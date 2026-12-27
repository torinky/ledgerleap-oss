<?php

namespace App\Livewire\Portal\V2;

use App\Livewire\BaseLivewireComponent;
use App\Livewire\Traits\InitializesTenantContext;
use App\Models\Folder;
use App\Repositories\WritableFolderRepository;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/**
 * ポータル（v2）の「アクセスと権限」のダイアログ。
 *
 * 「フォルダーから探す」と「問い合わせへの対応」が、`portal-open-access` で開く。
 * 開く側の表を描き直さずに済むよう、独立した部品にする。
 * 開けるのは、本人が管理できるフォルダーだけ。開くたびに確かめる。
 */
class AccessDialog extends BaseLivewireComponent
{
    use InitializesTenantContext;

    public bool $show = false;

    #[Locked]
    public ?int $folderId = null;

    #[Locked]
    public string $folderName = '';

    #[On('portal-open-access')]
    public function open(int $id): void
    {
        $folder = in_array($id, app(WritableFolderRepository::class)->getManageableFolderIds(Auth::user()), true)
            ? Folder::query()->find($id)
            : null;
        if ($folder === null) {
            return;
        }
        $this->folderId = $id;
        $this->folderName = (string) $folder->getAttribute('title');
        $this->show = true;
    }

    public function render()
    {
        return view('livewire.portal.v2.access-dialog');
    }
}
