<?php

use App\Enums\TokenAbility;
use App\Http\Controllers\Api\V1\BootstrapManifestController;
use App\Http\Controllers\Api\V1\OutsideSpaceHitsController;
use App\Http\Controllers\Api\V1\TenantController;
use App\Http\Middleware\EnsureAuthenticatedUserHasCurrentTenantAccess;
use App\Http\Middleware\EnsureTokenAbility;
use App\Http\Middleware\SetApiActivityChannel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Stancl\Tenancy\Middleware\InitializeTenancyByDomain;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

// Content routes, domain form: the tenant comes from the request host (the "api" group
// runs InitializeTenancyByDomain), and the user must belong to it. The path form of the
// same routes is registered in RouteServiceProvider (ADR 3 decision 3).
Route::middleware(['auth:sanctum', SetApiActivityChannel::class, EnsureAuthenticatedUserHasCurrentTenantAccess::class])
    ->name('api.')
    ->group(base_path('routes/api-content.php'));

// Central routes: they read no tenant content, so they skip tenant identification.
// tenants and bootstrap-manifest take any valid token: every client calls them before it
// knows which tenant or ability it needs, and they return no ledger data (#654).
Route::middleware(['auth:sanctum', SetApiActivityChannel::class])
    ->withoutMiddleware([InitializeTenancyByDomain::class])
    ->group(function () {
        // AI Bootstrap Discovery API
        Route::get('/v1/ai/bootstrap-manifest', [BootstrapManifestController::class, 'show'])
            ->name('api.v1.ai.bootstrap-manifest.show');
        Route::post('/v1/ai/bootstrap-manifest/resolve', [BootstrapManifestController::class, 'resolve'])
            ->name('api.v1.ai.bootstrap-manifest.resolve');

        // Tenants the user belongs to (ADR 3 decision 2), listed before calling the
        // per-tenant content routes.
        Route::get('/v1/tenants', [TenantController::class, 'index'])
            ->name('api.v1.tenants.index');

        // Keyword match counts and information owners of the spaces the user does NOT belong to (#472).
        // It returns names, counts and people only, never ledger titles, IDs or links.
        // mcp:* passes too: the same data is open to it through GetOutsideSpaceHitsTool.
        Route::get('/v1/outside-spaces', [OutsideSpaceHitsController::class, 'index'])
            ->middleware(EnsureTokenAbility::anyOf(TokenAbility::Read, TokenAbility::Mcp, TokenAbility::All))
            ->name('api.v1.outside-spaces.index');
    });

Route::get('/openapi.json', function () {
    $path = base_path('docs/api/openapi.json');

    if (! file_exists($path)) {
        abort(404, 'API documentation file not found.');
    }

    return response()->file($path, ['Content-Type' => 'application/json']);
})->name('api.openapi');
