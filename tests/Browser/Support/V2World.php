<?php

namespace Tests\Browser\Support;

use App\Enums\FolderPermissionType;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * v2 のブラウザ試験が使う、最小の世界（利用者、フォルダー、台帳定義、記録）。
 *
 * 利用者は管理の段（ADMIN）を持つ。台帳リスト、台帳フォーム、台帳定義とフォルダの 3 群の
 * 画面が、権限の不足で隠れないようにするため。
 */
final class V2World
{
    public function __construct(
        public readonly Tenant $tenant,
        public readonly User $user,
        public readonly Folder $folder,
        public readonly LedgerDefine $define,
        public readonly Ledger $ledger,
    ) {}

    public static function build(Tenant $tenant): self
    {
        config(['ledgerleap.features.ledger_v2' => true]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $names = [
            'view_folders', 'create_folders', 'update_folders', 'delete_folders',
            'view_ledger_defines', 'create_ledger_defines', 'update_ledger_defines',
            'view_ledgers', 'create_ledgers', 'update_ledgers', 'delete_ledgers', 'view_auto_links',
        ];
        foreach ($names as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $role = Role::findOrCreate('browser-v2-manager', 'web')->givePermissionTo($names);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create(['name' => 'Browser Manager'])->assignRole($role);

        $root = Folder::make(['title' => '/', 'tenant_id' => $tenant->id, 'creator_id' => $user->id, 'modifier_id' => $user->id]);
        $root->saveAsRoot();
        $folder = Folder::make(['title' => '購買', 'tenant_id' => $tenant->id, 'creator_id' => $user->id, 'modifier_id' => $user->id]);
        $folder->appendToNode($root)->save();

        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::ADMIN->value,
            'modifier_id' => $user->id,
        ]);

        $define = LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            // 作成者と更新者は固定する。factory の乱数の利用者だと、画面の「最終変更者」が毎回変わり、スクリーンショットの差分が出る
            'creator_id' => $user->id,
            'modifier_id' => $user->id,
            'title' => '発注台帳',
            'create_description' => '発注の内容を記録します',
            'list_description' => '発注の一覧',
            'detail_description' => '発注の詳細',
            'column_define' => [
                ['id' => 0, 'name' => '件名', 'type' => 'text', 'order' => 1, 'display_level' => 1],
                ['id' => 1, 'name' => '備考', 'type' => 'text', 'order' => 2, 'display_level' => 1],
            ],
        ]);
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $define->id,
            'content' => ['事務用品の発注', '月末までに納品'],
            'creator_id' => $user->id,
            'modifier_id' => $user->id,
        ]);

        app(UserService::class)->flushAllUserPermissionsCache();
        app(UserService::class)->clearFolderPermissionCache();
        app(TenantAccessService::class)->clearAllCache();

        return new self($tenant, $user, $folder, $define, $ledger);
    }
}
