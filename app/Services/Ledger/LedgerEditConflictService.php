<?php

namespace App\Services\Ledger;

use App\Exceptions\LedgerEditConflictException;
use App\Models\Ledger;
use App\Models\LedgerDiff;

/**
 * 編集画面の保存が版の衝突（LedgerEditConflictException）になったとき、
 * ダイアログに出す内容を組む（#501 §2.4）。
 *
 * 画面を開いた時点の内容、今の内容、画面の値の 3 つを列ごとに比べ、
 * 相手だけが変えた列、自分だけが変えた列、両方が変えた列に分ける。
 * 添付の列は画面の値を保存に使わず DB の最新から組み立てる（ModifyColumn::mergeFilesForSave）ため、比べない。
 */
class LedgerEditConflictService
{
    public const KIND_THEIRS = 'theirs';

    public const KIND_MINE = 'mine';

    public const KIND_BOTH = 'both';

    /**
     * @param  array<int|string, mixed>  $screenContent  保存しようとした画面の content
     * @return array{
     *     ledger_id: int, base_diff_id: int, current_diff_id: int,
     *     modifier_name: string, modified_at: string,
     *     change_source: string|null, change_source_label: string, ledger_import_id: int,
     *     columns: array<int, array{id: int, name: string, kind: string}>,
     *     compare_url: string|null
     * }
     */
    public function describe(LedgerEditConflictException $conflict, array $screenContent): array
    {
        $ledger = Ledger::query()->with('define')->find($conflict->ledgerId);
        $summary = $this->changeSourceSummary($conflict->currentDiff);

        return [
            'ledger_id' => $conflict->ledgerId,
            'base_diff_id' => $conflict->expectedDiffId,
            'current_diff_id' => $conflict->actualDiffId,
            'modifier_name' => $summary['name'],
            'modified_at' => $summary['at'],
            'change_source' => $summary['source'],
            'change_source_label' => $summary['source_label'],
            'ledger_import_id' => $summary['ledger_import_id'],
            'columns' => $ledger ? $this->changedColumns($ledger, $conflict->expectedDiffId, $screenContent) : [],
            'compare_url' => $this->compareUrl($conflict),
        ];
    }

    /**
     * REST と MCP の更新が版の衝突になったとき、応答の本文を組む（#502 §2.4）。
     *
     * 画面の衝突と違い、「自分」は content_patch を当てた結果である。
     * 変わった列には、patch に含まれないが相手が変えた列も含む（AI が読み直す材料になる）。
     * 読んだ時点の内容が分からない（版が 0 など）ときは、今の内容と patch の差だけを both として返す。
     * compare_url は外部の契約に出さない。
     *
     * @param  array<int|string, mixed>  $contentPatch  送られてきた content_patch
     * @return array{
     *     expected_latest_diff_id: int,
     *     current_latest_diff_id: int,
     *     changed_by: array{name: string, at: string, source: string|null, source_label: string, ledger_import_id: int},
     *     changed_columns: array<int, array{id: int, name: string, kind: string}>
     * }
     */
    public function describeForApi(LedgerEditConflictException $conflict, array $contentPatch): array
    {
        $ledger = Ledger::query()->with('define')->find($conflict->ledgerId);

        if ($ledger === null) {
            return [
                'expected_latest_diff_id' => $conflict->expectedDiffId,
                'current_latest_diff_id' => $conflict->actualDiffId,
                'changed_by' => $this->changeSourceSummary($conflict->currentDiff),
                'changed_columns' => [],
            ];
        }

        // 読んだ時点の内容は 1 回だけ引き、分類と patch の適用で同じものを共有する
        $base = $this->baseContent($ledger->id, $conflict->expectedDiffId);

        return [
            'expected_latest_diff_id' => $conflict->expectedDiffId,
            'current_latest_diff_id' => $conflict->actualDiffId,
            'changed_by' => $this->changeSourceSummary($conflict->currentDiff),
            'changed_columns' => $this->changedColumnsAgainst(
                $ledger,
                $base,
                $this->contentAfterPatch($ledger, $base, $contentPatch)
            ),
        ];
    }

    /**
     * 今の版を誰が、いつ、どの経路で作ったか。
     *
     * 版の行が引けないときは、名前は「不明な利用者」、時刻は空文字、経路は null になる。
     * REST はそのまま返し、MCP は時刻を「日時不明」と書く（契約文書 §14.2）。
     *
     * @return array{name: string, at: string, source: string|null, source_label: string, ledger_import_id: int}
     */
    private function changeSourceSummary(?LedgerDiff $currentDiff): array
    {
        $source = $currentDiff?->change_source;
        $importId = (int) ($currentDiff->ledger_import_id ?? 0);
        $label = $source !== null ? __($source->labelKey()) : __('ledger.edit_conflict.source_unknown');
        if ($source?->isImport() && $importId > 0) {
            $label = __('ledger.edit_conflict.via_import', ['label' => $label, 'id' => $importId]);
        }

        return [
            'name' => (string) ($currentDiff?->modifier->name ?? __('ledger.edit_conflict.unknown_user')),
            'at' => $currentDiff?->created_at?->format('Y-m-d H:i') ?? '',
            'source' => $source?->value,
            'source_label' => $label,
            'ledger_import_id' => $importId,
        ];
    }

    /**
     * content_patch を当てた結果。読んだ時点の内容が分からないときは今の内容に当てる。
     *
     * これは書き込み側の LedgerService::applyContentPatch() の近似である。
     * 保存の直前に走る自動入力（calculateAutoFillValues()）と型ごとの正規化
     * （normalizeValues()）は通さないため、衝突の分類は「どの列を触ったか」の
     * 目安であり、保存後にできる値と厳密には一致しない。
     *
     * @param  array<int|string, mixed>|null  $base  読んだ時点の内容（分からなければ null）
     * @param  array<int|string, mixed>  $contentPatch
     * @return array<int|string, mixed>
     */
    private function contentAfterPatch(Ledger $ledger, ?array $base, array $contentPatch): array
    {
        $content = $base ?? $ledger->content;

        foreach ($contentPatch as $columnId => $value) {
            $content[$columnId] = $value;
        }

        return $content;
    }

    /**
     * 画面を開いた時点の内容。版の行のうち、その版以前で内容を持つ最新のもの（遷移の行は内容を持たない）。
     * 版が無い（0）、または内容を持つ行が見つからなければ null。
     *
     * @return array<int|string, mixed>|null
     */
    public function baseContent(int $ledgerId, int $baseDiffId): ?array
    {
        if ($baseDiffId <= 0) {
            return null;
        }

        $diffs = LedgerDiff::query()
            ->where('ledger_id', $ledgerId)
            ->where('id', '<=', $baseDiffId)
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        foreach ($diffs as $diff) {
            $content = $diff->content;
            if (is_array($content) && $content !== []) {
                return $content;
            }
        }

        return null;
    }

    /**
     * @param  array<int|string, mixed>  $screenContent
     * @return array<int, array{id: int, name: string, kind: string}>
     */
    private function changedColumns(Ledger $ledger, int $baseDiffId, array $screenContent): array
    {
        return $this->changedColumnsAgainst($ledger, $this->baseContent($ledger->id, $baseDiffId), $screenContent);
    }

    /**
     * 読んだ時点の内容を受け取って列を分類する。内容は呼び出し元で 1 回だけ引く。
     *
     * @param  array<int|string, mixed>|null  $base  読んだ時点の内容（分からなければ null）
     * @param  array<int|string, mixed>  $screenContent
     * @return array<int, array{id: int, name: string, kind: string}>
     */
    private function changedColumnsAgainst(Ledger $ledger, ?array $base, array $screenContent): array
    {
        $current = is_array($ledger->content) ? $ledger->content : [];
        $columns = [];

        foreach ($ledger->define?->column_define ?? [] as $column) {
            if ($column->type === 'files') {
                continue;
            }

            $id = (int) $column->id;
            $mine = $screenContent[$id] ?? null;
            $theirs = $current[$id] ?? null;

            // 画面を開いた時点の内容が分からないときは、今の内容と画面の値が違う列を両方の変更として扱う
            $original = $base === null ? null : ($base[$id] ?? null);
            $theirsChanged = $base === null ? ! $this->same($theirs, $mine) : ! $this->same($theirs, $original);
            $mineChanged = $base === null ? $theirsChanged : ! $this->same($mine, $original);

            if (! $theirsChanged && ! $mineChanged) {
                continue;
            }

            $columns[] = [
                'id' => $id,
                'name' => (string) $column->name,
                'kind' => match (true) {
                    $theirsChanged && $mineChanged => self::KIND_BOTH,
                    $theirsChanged => self::KIND_THEIRS,
                    default => self::KIND_MINE,
                },
            ];
        }

        return $columns;
    }

    /** 空文字、null、空配列は同じとみなして比べる。 */
    private function same(mixed $a, mixed $b): bool
    {
        $norm = fn ($v) => ($v === null || $v === '' || $v === []) ? null : json_encode($v, JSON_UNESCAPED_UNICODE);

        return $norm($a) === $norm($b);
    }

    private function compareUrl(LedgerEditConflictException $conflict): ?string
    {
        if ($conflict->actualDiffId <= 0 || tenant() === null) {
            return null;
        }

        return route('ledgerDiff.show', [
            'tenant' => tenant('id'),
            'ledgerId' => $conflict->ledgerId,
            'diffId' => $conflict->actualDiffId,
        ]);
    }
}
