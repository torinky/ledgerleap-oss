<?php

use App\Http\Controllers\FontAwesomeIconController;
use App\Http\Controllers\GlobalMyPortalController;
use App\Http\Controllers\LedgerLookupController;
use App\Http\Controllers\NotificationController;
use App\Http\Middleware\RenderNotificationSettingsV2;
use App\Http\Middleware\RestoreTenantContextForCentralRoutes;
use App\Livewire\Notifications\Settings;
use App\Livewire\UiPreview\LedgerListMock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::redirect('/', '/login'); // サーバールートにアクセスされたときにloginにリダイレクト

Route::middleware('auth')->group(function () {
    Route::get('/ledgers/lookup/{query?}', [LedgerLookupController::class, 'searchAllTenants'])->name('ledger.lookup');
    Route::get('/l/{query}', [LedgerLookupController::class, 'searchAllTenants'])->name('ledger.shortcut_lookup');

    // ナビゲーション（daisyuiNavigation）を描画する画面のみ、テナントコンテキスト復元を適用する。
    // ledgers/lookup・icons はテナントに依存しないため対象外（不要な tenancy() 初期化を避ける）。
    Route::middleware(RestoreTenantContextForCentralRoutes::class)->group(function () {
        Route::get('/my-portal', [GlobalMyPortalController::class, 'index'])->name('global.my-portal');

        // --- 通知関連ルート ---
        Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
        // ledger_v2 が ON のときだけ、v2 の画面を返す（G2-b2 #635）。OFF は旧の部品のまま。
        Route::get('/notifications/settings', Settings::class)->middleware(RenderNotificationSettingsV2::class)->name('notifications.settings');
    });

    Route::redirect('/activity-log', '/notifications?tab=activity', 301)->name('activity-log');

    // --- ワークフロー関連ルート ---
    // 旧 URL。スペース（tenant）と種類（type）の指定を保って転送する（#608。以前は落ちて、全スペースの一覧が出た）。
    Route::get('/workflow/pending', fn (Request $request) => redirect()->route('notifications.index', array_filter([
        'tab' => 'tasks',
        'tenant' => $request->query('tenant'),
        'type' => $request->query('type'),
    ]), 301))->name('workflow.pending');

    // --- アイコン取得用ルート (FilePondプレビュー等で使用) ---
    // MIMEタイプからアイコンを取得
    Route::get('/icons/mime', [FontAwesomeIconController::class, 'serveIconByMime'])
        ->name('api.fontawesome.icon.by_mime');

    // スタイルとアイコン名で直接アイコンを取得 (サムネイルのフォールバック用)
    Route::get('/icons/{style}/{icon}', [FontAwesomeIconController::class, 'serveIcon'])
        ->whereIn('style', ['solid', 'regular', 'brands'])
        ->name('api.fontawesome.icon');
});

if (app()->environment(['local', 'testing'])) {
    Route::view('/__preview/admin-announcement-banner', 'ui-previews.admin-announcement-banner')
        ->name('preview.admin-announcement-banner');

    Route::get('/__preview/ledger-list-blade-mock', LedgerListMock::class)
        ->name('preview.ledger-list-blade-mock');

    // v2 部品集（components/v2）の見本。ledger_v2 が ON の開発環境だけ開く（P2 #599）。
    Route::middleware('auth')->group(function () {
        $gate = fn () => abort_unless(config('ledgerleap.features.ledger_v2'), 404);

        Route::get('/__preview/v2-parts', function () use ($gate) {
            $gate();

            return view('ui-previews.v2-parts');
        })->name('preview.v2-parts');

        Route::get('/__preview/v2-parts/page', function () use ($gate) {
            $gate();

            return view('ui-previews.v2-parts-page');
        })->name('preview.v2-parts.page');
    });
}
