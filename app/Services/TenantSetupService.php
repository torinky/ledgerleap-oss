<?php

namespace App\Services;

use App\Enums\FolderPermissionType;
use App\Models\Folder;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\InitialDataSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Support\ActivityLogStatus;
use Throwable;

/**
 * スペース（テナント）を、すぐ使い始められる空の状態で作る。
 *
 * `app:setup-tenant` と管理画面の作成フォームが共に使う。見本のデータは入れない。
 */
class TenantSetupService
{
    public function __construct(
        private readonly UserService $userService,
        private readonly TenantAccessService $tenantAccessService,
    ) {}

    public static function domainFor(string $tenantId): string
    {
        return $tenantId.'.localhost';
    }

    /**
     * スペース、ドメイン、ルートフォルダを作り、指定した利用者を管理者にする。
     *
     * 利用者がまだ保存されていなければ、一緒に保存する。
     * 途中で失敗したときは、何も残さず例外を投げる。
     */
    public function create(string $tenantId, string $name, User $admin, ?string $description = null): Tenant
    {
        $previousTenant = tenant();

        try {
            $tenant = DB::transaction(fn (): Tenant => $this->createWithinTransaction($tenantId, $name, $admin, $description));
        } catch (Throwable $e) {
            // Tenant::run() は例外のとき元のスペースへ戻さない
            $previousTenant ? tenancy()->initialize($previousTenant) : tenancy()->end();

            throw $e;
        }

        $this->userService->flushAllUserPermissionsCache();
        $this->tenantAccessService->clearAllCache();

        return $tenant;
    }

    private function createWithinTransaction(string $tenantId, string $name, User $admin, ?string $description): Tenant
    {
        $this->withoutActivityLog(
            fn () => Artisan::call('db:seed', ['--class' => InitialDataSeeder::class, '--force' => true])
        );

        $admin->save();

        $tenant = Tenant::create([
            'id' => $tenantId,
            'name' => $name,
            'description' => $description,
        ]);
        $tenant->domains()->create(['domain' => self::domainFor($tenantId)]);

        $superAdminRole = Role::query()
            ->where('name', Role::SUPER_ADMIN)
            ->where('guard_name', 'web')
            ->firstOrFail();

        $tenant->run(function () use ($admin, $superAdminRole): void {
            // フォルダー作成の通知は全利用者に届くため、器として作るルートフォルダーは記録しない
            $rootFolder = $this->withoutActivityLog(fn (): Folder => Folder::create([
                'title' => '/',
                'creator_id' => $admin->id,
                'modifier_id' => $admin->id,
            ]));

            RoleFolderPermission::create([
                'role_id' => $superAdminRole->id,
                'folder_id' => $rootFolder->id,
                'permission' => FolderPermissionType::ADMIN,
                'modifier_id' => $admin->id,
            ]);
        });

        // 誰が管理者を任命したかを追えるよう、ロールの付与は活動履歴に残す
        $admin->assignRole(Role::SUPER_ADMIN, 'All Users');

        return $tenant;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withoutActivityLog(callable $callback): mixed
    {
        if (app(ActivityLogStatus::class)->disabled()) {
            return $callback();
        }

        activity()->disableLogging();

        try {
            return $callback();
        } finally {
            activity()->enableLogging();
        }
    }
}
