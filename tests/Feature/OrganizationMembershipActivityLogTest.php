<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class OrganizationMembershipActivityLogTest extends TestCase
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
        return ['users', 'organizations', 'user_organizations', 'activity_log'];
    }

    #[Test]
    public function assigning_a_user_to_an_organization_creates_an_attached_activity_log(): void
    {
        $actor = User::factory()->create();
        $this->actingAs($actor);

        $user = User::factory()->create();
        $org = Organization::create(['name' => 'Test Org', 'org_id' => bin2hex(random_bytes(8))]);

        $user->assignOrganization($org);

        // User側のログ
        $activity = Activity::query()
            ->where('subject_type', User::class)
            ->where('subject_id', $user->id)
            ->where('event', 'attached')
            ->first();

        $this->assertNotNull($activity);
        $this->assertSame($actor->id, $activity->causer_id);
        $this->assertSame('organizations', $activity->properties->get('relation_name'));
        $this->assertSame(Organization::class, $activity->properties->get('related_model_type'));
        $this->assertSame([$org->id], $activity->properties->get('related_model_ids'));

        // Organization側にもログが記録されること
        $orgActivity = Activity::query()
            ->where('subject_type', Organization::class)
            ->where('subject_id', $org->id)
            ->where('event', 'attached')
            ->first();

        $this->assertNotNull($orgActivity);
        $this->assertSame($actor->id, $orgActivity->causer_id);
        $this->assertSame('users', $orgActivity->properties->get('relation_name'));
        $this->assertSame(User::class, $orgActivity->properties->get('related_model_type'));
        $this->assertSame([$user->id], $orgActivity->properties->get('related_model_ids'));
    }

    #[Test]
    public function removing_a_user_from_an_organization_creates_a_detached_activity_log(): void
    {
        $actor = User::factory()->create();
        $this->actingAs($actor);

        $user = User::factory()->create();
        $org = Organization::create(['name' => 'Test Org', 'org_id' => bin2hex(random_bytes(8))]);
        $user->assignOrganization($org);

        $user->removeOrganization($org);

        // User側のログ
        $activity = Activity::query()
            ->where('subject_type', User::class)
            ->where('subject_id', $user->id)
            ->where('event', 'detached')
            ->first();

        $this->assertNotNull($activity);
        $this->assertSame([$org->id], $activity->properties->get('related_model_ids'));

        // Organization側にもログが記録されること
        $orgActivity = Activity::query()
            ->where('subject_type', Organization::class)
            ->where('subject_id', $org->id)
            ->where('event', 'detached')
            ->first();

        $this->assertNotNull($orgActivity);
        $this->assertSame($actor->id, $orgActivity->causer_id);
        $this->assertSame('users', $orgActivity->properties->get('relation_name'));
        $this->assertSame(User::class, $orgActivity->properties->get('related_model_type'));
        $this->assertSame([$user->id], $orgActivity->properties->get('related_model_ids'));
    }

    #[Test]
    public function duplicate_assign_organization_does_not_create_duplicate_activity_log(): void
    {
        $actor = User::factory()->create();
        $this->actingAs($actor);

        $user = User::factory()->create();
        $org = Organization::create(['name' => 'Test Org', 'org_id' => bin2hex(random_bytes(8))]);

        $user->assignOrganization($org);
        $user->assignOrganization($org);

        $count = Activity::query()
            ->where('subject_type', User::class)
            ->where('subject_id', $user->id)
            ->where('event', 'attached')
            ->count();

        $this->assertSame(1, $count);
    }

    #[Test]
    public function assign_organization_with_is_primary_sets_previous_primary_to_false(): void
    {
        $actor = User::factory()->create();
        $this->actingAs($actor);

        $user = User::factory()->create();
        $orgA = Organization::create(['name' => 'Org A', 'org_id' => bin2hex(random_bytes(8))]);
        $orgB = Organization::create(['name' => 'Org B', 'org_id' => bin2hex(random_bytes(8))]);

        $user->assignOrganization($orgA, ['is_primary' => true]);
        $user->assignOrganization($orgB, ['is_primary' => true]);

        $pivotA = $user->organizations()->where('organization_id', $orgA->id)->first()->pivot;
        $pivotB = $user->organizations()->where('organization_id', $orgB->id)->first()->pivot;

        $this->assertSame(0, $pivotA->is_primary);
        $this->assertSame(1, $pivotB->is_primary);
    }

    #[Test]
    public function remove_organization_preserves_other_organizations_records(): void
    {
        $actor = User::factory()->create();
        $this->actingAs($actor);

        $user = User::factory()->create();
        $orgA = Organization::create(['name' => 'Org A', 'org_id' => bin2hex(random_bytes(8))]);
        $orgB = Organization::create(['name' => 'Org B', 'org_id' => bin2hex(random_bytes(8))]);

        $user->assignOrganization($orgA);
        $user->assignOrganization($orgB);

        $user->removeOrganization($orgA);

        $remainingOrgs = $user->organizations;
        $this->assertCount(1, $remainingOrgs);
        $this->assertSame($orgB->id, $remainingOrgs->first()->id);
    }
}
