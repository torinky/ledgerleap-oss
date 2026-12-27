<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\MembershipContactService;
use App\Services\TenantAccessService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAuthenticatedUserHasCurrentTenantAccess
{
    public function __construct(
        private readonly TenantAccessService $tenantAccessService,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            abort(401, 'Authentication required.');
        }

        $currentTenant = tenant();

        if ($currentTenant === null) {
            abort(404, 'Tenant context could not be resolved.');
        }

        $hasTenantAccess = $this->tenantAccessService
            ->getAccessibleTenants($user)
            ->contains(fn ($tenant): bool => $tenant->getTenantKey() === $currentTenant->getTenantKey());

        if (! $hasTenantAccess) {
            // 境界は 403 のまま。この middleware は API（routes/api.php）と MCP（routes/ai.php）にも掛かるので、
            // JSON を求める要求には従来どおりの 403 を返す。画面の要求にだけ、次に何をすればよいかを日本語で案内する。
            if ($request->expectsJson()) {
                abort(403, 'You do not have access to this tenant.');
            }

            return response()->view('errors.tenant-no-access', [
                'contact' => app(MembershipContactService::class)->for($user),
            ], 403);
        }

        return $next($request);
    }
}
