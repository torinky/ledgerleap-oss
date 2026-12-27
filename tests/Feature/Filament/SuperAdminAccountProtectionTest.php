<?php

namespace Tests\Feature\Filament;

use App\Enums\TokenAbility;
use App\Filament\Resources\ApiKeyResource\Pages\ListApiKeys;
use App\Filament\Resources\OrganizationResource\Pages\EditOrganization;
use App\Filament\Resources\OrganizationResource\Pages\ListOrganizations;
use App\Filament\Resources\OrganizationResource\Pages\ListOrganizationsTree;
use App\Filament\Resources\OrganizationResource\RelationManagers\UserRelationManager as OrganizationUsers;
use App\Filament\Resources\PermissionResource\Pages\CreatePermission;
use App\Filament\Resources\PermissionResource\Pages\EditPermission;
use App\Filament\Resources\PermissionResource\Pages\ListPermissions;
use App\Filament\Resources\RoleResource\Pages\CreateRole;
use App\Filament\Resources\RoleResource\Pages\EditRole;
use App\Filament\Resources\RoleResource\RelationManagers\UserRelationManager as RoleUsers;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Filament\Resources\UserResource\RelationManagers\OrganizationRelationManager as UserOrganizations;
use App\Filament\Resources\UserResource\RelationManagers\TokensRelationManager;
use App\Livewire\Notifications\Settings;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Services\ApiKeyService;
use App\Services\PermissionGrantService;
use Database\Seeders\InitialDataSeeder;
use DomainException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Studio15\FilamentTree\Components\Row;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

#[CoversClass(PermissionGrantService::class)]
#[CoversClass(UserPolicy::class)]
class SuperAdminAccountProtectionTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private User $superAdmin;

    private User $orgAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->seed(InitialDataSeeder::class);

        $this->superAdmin = User::factory()->create()->assignRole(Role::SUPER_ADMIN);
        $this->orgAdmin = User::factory()->create()->assignRole('Organization Admin');
    }

    private function permissionId(string $name): int
    {
        return Permission::findByName($name)->id;
    }

    #[Test]
    public function an_organization_admin_cannot_touch_the_account_of_a_super_admin(): void
    {
        $organization = Organization::create(['name' => '統括', 'org_id' => 'hq']);
        $organization->assignRole(Role::SUPER_ADMIN);
        $inherited = User::factory()->create()->assignOrganization($organization);
        $this->actingAs($this->orgAdmin);

        foreach ([$this->superAdmin, $inherited] as $target) {
            Livewire::test(EditUser::class, ['record' => $target->getRouteKey()])->assertForbidden();
            foreach (['update', 'delete'] as $ability) {
                $this->assertFalse($this->orgAdmin->can($ability, $target), $ability);
            }
            Livewire::test(TokensRelationManager::class, ['ownerRecord' => $target, 'pageClass' => EditUser::class])
                ->loadTable()
                ->assertTableActionHidden('issue')
                ->assertTableActionHidden('stopAll');
        }

        Livewire::test(RoleUsers::class, ['ownerRecord' => Role::findByName(Role::SUPER_ADMIN), 'pageClass' => EditRole::class])
            ->loadTable()
            ->assertTableActionHidden('edit', $this->superAdmin);
        Livewire::test(ListUsers::class)->loadTable()->callTableBulkAction('delete', [$this->superAdmin]);
        $this->assertNotSoftDeleted($this->superAdmin);
    }

    #[Test]
    public function an_organization_admin_cannot_stop_the_keys_of_a_super_admin(): void
    {
        $service = app(ApiKeyService::class);
        $protected = $service->issue($this->superAdmin, '基幹連携', TokenAbility::Read->value, 90, $this->superAdmin)->accessToken;
        $member = User::factory()->create()->assignRole('Viewer');
        $ordinary = $service->issue($member, '手元', TokenAbility::Read->value, 90, $member)->accessToken;
        $this->actingAs($this->orgAdmin);

        Livewire::test(ListApiKeys::class)
            ->loadTable()
            ->assertTableActionHidden('stop', $protected)
            ->assertTableActionVisible('stop', $ordinary)
            ->callTableBulkAction('stopSelected', [$protected, $ordinary], ['reason' => '棚卸し']);

        Livewire::test(TokensRelationManager::class, ['ownerRecord' => $this->superAdmin, 'pageClass' => EditUser::class])
            ->loadTable()
            ->assertTableActionHidden('stopAll');

        $this->assertNull($protected->fresh()->stopped_at);
        $this->assertNotNull($ordinary->fresh()->stopped_at);
    }

    #[Test]
    public function an_organization_admin_cannot_grant_permissions_they_do_not_have(): void
    {
        $this->actingAs($this->orgAdmin);
        $missing = $this->permissionId('manage_users');
        $own = $this->permissionId('view_users');

        Livewire::test(EditUser::class, ['record' => $this->orgAdmin->getRouteKey()])
            ->fillForm(['permissions' => [$own, $missing]])
            ->call('save')
            ->assertHasFormErrors(['permissions']);
        Livewire::test(CreateRole::class)
            ->fillForm(['name' => '何でもできる', 'permissions' => [$missing]])
            ->call('create')
            ->assertHasFormErrors(['permissions']);
        Livewire::test(EditRole::class, ['record' => Role::findByName('Viewer')->getRouteKey()])
            ->fillForm(['permissions' => [$missing]])
            ->call('save')
            ->assertHasFormErrors(['permissions']);

        $this->assertFalse($this->orgAdmin->fresh()->hasDirectPermission('view_users'));
    }

    #[Test]
    public function a_permission_editor_cannot_hand_out_or_rename_permissions_they_do_not_have(): void
    {
        $editor = User::factory()->create()->givePermissionTo('view_permissions', 'update_permissions');
        $this->actingAs($editor);
        $permission = Permission::findByName('manage_users');

        Livewire::test(EditPermission::class, ['record' => $permission->getRouteKey()])
            ->fillForm(['name' => 'manage_everyone', 'roles' => [Role::findByName('Viewer')->id, Role::findByName(Role::SUPER_ADMIN)->id]])
            ->call('save')
            ->assertHasFormErrors(['name', 'roles']);

        // 空にした保存でも、Super Admin のロールから権限は外れない
        Livewire::test(EditPermission::class, ['record' => $permission->getRouteKey()])
            ->fillForm(['roles' => []])
            ->call('save')
            ->assertHasFormErrors(['roles']);

        $editor->givePermissionTo('create_permissions', 'delete_permissions');
        Livewire::test(CreatePermission::class)
            ->fillForm(['name' => 'new_permission', 'roles' => [Role::findByName('Viewer')->id]])
            ->call('create')
            ->assertHasFormErrors(['roles']);
        $unused = Permission::create(['name' => 'unused_permission', 'guard_name' => 'web']);
        Livewire::test(ListPermissions::class)->loadTable()->callTableBulkAction('delete', [$permission, $unused]);
        $this->assertModelExists($permission);
        $this->assertModelMissing($unused);
    }

    #[Test]
    public function an_organization_admin_cannot_redirect_the_directory_sync_into_a_protected_organization(): void
    {
        $protected = Organization::create(['name' => '統括', 'org_id' => 'hq']);
        $protected->assignRole(Role::SUPER_ADMIN);
        $ordinary = Organization::create(['name' => '営業', 'org_id' => 'sales']);
        $this->actingAs($this->orgAdmin);

        foreach (['org_id' => 'sales-2', 'name' => '営業 2'] as $field => $value) {
            Livewire::test(EditOrganization::class, ['record' => $protected->getRouteKey()])
                ->fillForm([$field => $value])
                ->call('save')
                ->assertHasFormErrors([$field]);
            Livewire::test(Row::class, ['row' => $protected->fresh(), 'rowId' => $protected->id, 'component' => ListOrganizationsTree::class])
                ->callAction('edit', [$field => $value], ['id' => $protected->id])
                ->assertHasFormErrors([$field]);
            $this->assertThrows(fn () => $protected->fresh()->update([$field => $value]), DomainException::class);
        }

        Livewire::test(EditOrganization::class, ['record' => $protected->getRouteKey()])
            ->fillForm(['description' => '説明だけの変更'])
            ->call('save')
            ->assertHasNoFormErrors();
        Livewire::test(EditOrganization::class, ['record' => $ordinary->getRouteKey()])
            ->fillForm(['org_id' => 'sales-2', 'name' => '営業 2'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('hq', $protected->fresh()->org_id);
        $this->assertSame('sales-2', $ordinary->fresh()->org_id);
    }

    #[Test]
    public function the_tree_tells_why_a_protected_organization_cannot_be_deleted(): void
    {
        $protected = Organization::create(['name' => '統括', 'org_id' => 'hq']);
        $protected->assignRole(Role::SUPER_ADMIN);
        $ordinary = Organization::create(['name' => '営業', 'org_id' => 'sales']);
        $this->actingAs($this->orgAdmin);

        foreach ([$protected, $ordinary] as $organization) {
            $row = Livewire::test(Row::class, ['row' => $organization->fresh(), 'rowId' => $organization->id, 'component' => ListOrganizationsTree::class])
                ->callAction('delete', [], ['id' => $organization->id]);
            if ($organization->is($protected)) {
                $row->assertNotified(__('role.super_admin_appointment_denied'));
            }
        }

        $this->assertNotSoftDeleted($protected);
        $this->assertSoftDeleted($ordinary);
    }

    #[Test]
    public function an_organization_admin_cannot_unprotect_a_super_admin_through_the_organization(): void
    {
        $root = Organization::create(['name' => '本社', 'org_id' => 'root']);
        $child = Organization::create(['name' => '統括', 'org_id' => 'hq', 'parent_id' => $root->id]);
        $child->assignRole(Role::SUPER_ADMIN);
        $under = Organization::create(['name' => '統括の部署', 'org_id' => 'hq-1', 'parent_id' => $child->id]);
        $inherited = User::factory()->create()->assignOrganization($under);
        $this->actingAs($this->orgAdmin);

        Livewire::test(OrganizationUsers::class, ['ownerRecord' => $under->fresh(), 'pageClass' => EditOrganization::class])
            ->loadTable()
            ->assertTableActionHidden('detach', $inherited)
            ->assertTableBulkActionHidden('detach');
        Livewire::test(UserOrganizations::class, ['ownerRecord' => $inherited, 'pageClass' => EditUser::class])
            ->loadTable()
            ->assertTableActionHidden('detach', $under)
            ->callTableBulkAction('detach', [$under]);
        Livewire::test(EditOrganization::class, ['record' => $under->getRouteKey()])
            ->fillForm(['parent_id' => null])
            ->call('save')
            ->assertHasFormErrors(['parent_id']);
        Livewire::test(ListOrganizations::class)->loadTable()->callTableBulkAction('delete', [$root, $child, $under]);
        foreach ([$root, $child, $under] as $organization) {
            $this->assertFalse($this->orgAdmin->can('delete', $organization->fresh()), $organization->name);
            $this->assertThrows(fn () => $organization->fresh()->delete(), DomainException::class);
        }

        $this->assertTrue($inherited->fresh()->organizations()->exists());
        $this->assertFalse($this->orgAdmin->can('update', $inherited->fresh()));
    }

    #[Test]
    public function an_organization_admin_cannot_grant_missing_permissions_through_a_role(): void
    {
        $strong = Role::create(['name' => '監査と権限', 'guard_name' => 'web'])->givePermissionTo('manage_permissions');
        $organization = Organization::create(['name' => '監査室', 'org_id' => 'audit']);
        $organization->assignRole($strong);
        $this->actingAs($this->orgAdmin);

        Livewire::test(EditUser::class, ['record' => $this->orgAdmin->getRouteKey()])
            ->fillForm(['roles' => [$strong->id]])
            ->call('save')
            ->assertHasFormErrors(['roles']);
        Livewire::test(RoleUsers::class, ['ownerRecord' => $strong, 'pageClass' => EditRole::class])
            ->loadTable()
            ->assertTableActionHidden('attach');
        Livewire::test(OrganizationUsers::class, ['ownerRecord' => $organization, 'pageClass' => EditOrganization::class])
            ->loadTable()
            ->assertTableActionHidden('attach');
    }

    #[Test]
    public function an_organization_admin_cannot_run_bulk_actions_on_a_super_admin(): void
    {
        $manager = User::factory()->create()->assignRole('Organization Admin')->givePermissionTo('manage_users');
        $member = User::factory()->create();
        $deleted = User::factory()->create()->assignRole(Role::SUPER_ADMIN);
        $deleted->delete();
        $this->actingAs($manager);

        Livewire::test(ListUsers::class)->loadTable()
            ->callTableBulkAction('extendManualSync', [$this->superAdmin, $member], ['manual_sync_reason' => '確認中']);
        $this->assertNull($this->superAdmin->fresh()->ignore_ad_org_sync_until);
        $this->assertNotNull($member->fresh()->ignore_ad_org_sync_until);

        Livewire::test(ListUsers::class)->loadTable()
            ->filterTable('trashed', true)
            ->callTableBulkAction('restore', [$deleted]);
        $this->assertSoftDeleted($deleted);
        Livewire::test(ListUsers::class)->loadTable()
            ->filterTable('trashed', true)
            ->callTableBulkAction('forceDelete', [$deleted]);
        $this->assertSoftDeleted($deleted);
    }

    #[Test]
    public function the_key_list_does_not_query_per_row(): void
    {
        $service = app(ApiKeyService::class);
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::test(ListApiKeys::class)->loadTable();

            return count(DB::getQueryLog());
        };
        $issue = function () use ($service): void {
            $member = User::factory()->create()->assignRole('Viewer');
            $service->issue($member, '手元', TokenAbility::Read->value, 90, $member);
        };
        $this->actingAs($this->orgAdmin);

        $issue();
        $count();
        $one = $count();
        foreach (range(1, 5) as $_) {
            $issue();
        }

        $this->assertLessThanOrEqual($one + 2, $count());
    }

    #[Test]
    public function a_forged_notification_setting_does_not_grant_a_permission(): void
    {
        $member = User::factory()->create()->assignRole('Viewer');
        $this->actingAs($member);

        $component = Livewire::test(Settings::class);
        $item = $component->get('notificationSettings.receive_workflow_action_email');
        $component
            ->set('notificationSettings.receive_workflow_action_email.enabled', true)
            ->set('notificationSettings.manage_users', [...$item, 'enabled' => true])
            ->call('save');

        $this->assertTrue($member->fresh()->hasDirectPermission('receive_workflow_action_email'));
        $this->assertFalse($member->fresh()->hasDirectPermission('manage_users'));
    }

    #[Test]
    public function ordinary_administration_still_works(): void
    {
        $member = User::factory()->create();
        // Super Admin が付けた、組織管理者の持たない権限は、そのまま残せる
        $member->givePermissionTo('view_activity_logs');
        $this->actingAs($this->orgAdmin);

        Livewire::test(EditUser::class, ['record' => $member->getRouteKey()])
            ->fillForm([
                'password' => 'password123', 'passwordConfirmation' => 'password123',
                'permissions' => [$this->permissionId('view_activity_logs'), $this->permissionId('view_users')],
            ])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertTrue($member->fresh()->hasDirectPermission('view_users'));
        $this->assertTrue($this->orgAdmin->can('delete', $member));

        $this->actingAs($this->superAdmin);
        $other = User::factory()->create()->assignRole(Role::SUPER_ADMIN);
        Livewire::test(EditUser::class, ['record' => $other->getRouteKey()])
            ->fillForm(['email' => 'renamed@example.com', 'permissions' => [$this->permissionId('manage_users')]])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('renamed@example.com', $other->fresh()->email);
    }
}
