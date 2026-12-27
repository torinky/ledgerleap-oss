<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class RoleAssignmentActivityLogTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->tenant = Tenant::firstOrCreate(['id' => 'test-tenant']);
        tenancy()->initialize($this->tenant);
    }

    protected function getTablesToTruncate(): array
    {
        return ['users', 'roles', 'organizations', 'permissions', 'model_has_roles', 'activity_log'];
    }

    #[Test]
    public function assigning_a_role_to_a_user_creates_an_attached_activity_log(): void
    {
        $actor = User::factory()->create();
        $this->actingAs($actor);

        $target = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'Editor', 'guard_name' => 'web']);

        $target->assignRole($role);

        $activity = Activity::query()->where('subject_type', User::class)->where('subject_id', $target->id)->where('event', 'attached')->first();

        $this->assertNotNull($activity);
        $this->assertSame($actor->id, $activity->causer_id);
        $this->assertSame('roles', $activity->properties->get('relation_name'));
        $this->assertSame(Role::class, $activity->properties->get('related_model_type'));
        $this->assertSame([$role->id], $activity->properties->get('related_model_ids'));

        // Role側にもログが記録されること
        $roleActivity = Activity::query()->where('subject_type', Role::class)->where('subject_id', $role->id)->where('event', 'attached')->first();
        $this->assertNotNull($roleActivity);
        $this->assertSame($actor->id, $roleActivity->causer_id);
        $this->assertSame('users', $roleActivity->properties->get('relation_name'));
        $this->assertSame(User::class, $roleActivity->properties->get('related_model_type'));
        $this->assertSame([$target->id], $roleActivity->properties->get('related_model_ids'));
    }

    #[Test]
    public function removing_a_role_from_a_user_creates_a_detached_activity_log(): void
    {
        $actor = User::factory()->create();
        $this->actingAs($actor);

        $target = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'Editor', 'guard_name' => 'web']);
        $target->assignRole($role);

        $target->removeRole($role);

        $activity = Activity::query()->where('subject_type', User::class)->where('subject_id', $target->id)->where('event', 'detached')->first();

        $this->assertNotNull($activity);
        $this->assertSame([$role->id], $activity->properties->get('related_model_ids'));

        // Role側にもログが記録されること
        $roleActivity = Activity::query()->where('subject_type', Role::class)->where('subject_id', $role->id)->where('event', 'detached')->first();
        $this->assertNotNull($roleActivity);
        $this->assertSame($actor->id, $roleActivity->causer_id);
        $this->assertSame('users', $roleActivity->properties->get('relation_name'));
        $this->assertSame(User::class, $roleActivity->properties->get('related_model_type'));
        $this->assertSame([$target->id], $roleActivity->properties->get('related_model_ids'));
    }

    #[Test]
    public function assigning_an_already_held_role_does_not_create_a_duplicate_attached_log(): void
    {
        $actor = User::factory()->create();
        $this->actingAs($actor);

        $target = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'Editor', 'guard_name' => 'web']);
        $target->assignRole($role);

        $target->assignRole($role);

        $count = Activity::query()->where('subject_type', User::class)->where('subject_id', $target->id)->where('event', 'attached')->count();

        $this->assertSame(1, $count);
    }

    #[Test]
    public function assigning_a_role_to_an_organization_creates_an_attached_activity_log(): void
    {
        $actor = User::factory()->create();
        $this->actingAs($actor);

        $organization = Organization::create(['name' => 'Test Org', 'org_id' => bin2hex(random_bytes(8))]);
        $role = Role::firstOrCreate(['name' => 'OrgRole', 'guard_name' => 'web']);

        $organization->assignRole($role);

        $activity = Activity::query()->where('subject_type', Organization::class)->where('subject_id', $organization->id)->where('event', 'attached')->first();

        $this->assertNotNull($activity);
        $this->assertSame($actor->id, $activity->causer_id);
        $this->assertSame('roles', $activity->properties->get('relation_name'));
        $this->assertSame([$role->id], $activity->properties->get('related_model_ids'));

        // Role側にもログが記録されること
        $roleActivity = Activity::query()->where('subject_type', Role::class)->where('subject_id', $role->id)->where('event', 'attached')->first();
        $this->assertNotNull($roleActivity);
        $this->assertSame($actor->id, $roleActivity->causer_id);
        $this->assertSame('organizations', $roleActivity->properties->get('relation_name'));
        $this->assertSame(Organization::class, $roleActivity->properties->get('related_model_type'));
        $this->assertSame([$organization->id], $roleActivity->properties->get('related_model_ids'));
    }

    #[Test]
    public function removing_a_role_from_an_organization_creates_a_detached_activity_log(): void
    {
        $actor = User::factory()->create();
        $this->actingAs($actor);

        $organization = Organization::create(['name' => 'Test Org', 'org_id' => bin2hex(random_bytes(8))]);
        $role = Role::firstOrCreate(['name' => 'OrgRole', 'guard_name' => 'web']);
        $organization->assignRole($role);

        $organization->removeRole($role);

        $activity = Activity::query()->where('subject_type', Organization::class)->where('subject_id', $organization->id)->where('event', 'detached')->first();

        $this->assertNotNull($activity);
        $this->assertSame([$role->id], $activity->properties->get('related_model_ids'));

        // Role側にもログが記録されること
        $roleActivity = Activity::query()->where('subject_type', Role::class)->where('subject_id', $role->id)->where('event', 'detached')->first();
        $this->assertNotNull($roleActivity);
        $this->assertSame($actor->id, $roleActivity->causer_id);
        $this->assertSame('organizations', $roleActivity->properties->get('relation_name'));
        $this->assertSame(Organization::class, $roleActivity->properties->get('related_model_type'));
        $this->assertSame([$organization->id], $roleActivity->properties->get('related_model_ids'));
    }

    #[Test]
    public function sync_roles_with_logging_logs_attached_and_detached_via_the_overridden_methods(): void
    {
        // Filament の relationship フィールド保存経路(UserResource/OrganizationResource)の代理検証。
        // config('permission.events_enabled') が false のため素の syncRoles() は removeRole() を経由しない
        // (detach()を直接呼ぶ)ことを確認済みで、そのため syncRolesWithLogging() を介して保存する。
        $actor = User::factory()->create();
        $this->actingAs($actor);

        $target = User::factory()->create();
        $roleA = Role::firstOrCreate(['name' => 'RoleA', 'guard_name' => 'web']);
        $roleB = Role::firstOrCreate(['name' => 'RoleB', 'guard_name' => 'web']);
        $target->assignRole($roleA);

        $target->syncRolesWithLogging([$roleB->id]);

        $attached = Activity::query()->where('subject_type', User::class)->where('subject_id', $target->id)->where('event', 'attached')->where('created_at', '>=', now()->subMinute())->get();
        $detached = Activity::query()->where('subject_type', User::class)->where('subject_id', $target->id)->where('event', 'detached')->first();

        $this->assertNotNull($detached);
        $this->assertSame([$roleA->id], $detached->properties->get('related_model_ids'));
        $this->assertTrue($attached->contains(fn ($activity) => $activity->properties->get('related_model_ids') === [$roleB->id]));
    }

    #[Test]
    public function sync_roles_with_logging_does_not_log_when_selection_is_unchanged(): void
    {
        $actor = User::factory()->create();
        $this->actingAs($actor);

        $target = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'Editor', 'guard_name' => 'web']);
        $target->assignRole($role);

        $target->syncRolesWithLogging([$role->id]);

        // subject_type=User::class の活動履歴には User モデル自体の created ログも含まれるため、
        // ロール割当関連のイベント (attached/detached) のみに絞って検証する。
        $count = Activity::query()->where('subject_type', User::class)->where('subject_id', $target->id)->whereIn('event', ['attached', 'detached'])->count();

        $this->assertSame(1, $count);
    }
}
