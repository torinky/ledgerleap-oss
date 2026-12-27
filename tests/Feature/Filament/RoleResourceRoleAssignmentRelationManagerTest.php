<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\RoleResource\Pages\EditRole;
use App\Filament\Resources\RoleResource\RelationManagers\OrganizationRelationManager;
use App\Filament\Resources\RoleResource\RelationManagers\UserRelationManager;
use App\Models\Organization;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * Issue #325: RoleResource の User/Organization RelationManager からの
 * ロール付け外しが assignRole()/removeRole() 経由でActivityLogに記録されることを検証する。
 */
#[CoversClass(UserRelationManager::class)]
#[CoversClass(OrganizationRelationManager::class)]
class RoleResourceRoleAssignmentRelationManagerTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected User $adminUser;

    private const PERMISSIONS = [
        'view_roles', 'create_roles', 'update_roles',
        'delete_roles', 'manage_roles',
        'view_users', 'manage_users',
        'view_organizations', 'manage_organizations',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $tenant = Tenant::create();
        $tenant->domains()->create(['domain' => 'role-assignment-relation-manager-test.localhost']);
        tenancy()->initialize($tenant);

        foreach (self::PERMISSIONS as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        $adminRole = Role::firstOrCreate(['name' => Role::SUPER_ADMIN, 'guard_name' => 'web']);
        $adminRole->givePermissionTo(Permission::all());

        $this->adminUser = User::factory()->create();
        $this->adminUser->assignRole($adminRole);
        $this->actingAs($this->adminUser);
    }

    protected function getTablesToTruncate(): array
    {
        return ['users', 'roles', 'organizations', 'model_has_roles', 'activity_log'];
    }

    #[Test]
    public function attaching_a_user_via_the_relation_manager_logs_activity(): void
    {
        $role = Role::firstOrCreate(['name' => 'RelationManagerRole', 'guard_name' => 'web']);
        $target = User::factory()->create();

        Livewire::test(UserRelationManager::class, [
            'ownerRecord' => $role,
            'pageClass' => EditRole::class,
        ])
            ->loadTable()
            ->mountTableAction('attach')
            ->setTableActionData(['user_ids' => [$target->id]])
            ->callMountedTableAction();

        $this->assertTrue($target->fresh()->hasRole($role));

        $activity = Activity::query()->where('subject_type', User::class)->where('subject_id', $target->id)->where('event', 'attached')->first();
        $this->assertNotNull($activity);
        $this->assertSame([$role->id], $activity->properties->get('related_model_ids'));
    }

    #[Test]
    public function detaching_a_user_via_the_relation_manager_logs_activity(): void
    {
        $role = Role::firstOrCreate(['name' => 'RelationManagerRole', 'guard_name' => 'web']);
        $target = User::factory()->create();
        $target->assignRole($role);

        Livewire::test(UserRelationManager::class, [
            'ownerRecord' => $role,
            'pageClass' => EditRole::class,
        ])
            ->loadTable()
            ->mountTableAction('detach', $target)
            ->callMountedTableAction();

        $this->assertFalse($target->fresh()->hasRole($role));

        $activity = Activity::query()->where('subject_type', User::class)->where('subject_id', $target->id)->where('event', 'detached')->first();
        $this->assertNotNull($activity);
        $this->assertSame([$role->id], $activity->properties->get('related_model_ids'));
    }

    #[Test]
    public function attaching_an_organization_via_the_relation_manager_logs_activity(): void
    {
        $role = Role::firstOrCreate(['name' => 'RelationManagerOrgRole', 'guard_name' => 'web']);
        $organization = Organization::create(['name' => 'Test Org', 'org_id' => bin2hex(random_bytes(8))]);

        Livewire::test(OrganizationRelationManager::class, [
            'ownerRecord' => $role,
            'pageClass' => EditRole::class,
        ])
            ->loadTable()
            ->mountTableAction('attach')
            ->setTableActionData(['organization_ids' => [$organization->id]])
            ->callMountedTableAction();

        $this->assertTrue($organization->fresh()->hasRole($role));

        $activity = Activity::query()->where('subject_type', Organization::class)->where('subject_id', $organization->id)->where('event', 'attached')->first();
        $this->assertNotNull($activity);
        $this->assertSame([$role->id], $activity->properties->get('related_model_ids'));
    }

    #[Test]
    public function detaching_an_organization_via_the_relation_manager_logs_activity(): void
    {
        $role = Role::firstOrCreate(['name' => 'RelationManagerOrgRole', 'guard_name' => 'web']);
        $organization = Organization::create(['name' => 'Test Org', 'org_id' => bin2hex(random_bytes(8))]);
        $organization->assignRole($role);

        Livewire::test(OrganizationRelationManager::class, [
            'ownerRecord' => $role,
            'pageClass' => EditRole::class,
        ])
            ->loadTable()
            ->mountTableAction('detach', $organization)
            ->callMountedTableAction();

        $this->assertFalse($organization->fresh()->hasRole($role));

        $activity = Activity::query()->where('subject_type', Organization::class)->where('subject_id', $organization->id)->where('event', 'detached')->first();
        $this->assertNotNull($activity);
        $this->assertSame([$role->id], $activity->properties->get('related_model_ids'));
    }
}
