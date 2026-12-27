<?php

namespace App\Services\Ledger;

use App\Models\ColumnDefine;

/**
 * 保存前の確認に載せる、変更の一覧と入力した値の一覧を作る（#527 の段階 2、計画 §5.5）。
 *
 * 画面の値と、開いたときの値（保存済みの記録）を比べる。保存はしない。
 * 元へ戻した項目は変更から外す（「前」と「後」が同じなら一覧に出さない）。
 * 添付は中身を比べず、件数と、足した名前と外す名前で示す（保存するまで確定しない）。
 */
final class FormSaveSummary
{
    /**
     * @param  iterable<ColumnDefine>  $columns  画面に出す列（隠し列は呼び出し側で除く）
     */
    private readonly LedgerDiffProcessor $diffs;

    public function __construct(private readonly iterable $columns, ?LedgerDiffProcessor $diffs = null)
    {
        // 「空」の規則は履歴タブの差分と同じものを使う（LedgerDiffProcessor::normalizeEmptyValue）
        $this->diffs = $diffs ?? new LedgerDiffProcessor;
    }

    /**
     * 変更した項目。画面の並び順で返す。
     *
     * @param  array<int, mixed>  $original  開いたときの値（列 ID => 値）
     * @param  array<int, mixed>  $current  今の値
     * @param  array<int, array{before: int, added: list<string>, removed: list<string>}>  $files  添付の列ごとの差（列 ID => 差）
     * @return list<array{id: int, name: string, before: string, after: string}>
     */
    public function changes(array $original, array $current, array $files = []): array
    {
        $rows = [];
        foreach ($this->columns as $column) {
            $id = (int) $column->id;

            if ($column->type === 'files') {
                $delta = $files[$id] ?? null;
                if ($delta === null || ($delta['added'] === [] && $delta['removed'] === [])) {
                    continue;
                }
                $after = $delta['before'] + count($delta['added']) - count($delta['removed']);
                $detail = array_filter([
                    $delta['added'] !== [] ? __('ledger.form_v2.confirm_files_added', ['names' => $this->names($delta['added'])]) : null,
                    $delta['removed'] !== [] ? __('ledger.form_v2.confirm_files_removed', ['names' => $this->names($delta['removed'])]) : null,
                ]);
                $rows[] = [
                    'id' => $id,
                    'name' => (string) $column->name,
                    'before' => __('ledger.form_v2.confirm_count', ['count' => $delta['before']]),
                    'after' => __('ledger.form_v2.confirm_files_after', [
                        'count' => $after,
                        'detail' => implode(__('ledger.form_v2.confirm_detail_separator'), $detail),
                    ]),
                ];

                continue;
            }

            if ($this->same($original[$id] ?? null, $current[$id] ?? null)) {
                continue;
            }

            $rows[] = [
                'id' => $id,
                'name' => (string) $column->name,
                'before' => $this->format($column, $original[$id] ?? null),
                'after' => $this->format($column, $current[$id] ?? null),
            ];
        }

        return $rows;
    }

    /**
     * 入力のある項目（作成の確認で「入力した値を確認する」に載せる）。
     *
     * @param  array<int, mixed>  $current
     * @param  array<int, int>  $fileCounts  添付の列ごとの件数（列 ID => 件数）
     * @return list<array{id: int, name: string, value: string}>
     */
    public function filled(array $current, array $fileCounts = []): array
    {
        $rows = [];
        foreach ($this->columns as $column) {
            $id = (int) $column->id;

            if ($column->type === 'files') {
                if (($fileCounts[$id] ?? 0) > 0) {
                    $rows[] = ['id' => $id, 'name' => (string) $column->name, 'value' => __('ledger.form_v2.confirm_count', ['count' => $fileCounts[$id]])];
                }

                continue;
            }

            if ($this->isEmpty($current[$id] ?? null)) {
                continue;
            }
            $rows[] = ['id' => $id, 'name' => (string) $column->name, 'value' => $this->format($column, $current[$id])];
        }

        return $rows;
    }

    /** 値を画面の語で書く。空は「（空）」、複数の値は読点で並べ、数値は単位を添える。 */
    public function format(ColumnDefine $column, mixed $value): string
    {
        if ($this->isEmpty($value)) {
            return __('ledger.form_v2.confirm_empty');
        }

        if (is_array($value)) {
            return $this->names(array_map(fn ($v) => $this->scalarText($v), $value));
        }

        $unit = $column->type === 'number' ? ($column->options['unit'] ?? null) : null;

        return $this->scalarText($value).(is_string($unit) && $unit !== '' ? ' '.$unit : '');
    }

    /** @param  list<string>  $names */
    private function names(array $names): string
    {
        return implode(__('ledger.form_v2.confirm_list_separator'), $names);
    }

    /** 文字にできない値（入れ子の配列など）は、JSON で書く。警告を出さず、比較でも同じ文字になる。 */
    private function scalarText(mixed $value): string
    {
        return is_scalar($value) || $value === null ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE);
    }

    private function isEmpty(mixed $value): bool
    {
        return $this->diffs->normalizeEmptyValue($value) === null;
    }

    /** 空どうしは同じ。複数の値は順序を問わない。数値と文字は、画面の値が文字なので文字として比べる。 */
    private function same(mixed $a, mixed $b): bool
    {
        if ($this->isEmpty($a) && $this->isEmpty($b)) {
            return true;
        }
        if (is_array($a) || is_array($b)) {
            $x = array_map(fn ($v) => $this->scalarText($v), array_values((array) $a));
            $y = array_map(fn ($v) => $this->scalarText($v), array_values((array) $b));
            sort($x);
            sort($y);

            return $x === $y;
        }

        return $this->scalarText($a) === $this->scalarText($b);
    }
}
