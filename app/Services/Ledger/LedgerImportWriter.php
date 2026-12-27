<?php

namespace App\Services\Ledger;

use App\Enums\LedgerDiffChangeSource;
use App\Enums\LedgerImportAttachmentStatus;
use App\Enums\WorkflowStatus;
use App\Imports\LedgerImport;
use App\Imports\LedgerImportTargets;
use App\Models\AttachedFile;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\LedgerImportAttachment;
use App\Models\User;
use App\Policies\LedgerDefinePolicy;
use App\Services\WorkflowService;

/**
 * CSV 取り込みのチャンク（最大 1000 行）を受け取り、分類・整形・版・状態・待ち件数をまとめて書く（#498 §2.3〜§2.9）。
 *
 * 契約（計画書 §3 スプリント 2）:
 * - 各行は import_attach 以外の 5 値（§2.3）か「変化なし」「対象外」のどれか 1 つに分類される。
 * - 版を作った行は ledgers.latest_diff_id がその版を指し、version が 1 つ進む。
 * - 境界の判定は LedgerImportTargets::allows() を使う（#499 の境界を弱めない）。
 * - 新規行には tenant_id を明示する（#499）。
 * - 変わらない行は ledgers にも ledger_diffs にも書かない（§2.3）。
 * - 承認済みの値の書き換えは、確認（$acknowledgements の approved_value_change）が無ければ書かない（§2.4）。
 */
class LedgerImportWriter
{
    public function __construct(
        private readonly WorkflowService $workflowService,
        private readonly LedgerImportRowClassifier $classifier = new LedgerImportRowClassifier,
        private readonly LedgerImportAttachmentReuseService $reuseService = new LedgerImportAttachmentReuseService,
    ) {}

    /**
     * 点検（LedgerImportPreflight）と書き込みが共有する件数の語彙（#498 §3 スプリント 3）。
     * 点検はここに無いキー（状態ごとの内訳など）を自分の戻り値へ別に足してよいが、
     * 両方が数えるキーはここで 1 つに揃える。
     */
    public const EMPTY_COUNTS = [
        'created' => 0,
        'revived' => 0,
        'updated' => 0,
        'unchanged' => 0,
        'filled_approved' => 0,
        'changed_approved' => 0,
        'approved_change_blocked' => 0,
        'rejected' => 0,
        'owner_changed' => 0,
        'numeric_date_kept' => 0,
        'skipped_retry' => 0,
        'attachment_pending' => 0,
        'attachment_dropped' => 0,
        'attachment_reused' => 0,
        'timestamp_fallback' => 0,
        'duplicate_id' => 0,
    ];

    /**
     * @param  array<int, array<string, mixed>>  $rows  import_row（1 始まりの CSV データ行番号）=> CSV の 1 行
     * @param  array<string, mixed>  $acknowledgements  ledger_imports.acknowledgements
     * @param  callable(int): void|null  $onCreated  新規・再作成の行を保存した直後に呼ぶ（#498 §2.8 の孤児行検出用）
     * @return array<string, int|list<array{ledger_id:int,field:string,from:int,to:int}>>
     */
    public function writeRows(
        LedgerDefine $ledgerDefine,
        int $ledgerImportId,
        int $mode,
        array $acknowledgements,
        array $rows,
        LedgerImportTargets $targets,
        int $operatorId,
        ?callable $onCreated = null,
    ): array {
        // ledger_diffs と activity_log の tenant_id は BelongsToTenant が tenancy から埋める。
        // 初期化されていないと空で書かれ、履歴タブにも活動の画面にも出ない（#498 S3 の実機確認で発覚）。
        // キューのジョブ側で初期化する。ここでは書く前に止める。
        if (! tenancy()->initialized || tenant()?->getTenantKey() !== $ledgerDefine->tenant_id) {
            throw new \LogicException("取り込みは台帳定義のテナント（{$ledgerDefine->tenant_id}）を初期化してから書き込む。");
        }

        $counts = self::EMPTY_COUNTS;
        $ownerChanges = [];
        $seenIds = [];
        $createdIds = [];
        // 版を作った行（RAG の索引を積む対象）。取り込みの締めがこれを使う（#498 §11.2）。
        $versionedIds = [];

        if ($rows === []) {
            return $counts + ['owner_changes' => $ownerChanges, 'seen_ids' => $seenIds, 'created_ids' => $createdIds, 'versioned_ids' => $versionedIds];
        }

        // #498 §2.8: 同じ取り込みをやり直しても、既に版がある行は飛ばす。
        $alreadyVersioned = LedgerDiff::query()
            ->where('ledger_import_id', $ledgerImportId)
            ->whereIn('import_row', array_keys($rows))
            ->pluck('import_row')
            ->all();
        foreach ($alreadyVersioned as $rowNumber) {
            unset($rows[$rowNumber]);
            $counts['skipped_retry']++;
        }

        if ($rows === []) {
            return $counts + ['owner_changes' => $ownerChanges, 'seen_ids' => $seenIds, 'created_ids' => $createdIds, 'versioned_ids' => $versionedIds];
        }

        // フェーズ1: 書き込まずに分類する。
        $plans = [];
        $existingIdsNeeded = [];
        // #498 §3: CSV 内で同じ ID が複数回現れる行は、点検で拒むのが望ましいが（メモ §8）、
        // 書き込み側でも 2 行目以降を対象外にして数える（同一チャンク内の防御）。
        $seenInThisCall = [];

        foreach ($rows as $rowNumber => $row) {
            // 新規登録のみのモードは ID を読まず、すべて新しく作る。
            // 入れ替えモード（#498 §2.6）は上書きと同じく ID を読み、CSV に無い ID だけを締めで
            // アーカイブへ移す（LedgerImportPreflight::collection() と同じ判定）。
            $readsId = in_array($mode, [LedgerImport::MODE_UPDATE, LedgerImport::MODE_DESTOROY], true);
            $rawId = $readsId ? trim((string) ($row['[[[id]]]'] ?? '')) : '';
            $id = null;

            if ($rawId !== '') {
                $parsed = LedgerImportTargets::parseId($rawId);
                if ($parsed === null || ! $targets->allows($parsed)) {
                    $counts['rejected']++;

                    continue;
                }

                if (isset($seenInThisCall[$parsed])) {
                    $counts['duplicate_id']++;

                    continue;
                }
                $seenInThisCall[$parsed] = true;

                $id = $parsed;
                $seenIds[] = $id;
            }

            if ($id !== null && ! $targets->isRevival($id)) {
                $existingIdsNeeded[$id] = true;
            }

            $plans[$rowNumber] = ['row' => $row, 'id' => $id];
        }

        $existing = $targets->loadExistingRecords(
            (string) $ledgerDefine->tenant_id,
            $ledgerDefine->id,
            array_keys($existingIdsNeeded)
        );

        // 同一チャンクに同じ ID が複数回現れても、判定は常に取り込み前の値で行う。書き込みは
        // $existing のモデルを書き換えるため、スナップショットを持たないと 2 行目以降が 1 行目の
        // 結果（状態が作成中へ戻った等）を見て承認済みの書き換えの確認を素通りしてしまう（§2.4）。
        $baselines = [];
        foreach ($existing as $id => $record) {
            $baselines[$id] = [
                'content' => is_array($record->content) ? $record->content : [],
                'status' => $record->status,
                'latest_diff_id' => (int) $record->latest_diff_id,
            ];
        }

        // 承認済みで前の担当者の待ち件数を減らす必要がある行のため、latest_diff_id をまとめて引く。
        $pendingHandlerDiffIds = [];
        foreach ($existing as $record) {
            if (in_array($record->status, [WorkflowStatus::PENDING_INSPECTION, WorkflowStatus::PENDING_APPROVAL], true)
                && (int) $record->latest_diff_id > 0) {
                $pendingHandlerDiffIds[(int) $record->latest_diff_id] = true;
            }
        }
        $handlers = $pendingHandlerDiffIds === [] ? [] : LedgerDiff::query()
            ->whereIn('id', array_keys($pendingHandlerDiffIds))
            ->get(['id', 'inspector_id', 'approver_id'])
            ->keyBy('id')
            ->all();

        $workflowEnabled = (bool) $ledgerDefine->workflow_enabled;
        $importTime = now();
        $fileColumnIds = $this->classifier->fileColumnIds($ledgerDefine);

        // #498 スプリント 4a（ADR 8）: チャンクの全行の JSON のハッシュ名をまとめて 1 回で引く。
        // 行ごとに問い合わせない（計画書 §3 契約）。
        $candidateHashes = [];
        if ($fileColumnIds !== []) {
            foreach ($plans as $plan) {
                $planId = $plan['id'];
                $planBaseline = $planId !== null ? ($baselines[$planId] ?? null) : null;
                $candidateHashes = array_merge(
                    $candidateHashes,
                    $this->classifier->collectCandidateHashedBasenames($ledgerDefine, $plan['row'], $planBaseline['content'] ?? null)
                );
            }
        }
        $reusableAttachments = $candidateHashes === [] ? [] : $this->reuseService->findCandidates($ledgerDefine->id, $candidateHashes);
        // 実行者が取り込み先の台帳定義を閲覧できなければ、候補があっても付け直さない（ADR 8 の境界）。
        // 判定はチャンクごとに 1 回でよい（計画書 §3 契約）。
        $canReuseAttachments = $reusableAttachments === [] ? false : $this->operatorCanReuse($ledgerDefine, $operatorId);

        // レビュー F3（計画書メモ §12.7 処置5）: 添付待ちを書くとき、同じレコード・同じ列・同じ
        // 元の名前（NFC、大文字小文字を区別しない）の、attached ではない行が既にあれば重ねて
        // 作らない。既存の行はチャンクごとに 1 回のクエリで引く。cancelled はまだ無い（4b で
        // 追加）ので、いまは attached だけを除外の対象にする。追加されたら cancelled も除く。
        $pendingLookupLedgerIds = [];
        foreach ($plans as $plan) {
            if ($plan['id'] !== null) {
                $pendingLookupLedgerIds[$plan['id']] = true;
            }
        }
        $seenPendingKeys = [];
        if ($pendingLookupLedgerIds !== []) {
            foreach (
                LedgerImportAttachment::query()
                    ->whereIn('ledger_id', array_keys($pendingLookupLedgerIds))
                    ->where('status', '!=', LedgerImportAttachmentStatus::ATTACHED)
                    ->get(['ledger_id', 'column_id', 'filename']) as $existingPending
            ) {
                $seenPendingKeys[$this->pendingDedupeKey(
                    (int) $existingPending->ledger_id,
                    (int) $existingPending->column_id,
                    (string) $existingPending->filename
                )] = true;
            }
        }

        foreach ($plans as $rowNumber => $plan) {
            $row = $plan['row'];
            $id = $plan['id'];
            $existingRecord = $id !== null ? ($existing[$id] ?? null) : null;
            $baseline = $id !== null ? ($baselines[$id] ?? null) : null;
            $isRevival = $id !== null && $existingRecord === null && $targets->isRevival($id);

            $owners = $targets->resolveOwners($id, $row, $operatorId);

            $built = $this->classifier->buildContent(
                $ledgerDefine, $row, $baseline['content'] ?? null, $reusableAttachments, $canReuseAttachments
            );
            $normalized = $this->classifier->normalize($ledgerDefine, $built['content'], $built['numeric_date_columns']);
            $pendingAttachments = $built['pending_attachments'];
            $reuseAttachments = $built['reuse_attachments'];
            $counts['numeric_date_kept'] += count($built['numeric_date_columns']);
            $counts['attachment_dropped'] += $built['dropped_attachments'];

            $resolveTimestamps = function () use ($row, $importTime, &$counts): array {
                [$timestamps, $timestampCounts] = $this->classifier->resolveTimestamps($row, $importTime);
                foreach ($timestampCounts as $key => $value) {
                    $counts[$key] = ($counts[$key] ?? 0) + $value;
                }

                return $timestamps;
            };

            if ($id === null) {
                $timestamps = $resolveTimestamps();
                // 新規行は ledger id が保存まで決まらないため、控えは ledgers を保存した直後
                // （版を書く前、$onCreated と同じ位置）に作る（計画書 §3 契約）。
                $wrappedOnCreated = function (int $newId) use ($ledgerImportId, $reuseAttachments, &$counts, $onCreated): void {
                    $this->recordReuseControls($ledgerImportId, $newId, $reuseAttachments, $counts);
                    if ($onCreated !== null) {
                        $onCreated($newId);
                    }
                };
                $this->writeNew(
                    $ledgerDefine, $ledgerImportId, $rowNumber, $normalized, $owners,
                    $timestamps, $workflowEnabled, LedgerDiffChangeSource::IMPORT_CREATE, $counts, 'created',
                    null, $wrappedOnCreated
                );
                $newLedgerId = $counts['__last_ledger_id'] ?? null;
                unset($counts['__last_ledger_id']);
                $createdIds[] = (int) $newLedgerId;
                $versionedIds[] = (int) $newLedgerId;
                $this->recordPendingAttachments($ledgerImportId, (int) $newLedgerId, $pendingAttachments, $counts, $seenPendingKeys);
                $this->applyAttachmentReuse($ledgerDefine, $ledgerImportId, (int) $newLedgerId, $reuseAttachments, $operatorId, $counts);

                continue;
            }

            if ($isRevival) {
                $timestamps = $resolveTimestamps();
                $wrappedOnCreated = function (int $newId) use ($ledgerImportId, $reuseAttachments, &$counts, $onCreated): void {
                    $this->recordReuseControls($ledgerImportId, $newId, $reuseAttachments, $counts);
                    if ($onCreated !== null) {
                        $onCreated($newId);
                    }
                };
                $this->writeNew(
                    $ledgerDefine, $ledgerImportId, $rowNumber, $normalized, $owners,
                    $timestamps, $workflowEnabled, LedgerDiffChangeSource::IMPORT_REVIVE, $counts, 'revived',
                    $id, $wrappedOnCreated
                );
                unset($counts['__last_ledger_id']);
                $createdIds[] = $id;
                $versionedIds[] = $id;
                $this->recordPendingAttachments($ledgerImportId, $id, $pendingAttachments, $counts, $seenPendingKeys);
                $this->applyAttachmentReuse($ledgerDefine, $ledgerImportId, $id, $reuseAttachments, $operatorId, $counts);

                continue;
            }

            if ($existingRecord === null) {
                // allows() は真だが、既存でも削除済みでもない（想定外）。安全側で対象外にする。
                $counts['rejected']++;

                continue;
            }

            $this->recordPendingAttachments($ledgerImportId, $id, $pendingAttachments, $counts, $seenPendingKeys);

            $existingContentSorted = $baseline['content'];
            ksort($existingContentSorted, SORT_NUMERIC);
            $newContentSorted = $normalized;
            ksort($newContentSorted, SORT_NUMERIC);

            $oldStatus = $baseline['status'];
            $classification = $this->classifier->classifyExisting(
                $existingContentSorted,
                $newContentSorted,
                $oldStatus,
                $workflowEnabled,
                ($acknowledgements['approved_value_change'] ?? false) === true,
                $fileColumnIds,
            );

            if ($classification['kind'] === 'unchanged') {
                $counts['unchanged']++;

                continue;
            }

            // ここから先は実際に書き込む行だけである。内容が変わらない行は ledgers にも
            // ledger_diffs にも書かないため（§2.3）、作成者・更新者の差し替えも起きない。
            // 書かない行を owner_changed に数えると、活動記録の主張と実データが食い違う。
            if ($classification['kind'] === 'approved_change_blocked') {
                $counts['approved_change_blocked']++;

                continue;
            }

            foreach ($owners['changes'] as $change) {
                $counts['owner_changed']++;
                $ownerChanges[] = $change;
            }

            // 書き込みで latest_diff_id が新しい版へ変わる（共有インスタンス）ため、
            // 前の担当者を引くために取り込み前の値を控える。
            $oldLatestDiffId = $baseline['latest_diff_id'];

            // 既存行は行を書く前に控えを作る（計画書 §3、§7「付け直しの途中で止まる」）。
            $this->recordReuseControls($ledgerImportId, $id, $reuseAttachments, $counts);

            $timestamps = $resolveTimestamps();
            $this->writeExisting(
                $ledgerDefine, $ledgerImportId, $rowNumber, $existingRecord, $normalized, $owners,
                $timestamps, $classification['new_status'], $classification['change_source']
            );
            $counts[$classification['kind']]++;
            $versionedIds[] = $id;
            $this->applyAttachmentReuse($ledgerDefine, $ledgerImportId, $id, $reuseAttachments, $operatorId, $counts);

            if ($classification['kind'] === 'updated'
                && $workflowEnabled
                && in_array($oldStatus, [WorkflowStatus::PENDING_INSPECTION, WorkflowStatus::PENDING_APPROVAL], true)
            ) {
                $handler = $oldLatestDiffId > 0 ? ($handlers[$oldLatestDiffId] ?? null) : null;
                $handlerId = $oldStatus === WorkflowStatus::PENDING_INSPECTION ? $handler?->inspector_id : $handler?->approver_id;
                if ($handlerId) {
                    $taskType = $oldStatus === WorkflowStatus::PENDING_INSPECTION ? 'inspection' : 'approval';
                    $this->workflowService->decrementPendingTaskCount((int) $handlerId, $taskType);
                }
            }
        }

        return $counts + ['owner_changes' => $ownerChanges, 'seen_ids' => $seenIds, 'created_ids' => $createdIds, 'versioned_ids' => $versionedIds];
    }

    /**
     * @param  array<string,int>  $counts  参照渡し。created_at/updated_at の書き込み結果と ledger id を持ち帰る。
     * @param  callable(int): void|null  $onCreated  行を保存した直後に呼ぶ
     */
    private function writeNew(
        LedgerDefine $ledgerDefine,
        int $ledgerImportId,
        int $rowNumber,
        array $content,
        array $owners,
        array $timestamps,
        bool $workflowEnabled,
        LedgerDiffChangeSource $changeSource,
        array &$counts,
        string $countKey,
        ?int $explicitId = null,
        ?callable $onCreated = null,
    ): void {
        $status = $workflowEnabled ? WorkflowStatus::DRAFT : WorkflowStatus::NONE;

        $ledger = new Ledger([
            'id' => $explicitId,
            'ledger_define_id' => $ledgerDefine->id,
            'content' => $content,
            'content_attached' => [],
            'creator_id' => $owners['creator_id'],
            'modifier_id' => $owners['modifier_id'],
            'status' => $status,
            'version' => 1,
        ]);
        $ledger->tenant_id = $ledgerDefine->tenant_id;
        $ledger->setRelation('define', $ledgerDefine);
        $ledger->created_at = $timestamps['created_at'];
        $ledger->updated_at = $timestamps['updated_at'];
        // latest_diff_id の追記まで無効化を保つ。true に戻した状態で update() すると
        // updated_at が「今」に上書きされ、CSV の値を消してしまう。
        $ledger->timestamps = false;
        // #498 §2.3: 行ごとの活動記録は作らない。取り込み 1 回の活動記録で追える。
        $ledger->disableLogging();
        $ledger->save();

        // 版を書く前に知らせる。ここで止まっても孤児行として数えられる（#498 §2.8）。
        if ($onCreated !== null) {
            $onCreated($ledger->id);
        }

        $diff = LedgerDiff::create([
            'ledger_id' => $ledger->id,
            'tenant_id' => $ledgerDefine->tenant_id,
            'content' => $ledger->content,
            'column_define' => $ledgerDefine->column_define,
            'ledger_define_id' => $ledgerDefine->id,
            'creator_id' => $owners['creator_id'],
            'modifier_id' => $owners['modifier_id'],
            'status' => $status,
            'version' => 1,
            'completed_inspector_role_ids' => [],
            'completed_approver_role_ids' => [],
            'change_source' => $changeSource,
            'ledger_import_id' => $ledgerImportId,
            'import_row' => $rowNumber,
            'source_updated_at' => $timestamps['updated_at'],
        ]);
        $ledger->update(['latest_diff_id' => $diff->id]);
        $ledger->timestamps = true;

        $counts[$countKey]++;
        $counts['__last_ledger_id'] = $ledger->id;
    }

    private function writeExisting(
        LedgerDefine $ledgerDefine,
        int $ledgerImportId,
        int $rowNumber,
        Ledger $ledger,
        array $content,
        array $owners,
        array $timestamps,
        WorkflowStatus $status,
        LedgerDiffChangeSource $changeSource,
    ): void {
        $newVersion = (int) $ledger->version + 1;

        $ledger->setRelation('define', $ledgerDefine);
        $ledger->fill([
            'content' => $content,
            'modifier_id' => $owners['modifier_id'],
            'creator_id' => $owners['creator_id'],
            'status' => $status,
            'version' => $newVersion,
        ]);
        // #498 §2.2: CSV の created_at/updated_at は新規・既存の両方に適用する。
        $ledger->created_at = $timestamps['created_at'];
        $ledger->updated_at = $timestamps['updated_at'];
        $ledger->timestamps = false;
        // #498 §2.3: 行ごとの活動記録は作らない。取り込み 1 回の活動記録で追える。
        $ledger->disableLogging();
        $ledger->save();

        $diff = LedgerDiff::create([
            'ledger_id' => $ledger->id,
            'tenant_id' => $ledgerDefine->tenant_id,
            'content' => $ledger->content,
            'column_define' => $ledgerDefine->column_define,
            'ledger_define_id' => $ledgerDefine->id,
            'creator_id' => $owners['creator_id'],
            'modifier_id' => $owners['modifier_id'],
            'status' => $status,
            'version' => $newVersion,
            'completed_inspector_role_ids' => [],
            'completed_approver_role_ids' => [],
            'change_source' => $changeSource,
            'ledger_import_id' => $ledgerImportId,
            'import_row' => $rowNumber,
            'source_updated_at' => $timestamps['updated_at'],
        ]);
        $ledger->update(['latest_diff_id' => $diff->id]);
        $ledger->timestamps = true;
    }

    /**
     * @param  list<array{column_id:int,filename:string}>  $pendingAttachments
     * @param  array<string,int>  $counts  参照渡し
     * @param  array<string,true>  $seenPendingKeys  参照渡し。チャンクの中で既に作った（または
     *                                               既存の）添付待ちの鍵。レビュー F3（計画書メモ
     *                                               §12.7 処置5）
     */
    private function recordPendingAttachments(int $ledgerImportId, int $ledgerId, array $pendingAttachments, array &$counts, array &$seenPendingKeys): void
    {
        foreach ($pendingAttachments as $pending) {
            $key = $this->pendingDedupeKey($ledgerId, $pending['column_id'], $pending['filename']);
            if (isset($seenPendingKeys[$key])) {
                continue;
            }
            $seenPendingKeys[$key] = true;

            LedgerImportAttachment::create([
                'ledger_import_id' => $ledgerImportId,
                'ledger_id' => $ledgerId,
                'column_id' => $pending['column_id'],
                'filename' => $pending['filename'],
                'status' => LedgerImportAttachmentStatus::PENDING,
                'attached_file_id' => 0,
            ]);
            $counts['attachment_pending']++;
        }
    }

    /**
     * 添付待ちの重複判定の鍵（レコード・列・正規化した元の名前）。レビュー F3。
     */
    private function pendingDedupeKey(int $ledgerId, int $columnId, string $filename): string
    {
        return $ledgerId.':'.$columnId.':'.$this->classifier->normalizeAttachmentName($filename);
    }

    /**
     * 付け直しの控えを行を書く前に残す（計画書 §7「付け直しの途中で止まる」）。
     * 既存行はここが版より前、新規・再作成行は ledgers を保存した直後（$onCreated と同じ位置）。
     *
     * @param  list<array{column_id:int, source: AttachedFile, filename: string, new_hashedbasename: string}>  $reuseAttachments
     * @param  array<string,int>  $counts  参照渡し
     */
    private function recordReuseControls(int $ledgerImportId, int $ledgerId, array $reuseAttachments, array &$counts): void
    {
        foreach ($reuseAttachments as $reuse) {
            LedgerImportAttachment::create([
                'ledger_import_id' => $ledgerImportId,
                'ledger_id' => $ledgerId,
                'column_id' => $reuse['column_id'],
                'filename' => $reuse['filename'],
                'status' => LedgerImportAttachmentStatus::PENDING,
                'attached_file_id' => 0,
                'source_attached_file_id' => $reuse['source']->id,
                'hashedbasename' => $reuse['new_hashedbasename'],
            ]);
        }
    }

    /**
     * 行を書いた後に付け直しを行う（計画書 §3 契約）。ファイルと抽出の成果物を複製し、
     * AttachedFile を作り、控えを attached にし、content_attached の同じ列へ抽出の本文を写す。
     *
     * @param  list<array{column_id:int, source: AttachedFile, filename: string, new_hashedbasename: string}>  $reuseAttachments
     * @param  array<string,int>  $counts  参照渡し
     */
    private function applyAttachmentReuse(LedgerDefine $ledgerDefine, int $ledgerImportId, int $ledgerId, array $reuseAttachments, int $operatorId, array &$counts): void
    {
        if ($reuseAttachments === []) {
            return;
        }

        $sourceContentAttachedCache = [];
        $contentAttachedByColumn = [];

        foreach ($reuseAttachments as $reuse) {
            $source = $reuse['source'];
            $duplicated = $this->reuseService->duplicate(
                $source, $ledgerDefine, $ledgerId, $reuse['column_id'], $operatorId, $reuse['new_hashedbasename']
            );
            $newAttachedFile = $duplicated['attachedFile'];

            LedgerImportAttachment::query()
                ->where('ledger_import_id', $ledgerImportId)
                ->where('ledger_id', $ledgerId)
                ->where('hashedbasename', $reuse['new_hashedbasename'])
                ->update([
                    'status' => LedgerImportAttachmentStatus::ATTACHED,
                    'attached_file_id' => $newAttachedFile->id,
                ]);

            // レビュー F2: 複製元が抽出の途中・失敗のままだと duplicate() は抽出の列を写さず
            // reprocessed = true を返す。その場合、抽出の本文（content_attached）も写さない。
            // 新しい添付は自分の ProcessAttachedFile で抽出をやり直し、その結果を書く。
            if (! $duplicated['reprocessed']) {
                $sourceLedgerId = (int) $source->ledger_id;
                $cacheKey = $sourceLedgerId.':'.$source->column_id;
                if (! array_key_exists($cacheKey, $sourceContentAttachedCache)) {
                    $sourceLedger = Ledger::find($sourceLedgerId);
                    $sourceColumnContentAttached = is_array($sourceLedger?->content_attached[$source->column_id] ?? null)
                        ? $sourceLedger->content_attached[$source->column_id]
                        : [];
                    $sourceContentAttachedCache[$cacheKey] = $sourceColumnContentAttached;
                }

                $meta = $sourceContentAttachedCache[$cacheKey][$source->hashedbasename] ?? ['meta' => ['content' => '']];
                $contentAttachedByColumn[$reuse['column_id']][$reuse['new_hashedbasename']] = $meta;
            }

            $counts['attachment_reused']++;
        }

        if ($contentAttachedByColumn === []) {
            return;
        }

        // 付け直しのある行だけが通る。1 行あたりの費用はファイルの複製が大半を占め（メモ §12.8）、
        // 引き直しの 1 往復は小さい。writeNew() は保存したモデルを返さないため、ここで引き直す。
        $ledger = Ledger::find($ledgerId);
        if ($ledger === null) {
            return;
        }

        // AsColumnArrayJson::set() は 1 階層目を array_values() で詰め直すため、列 ID をそのまま
        // 疎な配列のキーにすると保存のたびにずれる（Mroonga のベクターカラム対策。#498 スプリント 4a
        // で判明）。ProcessAttachedFile と同じく、0 から最大列 ID まで隙間なく埋めてから代入する。
        $maxColumnId = (int) $ledgerDefine->column_define->max('id');
        $contentAttached = $ledger->content_attached ?? [];
        for ($columnId = 0; $columnId <= $maxColumnId; $columnId++) {
            $existingColumn = is_array($contentAttached[$columnId] ?? null) ? $contentAttached[$columnId] : [];
            $contentAttached[$columnId] = array_merge($existingColumn, $contentAttachedByColumn[$columnId] ?? []);
        }

        // 添付の本文だけを足す。取り込みの続きであり、利用者が CSV で決めた作成者・更新者・
        // 更新日時を上書きしない（計画書メモ §12.6）。行ごとの活動記録も作らない（§2.3）。
        $ledger->timestamps = false;
        $ledger->disableLogging();
        $ledger->update(['content_attached' => $contentAttached]);
        $ledger->timestamps = true;
    }

    /**
     * 実行者が取り込み先の台帳定義を閲覧できるか（LedgerDefinePolicy::ledgerView()）。
     * 満たさなければ、候補があっても付け直さず元の名前で添付待ちにする（ADR 8 の境界）。
     */
    private function operatorCanReuse(LedgerDefine $ledgerDefine, int $operatorId): bool
    {
        $operator = User::find($operatorId);
        if ($operator === null) {
            return false;
        }

        return (bool) app(LedgerDefinePolicy::class)->ledgerView($operator, $ledgerDefine);
    }
}
