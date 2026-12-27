<?php

namespace App\Models;

use App\Enums\AttachedFileStatus;
use App\Helpers\ActivityLogFormatter;
use App\Jobs\Ledger\GenerateThumbnail;
use App\Jobs\Ledger\ProcessAttachedFile;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * Represents an attached file associated with a ledger record.
 *
 * Handles file metadata, processing status tracking (Tika, OCR, VLM),
 * thumbnail generation, and activity logging for file operations.
 *
 * @see Ledger  The parent ledger record.
 * @see ProcessAttachedFile  Job that processes the attached file.
 *
 * @property int $id
 * @property string|null $tenant_id
 * @property int $ledger_id
 * @property int $ledger_define_id
 * @property int $column_id
 * @property string $filename
 * @property string $hashedbasename
 * @property AttachedFileStatus $status
 * @property bool $contain_content
 * @property bool $optimized
 * @property string $mime
 * @property string $path
 * @property string|null $original_file_path
 * @property \Illuminate\Support\Carbon|null $tika_processed_at Tika処理完了日時
 * @property \Illuminate\Support\Carbon|null $vlm_failed_at VLM処理失敗日時
 * @property \Illuminate\Support\Carbon|null $ocr_processed_at OCR処理完了日時
 * @property \Illuminate\Support\Carbon|null $ocr_failed_at OCR処理失敗日時
 * @property \Illuminate\Support\Carbon|null $processing_finalized_at 最終化処理完了日時
 * @property string|null $finalized_source 最終化時の採用ソース（vlm/ocr/tika）
 * @property string|null $vlm_markdown VLM抽出Markdown結果（RAG用）
 * @property array<array-key, mixed>|null $vlm_structured_data VLM構造化データ（エンティティ、テーブル等）
 * @property string|null $vlm_model 使用VLMモデル名
 * @property numeric|null $vlm_confidence VLM処理信頼度（0.000-1.000）
 * @property int|null $vlm_processing_time_ms VLM処理時間（ミリ秒）
 * @property \Illuminate\Support\Carbon|null $vlm_processed_at VLM処理完了日時
 * @property string|null $original_mime_type
 * @property int|null $size
 * @property int $creator_id
 * @property int $modifier_id
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property int $retry_count 自動リカバリの再投入回数
 * @property \Illuminate\Support\Carbon|null $last_retried_at 最終再投入日時
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Activity> $activities
 * @property-read int|null $activities_count
 * @property-read User|null $creator
 * @property-read LedgerDefine|null $define
 * @property-read \Illuminate\Support\Carbon|null $last_progress_at
 * @property-read Carbon|null $metadata_date
 * @property-read string|null $original_filename
 * @property-read string|null $previewable_text
 * @property-read string $processing_status
 * @property-read Collection $system_timeline
 * @property-read array $tika_metadata
 * @property-read Collection $user_timeline
 * @property-read string|null $vlm_confidence_formatted
 * @property-read Ledger|null $ledger
 * @property-read \Illuminate\Database\Eloquent\Collection<int, LedgerChunk> $ledgerChunks
 * @property-read int|null $ledger_chunks_count
 * @property-read User|null $modifier
 * @property-read Tenant|null $tenant
 *
 * @method static \Database\Factories\AttachedFileFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile onlyTrashed()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereColumnId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereContainContent($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereCreatorId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereDeletedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereFilename($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereFinalizedSource($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereHashedbasename($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereLastRetriedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereLedgerDefineId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereLedgerId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereMime($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereModifierId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereOcrFailedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereOcrProcessedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereOptimized($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereOriginalFilePath($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereOriginalMimeType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile wherePath($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereProcessingFinalizedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereRetryCount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereSize($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereTenantId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereTikaProcessedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereVlmConfidence($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereVlmFailedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereVlmMarkdown($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereVlmModel($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereVlmProcessedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereVlmProcessingTimeMs($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile whereVlmStructuredData($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile withTrashed(bool $withTrashed = true)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AttachedFile withoutTrashed()
 *
 * @mixin \Eloquent
 */
class AttachedFile extends Model
{
    use BelongsToTenant;
    use HasFactory;
    use SoftDeletes;

    protected $fillable = [
        'filename', 'hashedbasename', 'ledger_define_id',
        'ledger_id', 'column_id', 'mime', 'path', 'size', 'status',
        'contain_content', 'optimized', 'creator_id', 'modifier_id', 'original_file_path', 'original_mime_type',
        'vlm_markdown', 'vlm_structured_data', 'vlm_model', 'vlm_confidence', 'vlm_consensus_score', 'vlm_processing_time_ms', 'vlm_processed_at',
        'tika_processed_at', 'vlm_failed_at', 'ocr_processed_at', 'ocr_failed_at', 'processing_finalized_at', 'finalized_source',
        'retry_count', 'last_retried_at',
    ];

    protected $casts = [
        'optimized' => 'boolean',
        'contain_content' => 'boolean',
        'status' => AttachedFileStatus::class,
        'vlm_structured_data' => 'array',
        'vlm_processed_at' => 'datetime',
        'tika_processed_at' => 'datetime',
        'vlm_failed_at' => 'datetime',
        'ocr_processed_at' => 'datetime',
        'ocr_failed_at' => 'datetime',
        'processing_finalized_at' => 'datetime',
        'retry_count' => 'integer',
        'last_retried_at' => 'datetime',
    ];

    /**
     * Get the original filename from the ledger content.
     */
    public function getOriginalFilenameAttribute(): ?string
    {
        if ($this->ledger && $this->ledger->content) {
            $ledgerContent = $this->ledger->content; // json_decode() を削除
            foreach ($ledgerContent as $columnData) {
                if (isset($columnData[$this->hashedbasename])) {
                    return $columnData[$this->hashedbasename];
                }
            }
        }

        return null;
    }

    /**
     * Tikaから抽出されたメタデータを取得
     */
    public function getTikaMetadataAttribute(): array
    {
        if (! $this->ledger || ! $this->ledger->content_attached) {
            return [];
        }

        $allAttached = $this->ledger->content_attached;

        // 1. まず column_id で直接引いてみる
        if (isset($allAttached[$this->column_id])) {
            $columnContent = $allAttached[$this->column_id];
            if (isset($columnContent[$this->hashedbasename])) {
                return $columnContent[$this->hashedbasename]['meta'] ?? [];
            }
        }

        // 2. 見つからない場合は全カラムを走査（AsColumnArrayJsonでキーが失われている可能性を考慮）
        // 備考: getOriginalFilenameAttribute() と同様のロジック
        foreach ($allAttached as $columnContent) {
            if (is_array($columnContent) && isset($columnContent[$this->hashedbasename])) {
                return $columnContent[$this->hashedbasename]['meta'] ?? [];
            }
        }

        return [];
    }

    /**
     * メタデータから作成日時を取得
     */
    public function getMetadataDateAttribute(): ?Carbon
    {
        $meta = $this->tika_metadata;

        // Tikaの一般的な日付キーをチェック
        $dateKey = collect(['dcterms:created', 'Creation-Date', 'created', 'date'])
            ->first(fn ($key) => isset($meta[$key]));

        if (! $dateKey) {
            return null;
        }

        try {
            return Carbon::parse($meta[$dateKey]);
        } catch (\Exception $e) {
            return null;
        }
    }

    public function ledger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class, 'ledger_id');
    }

    public function define(): BelongsTo
    {
        return $this->belongsTo(LedgerDefine::class, 'ledger_define_id');
    }

    public function ledgerChunks(): HasMany
    {
        return $this->hasMany(LedgerChunk::class);
    }

    /**
     * 最終進捗時刻を取得する。
     * last_retried_at、tika_processed_at、ocr_processed_at、vlm_processed_at、created_at の
     * うち最も新しいもの（Issue #283）。監視コマンドの検出条件と同じ定義。
     */
    public function getLastProgressAtAttribute(): ?\Illuminate\Support\Carbon
    {
        $candidates = array_filter([
            $this->last_retried_at,
            $this->tika_processed_at,
            $this->ocr_processed_at,
            $this->vlm_processed_at,
            $this->created_at,
        ]);

        return $candidates ? max($candidates) : null;
    }

    /**
     * ファイルをアップロードしたユーザー
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    /**
     * ファイルを最後に更新したユーザー
     */
    public function modifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'modifier_id');
    }

    /**
     * ファイルに関連するアクティビティログ
     * (アップロード、ダウンロード、処理ステップ等)
     */
    public function activities(): MorphMany
    {
        return $this->morphMany(Activity::class, 'subject')
            ->orderBy('created_at', 'desc');
    }

    /**
     * システム処理イベントのタイムラインを取得
     */
    public function getSystemTimelineAttribute(): Collection
    {
        $events = collect();

        // 1. アップロード
        if ($this->created_at) {
            $events->push([
                'type' => 'system',
                'icon' => 'o-paper-clip',
                'color' => 'neutral',
                'title' => __('ledger.file_inspector.history.uploaded'),
                'description' => $this->creator?->name ?? 'System',
                'timestamp' => $this->created_at,
                'user' => $this->creator?->name ?? 'System',
            ]);
        }

        // 2. Tika処理完了
        if ($this->tika_processed_at) {
            $events->push([
                'type' => 'system',
                'icon' => 'o-document-text',
                'color' => 'info',
                'title' => __('ledger.file_inspector.history.tika_extraction'),
                'description' => null,
                'timestamp' => $this->tika_processed_at,
                'user' => 'System',
            ]);
        }

        // 3. OCR処理完了
        if ($this->ocr_processed_at) {
            $events->push([
                'type' => 'system',
                'icon' => 'o-eye',
                'color' => 'secondary',
                'title' => __('ledger.file_inspector.history.ocr_processing'),
                'description' => null,
                'timestamp' => $this->ocr_processed_at,
                'user' => 'System',
            ]);
        }

        // 4. VLM処理完了
        if ($this->vlm_processed_at) {
            $description = $this->vlm_confidence
                ? sprintf('%s: %.1f%%', __('ledger.file_inspector.info.confidence'), $this->vlm_confidence * 100)
                : null;
            if ($this->vlm_processing_time_ms) {
                $description .= sprintf(' | %.1f秒', $this->vlm_processing_time_ms / 1000);
            }

            $events->push([
                'type' => 'system',
                'icon' => 'o-cpu-chip',
                'color' => 'primary',
                'title' => __('ledger.file_inspector.history.vlm_analysis'),
                'description' => $description,
                'timestamp' => $this->vlm_processed_at,
                'user' => 'System',
            ]);
        }

        // 5. VLM処理失敗
        if ($this->vlm_failed_at) {
            $recovered = $this->isRecoveredExtractionFailure('vlm');
            $events->push([
                'type' => 'system',
                'icon' => 'o-exclamation-circle',
                'color' => $recovered ? 'warning' : 'error',
                'title' => __('ledger.file_inspector.history.vlm_failed'),
                'description' => $recovered
                    ? __('ledger.file_inspector.history.recovered_by_other_source', ['source' => $this->finalizedSourceLabel()])
                    : null,
                'timestamp' => $this->vlm_failed_at,
                'user' => 'System',
            ]);
        }

        // 6. OCR処理失敗
        if ($this->ocr_failed_at) {
            $recovered = $this->isRecoveredExtractionFailure('ocr');
            $events->push([
                'type' => 'system',
                'icon' => 'o-exclamation-circle',
                'color' => $recovered ? 'warning' : 'error',
                'title' => __('ledger.file_inspector.history.ocr_failed'),
                'description' => $recovered
                    ? __('ledger.file_inspector.history.recovered_by_other_source', ['source' => $this->finalizedSourceLabel()])
                    : null,
                'timestamp' => $this->ocr_failed_at,
                'user' => 'System',
            ]);
        }

        // 7. 処理確定
        if ($this->processing_finalized_at) {
            $events->push([
                'type' => 'system',
                'icon' => 'o-check-circle',
                'color' => 'success',
                'title' => __('ledger.file_inspector.history.processing_finalized'),
                'description' => $this->finalized_source ? "Source: {$this->finalized_source}" : null,
                'timestamp' => $this->processing_finalized_at,
                'user' => 'System',
            ]);
        }

        // 古い順にソート（時系列順：アップロード→処理→完了）
        return $events->sortBy('timestamp')->values();
    }

    /**
     * 抽出失敗したエンジンの結果が、別のソースによって上書きされ、
     * 致命的な欠損として扱わなくてよくなったかを判定する。
     *
     * 例: OCR が失敗しても VLM や Tika が成功し、その別ソースで最終化されていれば、
     * OCR 失敗は致命的ではないとみなし、UI 上はエラー色ではなく警告色へ降格する。
     * Issue #433。
     */
    /**
     * finalized_source を表示用のラベルへ変換する。
     *
     * 'vlm' / 'ocr' / 'tika' は内部キーであり、そのまま日本語文へ差し込むと
     * 利用者に意味が通らない。翻訳済みのソース名を使う。Issue #433。
     */
    private function finalizedSourceLabel(): string
    {
        $label = __('ledger.file_inspector.source.'.$this->finalized_source);

        // 未定義キーを翻訳すると配列が返る（開発規約）。未定義なら内部キーへ落とす。
        return is_string($label) ? $label : (string) $this->finalized_source;
    }

    public function isRecoveredExtractionFailure(string $source): bool
    {
        if (! $this->processing_finalized_at || ! $this->finalized_source) {
            return false;
        }

        // 判定は必ずソース単位で行う。ファイル単位にすると、OCR が失敗しつつ
        // 再試行で OCR が最終化したファイルで「OCR の失敗は OCR に救済された」という
        // 意味の通らない説明を出してしまう。
        return $this->finalized_source !== $source;
    }

    /**
     * ユーザー操作のタイムラインを取得
     */
    public function getUserTimelineAttribute(): Collection
    {
        return $this->activities()
            ->with(['causer' => function ($query) {
                $query->select('id', 'name');
            }])
            ->latest()
            ->limit(50)
            ->get()
            ->map(function ($activity) {
                // イベント名から表示情報を決定
                $icon = match ($activity->event) {
                    'downloaded', 'downloaded_original', 'downloaded_ocr_pdf' => 'arrow-down-tray',
                    'viewed_thumbnail' => 'eye',
                    'downloaded_vlm' => 'cpu-chip',
                    'deleted' => 'trash',
                    default => 'clock',
                };

                $color = match ($activity->event) {
                    'downloaded', 'downloaded_original', 'downloaded_vlm', 'downloaded_ocr_pdf' => 'success',
                    'viewed_thumbnail' => 'info',
                    'deleted' => 'error',
                    default => 'neutral',
                };

                return [
                    'type' => 'user',
                    'icon' => $icon,
                    'color' => $color,
                    'title' => ActivityLogFormatter::getOperationDescription($activity),
                    'description' => null,
                    'timestamp' => $activity->created_at,
                    'user' => $activity->causer?->name ?? __('ledger.activity.subject.unknown'),
                    'properties' => $activity->properties, // IP/UA等
                ];
            });
    }

    /**
     * Mark the attached file as optimized.
     *
     * @return void
     */
    public function optimize()
    {
        //        $this->status = AttachedFileStatus::OPTIMIZING->value;
        // ファイルの最適化処理
        $this->status = AttachedFileStatus::OPTIMIZED->value;
    }

    /**
     * Mark the attached file as having extracted metadata.
     *
     * @return void
     */
    public function extractMetadata()
    {
        //        $this->status = AttachedFileStatus::EXTRACTING->value;
        // メタデータ抽出処理
        $this->status = AttachedFileStatus::EXTRACTED_AND_SAVED->value;
    }

    /**
     * Reset processing state and re-dispatch processing jobs.
     *
     * Issue #283 第 3 版: 再投入の記録（retry_count の加算と last_retried_at の更新）を
     * ここで行い、経路によらず同じ結果にする。FileInspector の手動再試行も監視コマンドの
     * 自動リカバリも同じ経路を通るため、片方だけ記録が残って自動リカバリの残り回数を
     * 消費する状態を作らない。上限の判定（max_retry）は監視コマンド側に残す。
     *
     * 手動再試行も自動再投入も同じ retry_count を消費する（上限は共有）。
     * 上限に達した後の「手動なら何度でも再試行できる」逃げ道は、監視コマンドが
     * retry_count を上限判定に使うことによってのみ成立する。
     */
    public function retryProcessing(): void
    {
        try {
            $thumbnailFailed = ($this->status === AttachedFileStatus::THUMBNAIL_FAILED);
            $isImageOrigin = str_starts_with($this->original_mime_type ?? $this->mime ?? '', 'image/');

            // ステータスとタイムスタンプをリセットし、再投入記録を同じ save() に含める
            $this->status = AttachedFileStatus::PENDING_INITIAL_PROCESSING;
            $this->tika_processed_at = null;
            $this->ocr_processed_at = null;
            $this->ocr_failed_at = null;
            $this->vlm_processed_at = null;
            $this->vlm_failed_at = null;
            // Issue #433: 前回実行の派生値を残すと getVlmStatus() が 'missing' を返し、
            // 再処理中に「テキスト解析でエラーが発生しました」を誤表示する。
            // vlm_markdown は消さない。再処理が終わるまで前回の本文を読めるほうがよい。
            $this->vlm_processing_time_ms = null;
            $this->vlm_confidence = null;
            $this->clearFinalization();
            $this->retry_count = (int) $this->retry_count + 1;
            $this->last_retried_at = now();
            $this->save();

            ProcessAttachedFile::dispatch($this);

            if ($thumbnailFailed || $isImageOrigin) {
                Bus::dispatch(new GenerateThumbnail($this->id));
            }
        } catch (\Throwable $e) {
            // dispatch 失敗時の巻き戻しはモデル自身が行う。
            // last_retried_at を消すことで、次の巡回で再検出を妨げない（記録が残ったままだと
            // 「実際には再投入されていないのに last_retried_at が新しい」状態で再検出されない）。
            $this->retry_count = max(0, (int) $this->retry_count - 1);
            $this->last_retried_at = null;
            $this->save();
            throw $e;
        }
    }

    /**
     * 最終化状態（processing_finalized_at / finalized_source）のみをリセットする。
     *
     * VLM単体再処理（RetryVlmProcessingJob）のように処理の一部だけをやり直す場合でも、
     * 古い最終化情報を残したままにすると、後続ジョブの「最終化済みなら上書きしない」
     * ガードが誤って効いてしまい、タイムライン不整合が再発する（Issue #349）。
     */
    public function clearFinalization(): void
    {
        $this->processing_finalized_at = null;
        $this->finalized_source = null;
    }

    public function hasVlmResult(): bool
    {
        return ! empty($this->vlm_markdown) && $this->status === AttachedFileStatus::COMPLETED;
    }

    public function isVlmProcessing(): bool
    {
        return $this->status === AttachedFileStatus::VLM_PROCESSING;
    }

    public function isVlmFailed(): bool
    {
        return $this->status === AttachedFileStatus::VLM_FAILED;
    }

    public function hasMeaningfulVlmMarkdown(): bool
    {
        if (empty($this->vlm_markdown)) {
            return false;
        }

        $stripped = preg_replace('/!\[.*?\]\(.*?\)/', '', $this->vlm_markdown);
        $stripped = trim($stripped);

        return $stripped !== '';
    }

    public function isVlmOutputRepetitive(?string $markdown = null): bool
    {
        $content = $markdown ?? $this->vlm_markdown;
        if (empty($content)) {
            return true;
        }

        $lines = array_filter(
            explode("\n", $content),
            fn ($line) => trim($line) !== ''
        );

        if (count($lines) < 5) {
            return false;
        }

        $uniqueLines = count(array_unique($lines));
        $uniqueness = $uniqueLines / count($lines);
        $threshold = (float) config('vlm.quality.repetition_threshold', 0.2);

        return $uniqueness < $threshold;
    }

    public function getVlmConfidenceFormattedAttribute(): ?string
    {
        if ($this->vlm_confidence === null) {
            return null;
        }

        return number_format($this->vlm_confidence * 100, 1).'%';
    }

    /**
     * Get the full physical path to the file on disk.
     */
    public function getPhysicalPath(): ?string
    {
        if (empty($this->path)) {
            return null;
        }

        if (Storage::disk('public')->exists($this->path)) {
            return Storage::disk('public')->path($this->path);
        }

        return null;
    }

    /**
     * Get the current processing phase status.
     */
    public function getProcessingStatusAttribute(): string
    {
        if ($this->processing_finalized_at) {
            return 'finalized';
        }

        $tikaComplete = (bool) $this->tika_processed_at;
        $vlmComplete = (bool) $this->vlm_processed_at;
        $vlmFailed = (bool) $this->vlm_failed_at;
        $ocrComplete = (bool) $this->ocr_processed_at;
        $ocrFailed = (bool) $this->ocr_failed_at;

        if ($tikaComplete && ($vlmComplete || $vlmFailed) && ($ocrComplete || $ocrFailed)) {
            return 'ready_for_finalization';
        }

        if ($tikaComplete) {
            return 'parallel_processing';
        }

        return 'initial_processing';
    }

    /**
     * Determine if all parallel processing steps have completed.
     */
    public function isReadyForFinalization(): bool
    {
        if ($this->processing_finalized_at) {
            return false;
        }

        if (! $this->tika_processed_at) {
            return false;
        }

        $vlmDone = $this->vlm_processed_at || $this->vlm_failed_at;
        $ocrDone = $this->ocr_processed_at || $this->ocr_failed_at;

        return $vlmDone && $ocrDone;
    }

    private const OFFICE_MIME_TYPES = [
        // Modern OOXML
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        // Legacy binary
        'application/msword',
        'application/vnd.ms-excel',
        'application/vnd.ms-powerpoint',
        // Macro-enabled (OOXML)
        'application/vnd.ms-word.document.macroEnabled.12',
        'application/vnd.ms-excel.sheet.macroEnabled.12',
        'application/vnd.ms-powerpoint.presentation.macroEnabled.12',
        // Templates (OOXML)
        'application/vnd.openxmlformats-officedocument.wordprocessingml.template',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.template',
        'application/vnd.openxmlformats-officedocument.presentationml.template',
        // Macro-enabled templates (OOXML)
        'application/vnd.ms-word.template.macroEnabled.12',
        'application/vnd.ms-excel.template.macroEnabled.12',
        'application/vnd.ms-powerpoint.template.macroEnabled.12',
    ];

    /**
     * Determine if the file is a target for VLM or OCR processing.
     */
    public function isVlmOrOcrTarget(): bool
    {
        if (! $this->mime) {
            return false;
        }

        return str_starts_with($this->mime, 'image/') ||
               $this->mime === 'application/pdf' ||
               in_array($this->mime, self::OFFICE_MIME_TYPES, true);
    }

    public function isOfficeFile(): bool
    {
        return in_array($this->mime, self::OFFICE_MIME_TYPES, true)
            || ($this->original_mime_type && in_array($this->original_mime_type, self::OFFICE_MIME_TYPES, true));
    }

    /**
     * ファイルタイプごとに実際に実行されるテキスト抽出ソースの一覧を返す。
     *
     * 処理中アラートの進捗チップ（Issue #433）が「どのエンジンが走るか」の
     * 分母として使う。判定条件は docs/architecture/file-processing-pipeline.md の
     * 「ファイルタイプ別の処理パターン」と ProcessAttachedFile::shouldProcessWithVlm()
     * に合わせる。Office 文書は Tika のみ、画像 / PDF は VLM（設定有効時）と OCR を含む。
     *
     * @return list<string> 'tika' / 'vlm' / 'ocr' の部分集合
     */
    public function applicableExtractionSources(): array
    {
        $sources = ['tika'];

        $isImageOrPdf = $this->mime !== null
            && (str_starts_with($this->mime, 'image/') || $this->mime === 'application/pdf');

        if ($isImageOrPdf) {
            if (config('vlm.enabled', false)) {
                $sources[] = 'vlm';
            }

            $sources[] = 'ocr';
        }

        return $sources;
    }

    /**
     * UI表示用のステータスを取得
     *
     * Phase5並列処理において、最終化前は個別の失敗ステータス（OCR_FAILED等）を
     * 処理中ステータス（PARALLEL_PROCESSING）に変換する。
     * これにより、VLM処理が進行中の場合でもエラーアイコンではなく処理中アイコンが表示される。
     */
    public function getDisplayStatus(): AttachedFileStatus
    {
        // 最終化済みの場合は現在のステータスをそのまま返す
        if ($this->processing_finalized_at) {
            return $this->status;
        }

        // 最終化前で、VLM/OCR対象ファイルの場合
        if ($this->isVlmOrOcrTarget()) {
            // 個別処理の失敗ステータスは処理中に変換
            // （他の処理が成功する可能性があるため）
            if (
                in_array($this->status, [
                    AttachedFileStatus::OCR_FAILED,
                    AttachedFileStatus::VLM_FAILED,
                    AttachedFileStatus::TIKA_FAILED,
                ])
            ) {
                return AttachedFileStatus::PARALLEL_PROCESSING;
            }
        }

        // その他の場合は現在のステータスをそのまま返す
        return $this->status;
    }

    /**
     * テキスト抽出に失敗したか判定
     */
    public function hasExtractionError(): bool
    {
        // 最終化済みだがコンテンツが空
        if ($this->processing_finalized_at && ! $this->contain_content) {
            return true;
        }

        // VLM/OCR対象なのに両方失敗してコンテンツなし
        if (
            $this->isVlmOrOcrTarget() &&
            $this->vlm_failed_at &&
            $this->ocr_failed_at &&
            ! $this->contain_content
        ) {
            return true;
        }

        // 自動リカバリが上限に達した（未最終化で retry_count が上限到達）。
        // FileInspector の手動再試行と監視コマンドは同じ retry_count を共有するため、
        // 上限到達 = 自動では復旧しない状態 であり、手動再試行を許可すべき対象。
        $maxRetry = (int) config('ledgerleap.hang_monitor.max_retry', 3);
        if (! $this->processing_finalized_at && (int) $this->retry_count >= $maxRetry) {
            return true;
        }

        return false;
    }

    /**
     * 一般ユーザーが再処理をリクエストできるか
     */
    public function canUserRequestRetry(): bool
    {
        return $this->hasExtractionError();
    }

    /**
     * 管理者が再処理を実行できるか
     */
    public function canAdminRetry(): bool
    {
        // 自動リカバリ上限到達（未最終化 かつ retry_count >= max）は
        // 全処理再実行（retry_all）の対象であり、VLM 単体再処理の対象ではない。
        // VLM 起因でないハングファイルへ VLM 再処理ボタンを有効化しない。
        $maxRetry = (int) config('ledgerleap.hang_monitor.max_retry', 3);
        if (! $this->processing_finalized_at && (int) $this->retry_count >= $maxRetry) {
            return false;
        }

        return $this->hasExtractionError() ||
            ($this->finalized_source === 'vlm' &&
                $this->vlm_confidence !== null &&
                $this->vlm_confidence < 0.7) ||
            ($this->finalized_source === 'ocr' &&
                $this->vlm_failed_at);
    }

    /**
     * VLMによる高精度抽出が完了したか
     */
    public function isHighQualityExtraction(): bool
    {
        return $this->processing_finalized_at &&
            $this->finalized_source === 'vlm' &&
            $this->vlm_confidence >= 0.7;
    }

    /**
     * フォールバック処理で完了したか
     */
    public function isFallbackExtraction(): bool
    {
        return $this->processing_finalized_at &&
            in_array($this->finalized_source, ['ocr', 'tika']);
    }

    /**
     * プレビュー可能なテキストが存在するかを判定
     */
    public function hasPreviewableText(): bool
    {
        if (! $this->processing_finalized_at || ! $this->finalized_source) {
            return false;
        }

        // VLMの場合
        if ($this->finalized_source === 'vlm') {
            return ! empty($this->vlm_markdown);
        }

        // Eager Loadingチェック
        if (! $this->relationLoaded('ledger') || ! $this->ledger) {
            return false;
        }

        $contentAttached = $this->ledger->content_attached;
        $columnId = $this->column_id;
        $hashedbasename = $this->hashedbasename;

        // OCRの場合: .pdf付きと元の両方のキーをチェック
        if ($this->finalized_source === 'ocr') {
            $pdfHashedbasename = pathinfo($hashedbasename, PATHINFO_FILENAME).'.pdf';

            return isset($contentAttached[$columnId][$pdfHashedbasename]['meta']['content'])
                || isset($contentAttached[$columnId][$hashedbasename]['meta']['content']);
        }

        // Tikaの場合: 元のキーのみをチェック
        if ($this->finalized_source === 'tika') {
            return isset($contentAttached[$columnId][$hashedbasename]['meta']['content']);
        }

        return false;
    }

    /**
     * プレビュー用のテキストを取得（アクセサ）
     */
    public function getPreviewableTextAttribute(): ?string
    {
        if (! $this->processing_finalized_at || ! $this->finalized_source) {
            return null;
        }

        if ($this->finalized_source === 'vlm') {
            if (! $this->hasMeaningfulVlmMarkdown()) {
                return $this->getOcrTikaFormattedText('ocr')
                    ?? $this->getOcrTikaFormattedText('tika');
            }

            return $this->vlm_markdown;
        }

        return match ($this->finalized_source) {
            'ocr', 'tika' => $this->getOcrTikaFormattedText($this->finalized_source),
            default => null,
        };
    }

    /**
     * OCRまたはTikaの抽出テキストを取得
     *
     * @param  string|null  $source  指定のソース ('ocr' または 'tika')。省略時は finalized_source を使用。
     */
    public function getOcrTikaFormattedText(?string $source = null): ?string
    {
        // content_attachedからテキスト取得（Eager Loading推奨）
        if (! $this->relationLoaded('ledger') || ! $this->ledger) {
            return null; // N+1防止のため、Eager Loading必須
        }

        $source = $source ?? $this->finalized_source;
        if (! in_array($source, ['ocr', 'tika'])) {
            return null;
        }

        $columnId = $this->column_id;
        $hashedbasename = $this->hashedbasename;

        // OCRの場合は .pdf キーもチェック
        if ($source === 'ocr') {
            $originalExt = pathinfo($hashedbasename, PATHINFO_EXTENSION);
            if ($originalExt !== 'pdf') {
                // 画像ファイル（.jpg → .pdf）の場合
                $pdfHashedbasename = pathinfo($hashedbasename, PATHINFO_FILENAME).'.pdf';
                $text = $this->ledger->content_attached[$columnId][$pdfHashedbasename]['meta']['content'] ?? null;
                if ($text) {
                    return "```\n{$text}\n```";
                }
            }
        }

        // 元のキーをチェック（Tika、またはPDFのOCR）
        $text = $this->ledger->content_attached[$columnId][$hashedbasename]['meta']['content'] ?? null;

        return $text ? "```\n{$text}\n```" : null;
    }

    /**
     * Get badge display information for the processing confidence level.
     */
    public function getConfidenceBadgeInfo(): ?array
    {
        if (! $this->processing_finalized_at || ! $this->finalized_source) {
            return null;
        }

        return match ($this->finalized_source) {
            'vlm' => $this->getVlmBadgeInfo(),
            'ocr' => [
                'label' => __('ledger.vlm.source.ocr'),
                'color' => 'warning',
                'score' => null,
                'tooltip' => __('ledger.attached_file.badge.ocr_tooltip'),
            ],
            'tika' => [
                'label' => __('ledger.vlm.source.tika'),
                'color' => 'info',
                'score' => null,
                'tooltip' => __('ledger.attached_file.badge.tika_tooltip'),
            ],
            default => null,
        };
    }

    private function getVlmBadgeInfo(): array
    {
        if ($this->vlm_confidence === null) {
            return $this->getVlmBadgeInfoWithoutConfidence();
        }

        $score = $this->vlm_confidence * 100;

        if ($score >= 70) {
            $color = 'success';
            $tooltip = __('ledger.attached_file.badge.vlm_high_quality');
        } elseif ($score >= 50) {
            $color = 'warning';
            $tooltip = __('ledger.attached_file.badge.vlm_medium_quality');
        } else {
            $color = 'error';
            $tooltip = __('ledger.attached_file.badge.vlm_low_quality');
        }

        return [
            'label' => __('ledger.vlm.source.vlm'),
            'color' => $color,
            'score' => number_format($score, 1).'%',
            'tooltip' => $tooltip,
        ];
    }

    /**
     * 信頼度が不明なバックエンドの結果向けバッジ情報（Issue #435）。
     *
     * 「高精度AI」を名乗らない中立ラベルを常に使う。
     * MinerUとの突合結果（vlm_consensus_score）があれば、一致度に応じて色とツールチップを変える。
     */
    private function getVlmBadgeInfoWithoutConfidence(): array
    {
        $label = __('ledger.vlm.source.vlm_unverified');

        if ($this->vlm_consensus_score === null) {
            return [
                'label' => $label,
                'color' => 'info',
                'score' => null,
                'tooltip' => __('ledger.attached_file.badge.vlm_confidence_unavailable'),
            ];
        }

        $threshold = (float) config('vlm.quality.consensus_agreement_threshold', 0.6);

        if ($this->vlm_consensus_score < $threshold) {
            return [
                'label' => $label,
                'color' => 'warning',
                'score' => null,
                'tooltip' => __('ledger.attached_file.badge.vlm_consensus_disagree'),
            ];
        }

        return [
            'label' => $label,
            'color' => 'info',
            'score' => null,
            'tooltip' => __('ledger.attached_file.badge.vlm_consensus_agree'),
        ];
    }

    /**
     * 処理履歴をタイムライン形式で取得
     *
     * @return array タイムラインステップの配列
     */
    public function getProcessingTimeline(): array
    {
        $timeline = [];

        // 1. アップロード
        $timeline[] = [
            'step' => 'upload',
            'label' => __('file.timeline.upload'),
            'timestamp' => $this->created_at,
            'status' => 'completed',
            'icon' => 'fa-upload',
            'color' => 'success',
            'user' => $this->creator,
            'duration_ms' => null,
            'details' => [
                'size' => $this->size,
                'mime' => $this->original_mime_type ?? $this->mime,
            ],
        ];

        // 2. Tika処理
        if ($this->tika_processed_at) {
            $timeline[] = [
                'step' => 'tika',
                'label' => __('file.timeline.tika'),
                'timestamp' => $this->tika_processed_at,
                'status' => 'completed',
                'icon' => 'fa-file-text',
                'color' => 'success',
                'user' => null, // システム処理
                'duration_ms' => $this->calculateProcessingDuration('tika'),
                'details' => null,
            ];
        }

        // 3. VLM処理
        if ($this->vlm_processed_at) {
            $timeline[] = [
                'step' => 'vlm',
                'label' => __('file.timeline.vlm'),
                'timestamp' => $this->vlm_processed_at,
                'status' => 'completed',
                'icon' => 'fa-robot',
                'color' => 'success',
                'user' => null,
                'duration_ms' => $this->vlm_processing_time_ms,
                'details' => [
                    'model' => $this->vlm_model,
                    'confidence' => $this->vlm_confidence,
                ],
            ];
        } elseif ($this->vlm_failed_at) {
            $timeline[] = [
                'step' => 'vlm',
                'label' => __('file.timeline.vlm'),
                'timestamp' => $this->vlm_failed_at,
                'status' => 'failed',
                'icon' => 'fa-exclamation-triangle',
                'color' => 'error',
                'user' => null,
                'duration_ms' => null,
                'details' => $this->getVlmErrorDetails(),
            ];
        }

        // 4. OCR処理
        if ($this->ocr_processed_at) {
            $timeline[] = [
                'step' => 'ocr',
                'label' => __('file.timeline.ocr'),
                'timestamp' => $this->ocr_processed_at,
                'status' => 'completed',
                'icon' => 'fa-text-width',
                'color' => 'success',
                'user' => null,
                'duration_ms' => $this->calculateProcessingDuration('ocr'),
                'details' => null,
            ];
        } elseif ($this->ocr_failed_at) {
            $timeline[] = [
                'step' => 'ocr',
                'label' => __('file.timeline.ocr'),
                'timestamp' => $this->ocr_failed_at,
                'status' => 'failed',
                'icon' => 'fa-exclamation-triangle',
                'color' => 'error',
                'user' => null,
                'duration_ms' => null,
                'details' => $this->getOcrErrorDetails(),
            ];
        }

        // 5. 最終化
        if ($this->processing_finalized_at) {
            $timeline[] = [
                'step' => 'finalization',
                'label' => __('file.timeline.finalization'),
                'timestamp' => $this->processing_finalized_at,
                'status' => 'completed',
                'icon' => 'fa-check-circle',
                'color' => 'success',
                'user' => null,
                'duration_ms' => $this->calculateProcessingDuration('finalization'),
                'details' => [
                    'selected_source' => $this->finalized_source,
                    'contain_content' => $this->contain_content,
                ],
            ];
        }

        // 6. Activity Logからのダウンロード履歴（最新5件）
        if ($this->relationLoaded('activities')) {
            $downloadActivities = $this->activities
                ->where('description', 'downloaded')
                ->take(5);

            foreach ($downloadActivities as $activity) {
                $timeline[] = [
                    'step' => 'download',
                    'label' => __('file.timeline.download'),
                    'timestamp' => $activity->created_at,
                    'status' => 'info',
                    'icon' => 'fa-download',
                    'color' => 'info',
                    'user' => $activity->causer,
                    'duration_ms' => null,
                    'details' => $activity->properties?->toArray() ?? [],
                ];
            }
        }

        // タイムスタンプでソート（降順）
        usort($timeline, function ($a, $b) {
            return $b['timestamp'] <=> $a['timestamp'];
        });

        return $timeline;
    }

    /**
     * 各処理ステップの所要時間を計算（ミリ秒）
     *
     * @param  string  $step  処理ステップ名
     */
    public function calculateProcessingDuration(string $step): ?int
    {
        // 簡易実装: 実際のジョブログから取得する場合はHorizonのAPIを使用
        return match ($step) {
            'tika' => $this->tika_processed_at ?
                $this->created_at->diffInMilliseconds($this->tika_processed_at, true) : null,
            'ocr' => $this->ocr_processed_at && $this->tika_processed_at ?
                $this->tika_processed_at->diffInMilliseconds($this->ocr_processed_at, true) : null,
            'vlm' => $this->vlm_processing_time_ms ? (int) $this->vlm_processing_time_ms : null,
            'finalization' => $this->processing_finalized_at && $this->tika_processed_at ?
                $this->tika_processed_at->diffInMilliseconds($this->processing_finalized_at, true) : null,
            default => null,
        };
    }

    /**
     * VLMエラー詳細を取得（ヘルパーメソッド）
     */
    private function getVlmErrorDetails(): ?array
    {
        // Activity Logから取得
        if ($this->relationLoaded('activities')) {
            $errorActivity = $this->activities
                ->where('description', 'vlm_failed')
                ->first();

            if ($errorActivity) {
                return $errorActivity->properties?->toArray();
            }
        }

        return null;
    }

    /**
     * OCRエラー詳細を取得（ヘルパーメソッド）
     */
    private function getOcrErrorDetails(): ?array
    {
        // Activity Logから取得
        if ($this->relationLoaded('activities')) {
            $errorActivity = $this->activities
                ->where('description', 'ocr_failed')
                ->first();

            if ($errorActivity) {
                return $errorActivity->properties?->toArray();
            }
        }

        return null;
    }
}
