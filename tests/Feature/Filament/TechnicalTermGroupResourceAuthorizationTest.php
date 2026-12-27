<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Synonym\TechnicalTermGroupResource;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Lang;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

#[CoversClass(TechnicalTermGroupResource::class)]
class TechnicalTermGroupResourceAuthorizationTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
    }

    #[Test]
    public function stage5_synonym_translation_keys_are_defined(): void
    {
        $this->assertTrue(Lang::has('synonym.navigation_label'));
        $this->assertTrue(Lang::has('synonym.technical_term'));
    }

    private function loginAsRoleWithPermissions(string $roleName, array $permissionNames): void
    {
        $permissions = collect($permissionNames)->map(function (string $name): Permission {
            return Permission::updateOrCreate([
                'name' => $name,
                'guard_name' => 'web',
            ], [
                'description' => $name,
            ]);
        });

        $role = Role::firstOrCreate([
            'name' => $roleName,
            'guard_name' => 'web',
        ]);
        $role->syncPermissions($permissions->all());

        $user = User::factory()->create();
        $user->assignRole($role);
        $this->actingAs($user);
    }

    #[Test]
    public function user_with_technical_term_permissions_can_access(): void
    {
        $this->loginAsRoleWithPermissions('Tech Term Viewer', [
            'view_technical_terms',
            'create_technical_terms',
            'update_technical_terms',
            'delete_technical_terms',
        ]);

        $this->assertTrue(TechnicalTermGroupResource::canViewAny());
        $this->assertTrue(TechnicalTermGroupResource::canCreate());
    }

    #[Test]
    public function user_with_only_view_can_view_but_cannot_create(): void
    {
        $this->loginAsRoleWithPermissions('Tech Term View Only', ['view_technical_terms']);

        $this->assertTrue(TechnicalTermGroupResource::canViewAny());
        $this->assertFalse(TechnicalTermGroupResource::canCreate());
    }

    #[Test]
    public function user_without_technical_term_permissions_cannot_access(): void
    {
        $this->loginAsRoleWithPermissions('No Tech Term Access', []);

        $this->assertFalse(TechnicalTermGroupResource::canViewAny());
        $this->assertFalse(TechnicalTermGroupResource::canCreate());

        $this->get(TechnicalTermGroupResource::getUrl('index'))->assertForbidden();
        $this->get(TechnicalTermGroupResource::getUrl('create'))->assertForbidden();
    }
}
