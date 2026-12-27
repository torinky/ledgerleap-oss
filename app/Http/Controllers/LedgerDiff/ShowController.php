<?php

namespace App\Http\Controllers\LedgerDiff;

use App\Http\Controllers\Controller;
use App\Models\Ledger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\View;

class ShowController extends Controller
{
    /**
     * Handle the incoming request.
     *
     * @return Response|RedirectResponse
     */
    /*    public function __invoke()
        {

            return View::make('ledgerDiff.show');
        }*/
    public function __invoke(Request $request)
    {
        $ledgerId = (int) $request->route('ledgerId');
        $diffId = (int) $request->route('diffId');

        // 記録の詳細（ledger.show）と同じ閲覧の検査。読めない記録の本文を出さない（#631）
        $ledger = Ledger::with('define')->findOrFail($ledgerId);
        $this->authorize('view', $ledger);

        // v2 では差分の単独の画面を残さず、履歴のタブへ転送する（diffId は比べる対象 td として保つ。#636）。
        if (config('ledgerleap.features.ledger_v2')) {
            return redirect()->route('ledger.show', array_filter([
                'tenant' => tenant(),
                'ledgerId' => $ledgerId,
                'tab' => 'history',
                'td' => $diffId > 0 ? $diffId : null,
            ]));
        }

        return View::make('ledgerDiff.show', ['ledgerId' => $ledgerId, 'diffId' => $diffId]);
    }
}
