<?php

namespace App\Imports;

use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDeletion;

/**
 * CSV インポートで書き込み先に使ってよい ID と、その既存の作成者・更新者を持つ（#499）。
 *
 * 使えるのは、今のテナントのこの定義にあるレコードと、この定義から削除してアーカイブに残るレコードの ID だけである。
 * upsert は MySQL で主キーだけを突き合わせ、テナントの絞り込みも通らないため、ここで先に絞る。
 * 取り込み（LedgerImport）と、取り込み前の確認（LedgerImportPreflight）が同じ判定を使う。
 */
final class LedgerImportTargets
{
    public const OWNER_COLUMNS = [
        'creator_id' => '[[[creator_id]]]',
        'modifier_id' => '[[[modifier_id]]]',
    ];

    /**
     * 行ごとの配列を持つと 1 件あたり数百バイトになるため、ID をキーにした整数の配列を 2 つ持つ。
     * 1 定義あたり最大 10 万件の前提（IMP-12 のユーザー回答）で数 MB に収まる。
     *
     * @param  array<int, int>  $creators  ID => 既存の作成者
     * @param  array<int, int>  $modifiers  ID => 既存の更新者
     * @param  array<int, true>  $deleted  この定義から削除した ID
     */
    private function __construct(
        private readonly array $creators,
        private readonly array $modifiers,
        private readonly array $deleted,
    ) {}

    /**
     * 定義のテナントで絞って読み込む。テナントの文脈に頼らず tenant_id を明示する。
     */
    public static function load(LedgerDefine $ledgerDefine): self
    {
        $creators = [];
        $modifiers = [];
        Ledger::query()
            ->where('tenant_id', $ledgerDefine->tenant_id)
            ->where('ledger_define_id', $ledgerDefine->id)
            ->select(['id', 'creator_id', 'modifier_id'])
            ->toBase()
            ->orderBy('id')
            ->chunk(5000, function ($rows) use (&$creators, &$modifiers) {
                foreach ($rows as $row) {
                    $creators[(int) $row->id] = (int) $row->creator_id;
                    $modifiers[(int) $row->id] = (int) $row->modifier_id;
                }
            });

        $deleted = LedgerDeletion::query()
            ->completed()
            ->where('tenant_id', $ledgerDefine->tenant_id)
            ->where('ledger_define_id', $ledgerDefine->id)
            ->pluck('ledger_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])
            ->all();

        return new self($creators, $modifiers, $deleted);
    }

    /**
     * CSV の ID 欄を整数にする。数字以外を含むものは null を返す。
     */
    public static function parseId(mixed $value): ?int
    {
        $value = trim((string) $value);

        return ctype_digit($value) ? (int) $value : null;
    }

    /**
     * この定義に今あるレコードの数。入れ替えのモードで削除のアーカイブへ移る件数になる。
     */
    public function currentCount(): int
    {
        return count($this->creators);
    }

    /**
     * 今は無く、この定義から削除してアーカイブに残る ID か。取り込むと同じ ID で入れ直される。
     */
    public function isRevival(int $id): bool
    {
        return ! isset($this->creators[$id]) && isset($this->deleted[$id]);
    }

    public function allows(int $id): bool
    {
        return isset($this->creators[$id]) || isset($this->deleted[$id]);
    }

    /**
     * 既存行を ID で引けるようにする（#498 §2.3 の版判定と上書きに使う）。
     *
     * モデルをそのまま返すのは、書き込み側が SELECT をやり直さずに fill()->save() へ渡すためである。
     * 全件を先読みすると 10 万件規模で content の分だけメモリを圧迫するため、
     * 呼び出し側（LedgerImportWriter）はチャンク（最大 1000 件）ごとにこのメソッドを呼ぶ。
     *
     * @param  list<int>  $ids
     * @return array<int, Ledger>
     */
    public function loadExistingRecords(string $tenantId, int $ledgerDefineId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        // #499 と同じ境界: このテナントのこの定義に属する行だけを読む。
        // 主キーを指名しないと、台帳の索引が選ばれ、チャンクごとに台帳の全件を読む。台帳が大きいほど遅くなる（#633）。
        return Ledger::query()
            ->fromIndex('PRIMARY')
            ->where('tenant_id', $tenantId)
            ->where('ledger_define_id', $ledgerDefineId)
            ->whereIn('id', $ids)
            ->get()
            ->keyBy(fn (Ledger $ledger) => (int) $ledger->id)
            ->all();
    }

    /**
     * 書き込む作成者・更新者と、既存行から別の利用者へ書き換わる箇所を決める。
     *
     * 取り込み（書き込み側）と取り込み前の確認が、この 1 つの規則を使う。
     * - 既存行: CSV に値があればそれを使う。作成者が空欄なら既存の作成者を保ち、更新者が空欄なら実行者にする。
     *   CSV の値が既存と違う列を書き換えとして返す。作成者はワークフローの申請者なので、空欄から黙って変えない。
     * - 新しく作る行（ID 空欄、削除済みから入れ直す行）: CSV に値が無ければ実行者にする。書き換えは返さない（利用者の判断で対象外）。
     *
     * @param  array<string, mixed>  $row  CSV の 1 行
     * @return array{creator_id: int, modifier_id: int, changes: list<array{ledger_id: int, field: string, from: int, to: int}>}
     */
    public function resolveOwners(?int $id, array $row, int $operatorId): array
    {
        $csv = [];
        foreach (self::OWNER_COLUMNS as $field => $header) {
            $csv[$field] = self::parseId($row[$header] ?? '');
        }

        if ($id === null || ! isset($this->creators[$id])) {
            return [
                'creator_id' => $csv['creator_id'] ?? $operatorId,
                'modifier_id' => $csv['modifier_id'] ?? $operatorId,
                'changes' => [],
            ];
        }

        $stored = ['creator_id' => $this->creators[$id], 'modifier_id' => $this->modifiers[$id]];
        $changes = [];
        foreach ($csv as $field => $to) {
            if ($to !== null && $to !== $stored[$field]) {
                $changes[] = ['ledger_id' => $id, 'field' => $field, 'from' => $stored[$field], 'to' => $to];
            }
        }

        return [
            'creator_id' => $csv['creator_id'] ?? $stored['creator_id'],
            'modifier_id' => $csv['modifier_id'] ?? $operatorId,
            'changes' => $changes,
        ];
    }
}
