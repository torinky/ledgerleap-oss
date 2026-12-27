<?php

namespace App\Http\Controllers\LedgerDefine;

use App\Http\Controllers\Controller;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Services\LedgerDefine\LedgerDefineDeleter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;

class UpdateController extends Controller
{
    public function edit(Request $request): \Illuminate\Contracts\View\View
    {
        $ledgerDefine = new LedgerDefine;
        $ledgerDefineId = (int) $request->route('ledgerDefineId');

        $ledgerDefineRecord = $ledgerDefine->where('id', $ledgerDefineId)->firstOrFail();

        $this->authorize('update', $ledgerDefineRecord);

        $rootFolder = Folder::root()->get();
        $folderRecords = Folder::whereDescendantOf($rootFolder->pluck('id')[0])->get();
        $folderRecords = $rootFolder->merge($folderRecords);

        // ── パンくずリストの取得 ──────────────────────────────────────
        $breadcrumbs = [];
        if ($ledgerDefineRecord && $ledgerDefineRecord->folder_id) {
            $folder = Folder::with('ancestors')->find($ledgerDefineRecord->folder_id);
            if ($folder) {
                $breadcrumbs = $folder->ancestors->all();
                $breadcrumbs[] = $folder;
            }
        }

        return View::make(config('ledgerleap.features.ledger_v2') ? 'ledgerDefine.v2.edit' : 'ledgerDefine.edit', compact('ledgerDefineRecord', 'folderRecords', 'breadcrumbs'));
    }

    /**
     * 入力画面のプレビュー（#542 X8）。編集の画面の iframe と、新しいタブの両方がこの URL を開く。
     * 何も保存しない。定義を更新できる人だけが開ける（編集の画面と同じ判定）。フラグ ledger_v2 が切れているときは 404（旧の画面にはこの経路が無い）。
     */
    public function preview(Request $request): \Illuminate\Contracts\View\View
    {
        abort_unless(config('ledgerleap.features.ledger_v2'), 404);

        $ledgerDefineRecord = LedgerDefine::query()->where('id', (int) $request->route('ledgerDefineId'))->firstOrFail();
        $this->authorize('update', $ledgerDefineRecord);

        return View::make('ledgerDefine.v2.preview', compact('ledgerDefineRecord'));
    }

    /**
     * 台帳定義を削除する。
     *
     * 定義の論理削除だけを同期で行い、台帳レコードのアーカイブと物理削除は
     * キューへ渡す。1 定義あたり最大で数万件になり、1 件 7.16ms の実測から
     * 同期では応答時間に収まらないためである
     * （`内部の設計メモ` §2.7）。
     */
    public function delete(Request $request)
    {
        $ledgerDefineId = (int) $request->route('ledgerDefineId');

        $ledgerDefine = LedgerDefine::where('id', $ledgerDefineId)->firstOrFail();

        $this->authorize('delete', $ledgerDefine);

        app(LedgerDefineDeleter::class)->delete($ledgerDefine, $request->user());

        session()->flash('status', 'ledger define deleted successfully !');

        return View::make('ledger.message', ['windowTitle' => 'ledger setting']);
    }
}
