<?php

namespace Tests\Feature\Filament;

use App\Enums\FolderPermissionType;
use App\Filament\Pages\RoleParticipants;
use App\Models\Folder;
use App\Models\Organization;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class RoleParticipantsPageTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
    }

    #[Test]
    public function a_project_manager_who_manages_the_folder_can_open_the_page_and_see_participants(): void
    {
        $viewer = User::factory()->create();
        $folder = Folder::factory()->create();

        $viewerRole = Role::create(['name' => 'manager-role']);
        $viewer->assignRole($viewerRole);
        RoleFolderPermission::create([
            'role_id' => $viewerRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::ADMIN,
            'modifier_id' => $viewer->id,
        ]);

        $participant = User::factory()->create(['name' => 'Participant User']);
        $organization = Organization::create(['name' => 'Sales Division', 'org_id' => bin2hex(random_bytes(8))]);

        $targetRole = Role::create(['name' => 'target-role']);
        $participant->assignRole($targetRole);
        $organization->assignRole($targetRole);
        RoleFolderPermission::create([
            'role_id' => $targetRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $viewer->id,
        ]);

        $this->actingAs($viewer);

        $this->get(RoleParticipants::getUrl(['role' => $targetRole->id]))
            ->assertOk()
            ->assertSee('Participant User')
            ->assertSee('Sales Division');
    }

    #[Test]
    public function a_user_without_overlapping_manageable_folders_cannot_open_the_page(): void
    {
        $viewer = User::factory()->create();
        $role = Role::create(['name' => 'unrelated-role']);

        $this->actingAs($viewer);

        $this->get(RoleParticipants::getUrl(['role' => $role->id]))
            ->assertForbidden();
    }

    #[Test]
    public function a_user_who_belongs_only_to_a_participating_organization_appears_in_the_participant_user_list(): void
    {
        // #336: 組織経由のみでロールに参加しているユーザーを、参加ユーザーセクションから個人単位で特定できることの確認。
        $viewer = User::factory()->create();
        $folder = Folder::factory()->create();

        $viewerRole = Role::create(['name' => 'manager-role']);
        $viewer->assignRole($viewerRole);
        RoleFolderPermission::create([
            'role_id' => $viewerRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::ADMIN,
            'modifier_id' => $viewer->id,
        ]);

        $organization = Organization::create(['name' => 'Sales Division', 'org_id' => bin2hex(random_bytes(8))]);
        $targetRole = Role::create(['name' => 'target-role']);
        $organization->assignRole($targetRole);
        RoleFolderPermission::create([
            'role_id' => $targetRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $viewer->id,
        ]);

        $orgMember = User::factory()->create(['name' => 'Org Member Only']);
        $orgMember->organizations()->attach($organization->id);

        $this->actingAs($viewer);

        $this->get(RoleParticipants::getUrl(['role' => $targetRole->id]))
            ->assertOk()
            ->assertSee('Org Member Only')
            ->assertSee('Sales Division');
    }

    #[Test]
    public function organization_query_count_does_not_scale_with_the_number_of_participating_organizations(): void
    {
        // レビューで発覚したN+1の回帰テスト。Organization::getFullNameAttribute()は
        // ancestorsがeager loadingされていないと組織ごとにクエリを発行する。
        $viewer = User::factory()->create();
        $folder = Folder::factory()->create();

        $viewerRole = Role::create(['name' => 'n-plus-one-manager-role']);
        $viewer->assignRole($viewerRole);
        RoleFolderPermission::create([
            'role_id' => $viewerRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::ADMIN,
            'modifier_id' => $viewer->id,
        ]);

        $targetRole = Role::create(['name' => 'n-plus-one-target-role']);
        RoleFolderPermission::create([
            'role_id' => $targetRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $viewer->id,
        ]);

        $parentOrganization = Organization::create(['name' => 'Parent Org', 'org_id' => bin2hex(random_bytes(8))]);

        foreach (range(1, 5) as $i) {
            $childOrganization = Organization::create([
                'name' => "Child Org {$i}",
                'org_id' => bin2hex(random_bytes(8)),
                'parent_id' => $parentOrganization->id,
            ]);
            $childOrganization->assignRole($targetRole);
        }

        $this->actingAs($viewer);

        DB::enableQueryLog();
        $this->get(RoleParticipants::getUrl(['role' => $targetRole->id]))->assertOk();
        $organizationRelatedQueries = collect(DB::getQueryLog())
            ->filter(fn (array $query) => str_contains($query['query'], '`organizations`'))
            ->count();
        DB::disableQueryLog();

        // 5組織それぞれに対して個別にancestorsクエリが飛ぶN+1であれば5件以上になる。
        // eager loadingされていれば、組織一覧取得+ancestors一括取得で数件に収まる。
        $this->assertLessThan(5, $organizationRelatedQueries);
    }
}
