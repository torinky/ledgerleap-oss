<?php

namespace App\Http\Controllers\Ledger;

use App\Http\Controllers\Controller;
use App\Models\Folder;
use App\Models\Ledger;
use App\Services\Ledger\ExportCacheService;
use App\Services\Ledger\LedgerArchiveService;
use App\Support\LedgerListUrl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;

class UpdateController extends Controller
{
    public function edit(Request $request): \Illuminate\Contracts\View\View
    {

        $ledgerId = (int) $request->route('ledgerId');

        $ledgerRecord = Ledger::with('define')->where('ledgers.id', $ledgerId)->firstOrFail();
        // 権限チェック
        if (auth()->user()->cannot('update', $ledgerRecord)) {
            abort(403);
        }

        // ── パンくずリストの取得 ──────────────────────────────────────
        $breadcrumbs = [];
        if ($ledgerRecord->define && $ledgerRecord->define->folder_id) {
            $folder = Folder::with('ancestors')->find($ledgerRecord->define->folder_id);
            if ($folder) {
                $breadcrumbs = $folder->ancestors->all();
                $breadcrumbs[] = $folder;
            }
        }

        return View::make(config('ledgerleap.features.ledger_v2') ? 'ledger.v2.edit' : 'ledger.edit', [
            'ledgerDefineRecord' => $ledgerRecord->define,
            'ledger' => $ledgerRecord,
            'breadcrumbs' => $breadcrumbs,
        ]);
    }

    public function destroy(
        Request $request,
        Ledger $ledger,
        LedgerArchiveService $archiveService,
        ExportCacheService $exportCacheService,
    ) {
        // 他テナントの記録は、無かったものとして扱う。ルートの束縛は、テナントの初期化より前に走るため、
        // BelongsToTenant の絞り込みが効かず、他テナントの記録も見つかる（#532 F10。権限の検査まで進むと、定義が見えず 500 になっていた）。
        abort_unless($ledger->tenant_id === tenant()?->getTenantKey(), 404);

        // 権限チェック
        //        if (Gate::denies('delete', [Ledger::class, $ledger->define])) {
        if (auth()->user()->cannot('delete', $ledger)) {
            abort(403, __('ledger.not_allow_destroy'));
        }

        // 消す前に、LogsActivity が deleted で残していた old 属性を取っておく。
        $oldAttributes = Ledger::extractChanges($ledger);

        // Ledger::delete() はアーカイブを書かず、BI 転送の削除の口に現れない（#483）。
        $deletionId = $archiveService->archiveAndDelete($ledger, 'manual');
        $exportCacheService->clearByLedgerDefineId($ledger->ledger_define_id);

        // archiveAndDelete() は DB::table で消すため LogsActivity の deleted が記録されない。
        activity()
            ->performedOn($ledger)
            ->causedBy($request->user())
            ->event('deleted')
            ->withChanges(['old' => $oldAttributes])
            ->withProperties(['deletion_id' => $deletionId, 'deleted_reason' => 'manual'])
            ->log(__('ledger.activity.event.ledger_deleted'));

        // 消した記録の台帳の一覧へ戻す（一覧の入口は、台帳を選ぶ前の空の画面になる）。
        return redirect()->to(LedgerListUrl::byDefine($ledger->ledger_define_id))
            ->with('success', __('ledger.remove_success'));
    }
}
