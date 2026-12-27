<?php

namespace App\Services\Ledger;

use App\Enums\AttachedFileStatus;
use App\Models\AttachedFile;

/**
 * 台帳フォーム v2 の添付の一覧（モック v1.4、#526 F5）が描く 1 行を作る。
 *
 * 処理の状態（AttachedFileStatus の 24 値）は、画面では 4 群（待ち、処理中、失敗、無表示）にまとめる。
 * 完了は何も出さない（出すものが無い状態を静かにする）。語は ledger.uploadedFile.status.* から借りる。
 * 保存済みの行だけを作る。今回の追加（アップロード中を含む）は、画面側の FilePond のイベントから描く。
 */
class FormAttachmentPresenter
{
    /** 群の名前。画面側の CSS と JS が同じ文字列を見る。 */
    public const GROUP_WAIT = 'wait';

    public const GROUP_BUSY = 'busy';

    public const GROUP_ERROR = 'err';

    /**
     * 一時アップロード 1 ファイルの上限（KB）。Livewire の規則（livewire.temporary_file_upload.rules の max:）に従い、
     * 設定が無ければ Livewire の初期値（12MB）。画面は、選んだ時点でこれを超えるファイルを断る（60MB を送りきって 422 になるのを避ける）。
     */
    public static function maxUploadKb(): int
    {
        $rules = config('livewire.temporary_file_upload.rules');

        foreach ((array) $rules as $rule) {
            if (is_string($rule) && preg_match('/^max:(\d+)$/', $rule, $m)) {
                return (int) $m[1];
            }
        }

        return 12288;
    }

    /**
     * 処理の状態を群にまとめる。完了や最終化済みなど、出すものが無い状態は null。
     */
    public static function groupOf(AttachedFileStatus $status): ?string
    {
        return match ($status) {
            AttachedFileStatus::PENDING_INITIAL_PROCESSING,
            AttachedFileStatus::PENDING_OCR,
            AttachedFileStatus::PENDING_VLM,
            AttachedFileStatus::READY_FOR_FINALIZATION,
            AttachedFileStatus::UPLOADED => self::GROUP_WAIT,

            AttachedFileStatus::INITIAL_PROCESSING,
            AttachedFileStatus::OCR_PROCESSING,
            AttachedFileStatus::VLM_PROCESSING,
            AttachedFileStatus::PARALLEL_PROCESSING,
            AttachedFileStatus::OPTIMIZING,
            AttachedFileStatus::EXTRACTING => self::GROUP_BUSY,

            AttachedFileStatus::TIKA_FAILED,
            AttachedFileStatus::OCR_FAILED,
            AttachedFileStatus::THUMBNAIL_FAILED,
            AttachedFileStatus::PROCESSING_FAILED,
            AttachedFileStatus::VLM_FAILED,
            AttachedFileStatus::OPTIMIZE_FAILED,
            AttachedFileStatus::EXTRACTION_FAILED => self::GROUP_ERROR,

            default => null,
        };
    }

    /**
     * 保存済みの添付 1 件の行。
     *
     * @param  string  $displayName  一覧に出す元のファイル名（content の値）
     * @return array<string, mixed>
     */
    public static function row(AttachedFile $file, string $displayName, ?string $tenantId): array
    {
        $state = self::state($file, $tenantId);

        return [
            'id' => $file->id,
            'hash' => $file->hashedbasename,
            'name' => $displayName,
            'size' => (int) $file->size,
            'mime' => $file->original_mime_type ?? $file->mime ?? '',
            'by' => $file->creator?->name,
            'at' => $file->created_at?->format('Y-m-d H:i'),
            'download' => $tenantId ? route('file.download', ['tenant' => $tenantId, 'attachedFile' => $file->id]) : null,
            ...$state,
        ];
    }

    /**
     * 時間で変わる部分（状態、サムネイル）。処理の状態を追いかけるときは、この部分だけを返す。
     *
     * @return array{status: string, group: string|null, label: string|null, tip: string|null, thumb: string|null}
     */
    public static function state(AttachedFile $file, ?string $tenantId): array
    {
        $group = self::groupOf($file->status);

        return [
            'status' => $file->status->value,
            'group' => $group,
            'label' => $group ? __('ledger.uploadedFile.status.'.$file->status->value) : null,
            'tip' => $group ? $file->status->tooltip() : null,
            'thumb' => self::thumbnailUrl($file, $tenantId),
        ];
    }

    /**
     * サムネイルの URL。画像で、サムネイルを作れる状態のときだけ。それ以外は種類の札（PDF、CSV ほか）を出す。
     */
    private static function thumbnailUrl(AttachedFile $file, ?string $tenantId): ?string
    {
        $mime = $file->original_mime_type ?? $file->mime ?? '';
        $failedOrNotYet = in_array($file->status, [
            AttachedFileStatus::THUMBNAIL_FAILED,
            AttachedFileStatus::PENDING_INITIAL_PROCESSING,
            AttachedFileStatus::INITIAL_PROCESSING,
        ], true);

        if (! $tenantId || ! str_starts_with($mime, 'image/') || $failedOrNotYet) {
            return null;
        }

        return route('file.download', ['tenant' => $tenantId, 'attachedFile' => $file->id, 'thumbnail' => true]);
    }
}
