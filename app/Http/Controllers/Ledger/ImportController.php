<?php

namespace App\Http\Controllers\Ledger;

use App\Http\Controllers\Controller;
use App\Support\LedgerListUrl;
use Illuminate\Http\Request;

/**
 * 旧ページ（/ledger/import/{ledgerDefineId}）を一覧へリダイレクトする。
 *
 * #498 §3 スプリント 3b で、取り込みは専用ページではなく台帳一覧のモーダルへ移した
 * （画面自体は別窓で開く前提の名残で、通常の遷移で開くと閉じるボタンが効かなかった）。
 * `openImport` クエリを付けて送ることで、`App\Livewire\Ledger\Import::mount()` が
 * モーダルを開いた状態にする。取り込みそのものと権限の確認は引き続きそのコンポーネントが持つ。
 */
class ImportController extends Controller
{
    public function showUploadForm(Request $request)
    {
        // 新一覧（ledger_v2 が ON）のドロワー、OFF なら旧の一覧のダイアログを開いた状態で送る（#637）。
        return redirect(LedgerListUrl::byDefine(
            $request->route('ledgerDefineId'),
            (string) tenant()?->getTenantKey(),
            ['openImport' => $request->route('ledgerDefineId')],
        ));
    }
}
