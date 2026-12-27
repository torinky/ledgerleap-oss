<?php

namespace App\Services\Ledger;

use App\Enums\WorkflowStatus;
use App\Facades\Ledger\ColumnHtml;
use App\Models\AttachedFile;
use App\Models\ColumnDefine;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use Illuminate\Support\Collection;

/**
 * 記録 1 件の本文（行の展開・読むドロワー）に渡すデータを組む（#553 S1、計画 §2.1・§2.5・§2.6・§2.7）。
 *
 * 節ごとの列（表示レベルで絞らない全列。`isHidden()` の列は除く）、出す列（空でない列と直近の版で
 * 変わった列）、添付のファイル、コピーの文字列、要約の帯、直近の変更（変わった列、変更前の文字、版と日時と人）
 * を返す。描画は `resources/views/components/ledger-v2/record-body.blade.php` が担う。
 *
 * 権限の判定はしない。呼び出し側（RecordBodyController）が `ledgerView` を通した記録だけを渡すこと。
 */
class RecordBody
{
    public function __construct(
        private readonly AttachmentCellFiles $attachmentCellFiles,
        private readonly LedgerDiffProcessor $diffs,
    ) {}

    /**
     * @return array{
     *     record: Ledger,
     *     define: LedgerDefine,
     *     version: int,
     *     tenantId: string|null,
     *     displayName: string,
     *     recordName: RecordName,
     *     sections: list<array{name: string, changed: bool, fields: list<array<string, mixed>>}>,
     *     summary: array<string, mixed>,
     *     recent: array<string, mixed>|null,
     * }
     */
    public function forRecord(Ledger $ledger, string $variant, ?string $highlight = null): array
    {
        $define = $ledger->define;
        $tenantId = $ledger->tenant_id ?? tenant()?->getTenantKey();

        $columns = $this->visibleColumns($ledger);

        $changedOldValues = $this->changedColumnOldValues($ledger);
        $summary = new FormSaveSummary($columns);

        $includeEmpty = $variant !== 'reader';

        $fields = [];
        foreach ($columns as $column) {
            $id = (int) $column->id;
            $value = $ledger->content[$id] ?? null;
            $empty = $this->diffs->normalizeEmptyValue($value) === null;
            $changed = array_key_exists($id, $changedOldValues);

            // 値の無い項目は、全画面と行の展開では出す（全項目で入力漏れを探せる。#636 S1、メモ §12.1）。
            // 読むドロワーは今までどおり出さない。
            if ($empty && ! $changed && ! $includeEmpty) {
                continue;
            }

            $isFiles = in_array($column->type, ['file', 'files'], true);

            $fields[] = [
                'column' => $column,
                'id' => $id,
                'name' => (string) $column->name,
                'type' => (string) $column->type,
                // 項目の説明文（入力の手引き）と必須。詳細のページが出す（行の展開と読むパネルは必須の印だけ）。
                'hint' => trim((string) ($column->hint ?? '')),
                'required' => (bool) ($column->required ?? false),
                // 表示レベル（1 概要、2 詳細、3 全項目）。この値以下のレベルで出す。
                'level' => (int) ($column->display_level ?? 3),
                'empty' => $empty,
                'changed' => $changed,
                'copy' => $isFiles ? $this->filesCopy($value) : $summary->format($column, $value),
                'old_value' => $changed ? $this->formatValue($column, $changedOldValues[$id], $summary) : null,
                'html' => $isFiles || $empty
                    ? null
                    : ColumnHtml::setSource('record-body')
                        ->setVariant('v2')
                        ->show($column, $value, true, [], '', false, $ledger, $highlight, $tenantId)
                        ->toHtml(),
                'files' => $isFiles
                    ? $this->attachmentCellFiles->buildFiles(
                        $this->attachmentCellFiles->loadAttachments($ledger, $id),
                        $ledger,
                        $highlight,
                        null,
                        $tenantId,
                    )
                    : null,
            ];
        }

        $sections = $this->groupSections($fields);
        $recordName = app(RecordDisplayName::class)->describe($ledger, $columns, (string) $define->title);

        return [
            'record' => $ledger,
            'define' => $define,
            'version' => (int) $ledger->version,
            'tenantId' => $tenantId === null ? null : (string) $tenantId,
            'recordName' => $recordName,
            'displayName' => $recordName->text(),
            'sections' => $sections,
            'summary' => $this->summary($ledger, $tenantId),
            'recent' => $this->recentChange($ledger),
        ];
    }

    /**
     * 本文と同じ可視性の列で、記録の呼び名だけを返す（ブラウザーのタブの題に使う。本文は組まない）。
     * 閲覧の権限の判定は呼び出し側が行う。
     */
    public function recordName(Ledger $ledger): RecordName
    {
        return app(RecordDisplayName::class)->describe($ledger, $this->visibleColumns($ledger), (string) $ledger->define->title);
    }

    /**
     * 本文に出す列（利用者が隠せない、定義で隠した列を除く）。
     *
     * @return Collection<int, ColumnDefine>
     */
    private function visibleColumns(Ledger $ledger): Collection
    {
        return collect($ledger->define->column_define)
            ->reject(fn (ColumnDefine $column) => $column->isHidden())
            ->values();
    }

    /**
     * 直近の版で変わった列の ID と、変更前の値（生）を対応表で返す。前の版が無い（版 1）ときは空。
     *
     * @return array<int, mixed>
     */
    private function changedColumnOldValues(Ledger $ledger): array
    {
        $target = $this->diffs->findComparisonTargetDiff($ledger);
        if (! $target) {
            return [];
        }

        $result = $this->diffs->prepareContentDiff($ledger, $target);
        $map = [];

        foreach ($result['contentChanges'] ?? [] as $change) {
            $status = $change['status'] ?? 'unchanged';
            if ($status === 'unchanged' || $status === 'empty') {
                continue;
            }

            $columnId = (int) data_get($change['column_define'], 'id');
            $map[$columnId] = $change['old_value'] ?? null;
        }

        return $map;
    }

    /**
     * 節（column.group）ごとに列をまとめ、最初の列の order で節を並べる。
     *
     * @param  list<array<string, mixed>>  $fields
     * @return list<array{name: string, changed: bool, fields: list<array<string, mixed>>}>
     */
    private function groupSections(array $fields): array
    {
        $grouped = [];

        foreach ($fields as $field) {
            $group = $field['column']->group ?? __('ledger.form.group_default');
            $grouped[$group][] = $field;
        }

        uasort(
            $grouped,
            fn (array $a, array $b) => ($a[0]['column']->order ?? PHP_INT_MAX) <=> ($b[0]['column']->order ?? PHP_INT_MAX),
        );

        $sections = [];
        foreach ($grouped as $name => $sectionFields) {
            $sections[] = [
                'name' => (string) $name,
                'changed' => (bool) collect($sectionFields)->contains(fn (array $f) => $f['changed']),
                'fields' => $sectionFields,
            ];
        }

        return $sections;
    }

    /**
     * 要約の帯（§2.6）。状態、待っている人、版と変更履歴の入口、最終更新、添付の件数と合計、関連レコードの入口。
     *
     * @return array<string, mixed>
     */
    private function summary(Ledger $ledger, string|int|null $tenantId): array
    {
        $attachments = AttachedFile::query()
            ->where('ledger_id', $ledger->id)
            ->selectRaw('COUNT(*) as files, COALESCE(SUM(size), 0) as bytes')
            ->first();

        return [
            'workflow_enabled' => (bool) $ledger->define->workflow_enabled,
            'status' => $ledger->status,
            'waiting' => $this->waitingPerson($ledger),
            'version' => (int) $ledger->version,
            'updated_at' => $ledger->updated_at,
            'modifier_name' => $ledger->modifier?->name,
            'attachments' => [
                'files' => (int) ($attachments->files ?? 0),
                'bytes' => (int) ($attachments->bytes ?? 0),
            ],
            'show_url' => $tenantId === null
                ? null
                : route('ledger.show', ['tenant' => $tenantId, 'ledgerId' => $ledger->id]),
        ];
    }

    /**
     * いま誰の番か（§2.6）。workflow-status-card.blade.php の 20〜30 行と同じ判定。
     *
     * @return array{label: string, name: string}|null
     */
    private function waitingPerson(Ledger $ledger): ?array
    {
        $status = $ledger->status;

        if ($status === WorkflowStatus::PENDING_INSPECTION && $ledger->latestDiff?->inspector) {
            return ['label' => __('ledger.workflow.inspector'), 'name' => $ledger->latestDiff->inspector->name];
        }

        if ($status === WorkflowStatus::PENDING_APPROVAL && $ledger->latestDiff?->approver) {
            return ['label' => __('ledger.workflow.approver'), 'name' => $ledger->latestDiff->approver->name];
        }

        if ($status === WorkflowStatus::APPROVED && $ledger->latestDiff?->approver) {
            return ['label' => __('ledger.workflow.approved_by'), 'name' => $ledger->latestDiff->approver->name];
        }

        return null;
    }

    /**
     * 直近の変更（§2.7）。変わった列の版の遷移（v7 → v8）と、変えた日時と人。前の版が無いときは null。
     *
     * @return array<string, mixed>|null
     */
    private function recentChange(Ledger $ledger): ?array
    {
        $target = $this->diffs->findComparisonTargetDiff($ledger);
        if (! $target) {
            return null;
        }

        $latest = $ledger->latestDiff;

        // 版が無いときは `??` が拾う（null のオブジェクトでもプロパティ参照は警告にならない）。
        // `at` だけは `??` が無いので `?->` で受ける。
        return [
            'from_version' => (int) $target->version,
            'to_version' => (int) ($latest->version ?? $ledger->version),
            'at' => $latest?->created_at?->format('Y-m-d H:i'),
            'who' => $latest->modifier->name ?? '',
        ];
    }

    /**
     * 添付の列のコピー文字列。元のファイル名を改行でつなぐ（§2.5）。
     */
    private function filesCopy(mixed $value): string
    {
        if (! is_array($value)) {
            return '';
        }

        return implode("\n", array_filter(array_map(fn ($v) => is_string($v) ? $v : '', array_values($value)), fn ($v) => $v !== ''));
    }

    /**
     * 値を画面の語で書く。添付の列は元のファイル名を改行で、それ以外は FormSaveSummary::format()。
     */
    private function formatValue(ColumnDefine $column, mixed $value, FormSaveSummary $summary): string
    {
        if (in_array($column->type, ['file', 'files'], true)) {
            return $this->filesCopy($value);
        }

        return $summary->format($column, $value);
    }
}
