<?php

namespace App\Support;

use App\Models\User;
use App\Services\TenantAccessService;

/**
 * テナントコンテキストの認可判定を提供するヘルパ。
 *
 * URL クエリ、セッション、ルートパラメータ、Livewire の公開プロパティなど、
 * 外部から与えられたテナント ID に対して、認証済みユーザーがアクセス権限を持つかどうかを
 * EnsureAuthenticatedUserHasCurrentTenantAccess ミドルウェアと同一の基準で判定する。
 *
 * Filament パネル、Livewire コンポーネント、ミドルウェアが共通で使う。
 * 判定基準を 1 箇所に保つことが目的であり、特定の UI 層には依存しない。
 */
class TenantAccess
{
    /**
     * 認証済みユーザーが指定テナント ID へアクセス可能かを判定します。
     *
     * 未認証、テナント ID が空、またはユーザーが App\Models\User でない場合は false を返します。
     * 判定基準は EnsureAuthenticatedUserHasCurrentTenantAccess と同一で、
     * TenantAccessService::getAccessibleTenants() に含まれるかどうかで決まります。
     * Super Admin の特例はありません。
     *
     * @param  string|null  $tenantId  検証対象のテナント ID
     * @return bool アクセス可能な場合に true
     */
    public static function canAccessTenantId(?string $tenantId): bool
    {
        if (blank($tenantId)) {
            return false;
        }

        $user = auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        return app(TenantAccessService::class)
            ->getAccessibleTenants($user)
            ->contains(fn ($tenant): bool => (string) $tenant->getTenantKey() === (string) $tenantId);
    }
}
