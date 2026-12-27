<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\OrganizationResource\Pages\CreateOrganization;
use App\Filament\Resources\OrganizationResource\Pages\EditOrganization;
use App\Filament\Resources\UserResource\Pages\CreateUser;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Models\Organization;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * Issue #325: UserResource/OrganizationResource の roles フィールド(relationship)保存が
 * assignRole()/removeRole() 経由でActivityLogに記録されることを検証する。
 *
 * roles フィールドは saveRelationshipsUsing(null) でFilamentの自動リレーション保存を無効化し、
 * afterCreate/afterSave で syncRolesWithLogging() を明示的に呼ぶ構成になっている。
 */
class RoleAssignmentFormFieldTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private const PERMISSIONS = [
        'view_users', 'create_users', 'update_users', 'manage_users',
        'view_organizations', 'create_organizations', 'update_organizations', 'manage_organizations',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $tenant = Tenant::create();
        $tenant->domains()->create(['domain' => 'role-assignment-form-field-test.localhost']);
        tenancy()->initialize($tenant);

        foreach (self::PERMISSIONS as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        $adminRole = Role::firstOrCreate(['name' => Role::SUPER_ADMIN, 'guard_name' => 'web']);
        $adminRole->givePermissionTo(Permission::all());

        $adminUser = User::factory()->create();
        $adminUser->assignRole($adminRole);
        $this->actingAs($adminUser);
    }

    protected function getTablesToTruncate(): array
    {
        return ['users', 'roles', 'organizations', 'model_has_roles', 'activity_log'];
    }

    #[Test]
    public function creating_a_user_with_roles_logs_attached_activity(): void
    {
        $role = Role::firstOrCreate(['name' => 'FormFieldRole', 'guard_name' => 'web']);

        Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'FormFieldUser',
                'email' => 'form_field_user@ll.com',
                'password' => 'password123',
                'passwordConfirmation' => 'password123',
                'roles' => [$role->id],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $user = User::where('email', 'form_field_user@ll.com')->firstOrFail();
        $this->assertTrue($user->hasRole($role));

        $activity = Activity::query()->where('subject_type', User::class)->where('subject_id', $user->id)->where('event', 'attached')->first();
        $this->assertNotNull($activity);
        $this->assertSame([$role->id], $activity->properties->get('related_model_ids'));
    }

    #[Test]
    public function editing_a_user_to_remove_a_role_logs_detached_activity(): void
    {
        $role = Role::firstOrCreate(['name' => 'FormFieldRole', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->assignRole($role);

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->fillForm(['roles' => []])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse($user->fresh()->hasRole($role));

        $activity = Activity::query()->where('subject_type', User::class)->where('subject_id', $user->id)->where('event', 'detached')->first();
        $this->assertNotNull($activity);
        $this->assertSame([$role->id], $activity->properties->get('related_model_ids'));
    }

    #[Test]
    public function creating_an_organization_with_roles_logs_attached_activity(): void
    {
        $role = Role::firstOrCreate(['name' => 'FormFieldOrgRole', 'guard_name' => 'web']);

        Livewire::test(CreateOrganization::class)
            ->fillForm([
                'name' => 'FormFieldOrg',
                'org_id' => bin2hex(random_bytes(8)),
                'roles' => [$role->id],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $organization = Organization::where('name', 'FormFieldOrg')->firstOrFail();
        $this->assertTrue($organization->hasRole($role));

        $activity = Activity::query()->where('subject_type', Organization::class)->where('subject_id', $organization->id)->where('event', 'attached')->first();
        $this->assertNotNull($activity);
        $this->assertSame([$role->id], $activity->properties->get('related_model_ids'));
    }

    #[Test]
    public function editing_an_organization_to_remove_a_role_logs_detached_activity(): void
    {
        $role = Role::firstOrCreate(['name' => 'FormFieldOrgRole', 'guard_name' => 'web']);
        $organization = Organization::create(['name' => 'FormFieldOrg', 'org_id' => bin2hex(random_bytes(8))]);
        $organization->assignRole($role);

        Livewire::test(EditOrganization::class, ['record' => $organization->getRouteKey()])
            ->fillForm(['roles' => []])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse($organization->fresh()->hasRole($role));

        $activity = Activity::query()->where('subject_type', Organization::class)->where('subject_id', $organization->id)->where('event', 'detached')->first();
        $this->assertNotNull($activity);
        $this->assertSame([$role->id], $activity->properties->get('related_model_ids'));
    }
}
