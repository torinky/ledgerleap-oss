<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Synonym\WordResource;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

#[CoversClass(WordResource::class)]
class WordResourceAuthorizationTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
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
    public function user_with_view_synonyms_can_access(): void
    {
        $this->loginAsRoleWithPermissions('Synonym Viewer', ['view_synonyms']);

        $this->assertTrue(WordResource::canViewAny());
        $this->assertTrue(WordResource::canCreate());
    }

    #[Test]
    public function user_without_synonym_permissions_cannot_access(): void
    {
        $this->loginAsRoleWithPermissions('No Synonym Access', []);

        $this->assertFalse(WordResource::canViewAny());
        $this->assertFalse(WordResource::canCreate());

        $this->get(WordResource::getUrl('index'))->assertForbidden();
        $this->get(WordResource::getUrl('create'))->assertForbidden();
    }
}
