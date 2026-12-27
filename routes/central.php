<?php

use App\Http\Controllers\ProfileController;
use App\Http\Middleware\RestoreTenantContextForCentralRoutes;
use App\Models\Ledger;
use App\Providers\RouteServiceProvider;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Central Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register central web routes for your application.
| These routes are loaded by the RouteServiceProvider and are not
| subject to tenant middleware. Make something great!
|
*/

// 旧ダッシュボード（Breeze の雛形）。ブックマークや古いリンクのため URL は残し、マイポータルへ送る。
Route::redirect('/dashboard', RouteServiceProvider::HOME)->middleware(['auth', 'verified'])->name('dashboard');

Route::middleware(['auth', RestoreTenantContextForCentralRoutes::class])->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::get('/profile/api-keys/guide', [ProfileController::class, 'apiKeyGuide'])->name('profile.api-key-guide');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';

if (app()->environment('testing')) {
    Route::get('/test/ledger-diff-viewer/{ledger}', function (Ledger $ledger) {
        return view('testing.ledger-diff-viewer-test', ['ledger' => $ledger]);
    })->name('testing.ledger-diff-viewer');
}

Route::get('/phpinfo', function () {
    phpinfo();
});
