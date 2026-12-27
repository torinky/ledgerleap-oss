<?php

namespace Tests\Feature;

use App\Enums\FolderPermissionType;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 他テナントの記録を、自分のテナントのパスで削除できない（#532 F10）。
 *
 * ルートの束縛は、テナントの初期化より前に走り、BelongsToTenant の絞り込みが効かない。
 * 他テナントの記録が見つかり、権限の検査で定義が見えず TypeError の 500 になっていた。
 * 削除はされなかったが、拒否が偶然で、清潔な 404 ではなかった。実機で見つけた。
 */
class LedgerDestroyTenantBoundaryTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    private Tenant $tenantA;

    private Tenant $tenantB;

    private User $userB;

    private Ledger $ledgerA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenantA = $this->getTenant();
        $this->tenantB = Tenant::create(['id' => 'tenant-b-'.uniqid(), 'name' => 'B']);

        foreach (['view_ledgers', 'update_ledgers', 'delete_ledgers'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $role = Role::findOrCreate('tenant-b-editor', 'web');
        $role->givePermissionTo(['view_ledgers', 'update_ledgers', 'delete_ledgers']);
        $this->userB = User::factory()->create()->assignRole($role);

        // B のフォルダに ADMIN を持つ。A のフォルダには何も持たない。
        $this->tenantB->run(function () use ($role): void {
            $folderB = Folder::factory()->create(['title' => 'B folder']);
            RoleFolderPermission::create([
                'role_id' => $role->id,
                'folder_id' => $folderB->id,
                'permission' => FolderPermissionType::ADMIN,
                'modifier_id' => $this->userB->id,
            ]);
        });

        $this->tenantA->run(function (): void {
            $folderA = Folder::factory()->create(['title' => 'A folder']);
            $define = LedgerDefine::factory()->create(['folder_id' => $folderA->id]);
            $this->ledgerA = Ledger::factory()->create(['ledger_define_id' => $define->id]);
        });
    }

    #[Test]
    public function a_user_of_another_tenant_cannot_delete_a_ledger_through_their_own_tenant_path(): void
    {
        $response = $this->actingAs($this->userB)
            ->delete(route('ledger.destroy', ['tenant' => $this->tenantB, 'ledger' => $this->ledgerA->id]));

        $response->assertNotFound();
        $this->assertDatabaseHas('ledgers', ['id' => $this->ledgerA->id]);
    }

    #[Test]
    public function the_policy_denies_update_and_delete_when_the_definition_is_not_visible(): void
    {
        // テナントの外から引いた記録は、定義が見えない（define が null）。
        $ledger = Ledger::withoutGlobalScopes()->findOrFail($this->ledgerA->id);
        $ledger->setRelation('define', null);

        $this->assertFalse($this->userB->can('delete', $ledger));
        $this->assertFalse($this->userB->can('update', $ledger));
    }
}
