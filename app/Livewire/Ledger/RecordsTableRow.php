<?php

namespace App\Livewire\Ledger;

use App\Livewire\BaseLivewireComponent;
use App\Livewire\Traits\InitializesTenantContext;
use App\Models\Ledger;
use App\Models\LedgerImportAttachment;
use App\Services\Ledger\AttachmentCellFiles;
use Illuminate\Support\Collection;
use Livewire\Attributes\Lazy;
use Livewire\Attributes\Reactive;
use Stancl\Tenancy\Tenancy;

#[Lazy(isolate: false)]
class RecordsTableRow extends BaseLivewireComponent
{
    use InitializesTenantContext;

    public int $ledgerId;

    public int $columnId;

    public bool $canView = false;

    #[Reactive]
    public ?string $highlightKeyword = null;

    public string|int|null $currentTenantId = null;

    public ?int $selectedFileId = null;

    /**
     * 添付の見せ方（#514）。icon-only / compact / full。親が表示中の利用者設定から渡す。
     * 旧一覧と詳細は既定の compact のまま。
     */
    public string $mode = 'compact';

    /**
     * 添付待ち（#498 スプリント 4b）。親（table-row.blade.php）が表示中の行の ID で
     * 1 回だけ引いた結果から、このセル（ledgerId × columnId）分だけを渡される。
     * ここでは問い合わせない（契約: 「一覧は表示中の行の ID で 1 回だけ引く」）。
     *
     * @var Collection<int, LedgerImportAttachment>|null
     */
    public ?Collection $pendingFiles = null;

    public function mount(): void
    {
        if (is_null($this->tenantId)) {
            $this->tenantId = $this->currentTenantId ?? request()->route()?->originalParameters()['tenant'] ?? null;
        }

        // 公開プロパティはクライアントから書き換えられる。許す見せ方だけを受け付ける（#514）。
        $this->mode = in_array($this->mode, ['icon-only', 'compact', 'full'], true) ? $this->mode : 'compact';

        if ($this->tenantId) {
            $this->initializeTenantContext(app(Tenancy::class));
        }
    }

    public function render()
    {
        $ledgerRecord = Ledger::with(['define'])->findOrFail($this->ledgerId);
        $service = app(AttachmentCellFiles::class);

        $attachmentsStartedAt = microtime(true);
        $attachments = $service->loadAttachments($ledgerRecord, $this->columnId);

        $attachmentsFetchDurationMs = (microtime(true) - $attachmentsStartedAt) * 1000;

        $files = $service->buildFiles(
            $attachments,
            $ledgerRecord,
            $this->highlightKeyword,
            $this->pendingFiles,
            $this->resolveTenantId($ledgerRecord->tenant_id),
        );

        return view('livewire.ledger.records-table-row', [
            'files' => $files,
            'attachmentsFetchDurationMs' => $attachmentsFetchDurationMs,
            'columnId' => $this->columnId,
            'canView' => $this->canView,
            'currentTenantId' => $this->currentTenantId,
            'highlightKeyword' => $this->highlightKeyword,
            'selectedFileId' => $this->selectedFileId,
            'mode' => $this->mode,
        ]);
    }

    public function placeholder()
    {
        return view('livewire.ledger.records-table-row-placeholder', [
            'columnCount' => 1,
        ]);
    }
}
