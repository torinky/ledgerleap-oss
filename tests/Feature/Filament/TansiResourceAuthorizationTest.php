<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Synonym\TansiResource;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

#[CoversClass(TansiResource::class)]
class TansiResourceAuthorizationTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        // 展開後の辞書は Git に含まれない。権限の試験は、置かれている状態で見る。
        config(['database.connections.tansi.database' => __FILE__]);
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

        $this->assertTrue(TansiResource::canViewAny());
        $this->assertTrue(TansiResource::canCreate());
    }

    #[Test]
    public function page_is_unavailable_when_the_dictionary_is_not_installed(): void
    {
        config(['database.connections.tansi.database' => base_path('no-such-dictionary.db')]);
        $this->loginAsRoleWithPermissions('Synonym Viewer', ['view_synonyms']);

        $this->assertFalse(TansiResource::canViewAny());
        $this->get(TansiResource::getUrl('index'))->assertForbidden();
    }

    #[Test]
    public function user_without_synonym_permissions_cannot_access(): void
    {
        $this->loginAsRoleWithPermissions('No Synonym Access', []);

        $this->assertFalse(TansiResource::canViewAny());
        $this->assertFalse(TansiResource::canCreate());

        $this->get(TansiResource::getUrl('index'))->assertForbidden();
    }
}
