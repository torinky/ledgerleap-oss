<?php

namespace App\Http\Controllers\LedgerDefine;

use App\Http\Controllers\Controller;
use App\Models\LedgerDefine;
use App\Support\LedgerListUrl;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

class IndexController extends Controller
{
    /**
     * 台帳定義の旧の一覧。ledger_v2 が ON のときは、台帳リスト v2 の入口へ送る（G4 R7 Q6、#670）。
     * フォルダーを指す URL（/ledgerDefine/folder/{folderId}）は、同じフォルダーの v2 の一覧へ送る。
     * 権限の検査（view_ledger_defines）は、送る前に通す。OFF は旧の画面のまま。
     *
     * @return Application|Factory|View|RedirectResponse
     */
    public function index(?string $folderId = null)
    {
        $this->authorize('view_ledger_defines', LedgerDefine::class);

        if (config('ledgerleap.features.ledger_v2')) {
            return redirect()->to(filled($folderId) ? LedgerListUrl::byFolder($folderId) : LedgerListUrl::defineEntry());
        }

        return view('ledgerDefine.index');
    }
}
