<?php

namespace App\Livewire\Traits;

use App\Models\AttachedFile;
use Livewire\Attributes\On;

/**
 * 台帳リストとファイルインスペクタの選択の同期。
 *
 * 旧一覧の RecordsTable と新一覧の V2\IndexManager が共有する（#514）。
 * ファイルインスペクタ（attached-file.file-inspector）が選択を変えると file-inspector-selection-changed が届き、
 * 選んだ添付の記録と列を求めて file-inspector-selection-applied を返す。一覧はこれで行を強調し、行まで送る。
 */
trait HandlesFileInspectorSelection
{
    public ?int $selectedFileId = null;

    public ?int $selectedLedgerId = null;

    public ?int $selectedColumnId = null;

    public bool $isFileInspectorOpen = false;

    /**
     * Synchronizes the file inspector selection state and dispatches events.
     */
    #[On('file-inspector-selection-changed')]
    public function syncFileInspectorSelection(
        ?int $selectedFileId = null,
        ?int $selectedColumnId = null,
        bool $isOpen = false,
    ): void {
        // 選択状態が変わっていない場合は re-render を抑制
        if (
            $this->selectedFileId === $selectedFileId
            && $this->isFileInspectorOpen === $isOpen
        ) {
            $this->skipRender();

            return;
        }
        $this->selectedFileId = $selectedFileId;
        $this->selectedColumnId = $selectedColumnId;
        $this->isFileInspectorOpen = $isOpen;
        if (! $this->rendersOnInspectorSelection()) {
            $this->skipRender();
        }

        if ($selectedFileId === null) {
            $this->selectedLedgerId = null;

            $this->dispatch(
                'file-inspector-selection-applied',
                selectedFileId: null,
                selectedLedgerId: null,
                selectedColumnId: null,
                isOpen: false,
            );

            return;
        }

        $attachment = AttachedFile::find($selectedFileId);

        $this->selectedLedgerId = $attachment?->ledger_id;

        if ($this->selectedColumnId === null) {
            $this->selectedColumnId = $attachment?->column_id;
        }

        $this->dispatch(
            'file-inspector-selection-applied',
            selectedFileId: $this->selectedFileId,
            selectedLedgerId: $this->selectedLedgerId,
            selectedColumnId: $this->selectedColumnId,
            isOpen: $this->isFileInspectorOpen,
        );
    }

    /**
     * 選択が変わったときに一覧を描き直すか。旧一覧（RecordsTable）は描き直して行を強調する。
     * 新一覧は 1 つのコンポーネントが全台帳を持つので描き直さず、画面側（ledger-list-v2.js）で強調する。
     */
    protected function rendersOnInspectorSelection(): bool
    {
        return true;
    }
}
