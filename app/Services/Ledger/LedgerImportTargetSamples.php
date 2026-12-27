<?php

namespace App\Services\Ledger;

use App\Models\ColumnDefine;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use Illuminate\Support\Collection;

/**
 * 取り込み前の確認で画面に見せる、対象のレコードの例を集める（#633、IM-B06）。
 *
 * 種類（更新、承認済みの値の書き換え、承認済みの空欄の補填、取り込まない）ごとに、先に現れた LIMIT 件だけを持つ。
 * 総数は LedgerImportPreflight::counts() が数える。例の件数を総数として扱わないこと。
 * 書く先（LedgerImportCheckCsvWriter）を渡すと、全件を「確認結果の CSV」にも書く。見せる範囲は例と同じで、値は切らない。
 *
 * 例は既存のレコードの値を含むので、見せる範囲を記録の本文（RecordBody）と同じにする。
 * - 台帳を読めない利用者（LedgerDefinePolicy::ledgerView() が偽）には、値と呼び名を持たせない。
 *   行番号、レコード ID、項目名は構造の情報なので持たせる。
 * - 定義で隠した列（ColumnDefine::isHidden()）は、項目名も値も持たせず、変わる数だけを数える。
 *
 * 何が変わったかの判定は LedgerImportRowClassifier を使い、件数の分類と規則を共有する。
 */
final class LedgerImportTargetSamples
{
    /** 種類ごとに持つ例の数。 */
    public const LIMIT = 20;

    /** 1 件の例に持つ項目の数。超えた数は more_changes に入れる。 */
    public const CHANGES_PER_ROW = 5;

    /** 1 つの値に持つ文字の数。画面の状態として往復するので、長い文は変わる所の近くだけにする。 */
    public const VALUE_LENGTH = 80;

    /** 長い値を切り出すとき、変わる所の前に残す文字の数。 */
    private const EXCERPT_LEAD = 20;

    public const REASON_INVALID_ID = 'invalid_id';

    public const REASON_NOT_IN_LEDGER = 'not_in_ledger';

    /** @var array{updated: list<array<string, mixed>>, changed_approved: list<array<string, mixed>>, filled_approved: list<array<string, mixed>>, rejected: list<array<string, mixed>>} */
    private array $samples = ['updated' => [], 'changed_approved' => [], 'filled_approved' => [], 'rejected' => []];

    /** @var Collection<int, ColumnDefine> */
    private Collection $visibleColumns;

    /** @var list<int> */
    private array $hiddenColumnIds;

    private FormSaveSummary $formatter;

    private LedgerDiffProcessor $diffs;

    public function __construct(
        private readonly LedgerDefine $ledgerDefine,
        private readonly LedgerImportRowClassifier $classifier,
        private readonly ?LedgerImportCheckCsvWriter $checkCsv = null,
        private readonly RecordDisplayName $displayName = new RecordDisplayName,
    ) {
        [$hidden, $visible] = collect($ledgerDefine->column_define)
            ->partition(fn (ColumnDefine $column) => $column->isHidden());
        $this->visibleColumns = $visible->values();
        $this->hiddenColumnIds = $hidden->map(fn (ColumnDefine $column) => (int) $column->id)->values()->all();
        $this->formatter = new FormSaveSummary($this->visibleColumns, $this->diffs = new LedgerDiffProcessor);
    }

    /**
     * 既存のレコードを変える行を 1 件足す。その種類の例が LIMIT 件あれば、CSV にだけ書く。
     *
     * @param  string  $kind  updated、changed_approved、filled_approved（classifyExisting() の kind）
     * @param  int  $line  CSV の行番号（見出しを 1 行目とする）
     * @param  array<int, mixed>  $old
     * @param  array<int, mixed>  $new
     * @param  callable(): bool  $canView  台帳を読めるか。例を足すか CSV に書くときだけ呼ぶ
     */
    public function addChange(string $kind, int $line, Ledger $record, array $old, array $new, callable $canView): void
    {
        $wantsSample = count($this->samples[$kind]) < self::LIMIT;
        if (! $wantsSample && $this->checkCsv === null) {
            return;
        }

        $readable = $canView();
        $changed = $this->visibleColumns
            ->filter(fn (ColumnDefine $column) => $this->isChanged((int) $column->id, $old, $new))
            ->values();
        $name = $readable
            ? $this->displayName->describe($record, $this->visibleColumns, (string) $this->ledgerDefine->title)->label
            : null;
        $hiddenChanges = count(array_filter($this->hiddenColumnIds, fn (int $id) => $this->isChanged($id, $old, $new)));

        $this->checkCsv?->change($kind, $line, (int) $record->id, $name, $readable, $changed->map(fn (ColumnDefine $column): array => [
            'name' => (string) $column->name,
            'before' => $readable ? $this->fullValue($column, $old[(int) $column->id] ?? null) : null,
            'after' => $readable ? $this->fullValue($column, $new[(int) $column->id] ?? null) : null,
        ])->all(), $hiddenChanges);

        if (! $wantsSample) {
            return;
        }

        $this->samples[$kind][] = [
            'line' => $line,
            'ledger_id' => (int) $record->id,
            'name' => $this->clip($name),
            'readable' => $readable,
            'changes' => $changed->take(self::CHANGES_PER_ROW)->map(function (ColumnDefine $column) use ($readable, $old, $new): array {
                [$before, $after] = $readable
                    ? $this->excerpt(
                        $this->formatter->format($column, $old[(int) $column->id] ?? null),
                        $this->formatter->format($column, $new[(int) $column->id] ?? null),
                    )
                    : [null, null];

                return ['name' => (string) $column->name, 'before' => $before, 'after' => $after];
            })->all(),
            'more_changes' => max(0, $changed->count() - self::CHANGES_PER_ROW),
            'hidden_changes' => $hiddenChanges,
        ];
    }

    /**
     * 取り込まない行を 1 件足す。ID は CSV に書かれた文字をそのまま（長ければ切って）持つ。
     *
     * 別の台帳や別のテナントにある ID かどうかは、理由に出さない。
     */
    public function addRejected(int $line, string $rawId, string $reason): void
    {
        $this->checkCsv?->rejected($line, $rawId, $reason);

        if (count($this->samples['rejected']) >= self::LIMIT) {
            return;
        }

        $this->samples['rejected'][] = ['line' => $line, 'id' => $this->clip($rawId), 'reason' => $reason];
    }

    /**
     * 種類ごとの例を、CSV の行の順で返す。
     *
     * @return array{updated: list<array<string, mixed>>, changed_approved: list<array<string, mixed>>, filled_approved: list<array<string, mixed>>, rejected: list<array<string, mixed>>}
     */
    public function all(): array
    {
        return array_map(function (array $rows): array {
            usort($rows, fn (array $a, array $b) => $a['line'] <=> $b['line']);

            return $rows;
        }, $this->samples);
    }

    /**
     * @param  array<int, mixed>  $old
     * @param  array<int, mixed>  $new
     */
    private function isChanged(int $columnId, array $old, array $new): bool
    {
        return ! $this->classifier->isUnchanged([$columnId => $old[$columnId] ?? null], [$columnId => $new[$columnId] ?? null]);
    }

    /** CSV に書く値。画面の「（空）」は、値がその文字のときと区別できないので、空欄にする。 */
    private function fullValue(ColumnDefine $column, mixed $value): string
    {
        return $this->diffs->normalizeEmptyValue($value) === null ? '' : $this->formatter->format($column, $value);
    }

    /**
     * 前と後の値を、画面に持つ長さに切る。長い文の途中だけが変わると、先頭から切った 2 つが同じ文字になり
     * 区別できないので、最初に違う文字の少し前から切り出す。
     *
     * @return array{0: string, 1: string}
     */
    private function excerpt(string $before, string $after): array
    {
        if (mb_strlen($before) <= self::VALUE_LENGTH && mb_strlen($after) <= self::VALUE_LENGTH) {
            return [$before, $after];
        }

        $a = mb_str_split($before);
        $b = mb_str_split($after);
        $limit = min(count($a), count($b));
        $first = 0;
        while ($first < $limit && $a[$first] === $b[$first]) {
            $first++;
        }
        $start = $first < self::VALUE_LENGTH - self::EXCERPT_LEAD ? 0 : $first - self::EXCERPT_LEAD;

        return [$this->clip($before, $start), $this->clip($after, $start)];
    }

    private function clip(?string $text, int $start = 0): ?string
    {
        if ($text === null) {
            return null;
        }

        return ($start > 0 ? '…' : '')
            .mb_substr($text, $start, self::VALUE_LENGTH)
            .(mb_strlen($text) > $start + self::VALUE_LENGTH ? '…' : '');
    }
}
