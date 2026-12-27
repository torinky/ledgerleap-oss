<?php

namespace App\Imports;

use App\Enums\LedgerImportAttachmentStatus;
use App\Enums\WorkflowStatus;
use App\Models\LedgerDefine;
use App\Models\LedgerImportAttachment;
use App\Models\User;
use App\Policies\LedgerDefinePolicy;
use App\Services\Ledger\LedgerImportAttachmentReuseService;
use App\Services\Ledger\LedgerImportCheckCsvWriter;
use App\Services\Ledger\LedgerImportRowClassifier;
use App\Services\Ledger\LedgerImportTargetSamples;
use App\Services\Ledger\LedgerImportWriter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithCustomCsvSettings;
use Maatwebsite\Excel\Concerns\WithGroupedHeadingRow;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Imports\HeadingRowFormatter;

/**
 * 取り込みを始める前に、CSV が何をするかを 1 回の走査でまとめて数える（#499、#498 §3 スプリント 3）。
 *
 * 何も書き込まない。画面はファイルを選んだ時点でこの結果を出し、利用者は取り込みの前に 1 度だけ判断する。
 * 取り込みの途中や後で判断を求めないためであり、取り込みをキューへ回す場合もキューへ入れる前に判断が済む。
 *
 * 分類・整形の規則は App\Services\Ledger\LedgerImportRowClassifier を書き込み側（LedgerImportWriter）と
 * 共有する。点検と書き込みで規則を別々に持つと、点検の件数と結果の件数がずれる
 * （#499 のレビューで blocking の指摘になった経緯、下調べメモ §8）。
 */
class LedgerImportPreflight implements ToCollection, WithChunkReading, WithCustomCsvSettings, WithGroupedHeadingRow, WithHeadingRow
{
    public const SAMPLE_LIMIT = 20;

    private LedgerImportTargets $targets;

    private LedgerImportRowClassifier $classifier;

    private LedgerImportAttachmentReuseService $reuseService;

    private ?int $operatorId;

    /** 実行者が台帳を読めるか。1 回だけ判定して持つ。 */
    private ?bool $operatorCanView = null;

    private LedgerImportTargetSamples $targetSamples;

    /**
     * @var array<string, int>
     */
    private array $counts;

    /**
     * この定義に今ある行のうち、CSV に現れた ID。入れ替えモードで「CSV に無い ID」を数えるのに使う（#498 §2.6）。
     * 同じ ID が複数回現れても 1 度しか登録しない（重複は duplicate_id で別に数える）。
     *
     * 値は、その ID が最初に現れた行の番号（見出しを 1 行目とした、表計算ソフトで開いたときの行）。
     *
     * @var array<int, int>
     */
    private array $seenIds = [];

    /**
     * 重複した ID と、その ID が現れた行の番号。利用者がどこを直せばよいかを示すため、
     * 最初の SAMPLE_LIMIT 個の ID だけを控える（件数は counts の duplicate_id が全件を数える）。
     *
     * @var array<int, list<int>>
     */
    private array $duplicateSamples = [];

    /**
     * @var list<array{ledger_id: int, field: string, from: int, to: int}>
     */
    private array $ownerChangeSamples = [];

    /**
     * 状態ごとの件数（取り込み前の既存レコードの状態）。取り込み後の分類ではない。
     *
     * @var array<string, int>
     */
    private array $byStatus = [
        'none' => 0,
        'draft' => 0,
        'pending_inspection' => 0,
        'pending_approval' => 0,
        'approved' => 0,
    ];

    /**
     * CSV のデータ行数（見出しを除く）。ledger_imports.total_rows の初期値に使う
     * （#498 §3 スプリント 3b 設計 7）。分類の結果に関わらず読んだ行をすべて数える。
     */
    private int $rowCount = 0;

    /**
     * 添付待ちの重複判定の鍵（レコード・列・正規化した元の名前）。チャンクをまたいで持ち越す
     * （collection() は WithChunkReading で複数回呼ばれる）。LedgerImportWriter::recordPendingAttachments()
     * と同じ判定をここでも数えるため（レビュー F3、計画書メモ §12.7 処置5）。
     *
     * @var array<string, true>
     */
    private array $seenPendingKeys = [];

    /**
     * @param  LedgerImportCheckCsvWriter|null  $checkCsv  対象の全件を書く先（#633）。省くと、画面の例だけを集める
     */
    public function __construct(private readonly LedgerDefine $ledgerDefine, private readonly int $mode, ?int $operatorId = null, private readonly ?LedgerImportCheckCsvWriter $checkCsv = null)
    {
        // LedgerImport と同じ見出しの読み方にする。既定だと日本語の列名が消える。
        HeadingRowFormatter::default('none');
        $this->targets = LedgerImportTargets::load($ledgerDefine);
        $this->classifier = new LedgerImportRowClassifier;
        $this->reuseService = new LedgerImportAttachmentReuseService;
        $this->targetSamples = new LedgerImportTargetSamples($ledgerDefine, $this->classifier, $checkCsv);
        // #498 スプリント 4a: 実際に取り込む利用者が閲覧できる範囲と、点検の付け直しの見積もりを
        // 揃える（ADR 8 の境界）。省略時はログイン中の利用者（画面から呼ぶ通常の経路）。
        $this->operatorId = $operatorId ?? Auth::id();
        $this->counts = LedgerImportWriter::EMPTY_COUNTS;
    }

    public function collection(Collection $rows): void
    {
        // このチャンクの先頭の行の番号。見出しが 1 行目なので、データの 1 件目は 2 行目になる。
        $firstLine = $this->rowCount + 2;
        $this->rowCount += $rows->count();
        $readsId = in_array($this->mode, [LedgerImport::MODE_UPDATE, LedgerImport::MODE_DESTOROY], true);
        $workflowEnabled = (bool) $this->ledgerDefine->workflow_enabled;
        $importTime = now();

        // フェーズ1: ID を読み、重複と境界外を先に弾く。
        $plans = [];
        $existingIdsNeeded = [];

        foreach ($rows->values() as $index => $row) {
            $row = $row->all();
            $line = $firstLine + $index;
            $raw = $readsId ? trim((string) ($row['[[[id]]]'] ?? '')) : '';

            if ($raw === '') {
                $plans[] = ['row' => $row, 'id' => null, 'line' => $line];

                continue;
            }

            $id = LedgerImportTargets::parseId($raw);
            if ($id === null || ! $this->targets->allows($id)) {
                $this->counts['rejected']++;
                $this->targetSamples->addRejected($line, $raw, $id === null
                    ? LedgerImportTargetSamples::REASON_INVALID_ID
                    : LedgerImportTargetSamples::REASON_NOT_IN_LEDGER);

                continue;
            }

            if (isset($this->seenIds[$id])) {
                $this->counts['duplicate_id']++;
                if (isset($this->duplicateSamples[$id])) {
                    $this->duplicateSamples[$id][] = $line;
                } elseif (count($this->duplicateSamples) < self::SAMPLE_LIMIT) {
                    $this->duplicateSamples[$id] = [$this->seenIds[$id], $line];
                }

                continue;
            }
            $this->seenIds[$id] = $line;

            if (! $this->targets->isRevival($id)) {
                $existingIdsNeeded[$id] = true;
            }

            $plans[] = ['row' => $row, 'id' => $id, 'line' => $line];
        }

        $existing = $existingIdsNeeded === [] ? [] : $this->targets->loadExistingRecords(
            (string) $this->ledgerDefine->tenant_id,
            $this->ledgerDefine->id,
            array_keys($existingIdsNeeded)
        );

        // #498 スプリント 4a（ADR 8）: 書き込み側（LedgerImportWriter）と同じく、チャンクの
        // 全行のハッシュ名をまとめて 1 回で引く。件数を書き込みと一致させるため同じ判定を使う。
        $fileColumnIds = $this->classifier->fileColumnIds($this->ledgerDefine);
        $candidateHashes = [];
        if ($fileColumnIds !== []) {
            foreach ($plans as $plan) {
                $planId = $plan['id'];
                $planIsRevival = $planId !== null && $this->targets->isRevival($planId);
                $planExistingRecord = ($planId !== null && ! $planIsRevival) ? ($existing[$planId] ?? null) : null;
                $planExistingContent = $planExistingRecord?->content;
                $candidateHashes = array_merge(
                    $candidateHashes,
                    $this->classifier->collectCandidateHashedBasenames($this->ledgerDefine, $plan['row'], $planExistingContent)
                );
            }
        }
        $reusableAttachments = $candidateHashes === [] ? [] : $this->reuseService->findCandidates($this->ledgerDefine->id, $candidateHashes);
        $canReuseAttachments = $reusableAttachments === [] ? false : $this->operatorCanView();

        // レビュー F3: 書き込み側（LedgerImportWriter::recordPendingAttachments()）と同じ重複判定を
        // 点検側でも数える。既存の行はチャンクごとに 1 回のクエリで引く。
        $pendingLookupLedgerIds = [];
        foreach ($plans as $plan) {
            if ($plan['id'] !== null) {
                $pendingLookupLedgerIds[$plan['id']] = true;
            }
        }
        if ($pendingLookupLedgerIds !== []) {
            foreach (
                LedgerImportAttachment::query()
                    ->whereIn('ledger_id', array_keys($pendingLookupLedgerIds))
                    ->where('status', '!=', LedgerImportAttachmentStatus::ATTACHED)
                    ->get(['ledger_id', 'column_id', 'filename']) as $existingPending
            ) {
                $this->seenPendingKeys[$this->pendingDedupeKey(
                    (int) $existingPending->ledger_id,
                    (int) $existingPending->column_id,
                    (string) $existingPending->filename
                )] = true;
            }
        }

        foreach ($plans as $plan) {
            $row = $plan['row'];
            $id = $plan['id'];
            $isRevival = $id !== null && $this->targets->isRevival($id);
            $existingRecord = ($id !== null && ! $isRevival) ? ($existing[$id] ?? null) : null;

            if ($id !== null && ! $isRevival && $existingRecord === null) {
                $this->counts['rejected']++;
                $this->targetSamples->addRejected($plan['line'], (string) $id, LedgerImportTargetSamples::REASON_NOT_IN_LEDGER);

                continue;
            }

            // 数え方は LedgerImportWriter::writeRows() と同じにする（#498 S3 のレビュー）。
            // 数字だけの日付、捨てる添付、添付待ち、付け直しはすべての行で、日時の読み替えは書く行だけで数える。
            $existingContent = ($existingRecord !== null && is_array($existingRecord->content)) ? $existingRecord->content : null;
            $built = $this->classifier->buildContent($this->ledgerDefine, $row, $existingContent, $reusableAttachments, $canReuseAttachments);
            $normalized = $this->classifier->normalize($this->ledgerDefine, $built['content'], $built['numeric_date_columns']);
            $this->counts['numeric_date_kept'] += count($built['numeric_date_columns']);
            $this->counts['attachment_dropped'] += $built['dropped_attachments'];
            $this->counts['attachment_pending'] += $this->countNewPendingAttachments($id, $built['pending_attachments']);
            $this->counts['attachment_reused'] += count($built['reuse_attachments']);

            if ($existingRecord === null) {
                $this->counts[$isRevival ? 'revived' : 'created']++;
                $this->countTimestamps($row, $importTime);

                continue;
            }

            $status = $existingRecord->status instanceof WorkflowStatus ? $existingRecord->status : WorkflowStatus::from((string) $existingRecord->status);
            $this->byStatus[$status->value]++;

            $existingContentSorted = $existingContent ?? [];
            ksort($existingContentSorted, SORT_NUMERIC);
            $newContentSorted = $normalized;
            ksort($newContentSorted, SORT_NUMERIC);

            // 点検は「何件が承認後の補填/変更に当たるか」を示したいだけなので、確認済みとして分類する。
            // 実際に確認が要る（取り込みを止める）かどうかは画面側（changed_approved の件数）が判断する。
            $classification = $this->classifier->classifyExisting(
                $existingContentSorted, $newContentSorted, $status, $workflowEnabled, true, $fileColumnIds
            );

            if ($classification['kind'] === 'unchanged') {
                $this->counts['unchanged']++;

                continue;
            }

            $this->counts[$classification['kind']]++;
            $this->targetSamples->addChange(
                $classification['kind'], $plan['line'], $existingRecord, $existingContentSorted, $newContentSorted, $this->operatorCanView(...)
            );
            $this->countTimestamps($row, $importTime);

            // 実行者は書き換えの判定に使わないため 0 を渡す。
            foreach ($this->targets->resolveOwners($id, $row, 0)['changes'] as $change) {
                $this->counts['owner_changed']++;
                if (count($this->ownerChangeSamples) < self::SAMPLE_LIMIT) {
                    $this->ownerChangeSamples[] = $change;
                }
            }
        }

        $this->checkCsv?->flush();
    }

    /**
     * 実行者が取り込み先の台帳定義を閲覧できるか（LedgerDefinePolicy::ledgerView()）。
     * LedgerImportWriter::operatorCanReuse() と同じ判定（#498 スプリント 4a）。
     * 対象の例に既存の値を出すかどうかも、この判定で決める（#633）。
     */
    private function operatorCanView(): bool
    {
        return $this->operatorCanView ??= $this->resolveOperatorCanView();
    }

    private function resolveOperatorCanView(): bool
    {
        $operator = $this->operatorId === null ? null : User::find($this->operatorId);

        return $operator !== null && (bool) app(LedgerDefinePolicy::class)->ledgerView($operator, $this->ledgerDefine);
    }

    /**
     * LedgerImportWriter::recordPendingAttachments() と同じ重複判定で件数を数える（レビュー F3）。
     * 既存レコード（$id が非 null）は $this->seenPendingKeys（チャンクをまたいで持ち越す）で数え、
     * 新規行（$id が null）はまだ実在の ID を持たないため、その行のセルの中だけで重複を見る。
     *
     * @param  list<array{column_id:int, filename:string}>  $pendingAttachments
     */
    private function countNewPendingAttachments(?int $id, array $pendingAttachments): int
    {
        $count = 0;
        $localSeen = [];

        foreach ($pendingAttachments as $pending) {
            $normalized = $this->classifier->normalizeAttachmentName($pending['filename']);

            if ($id !== null) {
                $key = $this->pendingDedupeKey($id, $pending['column_id'], $pending['filename']);
                if (isset($this->seenPendingKeys[$key])) {
                    continue;
                }
                $this->seenPendingKeys[$key] = true;
            } else {
                $key = $pending['column_id'].':'.$normalized;
                if (isset($localSeen[$key])) {
                    continue;
                }
                $localSeen[$key] = true;
            }

            $count++;
        }

        return $count;
    }

    private function pendingDedupeKey(int $ledgerId, int $columnId, string $filename): string
    {
        return $ledgerId.':'.$columnId.':'.$this->classifier->normalizeAttachmentName($filename);
    }

    private function countTimestamps(array $row, Carbon $importTime): void
    {
        [, $timestampCounts] = $this->classifier->resolveTimestamps($row, $importTime);
        foreach ($timestampCounts as $key => $value) {
            $this->counts[$key] += $value;
        }
    }

    /**
     * @return array<string, int|array<string, int>|bool>
     */
    public function counts(): array
    {
        return $this->counts + [
            // 入れ替えは締めのジョブで「CSV に無い ID」の行だけをアーカイブへ移す（#498 §2.6）。
            // 取り込みの途中では消さないため、ここでは件数の見積もりだけを返す。
            'archived' => $this->mode === LedgerImport::MODE_DESTOROY
                ? max(0, $this->targets->currentCount() - count($this->seenIds))
                : 0,
            // 作成中・点検待ち・承認待ちの行は、内容が変われば作成中へ戻す（#498 §2.4）。
            // 分類の updated がその行である。ワークフローが有効なときだけ作成中へ戻る。
            'returns_to_draft' => $this->ledgerDefine->workflow_enabled ? $this->counts['updated'] : 0,
            'by_status' => $this->byStatus,
            // CSV 内で ID が重複する行があると、書き込み側で 2 行目以降を対象外にするため
            // 利用者の意図と結果がずれうる。点検では取り込みそのものを止める（画面側が判定）。
            'has_duplicates' => $this->counts['duplicate_id'] > 0,
        ];
    }

    /**
     * ledger_imports.total_rows の初期値に使う（#498 §3 スプリント 3b）。
     */
    public function rowCount(): int
    {
        return $this->rowCount;
    }

    /**
     * @return list<array{ledger_id: int, field: string, from: int, to: int}>
     */
    public function ownerChangeSamples(): array
    {
        return $this->ownerChangeSamples;
    }

    /**
     * 重複した ID と、その ID が現れた行の番号（最初の SAMPLE_LIMIT 個の ID まで）。
     *
     * @return list<array{id: int, lines: list<int>}>
     */
    public function duplicateSamples(): array
    {
        $samples = [];
        foreach ($this->duplicateSamples as $id => $lines) {
            $samples[] = ['id' => $id, 'lines' => $lines];
        }

        return $samples;
    }

    /**
     * 種類ごとの対象のレコードの例（#633）。既存の値を含むので、取り込みの記録（ledger_imports）へ保存しない。
     *
     * @return array{updated: list<array<string, mixed>>, changed_approved: list<array<string, mixed>>, filled_approved: list<array<string, mixed>>, rejected: list<array<string, mixed>>}
     */
    public function targetSamples(): array
    {
        return $this->targetSamples->all();
    }

    public function chunkSize(): int
    {
        return 1000;
    }

    public function getCsvSettings(): array
    {
        return LedgerImport::CSV_SETTINGS;
    }
}
