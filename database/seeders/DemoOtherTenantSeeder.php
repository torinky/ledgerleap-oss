<?php

namespace Database\Seeders;

use App\Enums\FolderPermissionType;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * 2 つ目のテナント（other-tenant）と、そのテナントだけに属する利用者を作る（#532 F10）。
 *
 * 台帳フォーム v2 は、他テナントの記録の保存と削除を拒む。これを実機で確かめるには、
 * demo-tenant の利用者とは別に、demo-tenant の権限を持たない利用者が要る。
 * 利用者は、他テナントのフォルダにだけ WRITE を持つ。更新と削除の権限（update_ledgers、delete_ledgers）は
 * 持たせる。拒まれる理由が、権限の不足でなく、テナントの境界であることを確かめるためである。
 *
 * 開発とデモ環境専用。何度流しても増えない。
 *   ログイン: other-tenant@example.com / DemoCredentials::PASSWORD
 */
class DemoOtherTenantSeeder extends Seeder
{
    public const TENANT = 'other-tenant';

    public const EMAIL = 'other-tenant@example.com';

    public function run(): void
    {
        $tenant = Tenant::firstOrCreate(['id' => self::TENANT], ['name' => 'Other Tenant']);

        $user = DemoCredentials::makeUser(self::EMAIL, '他テナント太郎');

        foreach (['view_ledgers', 'create_ledgers', 'update_ledgers', 'delete_ledgers'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $role = Role::findOrCreate('他テナントの編集者', 'web');
        $role->givePermissionTo(['view_ledgers', 'create_ledgers', 'update_ledgers', 'delete_ledgers']);
        $user->assignRole($role);

        $tenant->run(function () use ($tenant, $role, $user): void {
            $folder = Folder::firstOrCreate(
                ['title' => '他テナントの報告書', 'tenant_id' => $tenant->id],
                ['creator_id' => $user->id, 'modifier_id' => $user->id],
            );
            RoleFolderPermission::firstOrCreate(
                ['role_id' => $role->id, 'folder_id' => $folder->id],
                ['permission' => FolderPermissionType::WRITE, 'modifier_id' => $user->id],
            );

            /** @var LedgerDefine $define */
            $define = LedgerDefine::firstWhere('title', '他テナントの点検表')
                ?? LedgerDefine::factory()->create([
                    'title' => '他テナントの点検表',
                    'folder_id' => $folder->id,
                    'tenant_id' => $tenant->id,
                    'column_define' => [new ColumnDefine((object) [
                        'id' => 1, 'name' => '設備名', 'type' => 'text', 'order' => 1, 'required' => false,
                        'unique' => false, 'options' => [], 'group' => '基本', 'file' => null, 'sort_index' => null,
                    ])],
                ]);

            if (! Ledger::where('ledger_define_id', $define->id)->exists()) {
                Ledger::factory()->create([
                    'ledger_define_id' => $define->id,
                    'tenant_id' => $tenant->id,
                    'content' => [0 => '', 1 => '他テナントの設備'],
                ]);
            }
        });

        $this->command->info('   ✓ Other tenant: '.self::TENANT.'（'.self::EMAIL.'）');
    }
}
