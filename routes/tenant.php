<?php

use App\Helpers\AttachedFilePathHelper;
use App\Http\Controllers\AttachedFileDownloadController;
use App\Http\Controllers\Folder\FormController as FolderFormController;
use App\Http\Controllers\Ledger\CreateController;
use App\Http\Controllers\Ledger\DuplicateController;
use App\Http\Controllers\Ledger\ImportController;
use App\Http\Controllers\Ledger\LedgerExportDownloadController;
use App\Http\Controllers\Ledger\LedgerImportCheckDownloadController;
use App\Http\Controllers\Ledger\ShowController as LedgerShowController;
use App\Http\Controllers\Ledger\UpdateController;
use App\Http\Controllers\Ledger\V2\RecordBodyController; // 追加
use App\Http\Controllers\LedgerDefine\CreateController as LedgerDefineCreateController;
use App\Http\Controllers\LedgerDefine\IndexController as LedgerDefineIndexController;
use App\Http\Controllers\LedgerDefine\UpdateController as LedgerDefineUpdateController;
use App\Http\Controllers\LedgerDefineBackgroundImageController;
use App\Http\Controllers\LedgerDiff\ShowController as LedgerDiffShowController;
use App\Http\Controllers\LedgerLookupController;
use App\Http\Controllers\SynonymController;
use App\Http\Middleware\EnsureAuthenticatedUserHasCurrentTenantAccess;
use App\Http\Middleware\EnsureFeatureEnabled;
use App\Http\Middleware\RedirectLegacyLedgerList;
use App\Livewire\Ledger\IndexManager;
use App\Livewire\Ledger\V2\IndexManager as IndexManagerV2;
use App\Livewire\MyPortal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Stancl\Tenancy\Middleware\InitializeTenancyByPath;

/*
|--------------------------------------------------------------------------
| Tenant Routes
|--------------------------------------------------------------------------
|
| Here is where you can register tenant routes for your application. These
| routes are loaded by the TenantRouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::group([
    'prefix' => '/{tenant}', // テナントIDをパスから取得
    'middleware' => [
        'web',
        InitializeTenancyByPath::class,
        'auth', // ここを追加
        // ADD-16 (#352): InitializeTenancyByPath はパスからテナントを解決するだけで
        // アクセス権を見ないため、認証済みユーザーは URL のテナント ID を書き換えるだけで
        // 他テナントのコンテキストへ入れた。判定用のミドルウェアは既にあったが
        // routes/ai.php の MCP ルートにしか付いていなかった（commit 06a06d2b）。
        // auth より後に置くこと。未認証時は 401 ではなくログイン画面へ送りたいため。
        EnsureAuthenticatedUserHasCurrentTenantAccess::class,
    ],
], function () {
    // Auto-link lookup
    Route::get('/l/{query}', [LedgerLookupController::class, 'handle'])->name('ledger.lookup');

    // ledger
    Route::get('/ledger/{ledgerId}', LedgerShowController::class)->name('ledger.show')
        ->where('ledgerId', '[0-9]+');
    Route::get('/ledger', IndexManager::class)->middleware(RedirectLegacyLedgerList::class)->name('ledger.index'); // LedgerIndexController から変更

    // ledger duplicate
    Route::get('/ledger/duplicate/{ledgerId}', [DuplicateController::class, 'duplicate'])
        ->name('ledger.duplicate')
        ->where('ledgerId', '[0-9]+');

    // ledgerDefine
    Route::get('/ledgerDefine', [LedgerDefineIndexController::class, 'index'])->name('ledgerDefine.index');
    Route::get('/ledgerDefine/folder/{folderId}', [LedgerDefineIndexController::class, 'index'])
        ->name('ledgerDefinesByFolderId')
        ->where('folderId', '[0-9]+');
    Route::get('/ledgerDefine/create', [LedgerDefineCreateController::class, 'create'])
        ->name('ledgerDefine.create');
    Route::get('/ledgerDefine/create/folder/{folderId}', [LedgerDefineCreateController::class, 'create'])
        ->name('ledgerDefine.createWithFolderId')
        ->where('folderId', '[0-9]+');
    Route::get('/ledgerDefine/edit/{ledgerDefineId}', [LedgerDefineUpdateController::class, 'edit'])
        ->name('ledgerDefine.edit')
        ->where('ledgerDefineId', '[0-9]+');
    Route::get('/ledgerDefine/{ledgerDefineId}/preview', [LedgerDefineUpdateController::class, 'preview'])
        ->name('ledgerDefine.preview')
        ->where('ledgerDefineId', '[0-9]+');
    Route::get('/ledgerDefine/{ledgerDefineId}/background-image/{columnId}', [LedgerDefineBackgroundImageController::class, 'download'])
        ->name('ledgerDefine.background-image')
        ->where('ledgerDefineId', '[0-9]+')
        ->where('columnId', '[0-9]+');
    // 台帳定義の更新は Livewire（LedgerDefine\Edit / ModifyColumn）が担う。
    // PUT /ledgerDefine/{id} は画面から使われておらず、認可が無いまま本文の id で
    // 記録を書き換えられたため経路ごと外した。復活させる場合は authorize('update') を掛けること。
    Route::delete('/ledgerDefine/{ledgerDefineId}', [LedgerDefineUpdateController::class, 'delete'])
        ->name('ledgerDefine.delete')
        ->where('ledgerDefineId', '[0-9]+');

    //    ledger (残りのルート)
    Route::get('/ledger/define/{defineId}', IndexManager::class)->middleware(RedirectLegacyLedgerList::class)->name('ledgersByDefineId') // LedgerIndexController から変更
        ->where('defineId', '[0-9]+');
    Route::get('/ledger/folder/{folderId}', IndexManager::class)->middleware(RedirectLegacyLedgerList::class)->name('ledgersByFolderId') // LedgerIndexController から変更
        ->where('folderId', '[0-9]+');
    // 台帳リスト再設計 (#503 / #511)。フラグが OFF のときは 404。旧 ledger.index は S7 まで残す。
    Route::middleware(EnsureFeatureEnabled::class.':ledger_v2')->group(function () {
        Route::get('/ledger-v2', IndexManagerV2::class)->name('ledgerV2.index');
        Route::get('/ledger-v2/define/{defineId}', IndexManagerV2::class)->name('ledgerV2.byDefine')
            ->where('defineId', '[0-9]+');
        Route::get('/ledger-v2/folder/{folderId}', IndexManagerV2::class)->name('ledgerV2.byFolder')
            ->where('folderId', '[0-9]+');
        // 記録の本文（#553 S1）。行を初めて開いたときに遅延取得する口。
        Route::get('/ledger-v2/record-bodies', RecordBodyController::class)->name('ledgerV2.recordBodies');

        // G2-a R6（#630）の試作。通知とタスクの一覧と、記録の読むシート。local と testing の環境でだけ開く。R7 で本番の画面に置き換えて消す。
        if (app()->environment(['local', 'testing'])) {
            Route::get('/ledger-v2/approval-prototype/{ledgerId?}', fn (Request $request) => view('ui-previews.approval-prototype', [
                'ledgerId' => $request->route('ledgerId') !== null ? (int) $request->route('ledgerId') : null,
            ]))->name('ledgerV2.approvalPrototype')->where('ledgerId', '[0-9]+');
        }
    });

    Route::get('/ledger/create/{ledgerDefineId}', [CreateController::class, 'create'])->name('ledger.create')
        ->where('ledgerDefineId', '[0-9]+');

    Route::get('/ledger/edit/{ledgerId}', [UpdateController::class, 'edit'])->name('ledger.edit')
        ->where('ledgerId', '[0-9]+');
    Route::get('/ledger/import/{ledgerDefineId}', [ImportController::class, 'showUploadForm'])->name('ledger.import.show')
        ->where('ledgerDefineId', '[0-9]+');
    Route::delete('/ledgers/{ledger}', [UpdateController::class, 'destroy'])->name('ledger.destroy');

    //    ledgerDiff
    Route::get('/ledgerDiff/{ledgerId}/{diffId?}', LedgerDiffShowController::class) // ShowController を使う場合
        ->name('ledgerDiff.show')
        ->where('ledgerId', '[0-9]+')
        ->where('diffId', '[0-9]+'); // diffId も数字のみ

    // folder
    // 単独画面。フラグ ledger_v2 の ON のときは v2 の枠を出す（#542 X4。URL は同じ）。
    Route::get('/folders/create/{parentId?}', [FolderFormController::class, 'create'])->name('folder.create');
    Route::get('/folders/{folder}/edit', [FolderFormController::class, 'edit'])->name('folder.edit');

    Route::get('/synonyms/{word}', [SynonymController::class, 'search']);

    Route::get('/my-portal', MyPortal::class)->name('my-portal');

    Route::get('/test-activity', function () {
        return view('test-activity');
    })->middleware(['auth', 'verified'])->name('test-activity');

    // Attachment Download Route
    Route::get('/files/{attachedFile}/download', [AttachedFileDownloadController::class, 'download'])
        ->name('file.download')
        ->where('attachedFile', '[0-9]+');

    // VLM Result Download Route
    Route::get('/files/{attachedFile}/download-vlm', [AttachedFileDownloadController::class, 'downloadVlm'])
        ->name('file.download-vlm')
        ->where('attachedFile', '[0-9]+');

    // VLM Image Route (MinerU が切り出した画像)
    Route::get('/files/{attachedFile}/vlm-image/{name}', [AttachedFileDownloadController::class, 'vlmImage'])
        ->name('file.vlm-image')
        ->where('attachedFile', '[0-9]+')
        ->where('name', AttachedFilePathHelper::VLM_IMAGE_NAME_PATTERN);

    // OCR PDF Download Route
    Route::get('/files/{attachedFile}/download-ocr-pdf', [AttachedFileDownloadController::class, 'downloadOcrPdf'])
        ->name('file.download-ocr-pdf')
        ->where('attachedFile', '[0-9]+');

    // Ledger CSV Export Download Route
    Route::get('/ledger/export/{ledgerDefineId}/download/{filename}', LedgerExportDownloadController::class)
        ->name('ledger.export.download')
        ->where('ledgerDefineId', '[0-9]+')
        ->where('filename', '.*');

    // 取り込み前の確認結果の CSV（#633）
    Route::get('/ledger/import-check/{ledgerDefineId}/{checkId}/download', LedgerImportCheckDownloadController::class)
        ->name('ledger.import-check.download')
        ->where('ledgerDefineId', '[0-9]+')
        ->whereUuid('checkId');
});
