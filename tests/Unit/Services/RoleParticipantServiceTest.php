<?php

namespace Tests\Unit\Services;

use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use App\Services\RoleParticipantService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class RoleParticipantServiceTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
    }

    #[Test]
    public function includes_a_user_who_holds_the_role_only_through_organization_membership(): void
    {
        $role = Role::create(['name' => 'target-role']);
        $organization = Organization::create(['name' => 'Sales Division', 'org_id' => bin2hex(random_bytes(8))]);
        $organization->assignRole($role);

        $orgMember = User::factory()->create(['name' => 'Org Member']);
        $orgMember->organizations()->attach($organization->id);

        $unrelatedUser = User::factory()->create(['name' => 'Unrelated User']);

        $participants = app(RoleParticipantService::class)->getParticipantUsers($role);

        $this->assertTrue($participants->contains('id', $orgMember->id));
        $this->assertFalse($participants->contains('id', $unrelatedUser->id));

        $resolvedOrgMember = $participants->firstWhere('id', $orgMember->id);
        $this->assertFalse($resolvedOrgMember->is_direct_participant);
        $this->assertTrue($resolvedOrgMember->grounding_organizations->contains('id', $organization->id));
    }

    #[Test]
    public function includes_a_user_who_holds_the_role_via_an_ancestor_organization(): void
    {
        $role = Role::create(['name' => 'target-role']);
        $parentOrg = Organization::create(['name' => 'Parent Org', 'org_id' => bin2hex(random_bytes(8))]);
        $childOrg = Organization::create([
            'name' => 'Child Org',
            'org_id' => bin2hex(random_bytes(8)),
            'parent_id' => $parentOrg->id,
        ]);
        $parentOrg->assignRole($role);

        $childOrgMember = User::factory()->create(['name' => 'Child Org Member']);
        $childOrgMember->organizations()->attach($childOrg->id);

        $participants = app(RoleParticipantService::class)->getParticipantUsers($role);

        $this->assertTrue($participants->contains('id', $childOrgMember->id));

        $resolvedMember = $participants->firstWhere('id', $childOrgMember->id);
        $this->assertFalse($resolvedMember->is_direct_participant);
        // 根拠組織は「ユーザーが実際に所属する組織」（Child Org）。ユーザーはParent Orgのメンバーではないため、
        // Parent Orgはgrounding_organizationsには現れない（3.4節の設計どおり）。
        $this->assertTrue($resolvedMember->grounding_organizations->contains('id', $childOrg->id));
        $this->assertFalse($resolvedMember->grounding_organizations->contains('id', $parentOrg->id));
    }

    #[Test]
    public function marks_a_directly_assigned_user_as_direct_participant_even_when_also_covered_by_an_organization(): void
    {
        $role = Role::create(['name' => 'target-role']);
        $organization = Organization::create(['name' => 'Sales Division', 'org_id' => bin2hex(random_bytes(8))]);
        $organization->assignRole($role);

        $user = User::factory()->create(['name' => 'Both Direct And Org']);
        $user->assignRole($role);
        $user->organizations()->attach($organization->id);

        $participants = app(RoleParticipantService::class)->getParticipantUsers($role);

        $resolvedUser = $participants->firstWhere('id', $user->id);
        $this->assertTrue($resolvedUser->is_direct_participant);
        $this->assertTrue($resolvedUser->grounding_organizations->contains('id', $organization->id));
    }

    #[Test]
    public function filters_participants_by_search_query(): void
    {
        $role = Role::create(['name' => 'target-role']);
        $matching = User::factory()->create(['name' => 'Findable Person']);
        $matching->assignRole($role);
        $nonMatching = User::factory()->create(['name' => 'Someone Else']);
        $nonMatching->assignRole($role);

        $participants = app(RoleParticipantService::class)->getParticipantUsers($role, 'Findable');

        $this->assertTrue($participants->contains('id', $matching->id));
        $this->assertFalse($participants->contains('id', $nonMatching->id));
    }

    #[Test]
    public function applies_the_search_filter_when_the_query_is_the_literal_string_zero(): void
    {
        // PHPの `if ($searchQuery)` は文字列 "0" を falsy と判定して検索条件を無視してしまう
        // (コードレビューで指摘、filled() に修正)。名前に "0" を含むユーザーで絞り込みが機能することを確認する。
        // email はFakerのランダム生成に偶然"0"が含まれるとテストが不安定になるため、明示的に固定する。
        $role = Role::create(['name' => 'target-role']);
        $matching = User::factory()->create(['name' => 'User 0', 'email' => 'user-zero@example.test']);
        $matching->assignRole($role);
        $nonMatching = User::factory()->create(['name' => 'Someone Else', 'email' => 'someone-else@example.test']);
        $nonMatching->assignRole($role);

        $participants = app(RoleParticipantService::class)->getParticipantUsers($role, '0');

        $this->assertTrue($participants->contains('id', $matching->id));
        $this->assertFalse($participants->contains('id', $nonMatching->id));
    }
}
