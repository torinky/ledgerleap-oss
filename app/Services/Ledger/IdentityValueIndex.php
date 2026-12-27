<?php

namespace App\Services\Ledger;

use App\Models\ColumnDefine;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Services\Search\MroongaQuery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stancl\Tenancy\Database\TenantScope;

/**
 * 名前の逆引きの控え（#676 U2）。
 *
 * 自動採番の列と、印（disclose_identity）の付いた列の値を、記録ごとに `ledger_identity_values` へ入れる。
 * 値の重複を除いた集まりを、Mroonga の表 `ledger_identity_terms` に置き、Groonga の TokenTable の辞書にする。
 * 開いている記録の文の中から、他の記録の番号や名前を切り出すのは {@see self::lookup()} である。
 *
 * 辞書はテナントをまたぐ。切り出した語は必ず `ledger_identity_values` をテナントで絞って引くので、他のテナントの記録は出ない。
 * 辞書そのものは画面にも API にも出さない。
 */
class IdentityValueIndex
{
    public const VALUES_TABLE = 'ledger_identity_values';

    public const TERMS_TABLE = 'ledger_identity_terms';

    /** 控えに入れる値の長さ（文字数）。 */
    private const VALUE_MIN = 2;

    private const VALUE_MAX = 191;

    /** 逆引きで文として渡す、本文の先頭からの文字数。 */
    private const TEXT_LIMIT = 4000;

    /** 1 回の切り出しで受け取る語の上限。 */
    private const TOKEN_LIMIT = 500;

    private const INSERT_CHUNK = 500;

    /**
     * 控えに入れる列か。自動採番の列と、印の付いた列（印を付けられる型に限る）である。
     */
    public static function isMarkedColumn(mixed $column): bool
    {
        $type = (string) data_get($column, 'type');

        return $type === 'auto_number'
            || ((bool) data_get($column, 'disclose_identity') && ColumnDefine::canDiscloseType($type));
    }

    /**
     * 控えに入れる列の組。型の変更や印の付け外しで変わる。台帳定義の保存のとき、前と後を比べるために使う。
     *
     * @param  iterable<mixed>|null  $columns  ColumnDefine の並び、またはその配列
     * @return list<int>
     */
    public static function markedColumnIds(mixed $columns): array
    {
        $ids = [];
        foreach ($columns ?? [] as $column) {
            if (self::isMarkedColumn($column)) {
                $ids[] = (int) data_get($column, 'id');
            }
        }
        sort($ids);

        return $ids;
    }

    /**
     * その記録の行を消して入れ直し、辞書に新しい値を足す。辞書の語は足すだけで、消すのは {@see self::rebuildAll()} に任せる。
     */
    public function syncLedger(Ledger $ledger): void
    {
        DB::table(self::VALUES_TABLE)->where('ledger_id', $ledger->id)->delete();

        $ledger->loadMissing('define');
        $define = $ledger->define;
        $tenantId = $this->tenantIdOf($ledger);
        if (! $define || $tenantId === null) {
            return;
        }

        $marked = $this->markedColumns($define);
        if ($marked === []) {
            return;
        }

        $this->insertRows($this->rowsFor($ledger, $marked, $tenantId));
    }

    public function forgetLedger(int $ledgerId): void
    {
        DB::table(self::VALUES_TABLE)->where('ledger_id', $ledgerId)->delete();
    }

    public function forgetDefine(int $ledgerDefineId): void
    {
        DB::table(self::VALUES_TABLE)->where('ledger_define_id', $ledgerDefineId)->delete();
    }

    /**
     * その台帳定義の行を消して、記録を chunkById でたどって入れ直す。
     */
    public function rebuildDefine(LedgerDefine $define): void
    {
        $this->forgetDefine($define->id);

        $marked = $this->markedColumns($define);
        if ($marked === []) {
            return;
        }

        Ledger::withoutGlobalScope(TenantScope::class)
            ->where('ledger_define_id', $define->id)
            ->chunkById(500, function ($ledgers) use ($marked): void {
                $rows = [];
                foreach ($ledgers as $ledger) {
                    $tenantId = $this->tenantIdOf($ledger);
                    if ($tenantId === null) {
                        continue;
                    }
                    array_push($rows, ...$this->rowsFor($ledger, $marked, $tenantId));
                }
                $this->insertRows($rows);
            });
    }

    /**
     * テナント（省けば全部）を作り直し、使われなくなった辞書の語を消す。
     */
    public function rebuildAll(?string $tenantId = null): void
    {
        DB::table(self::VALUES_TABLE)
            ->when($tenantId !== null, fn ($q) => $q->where('tenant_id', $tenantId))
            ->delete();

        LedgerDefine::withoutGlobalScope(TenantScope::class)
            ->when($tenantId !== null, fn ($q) => $q->where('tenant_id', $tenantId))
            ->chunkById(100, function ($defines): void {
                foreach ($defines as $define) {
                    $this->rebuildDefine($define);
                }
            });

        $this->pruneTerms();
    }

    /**
     * 控えの値に 1 つも無くなった辞書の語を消す。
     */
    public function pruneTerms(): void
    {
        DB::statement(
            'DELETE FROM '.self::TERMS_TABLE.' WHERE NOT EXISTS (SELECT 1 FROM '.self::VALUES_TABLE.' v WHERE v.value = '.self::TERMS_TABLE.'.term)'
        );
    }

    /**
     * 開いている記録の文字の値の中から、他の記録の控えにある値を逆引きで探す。
     *
     * 手順は、文をつなぎ、TokenTable で辞書に載った語を切り出し、その語で控えをテナントと台帳定義で絞って引く。
     * 開いている記録自身の値（自分の番号や名前）は手がかりにしない。
     *
     * @param  list<int>  $defineIds  読める台帳定義
     * @return list<array{ledger_id: int, ledger_define_id: int, column_id: int, value: string}>
     */
    public function lookup(Ledger $ledger, array $defineIds, int $limit): array
    {
        if ($defineIds === [] || $limit < 1 || ! tenancy()->initialized) {
            return [];
        }
        $tenantId = (string) tenancy()->tenant->getTenantKey();

        $text = $this->textOf($ledger);
        if ($text === '') {
            return [];
        }

        $tokens = $this->tokenize($text);
        if ($tokens === []) {
            return [];
        }

        $own = [];
        $ledger->loadMissing('define');
        if ($ledger->define) {
            foreach ($this->rowsFor($ledger, $this->markedColumns($ledger->define), $tenantId) as $row) {
                $own[$row['value']] = true;
            }
        }
        $tokens = array_values(array_filter($tokens, fn (string $t) => ! isset($own[$t])));
        if ($tokens === []) {
            return [];
        }

        $found = DB::table(self::VALUES_TABLE)
            ->where('tenant_id', $tenantId)
            ->whereIn('ledger_define_id', $defineIds)
            ->where('ledger_id', '!=', $ledger->id)
            ->whereIn('value', $tokens)
            // 並べ替えない。多くの記録に入る値（担当者名など）で当てはまる行をすべて並べ替えると重くなる（#676 U3 の審査）。
            // 索引（tenant_id, value）を読み、上限に達したところで止める。並びは呼ぶ側が決める
            ->limit($limit)
            ->get(['ledger_id', 'ledger_define_id', 'column_id', 'value']);

        return $found->map(fn ($row) => [
            'ledger_id' => (int) $row->ledger_id,
            'ledger_define_id' => (int) $row->ledger_define_id,
            'column_id' => (int) $row->column_id,
            'value' => (string) $row->value,
        ])->all();
    }

    /**
     * Groonga の TokenTable で、文の中から辞書に載った語だけを切り出す。
     *
     * @return list<string>
     */
    private function tokenize(string $text): array
    {
        $command = 'tokenize '
            .MroongaQuery::groongaArg('TokenTable("table", "'.self::TERMS_TABLE.'")')
            .' '.MroongaQuery::groongaArg($text)
            .' NormalizerAuto';

        try {
            $result = DB::selectOne('SELECT mroonga_command(?) AS r', [$command]);
        } catch (\Throwable $e) {
            Log::warning('名前の逆引きの切り出しに失敗しました: '.$e->getMessage());

            return [];
        }

        $decoded = json_decode((string) ($result->r ?? ''), true);
        $tokens = [];
        // mroonga_command() は、応答のヘッダーを除いた本体（語の一覧）を返す
        foreach (is_array($decoded) ? $decoded : [] as $token) {
            $value = is_array($token) ? ($token['value'] ?? null) : null;
            if (is_string($value) && $value !== '') {
                $tokens[$value] = true;
            }
            if (count($tokens) >= self::TOKEN_LIMIT) {
                break;
            }
        }

        return array_map('strval', array_keys($tokens));
    }

    /**
     * 記録の文字の値（文字列と、配列の文字列の要素）をつなぎ、先頭から切る。改行は Groonga のコマンドを切るので空白にする。
     */
    private function textOf(Ledger $ledger): string
    {
        $parts = [];
        foreach ((array) $ledger->content as $value) {
            foreach (is_array($value) ? $value : [$value] as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $parts[] = $item;
                }
            }
        }

        $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', implode(' ', $parts)) ?? '';

        return trim(mb_substr($text, 0, self::TEXT_LIMIT));
    }

    /**
     * @return list<mixed>
     */
    private function markedColumns(LedgerDefine $define): array
    {
        return array_values(array_filter(
            iterator_to_array($define->column_define ?? [], false),
            fn ($column) => self::isMarkedColumn($column),
        ));
    }

    /**
     * @param  list<mixed>  $marked
     * @return list<array<string, mixed>>
     */
    private function rowsFor(Ledger $ledger, array $marked, string $tenantId): array
    {
        $now = now();
        $rows = [];
        $seen = [];
        $content = (array) $ledger->content;

        foreach ($marked as $column) {
            $columnId = (int) data_get($column, 'id');
            $raw = $content[$columnId] ?? null;
            foreach (is_array($raw) ? $raw : [$raw] as $value) {
                if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
                    continue;
                }
                $normalized = RelatedLedgerService::normalizeIdentifier((string) $value);
                $length = mb_strlen($normalized);
                if ($length < self::VALUE_MIN || $length > self::VALUE_MAX || isset($seen[$columnId."\0".$normalized])) {
                    continue;
                }
                $seen[$columnId."\0".$normalized] = true;
                $rows[] = [
                    'tenant_id' => $tenantId,
                    'ledger_define_id' => $ledger->ledger_define_id,
                    'ledger_id' => $ledger->id,
                    'column_id' => $columnId,
                    'value' => $normalized,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function insertRows(array $rows): void
    {
        foreach (array_chunk($rows, self::INSERT_CHUNK) as $chunk) {
            DB::table(self::VALUES_TABLE)->insert($chunk);
            DB::table(self::TERMS_TABLE)->insertOrIgnore(
                array_map(fn (string $term) => ['term' => $term], array_values(array_unique(array_column($chunk, 'value'))))
            );
        }
    }

    private function tenantIdOf(Ledger $ledger): ?string
    {
        if ($ledger->tenant_id !== null && $ledger->tenant_id !== '') {
            return (string) $ledger->tenant_id;
        }

        return tenancy()->initialized ? (string) tenancy()->tenant->getTenantKey() : null;
    }
}
