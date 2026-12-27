<?php

namespace Tests\Feature\Seeders;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Tests\TestCase;

class RolesAndPermissionsSeederTest extends TestCase
{
    protected bool $tenancy = true;

    public function test_folder_roles_are_not_seeded(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->assertFalse(Role::query()->whereIn('name', ['Folder Manager', 'Folder Viewer'])->exists());
        $this->assertTrue(Role::query()->where('name', 'Project Manager')->exists());
    }

    public function test_retired_role_without_users_is_removed_and_with_users_is_kept(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        Role::create(['name' => 'Folder Manager', 'guard_name' => 'web']);
        $kept = Role::create(['name' => 'Folder Viewer', 'guard_name' => 'web']);
        User::factory()->create()->assignRole($kept);

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->assertFalse(Role::query()->where('name', 'Folder Manager')->exists());
        $this->assertTrue(Role::query()->where('name', 'Folder Viewer')->exists());
    }
}
