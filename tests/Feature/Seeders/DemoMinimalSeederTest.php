<?php

namespace Tests\Feature\Seeders;

use App\Models\Role;
use App\Models\User;
use App\Services\UserService;
use Database\Seeders\DemoMinimalSeeder;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * README の手順どおり、何も入っていない DB に見本データだけを入れた人が、記録を作れることを確かめる。
 */
class DemoMinimalSeederTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
    }

    public function test_both_demo_users_can_open_and_create_records_without_other_seeders(): void
    {
        $this->seed(DemoMinimalSeeder::class);

        $userService = app(UserService::class);
        foreach (['demo@example.com', 'admin@example.com'] as $email) {
            $user = User::query()->where('email', $email)->firstOrFail();
            foreach (['view_ledgers', 'create_ledgers'] as $permission) {
                $this->assertTrue($userService->hasPermission($user, [$permission]), "{$email} に {$permission} が無い");
            }
        }
    }

    public function test_reseeding_keeps_permissions_changed_by_an_administrator(): void
    {
        $this->seed(DemoMinimalSeeder::class);
        $editor = Role::query()->where('name', 'Editor')->firstOrFail();
        $editor->revokePermissionTo('create_ledgers');

        $this->seed(DemoMinimalSeeder::class);

        $this->assertFalse($editor->fresh()->hasPermissionTo('create_ledgers'));
    }
}
