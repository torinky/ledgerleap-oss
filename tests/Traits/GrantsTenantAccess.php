<?php

namespace Tests\Traits;

use App\Enums\FolderPermissionType;
use App\Models\Folder;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Illuminate\Support\Facades\DB;

/**
 * テストユーザーへテナントアクセス権を与えるヘルパ（ADD-16 / Issue #352）。
 *
 * `TenantAccessService::getAccessibleTenants()` はロールのフォルダ権限から
 * アクセス可能テナントを導出する。専用の所属テーブルは無く、この連鎖が
 * 「そのテナントに配属されている」ことの唯一の表現である。
 *
 * したがって `routes/tenant.php` の `EnsureAuthenticatedUserHasCurrentTenantAccess` を
 * 通すには、テストユーザーがそのテナント配下のフォルダに何らかの権限を持っている
 * 必要がある。`User::factory()->create()` だけのフィクスチャは、実運用に存在しない
 * 「どのテナントにも配属されていない利用者」を作っていることになる。
 *
 * 手段は 2 つあり、使い分けは「そのテストクラスが何を検証しているか」で決まる。
 *
 * - `grantTenantAccess()`: 実際のロールとフォルダ権限を作る。権限の有無そのものを
 *   検証していないクラス向け。
 * - `allowTenantAccess()`: `TenantAccessService::getAccessibleTenants()` だけを差し替える。
 *   フォルダ権限による絞り込みを検証しているクラスでは、実権限を与えると被検証対象を
 *   書き換えてしまうため、こちらを使う。
 */
trait GrantsTenantAccess
{
    /**
     * ユーザーへ指定テナントのフォルダ権限を与え、アクセス可能テナントに含める。
     *
     * 既存のフォルダがあればそれを使う。新規に作るとフォルダ数を数えている
     * 既存アサーションを壊すため、増やすのは最後の手段とする。
     *
     * @param  User  $user  対象ユーザー
     * @param  Tenant|null  $tenant  対象テナント。省略時は現在のテナントコンテキスト
     * @param  FolderPermissionType  $permission  与える権限。既定は READ
     */
    protected function grantTenantAccess(
        User $user,
        ?Tenant $tenant = null,
        FolderPermissionType $permission = FolderPermissionType::READ,
    ): Folder {
        $tenant ??= tenant();

        if (! $tenant) {
            throw new \RuntimeException('grantTenantAccess() にテナントを渡すか、テナントコンテキストを初期化してください。');
        }

        $folder = Folder::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->orderBy('id')
            ->first()
            ?? Folder::factory()->for($tenant)->create([
                'creator_id' => $user->id,
                'modifier_id' => $user->id,
            ]);

        $role = Role::firstOrCreate(['name' => 'tenant-access-test-role', 'guard_name' => 'web']);

        if (! $user->hasRole($role)) {
            $user->assignRole($role);
        }

        // (role_id, folder_id, notification_type_id, permission) に一意制約があるため
        // 重複投入を避ける。
        DB::table('role_folder_permissions')->insertOrIgnore([
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => $permission->value,
            'modifier_id' => $user->id,
        ]);

        // Role / 権限を変更したら両方のキャッシュを落とす（プロジェクトの規約）。
        app(UserService::class)->flushAllUserPermissionsCache();
        app(TenantAccessService::class)->clearAllCache();
        app(WritableFolderRepository::class)->clearAllCache($user);

        return $folder;
    }

    /**
     * アクセス可能テナントの算出だけを差し替え、フォルダ権限には触れない。
     *
     * `EnsureAuthenticatedUserHasCurrentTenantAccess` はこのメソッドの戻り値しか見ない。
     * フォルダ権限による表示絞り込みを検証しているテストクラスでは、実権限を与えると
     * 隠れているはずのフォルダ名が出てしまい `assertDontSee` が壊れる。上位の関門だけを
     * 差し替えれば、被検証対象であるフォルダ権限は素のまま残る。
     *
     * 引数を空にするとアクセス可能テナントが 0 件になる。`GlobalMyPortalController::index()`
     * は 1 件のときテナントへリダイレクトするため、グローバル文脈のページを検証する
     * テストでは 0 件へ戻す必要がある。
     *
     * @param  Tenant  ...$tenants  アクセスを許可するテナント
     */
    protected function allowTenantAccess(Tenant ...$tenants): void
    {
        $accessible = collect($tenants);

        $this->partialMock(TenantAccessService::class, function ($mock) use ($accessible) {
            $mock->shouldReceive('getAccessibleTenants')->andReturn($accessible);
        });
    }
}
