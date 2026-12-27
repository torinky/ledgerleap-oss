<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\OrganizationResource\Pages\CreateOrganization;
use App\Filament\Resources\OrganizationResource\Pages\EditOrganization;
use App\Filament\Resources\OrganizationResource\Pages\ListOrganizationsTree;
use App\Filament\Resources\OrganizationResource\RelationManagers\ChildrenRelationManager;
use App\Filament\Resources\OrganizationResource\RelationManagers\UserRelationManager as OrganizationUsers;
use App\Filament\Resources\RoleResource\Pages\EditRole;
use App\Filament\Resources\RoleResource\Pages\ListRoles;
use App\Filament\Resources\RoleResource\RelationManagers\OrganizationRelationManager as RoleOrganizations;
use App\Filament\Resources\RoleResource\RelationManagers\UserRelationManager as RoleUsers;
use App\Filament\Resources\TenantResource\Pages\CreateTenant;
use App\Filament\Resources\UserResource\Pages\CreateUser;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\RelationManagers\OrganizationRelationManager as UserOrganizations;
use App\Models\Organization;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\SuperAdminAppointmentService;
use Database\Seeders\InitialDataSeeder;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Studio15\FilamentTree\Components\Move;
use Studio15\FilamentTree\Components\Row;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

#[CoversClass(SuperAdminAppointmentService::class)]
class SuperAdminAppointmentTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private User $superAdmin;

    private User $orgAdmin;

    private Role $superRole;

    private Organization $superOrganization;

    private Organization $plainOrganization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->seed(InitialDataSeeder::class);

        $this->superRole = Role::findByName(Role::SUPER_ADMIN);
        $this->superAdmin = User::factory()->create()->assignRole(Role::SUPER_ADMIN);
        $this->orgAdmin = User::factory()->create()->assignRole('Organization Admin');
        $this->superOrganization = $this->organization('統括');
        $this->superOrganization->assignRole(Role::SUPER_ADMIN);
        $this->plainOrganization = $this->organization('営業');
    }

    private function organization(string $name): Organization
    {
        return Organization::create(['name' => $name, 'org_id' => bin2hex(random_bytes(8))]);
    }

    private function relation(string $manager, Organization|Role|User $owner, string $page): mixed
    {
        return Livewire::test($manager, ['ownerRecord' => $owner, 'pageClass' => $page])->loadTable();
    }

    #[Test]
    public function an_organization_admin_cannot_appoint_through_the_forms(): void
    {
        $this->actingAs($this->orgAdmin);

        Livewire::test(EditUser::class, ['record' => $this->orgAdmin->getRouteKey()])
            ->fillForm(['roles' => [$this->superRole->id]])
            ->call('save')
            ->assertHasFormErrors(['roles']);
        Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => '新人', 'email' => 'new@example.com',
                'password' => 'password123', 'passwordConfirmation' => 'password123',
                'roles' => [$this->superRole->id],
            ])
            ->call('create')
            ->assertHasFormErrors(['roles']);
        Livewire::test(CreateOrganization::class)
            ->fillForm(['name' => '新部署', 'roles' => [$this->superRole->id]])
            ->call('create')
            ->assertHasFormErrors(['roles']);
        Livewire::test(EditOrganization::class, ['record' => $this->plainOrganization->getRouteKey()])
            ->fillForm(['roles' => [$this->superRole->id], 'parent_id' => $this->superOrganization->id])
            ->call('save')
            ->assertHasFormErrors(['roles', 'parent_id']);
        Livewire::test(CreateTenant::class)
            ->fillForm(['name' => '支社', 'id' => 'branch', 'admin_email' => $this->orgAdmin->email])
            ->call('create')
            ->assertHasFormErrors(['admin_email']);
        Livewire::test(EditRole::class, ['record' => $this->superRole->getRouteKey()])->assertForbidden();
        Livewire::test(Row::class, ['row' => $this->plainOrganization, 'rowId' => $this->plainOrganization->id, 'component' => ListOrganizationsTree::class])
            ->callAction('edit', ['name' => '営業', 'roles' => [$this->superRole->id], 'parent_id' => $this->superOrganization->id])
            ->assertHasFormErrors(['roles', 'parent_id']);

        $this->assertFalse($this->orgAdmin->fresh()->hasRole(Role::SUPER_ADMIN));
        $this->assertFalse($this->plainOrganization->fresh()->hasRole(Role::SUPER_ADMIN));
        $this->assertNull(Tenant::find('branch'));
    }

    #[Test]
    public function an_organization_admin_cannot_appoint_through_membership_or_hierarchy(): void
    {
        $this->actingAs($this->orgAdmin);

        $this->relation(RoleUsers::class, $this->superRole, EditRole::class)
            ->assertTableActionHidden('attach')
            ->assertTableActionHidden('detach', $this->superAdmin)
            ->assertTableBulkActionHidden('detach');
        $this->relation(RoleOrganizations::class, $this->superRole, EditRole::class)->assertTableActionHidden('attach');
        $this->relation(OrganizationUsers::class, $this->superOrganization, EditOrganization::class)->assertTableActionHidden('attach');
        $this->relation(ChildrenRelationManager::class, $this->superOrganization, EditOrganization::class)
            ->callTableAction('attach_children', data: ['children_ids' => [$this->plainOrganization->id]])
            ->assertHasTableActionErrors(['children_ids']);
        $this->relation(UserOrganizations::class, $this->orgAdmin, EditUser::class)
            ->callTableAction('attach', data: ['organization_ids' => [$this->superOrganization->id]])
            ->assertHasTableActionErrors(['organization_ids']);

        Livewire::test(Move::class, ['component' => ListOrganizationsTree::class])
            ->call('moveTreeItem', $this->plainOrganization->id, null, (string) $this->superOrganization->id, 0, 0)
            ->assertNotified(__('role.super_admin_appointment_denied'));

        $this->assertFalse($this->orgAdmin->fresh()->organizations()->exists());
        $this->assertNull($this->plainOrganization->fresh()->parent_id);
    }

    #[Test]
    public function attaching_a_child_moves_it_in_the_tree_so_that_roles_do_not_leak(): void
    {
        $child = $this->organization('統括の部署');
        $child->update(['parent_id' => $this->superOrganization->id]);
        // 組織管理者が組織を Super Admin の範囲から出すと、所属する人の保護が外れる
        $this->actingAs($this->orgAdmin);
        $this->relation(ChildrenRelationManager::class, $this->plainOrganization, EditOrganization::class)
            ->callTableAction('attach_children', data: ['children_ids' => [$child->id]])
            ->assertHasTableActionErrors(['children_ids']);

        $this->actingAs($this->superAdmin);
        $this->relation(ChildrenRelationManager::class, $this->plainOrganization, EditOrganization::class)
            ->callTableAction('attach_children', data: ['children_ids' => [$child->id]]);

        $this->assertTrue($child->fresh()->isDescendantOf($this->plainOrganization->fresh()));
        $this->assertFalse(Organization::isBroken());
        $this->assertFalse(app(SuperAdminAppointmentService::class)->organizationGrantsSuperAdmin($child->fresh()));
    }

    #[Test]
    public function an_organization_admin_cannot_remove_the_last_super_admin(): void
    {
        $this->actingAs($this->orgAdmin);

        Livewire::test(EditUser::class, ['record' => $this->superAdmin->getRouteKey()])->assertForbidden();
        Livewire::test(ListRoles::class)
            ->loadTable()
            ->assertTableActionHidden('delete', $this->superRole)
            ->callTableBulkAction('delete', [$this->superRole]);

        $this->assertTrue($this->superAdmin->fresh()->hasRole(Role::SUPER_ADMIN));
        $this->assertNotNull($this->superRole->fresh());
    }

    #[Test]
    public function an_organization_admin_can_move_organizations_that_already_inherit_the_role(): void
    {
        [$first, $second] = [$this->organization('第一'), $this->organization('第二')];
        $first->update(['parent_id' => $this->superOrganization->id]);
        $second->refresh()->update(['parent_id' => $this->superOrganization->id]);
        $this->actingAs($this->orgAdmin);

        Livewire::test(EditOrganization::class, ['record' => $second->getRouteKey()])
            ->fillForm(['parent_id' => $first->id])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($first->id, $second->fresh()->parent_id);
    }

    #[Test]
    public function an_organization_admin_keeps_the_rest_of_the_work(): void
    {
        $this->actingAs($this->orgAdmin);
        $viewer = Role::findByName('Viewer');
        $member = User::factory()->create();

        Livewire::test(EditUser::class, ['record' => $member->getRouteKey()])
            ->fillForm(['roles' => [$viewer->id]])
            ->call('save')
            ->assertHasNoFormErrors();
        Livewire::test(EditOrganization::class, ['record' => $this->superOrganization->getRouteKey()])
            ->fillForm(['abbreviation' => '統括本'])
            ->call('save')
            ->assertHasNoFormErrors();
        Livewire::test(CreateOrganization::class)
            ->fillForm(['name' => '統括の新部署', 'parent_id' => $this->superOrganization->id])
            ->call('create')
            ->assertHasNoFormErrors();
        $this->relation(UserOrganizations::class, $member, EditUser::class)
            ->callTableAction('attach', data: ['organization_ids' => [$this->plainOrganization->id]])
            ->assertHasNoTableActionErrors();
        Livewire::test(CreateTenant::class)
            ->fillForm(['name' => '支社', 'id' => 'branch', 'admin_email' => $this->superAdmin->email])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertTrue($member->fresh()->hasRole('Viewer'));
        $this->assertSame('統括本', $this->superOrganization->fresh()->abbreviation);
        $this->assertTrue($this->superOrganization->fresh()->hasRole(Role::SUPER_ADMIN));
        $this->assertTrue($member->fresh()->organizations()->exists());
        $this->assertNotNull(Tenant::find('branch'));
    }

    #[Test]
    public function a_super_admin_can_appoint_even_when_the_role_comes_from_an_organization(): void
    {
        $inherited = User::factory()->create()->assignOrganization($this->superOrganization);
        $target = User::factory()->create();

        foreach ([$this->superAdmin, $inherited] as $actor) {
            $this->actingAs($actor);
            $target->removeRole(Role::SUPER_ADMIN);

            Livewire::test(EditUser::class, ['record' => $target->getRouteKey()])
                ->fillForm(['roles' => [$this->superRole->id]])
                ->call('save')
                ->assertHasNoFormErrors();

            $this->assertTrue($target->fresh()->hasRole(Role::SUPER_ADMIN));
        }

        $this->relation(RoleUsers::class, $this->superRole, EditRole::class)->assertTableActionVisible('attach');
        $this->plainOrganization->update(['parent_id' => $this->superOrganization->id]);
        $this->assertSame($this->superOrganization->id, $this->plainOrganization->fresh()->parent_id);
    }
}
