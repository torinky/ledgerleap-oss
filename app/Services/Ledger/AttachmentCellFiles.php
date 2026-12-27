<?php

namespace App\Services\Ledger;

use App\Helpers\SearchHelper;
use App\Models\AttachedFile;
use App\Models\Ledger;
use App\Models\LedgerImportAttachment;
use Illuminate\Support\Collection;

/**
 * 添付のセルに出すファイル一覧の組み立て（#553 S1、計画 §2.4）。
 *
 * `RecordsTableRow`（Livewire の添付セル）と、記録の本文（`RecordBody` → `x-ledger.attachment-list`）の
 * 両方が使う。元は `RecordsTableRow` の private メソッド（loadAttachments / buildOriginalFilenameMap / buildFiles）
 * だったものを、振る舞いを変えずに移した。
 *
 * どちらも、記録 1 件の 1 列分の添付を、添付待ち（`LedgerImportAttachment`）まで含めた「不活性の添付」の
 * 配列として返す。外部の処理（埋め込み、VLM、OCR）は呼ばない。
 */
class AttachmentCellFiles
{
    /**
     * 記録 1 件の指定の列の添付を、実体のあるものから順に返す。
     *
     * @return Collection<int, AttachedFile>
     */
    public function loadAttachments(Ledger $ledger, int $columnId): Collection
    {
        return AttachedFile::query()
            ->where('ledger_id', $ledger->id)
            ->where('column_id', $columnId)
            ->get()
            ->values();
    }

    /**
     * content の添付列の値（hashedbasename => 元のファイル名）から、元のファイル名の対応表を組み立てる。
     *
     * @return array<string, string>
     */
    public function buildOriginalFilenameMap(Ledger $ledger): array
    {
        $originalFilenameMap = [];

        foreach ((array) ($ledger->content ?? []) as $columnContent) {
            if (! is_array($columnContent)) {
                continue;
            }

            foreach ($columnContent as $hashedbasename => $originalName) {
                if (is_string($originalName) && $originalName !== '') {
                    $originalFilenameMap[$hashedbasename] = $originalName;
                }
            }
        }

        return $originalFilenameMap;
    }

    /**
     * `attachment-list` コンポーネントが描くファイル配列を組み立てる。
     *
     * @param  Collection<int, AttachedFile>  $attachments
     * @param  Collection<int, LedgerImportAttachment>|null  $pendingFiles
     * @return array<int, array<string, mixed>>
     */
    public function buildFiles(
        Collection $attachments,
        Ledger $ledger,
        ?string $highlightKeyword = null,
        ?Collection $pendingFiles = null,
        string|int|null $tenantId = null,
    ): array {
        $searchKeywords = SearchHelper::extractKeywords($highlightKeyword);
        $originalFilenameMap = $this->buildOriginalFilenameMap($ledger);
        $tenantId = $tenantId ?? $ledger->tenant_id;

        $files = [];

        foreach ($attachments as $attachment) {
            $routeParams = [
                'tenant' => $tenantId,
                'attachedFile' => $attachment->id,
            ];

            $filename = $originalFilenameMap[$attachment->hashedbasename]
                ?? ($attachment->original_filename ?? $attachment->filename);
            $originalMimeType = $attachment->original_mime_type ?? $attachment->mime ?? 'application/octet-stream';
            $isImage = str_starts_with($originalMimeType, 'image/');
            $mainDownloadUrl = route('file.download', $routeParams);
            $thumbnailUrl = $isImage
                ? route('file.download', $routeParams + ['thumbnail' => true])
                : null;
            $originalDownloadUrl = route('file.download', $routeParams + ['original' => true]);
            $optimizedPdfDownloadUrl = $mainDownloadUrl;

            $primaryDownload = [
                'url' => $mainDownloadUrl,
                'label' => __('ledger.download'),
                'icon' => 'fa-solid fa-download',
            ];
            $secondaryDownload = null;

            if ($isImage) {
                $primaryDownload = [
                    'url' => $originalDownloadUrl,
                    'label' => __('ledger.uploadedFile.download_image'),
                    'icon' => 'fa-solid fa-download',
                ];
                $secondaryDownload = [
                    'url' => $optimizedPdfDownloadUrl,
                    'label' => 'PDF',
                    'icon' => 'fa-solid fa-file-pdf',
                    'tooltip' => __('ledger.uploadedFile.download_pdf_with_text'),
                ];
            } elseif ($originalMimeType === 'application/pdf' && $attachment->optimized) {
                $primaryDownload = [
                    'url' => $optimizedPdfDownloadUrl,
                    'label' => __('ledger.uploadedFile.download_optimized_pdf'),
                    'icon' => 'fa-solid fa-file-pdf',
                ];
                $secondaryDownload = [
                    'url' => $originalDownloadUrl,
                    'label' => 'Original',
                    'icon' => 'fa-solid fa-file',
                    'tooltip' => __('ledger.uploadedFile.download_original_pdf'),
                ];
            }

            $status = $attachment->getDisplayStatus()->value ?? 'completed';
            $isHit = ! empty($searchKeywords)
                && SearchHelper::hasHit($filename, $searchKeywords);

            $files[] = [
                'id' => $attachment->id,
                'column_id' => $attachment->column_id,
                'filename' => $filename,
                'mime' => $originalMimeType,
                'status' => $status,
                'size' => $attachment->size,
                'thumbnailUrl' => $thumbnailUrl,
                'downloadUrl' => $mainDownloadUrl,
                'primary_download' => $primaryDownload,
                'secondary_download' => $secondaryDownload,
                'created_at' => $attachment->created_at,
                'is_hit' => $isHit,
            ];
        }

        // 添付待ち（#498 スプリント 4b）: 実体のある添付の並びの後ろに、不活性の添付として追加する。
        foreach ($pendingFiles ?? [] as $pending) {
            $files[] = PendingAttachmentPresenter::toFileArray($pending);
        }

        return $files;
    }
}
