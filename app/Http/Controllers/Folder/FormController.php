<?php

namespace App\Http\Controllers\Folder;

use App\Http\Controllers\Controller;
use App\Models\Folder;
use Illuminate\Contracts\View\View;

/**
 * フォルダの作成と編集の単独画面。URL は旧と同じで、フラグ ledger_v2 の ON のときに v2 の枠を出す（#542 X4）。
 *
 * 権限の判定は部品（FolderForm::mount と save）が持つ。ここでは出し分けだけを行う。
 */
class FormController extends Controller
{
    public function create(?int $parentId = null): View
    {
        return $this->form(null, $parentId);
    }

    public function edit(Folder $folder): View
    {
        // ルートモデルバインディングはテナントの初期化より先に走り、別のスペースのフォルダーも解決される。ここで止める
        abort_unless($folder->tenant_id === tenant()?->getTenantKey(), 404);

        return $this->form($folder, null);
    }

    private function form(?Folder $folder, ?int $parentId): View
    {
        return view(config('ledgerleap.features.ledger_v2') ? 'folder.v2.form' : 'folder.form', [
            'folder' => $folder,
            'parentId' => $parentId,
        ]);
    }
}
