<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Support\TenantAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * central / web ルート（プロフィール、通知設定など `{tenant}` パスを持たない画面）で
 * ナビゲーション表示用のテナントコンテキストを復元するミドルウェア。
 *
 * Filament 管理画面の topbar.blade.php と同じ仕組み（session('filament_from_tenant_id')
 * + TenantAccess による認可検証）をセントラルルート側にも適用する（Issue #321）。
 * アクセス不可なテナントIDは無視してグローバル表示にフォールバックする。
 */
class RestoreTenantContextForCentralRoutes
{
    public function handle(Request $request, Closure $next): Response
    {
        $queryTenantId = $request->query('tenant');
        $tenantId = session('filament_from_tenant_id');

        if (filled($queryTenantId) && TenantAccess::canAccessTenantId((string) $queryTenantId)) {
            session()->put('filament_from_tenant_id', (string) $queryTenantId);
            $tenantId = (string) $queryTenantId;
        }

        if (filled($tenantId) && ! tenant() && TenantAccess::canAccessTenantId((string) $tenantId)) {
            if ($tenant = Tenant::find($tenantId)) {
                tenancy()->initialize($tenant);
            }
        }

        return $next($request);
    }
}
