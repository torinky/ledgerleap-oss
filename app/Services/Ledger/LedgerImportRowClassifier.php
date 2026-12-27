<?php

namespace App\Services\Ledger;

use App\Enums\LedgerDiffChangeSource;
use App\Enums\WorkflowStatus;
use App\Models\AttachedFile;
use App\Models\ColumnTypes\DateType;
use App\Models\ColumnTypes\FilesType;
use App\Models\LedgerDefine;
use Illuminate\Support\Carbon;

/**
 * CSV 取り込みの 1 行を、書き込まずに分類する規則を持つ（#498 §3 スプリント 3）。
 *
 * LedgerImportWriter（実際に書く）と LedgerImportPreflight（点検で件数を数えるだけ）が
 * この 1 つの規則を共有する。分類・整形の規則を点検側と書き込み側で別々に持つと、
 * 点検の件数と結果の件数がずれる（#499 のレビューで blocking の指摘になった経緯、メモ §8）。
 */
class LedgerImportRowClassifier
{
    public function __construct(
        private readonly LedgerImportAttachmentReuseService $reuseService = new LedgerImportAttachmentReuseService,
    ) {}

    /**
     * CSV の 1 行から列ごとの値を組み立てる。書き込みは行わない。
     *
     * 添付ファイル列のセルは「この行に足す添付の一覧」と読む（ADR 8）。書かれていない添付は
     * 外さない。JSON のハッシュ名は、その行の既存の添付を指せば残し、同じ台帳定義の別の行の
     * 削除されていない添付を指し保管領域にファイルがあれば付け直しの対象にし、どちらでもなければ
     * 元のファイル名で添付待ちにする。ファイル名だけの値は、同じ元の名前の添付が既にあれば変えず、
     * 無ければ添付待ちにする。呼び出し側（Writer は保存する、Preflight は件数だけ数える）が
     * 結果をどう使うかを決める。
     *
     * @param  array<string, AttachedFile>  $reusableAttachments  findCandidates() の戻り値。ハッシュ名をキーにする
     * @param  bool  $canReuse  実行者が取り込み先の台帳定義を閲覧できるか（LedgerDefinePolicy::ledgerView()）。
     *                          偽なら候補があっても付け直さず添付待ちにする（ADR 8 の境界）
     * @return array{content: array<int, mixed>, numeric_date_columns: list<int>, pending_attachments: list<array{column_id:int, filename:string}>, reuse_attachments: list<array{column_id:int, source: AttachedFile, filename: string, new_hashedbasename: string}>, dropped_attachments: int}
     */
    public function buildContent(
        LedgerDefine $ledgerDefine,
        array $row,
        ?array $existingContent,
        array $reusableAttachments = [],
        bool $canReuse = true,
    ): array {
        $content = [];
        $numericDateColumns = [];
        $pendingAttachments = [];
        $reuseAttachments = [];
        $droppedAttachments = 0;

        foreach ($ledgerDefine->column_define as $columnDefine) {
            $raw = $row[$columnDefine->name] ?? null;
            $inputType = $columnDefine->getInputType();

            if ($inputType instanceof FilesType) {
                $content[$columnDefine->id] = $this->resolveFilesColumnValue(
                    $raw,
                    $existingContent[$columnDefine->id] ?? null,
                    $columnDefine->id,
                    $pendingAttachments,
                    $droppedAttachments,
                    $reusableAttachments,
                    $canReuse,
                    $reuseAttachments,
                );

                continue;
            }

            if ($inputType instanceof DateType) {
                $trimmedRaw = trim((string) $raw);
                if ($trimmedRaw !== '' && ctype_digit($trimmedRaw)) {
                    $numericDateColumns[] = $columnDefine->id;
                }
            }

            $content[$columnDefine->id] = $columnDefine->restoreColumnValueFromText($raw);
        }

        return [
            'content' => $content,
            'numeric_date_columns' => $numericDateColumns,
            'pending_attachments' => $pendingAttachments,
            'reuse_attachments' => $reuseAttachments,
            // JSON として読めない値だけを捨てる（ADR 8）。既存を指さないハッシュ名は、付け直しの
            // 候補で無ければ元の名前で添付待ちにするため、ここでは数えない。
            'dropped_attachments' => $droppedAttachments,
        ];
    }

    /**
     * チャンクの全行から、付け直しの候補として引くべきハッシュ名を集める（書き込まずに集めるだけ）。
     * その行の既存の添付を指すハッシュ名は候補にならないため除く。
     *
     * @return list<string>
     */
    public function collectCandidateHashedBasenames(LedgerDefine $ledgerDefine, array $row, ?array $existingContent): array
    {
        $hashes = [];

        foreach ($ledgerDefine->column_define as $columnDefine) {
            if (! $columnDefine->getInputType() instanceof FilesType) {
                continue;
            }

            $raw = $row[$columnDefine->name] ?? null;
            $raw = is_string($raw) ? trim($raw) : $raw;
            if (! is_string($raw) || $raw === '' || ! (str_starts_with($raw, '[') || str_starts_with($raw, '{'))) {
                continue;
            }

            try {
                $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                continue;
            }
            if (! is_array($decoded)) {
                continue;
            }

            $existingKeys = is_array($existingContent[$columnDefine->id] ?? null) ? array_keys($existingContent[$columnDefine->id]) : [];
            foreach (array_keys($decoded) as $hash) {
                $hash = (string) $hash;
                if (! in_array($hash, $existingKeys, true)) {
                    $hashes[] = $hash;
                }
            }
        }

        return $hashes;
    }

    /**
     * §2.5 の整形（normalizeByColumnDefine + normalizeValues）を適用する。
     * 数字だけの日付列は UNIX 秒として誤読されるため、整形前の値へ戻す。
     *
     * @param  list<int>  $numericDateColumns
     */
    public function normalize(LedgerDefine $ledgerDefine, array $content, array $numericDateColumns): array
    {
        $content = $ledgerDefine->normalizeByColumnDefine($content);
        $normalized = $ledgerDefine->normalizeValues($content);
        foreach ($numericDateColumns as $columnId) {
            $normalized[$columnId] = $content[$columnId];
        }

        return $normalized;
    }

    /**
     * @param  list<array{column_id:int, filename:string}>  $pendingAttachments  参照渡し
     * @param  array<string, AttachedFile>  $reusableAttachments
     * @param  list<array{column_id:int, source: AttachedFile, filename: string, new_hashedbasename: string}>  $reuseAttachments  参照渡し
     */
    private function resolveFilesColumnValue(
        mixed $raw,
        ?array $existingValue,
        int $columnId,
        array &$pendingAttachments,
        int &$droppedAttachments,
        array $reusableAttachments,
        bool $canReuse,
        array &$reuseAttachments,
    ): array {
        $raw = is_string($raw) ? trim($raw) : $raw;
        $existingValue = is_array($existingValue) ? $existingValue : [];

        if ($raw === null || $raw === '') {
            // 空欄はこの列を変えない（ADR 8）。
            return $existingValue;
        }

        if (is_string($raw) && (str_starts_with($raw, '[') || str_starts_with($raw, '{'))) {
            try {
                $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $droppedAttachments++;

                return $existingValue;
            }

            if (! is_array($decoded)) {
                $droppedAttachments++;

                return $existingValue;
            }

            $result = $existingValue;
            $existingKeys = array_keys($existingValue);

            foreach ($decoded as $hash => $originalName) {
                $hash = (string) $hash;

                if (in_array($hash, $existingKeys, true)) {
                    // この行の添付を指す。残す（変化なし）。
                    continue;
                }

                if ($canReuse && isset($reusableAttachments[$hash])) {
                    $source = $reusableAttachments[$hash];
                    $filename = is_string($originalName) && $originalName !== '' ? $originalName : (string) $source->filename;
                    // 新規行は ID が保存まで決まらないため 0 を渡す。名前の一意性は時刻と乱数が担う。
                    $newHash = $this->reuseService->newHashedBasename($source, 0, $columnId);
                    $result[$newHash] = $filename;
                    $reuseAttachments[] = [
                        'column_id' => $columnId,
                        'source' => $source,
                        'filename' => $filename,
                        'new_hashedbasename' => $newHash,
                    ];

                    continue;
                }

                // 同じ定義の外を指す、候補にファイルが無い、または実行者が定義を閲覧できない。
                // 元のファイル名（JSON の値）で添付待ちにする（ADR 8）。
                $filename = is_string($originalName) && $originalName !== '' ? $originalName : $hash;
                $pendingAttachments[] = ['column_id' => $columnId, 'filename' => $filename];
            }

            return $result;
        }

        // ファイル名だけの値: その行に同じ元の名前（NFC、大文字と小文字を区別しない）の添付が
        // 既にあれば変えず、無ければ添付待ちにする（ADR 8）。
        // 複数のファイルは `|` で区切って書ける（例: 報告書.pdf|写真1.jpg）。`|` は Windows の
        // ファイル名に使えない文字であり、区切りと取り違えない（#498 §3 スプリント 3b 設計 9）。
        // 前後の空白を除き、空の要素（連続する `|` や末尾の `|`）は捨てて 1 ファイルずつ数える。
        $existingNames = $this->normalizedNameSet($existingValue);
        foreach (explode('|', (string) $raw) as $filename) {
            $filename = trim($filename);
            if ($filename === '') {
                continue;
            }
            if (isset($existingNames[$this->normalizeAttachmentName($filename)])) {
                continue;
            }
            $pendingAttachments[] = ['column_id' => $columnId, 'filename' => $filename];
        }

        return $existingValue;
    }

    /**
     * @return array<string, true>
     */
    private function normalizedNameSet(array $existingValue): array
    {
        $set = [];
        foreach ($existingValue as $name) {
            if (is_string($name) && $name !== '') {
                $set[$this->normalizeAttachmentName($name)] = true;
            }
        }

        return $set;
    }

    /**
     * ファイル名を NFC に正規化し、大文字と小文字を区別せず比べられるようにする（計画書メモ §12.6）。
     * macOS の分解形（NFD）と結合形（NFC）の違いを吸収する。
     * LedgerImportWriter::recordPendingAttachments() の重複判定（レビュー F3）とも共有する。
     */
    public function normalizeAttachmentName(string $name): string
    {
        $normalized = \Normalizer::isNormalized($name, \Normalizer::FORM_C)
            ? $name
            : (\Normalizer::normalize($name, \Normalizer::FORM_C) ?: $name);

        return mb_strtolower($normalized);
    }

    /**
     * @return array{0: array{created_at: Carbon, updated_at: Carbon}, 1: array{timestamp_fallback: int}}
     */
    public function resolveTimestamps(array $row, Carbon $importTime): array
    {
        $counts = ['timestamp_fallback' => 0];
        $createdAt = $this->parseTimestamp($row['[[[created_at]]]'] ?? null, $importTime, $counts);
        $updatedAt = $this->parseTimestamp($row['[[[updated_at]]]'] ?? null, $importTime, $counts);

        return [['created_at' => $createdAt, 'updated_at' => $updatedAt], $counts];
    }

    private function parseTimestamp(mixed $raw, Carbon $importTime, array &$counts): Carbon
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return $importTime->copy();
        }

        try {
            $parsed = Carbon::parse($raw);
        } catch (\Throwable) {
            $counts['timestamp_fallback']++;

            return $importTime->copy();
        }

        if ($parsed->greaterThan($importTime)) {
            $counts['timestamp_fallback']++;

            return $importTime->copy();
        }

        return $parsed;
    }

    /**
     * 内容が変わらないかを列ごとに比べる。空の表し方の違い（'' と [] と null、列そのものが無い）は
     * 同じとみなす。厳密な一致だけで比べると、値が同じ行にも版ができる（#498 S3 のレビュー）。
     */
    public function isUnchanged(array $existingContentSorted, array $newContentSorted): bool
    {
        foreach (array_keys($existingContentSorted + $newContentSorted) as $columnId) {
            if (! $this->sameValue($existingContentSorted[$columnId] ?? null, $newContentSorted[$columnId] ?? null)) {
                return false;
            }
        }

        return true;
    }

    private function sameValue(mixed $a, mixed $b): bool
    {
        return $a === $b || ($this->isEmptyValue($a) && $this->isEmptyValue($b));
    }

    /**
     * @param  list<int>  $fileColumnIds  添付ファイル列の ID（#498 ADR 8）。この列は常に足すだけ
     *                                    （既存の添付を外さない）ため、既存の添付があっても新しい
     *                                    添付が増えただけなら補填として扱う。isEmptyValue の判定
     *                                    （既存が空でなければ変更とみなす）をこの列にだけ緩める。
     */
    public function isFillOnly(array $oldContentSorted, array $newContentSorted, array $fileColumnIds = []): bool
    {
        foreach ($newContentSorted as $columnId => $newValue) {
            $oldValue = $oldContentSorted[$columnId] ?? null;
            if ($this->sameValue($oldValue, $newValue)) {
                continue;
            }

            if (in_array($columnId, $fileColumnIds, true) && $this->isAttachmentSuperset($oldValue, $newValue)) {
                continue;
            }

            if (! $this->isEmptyValue($oldValue) || $this->isEmptyValue($newValue)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 添付ファイル列は足すだけ（ADR 8）なので、新しい値が既存の値をすべて含んでいれば補填とみなす。
     */
    private function isAttachmentSuperset(mixed $oldValue, mixed $newValue): bool
    {
        if (! is_array($newValue)) {
            return false;
        }
        if (! is_array($oldValue)) {
            return $oldValue === null || $oldValue === '';
        }

        foreach ($oldValue as $key => $value) {
            if (! array_key_exists($key, $newValue) || $newValue[$key] !== $value) {
                return false;
            }
        }

        return true;
    }

    private function isEmptyValue(mixed $value): bool
    {
        return $value === '' || $value === null || $value === [];
    }

    /**
     * @return list<int>
     */
    public function fileColumnIds(LedgerDefine $ledgerDefine): array
    {
        $ids = [];
        foreach ($ledgerDefine->column_define as $columnDefine) {
            if ($columnDefine->getInputType() instanceof FilesType) {
                $ids[] = $columnDefine->id;
            }
        }

        return $ids;
    }

    /**
     * 既存行（新規・再作成以外）の分類を、書き込まずに決める（#498 §2.3、§2.4）。
     *
     * $approvedValueChangeAcknowledged は、承認済みの値の書き換えを利用者が確認済みかどうか。
     * 点検（LedgerImportPreflight）は「変更する行が何件あるか」を示したいだけなので true を渡し、
     * 書き込み（LedgerImportWriter）は ledger_imports.acknowledgements の値をそのまま渡す。
     *
     * @return array{kind: string, change_source: LedgerDiffChangeSource|null, new_status: WorkflowStatus|null}
     *                                                                                                          kind: unchanged / filled_approved / changed_approved / approved_change_blocked / updated
     */
    public function classifyExisting(
        array $existingContentSorted,
        array $newContentSorted,
        WorkflowStatus $oldStatus,
        bool $workflowEnabled,
        bool $approvedValueChangeAcknowledged,
        array $fileColumnIds = [],
    ): array {
        if ($this->isUnchanged($existingContentSorted, $newContentSorted)) {
            return ['kind' => 'unchanged', 'change_source' => null, 'new_status' => null];
        }

        if ($oldStatus === WorkflowStatus::APPROVED) {
            if ($this->isFillOnly($existingContentSorted, $newContentSorted, $fileColumnIds)) {
                return [
                    'kind' => 'filled_approved',
                    'change_source' => LedgerDiffChangeSource::IMPORT_FILL_APPROVED,
                    'new_status' => WorkflowStatus::APPROVED,
                ];
            }

            if (! $approvedValueChangeAcknowledged) {
                return ['kind' => 'approved_change_blocked', 'change_source' => null, 'new_status' => null];
            }

            return [
                'kind' => 'changed_approved',
                'change_source' => LedgerDiffChangeSource::IMPORT_CHANGE_APPROVED,
                'new_status' => WorkflowStatus::APPROVED,
            ];
        }

        // 作成中・点検待ち・承認待ち（ワークフロー無効なら NONE）は変われば作成中へ戻す。
        $newStatus = $workflowEnabled ? WorkflowStatus::DRAFT : WorkflowStatus::NONE;

        return ['kind' => 'updated', 'change_source' => LedgerDiffChangeSource::IMPORT_UPDATE, 'new_status' => $newStatus];
    }
}
