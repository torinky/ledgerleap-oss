<?php

use App\Enums\TokenAbility;
use App\Http\Controllers\Api\V1\LedgerController;
use App\Http\Controllers\Api\V1\LedgerDefineController;
use App\Http\Controllers\Api\V1\LedgerTransferController;
use App\Http\Controllers\Api\V1\SearchController;
use App\Http\Middleware\EnsureTokenAbility;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| REST content routes (1 request = 1 tenant)
|--------------------------------------------------------------------------
|
| Routes that read or write tenant content. They are registered twice, with the
| same names under different prefixes (ADR 3 decision 3):
|
| - domain form /api/v1/*           routes/api.php, names "api.v1.*"
| - path form   /{tenant}/api/v1/*  RouteServiceProvider, names "api.tenant.v1.*"
|
| Both check that the user belongs to the tenant
| (EnsureAuthenticatedUserHasCurrentTenantAccess). Central routes that read no
| tenant content (tenants, bootstrap-manifest) stay in routes/api.php.
|
| Token abilities (#654): a route that reads takes read:* or *, a route that writes
| takes * only. mcp:* does not open these routes. New routes go in one of the two groups.
|
*/

Route::middleware(EnsureTokenAbility::anyOf(TokenAbility::Read, TokenAbility::All))->group(function () {
    // Ledger Search API (GET for simple queries, POST for complex/Japanese queries)
    Route::get('/v1/search', [SearchController::class, 'search'])->name('v1.search');
    Route::post('/v1/search', [SearchController::class, 'search'])->name('v1.search.post');

    // Ledger Defines API
    Route::get('/v1/ledger-defines', [LedgerDefineController::class, 'index'])->name('v1.ledger-defines.index');

    // Ledger Index / Detail API
    Route::get('/v1/ledgers', [LedgerController::class, 'index'])->name('v1.ledgers.index');
    Route::get('/v1/ledgers/{ledger}', [LedgerController::class, 'show'])->name('v1.ledgers.show');
});

Route::middleware(EnsureTokenAbility::anyOf(TokenAbility::All))->group(function () {
    // Ledger Create / Update API
    Route::post('/v1/ledgers', [LedgerController::class, 'store'])->name('v1.ledgers.store');
    Route::patch('/v1/ledgers/{ledger}', [LedgerController::class, 'update'])->name('v1.ledgers.update');
});

// ETL transfer API (IMP-06c #440). Not filtered by the caller's folder permissions;
// LedgerTransferController authorizes the caller with the transfer-ledger-records gate,
// which also checks the etl:* ability.
Route::get('/v1/etl/ledgers', [LedgerTransferController::class, 'ledgers'])->name('v1.etl.ledgers');
Route::get('/v1/etl/ledger-deletions', [LedgerTransferController::class, 'deletions'])->name('v1.etl.ledger-deletions');
Route::get('/v1/etl/readable-folders', [LedgerTransferController::class, 'readableFolders'])->name('v1.etl.readable-folders');
Route::get('/v1/etl/schema', [LedgerTransferController::class, 'schema'])->name('v1.etl.schema');
