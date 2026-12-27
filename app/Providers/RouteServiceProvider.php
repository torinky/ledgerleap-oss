<?php

namespace App\Providers;

use App\Http\Middleware\EnsureAuthenticatedUserHasCurrentTenantAccess;
use App\Http\Middleware\SetApiActivityChannel;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Stancl\Tenancy\Middleware\InitializeTenancyByPath;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to your application's "home" route.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/my-portal';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            // REST content routes, path form /{tenant}/api/v1/* (ADR 3 decision 3).
            // The "api" group is not used: it runs SubstituteBindings before any route
            // middleware, so {ledger} would bind before the tenant is initialized and
            // could resolve another tenant's ledger. The list below keeps the "api" group
            // members minus InitializeTenancyByDomain, with tenancy first. Registered
            // before routes/tenant.php, whose /{tenant}/... routes would shadow it.
            Route::middleware([
                InitializeTenancyByPath::class,
                EnsureFrontendRequestsAreStateful::class,
                ThrottleRequests::class.':api',
                'auth:sanctum',
                SubstituteBindings::class,
                SetApiActivityChannel::class,
                EnsureAuthenticatedUserHasCurrentTenantAccess::class,
            ])
                ->prefix('{tenant}/api')
                ->name('api.tenant.')
                ->group(base_path('routes/api-content.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));

            Route::middleware('web')
                ->group(base_path('routes/auth.php'));

            // Central domains routes
            Route::middleware('web')
                ->group(base_path('routes/central.php'));

            // Tenant routes
            Route::middleware([
                'web',
                InitializeTenancyByPath::class,
            ])->group(base_path('routes/tenant.php'));
        });
    }
}
