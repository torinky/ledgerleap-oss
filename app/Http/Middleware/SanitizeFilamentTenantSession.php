<?php

namespace App\Http\Middleware;

use App\Support\TenantAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Filament 管理画面のテナントコンテキストセッションを認可済みの値に保つミドルウェア。
 *
 * AdminPanelProvider::panel() は認証確立前に走るため、URL クエリ ?tenant= を
 * 無検証で session('filament_from_tenant_id') へ保存してしまう。
 * このミドルウェアは認証後（authMiddleware チェーンの Authenticate の後）に走り、
 * アクセス権限のないテナント ID をセッションから除去する。
 * 403 は返さず、グローバルコンテキストへのフォールバックに委ねる（Issue #320 / #321）。
 */
class SanitizeFilamentTenantSession
{
    /**
     * セッション上のテナント ID を検証し、アクセス不可なら除去して続行します。
     */
    public function handle(Request $request, Closure $next): Response
    {
        $fromTenantId = session('filament_from_tenant_id');

        if (filled($fromTenantId) && ! TenantAccess::canAccessTenantId((string) $fromTenantId)) {
            session()->forget('filament_from_tenant_id');
        }

        return $next($request);
    }
}
