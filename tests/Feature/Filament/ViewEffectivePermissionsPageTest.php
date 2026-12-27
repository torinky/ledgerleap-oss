<?php

namespace Tests\Feature\Filament;

use App\Enums\FolderPermissionType;
use App\Filament\Pages\ViewEffectivePermissions;
use App\Models\Folder;
use App\Models\Organization;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class ViewEffectivePermissionsPageTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
    }

    #[Test]
    public function a_holder_of_view_users_can_open_the_page_and_see_effective_data(): void
    {
        Permission::firstOrCreate(['name' => 'view_users', 'guard_name' => 'web']);
        $viewerRole = Role::firstOrCreate(['name' => 'central-admin', 'guard_name' => 'web']);
        $viewerRole->givePermissionTo('view_users');

        $viewer = User::factory()->create();
        $viewer->assignRole($viewerRole);

        $target = User::factory()->create(['name' => 'Target User']);
        $organization = Organization::create(['name' => 'Org', 'org_id' => bin2hex(random_bytes(8))]);
        $orgRole = Role::create(['name' => 'target-org-role']);
        $tenant = $this->getTenant();
        $folder = Folder::factory()->for($tenant)->create(['title' => 'Shared Folder']);

        $target->organizations()->attach($organization);
        $organization->assignRole($orgRole);
        RoleFolderPermission::create([
            'role_id' => $orgRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $viewer->id,
        ]);

        $this->actingAs($viewer);

        $this->get(ViewEffectivePermissions::getUrl(['user' => $target->id]))
            ->assertOk()
            ->assertSee('Target User')
            ->assertSee('Shared Folder');
    }

    #[Test]
    public function an_unrelated_user_cannot_open_the_page_for_another_user(): void
    {
        $viewer = User::factory()->create();
        $target = User::factory()->create();

        $this->actingAs($viewer);

        $this->get(ViewEffectivePermissions::getUrl(['user' => $target->id]))
            ->assertForbidden();
    }

    #[Test]
    public function a_user_can_always_open_the_page_for_themselves(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $this->get(ViewEffectivePermissions::getUrl(['user' => $user->id]))
            ->assertOk();
    }

    #[Test]
    public function a_manager_of_a_shared_folder_can_open_the_page_for_the_target(): void
    {
        $viewer = User::factory()->create();
        $target = User::factory()->create();

        $folder = Folder::factory()->create();

        $viewerRole = Role::create(['name' => 'manager-role']);
        $viewer->assignRole($viewerRole);
        RoleFolderPermission::create([
            'role_id' => $viewerRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::ADMIN,
            'modifier_id' => $viewer->id,
        ]);

        $targetRole = Role::create(['name' => 'managed-role']);
        $target->assignRole($targetRole);
        RoleFolderPermission::create([
            'role_id' => $targetRole->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::WRITE,
            'modifier_id' => $viewer->id,
        ]);

        $this->actingAs($viewer);

        $this->get(ViewEffectivePermissions::getUrl(['user' => $target->id]))
            ->assertOk();
    }

    // ================================================================
    // フォルダ権限ツリー（#338）
    // ================================================================

    /**
     * 付与フォルダより上の祖先が構造ノードとして補完され、
     * エントリが階層どおりネストされることを確認する。
     */
    #[Test]
    public function folder_permission_tree_nests_descendants_and_adds_structural_ancestors(): void
    {
        $tenant = $this->getTenant();
        $root = Folder::factory()->for($tenant)->create(['title' => 'TreeRoot']);
        $dept = Folder::factory()->for($tenant)->create(['title' => 'TreeDept']);
        $dept->appendToNode($root)->save();
        $daily = Folder::factory()->for($tenant)->create(['title' => 'TreeDaily']);
        $daily->appendToNode($dept)->save();

        $target = User::factory()->create();
        $role = Role::create(['name' => 'tree-test-role']);
        $target->assignRole($role);
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $dept->id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $target->id,
        ]);

        $this->actingAs($target);

        $component = Livewire::test(ViewEffectivePermissions::class, ['user' => $target->id])
            ->assertOk()
            ->instance();

        $tree = $component->folderPermissionTree;

        $rootNode = collect($tree)->first(fn (array $node) => $node['folder']->title === 'TreeRoot');
        $this->assertNotNull($rootNode, '付与フォルダの祖先が構造ノードとして含まれること');
        $this->assertNull($rootNode['entry'], '権限を持たない祖先は権限エントリなしの構造ノードであること');

        $deptNode = collect($rootNode['children'])->first(fn (array $node) => $node['folder']->title === 'TreeDept');
        $this->assertNotNull($deptNode);
        $this->assertNotNull($deptNode['entry'], '付与フォルダにはエントリが紐づくこと');

        $dailyNode = collect($deptNode['children'])->first(fn (array $node) => $node['folder']->title === 'TreeDaily');
        $this->assertNotNull($dailyNode, '子孫フォルダが親ノードの下にネストされること');

        $this->assertStringContainsString('treedaily', $rootNode['branch'], 'branch には子孫のフォルダ名が含まれること（フィルタ用）');
    }

    /**
     * ツリー表示でも祖先フォルダ名がページに描画されることを確認する。
     */
    #[Test]
    public function the_page_renders_structural_ancestor_titles(): void
    {
        $tenant = $this->getTenant();
        $root = Folder::factory()->for($tenant)->create(['title' => 'AncestorVisibleRoot']);
        $child = Folder::factory()->for($tenant)->create(['title' => 'AncestorVisibleChild']);
        $child->appendToNode($root)->save();

        $target = User::factory()->create();
        $role = Role::create(['name' => 'ancestor-visible-role']);
        $target->assignRole($role);
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $child->id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $target->id,
        ]);

        $this->actingAs($target);

        $this->get(ViewEffectivePermissions::getUrl(['user' => $target->id]))
            ->assertOk()
            ->assertSee('AncestorVisibleRoot')
            ->assertSee('AncestorVisibleChild');
    }

    /**
     * 直接付与された根拠フォルダと、そこから継承した子孫フォルダを
     * 視覚的に区別するツールチップ文言が出し分けられることを確認する（#338）。
     */
    #[Test]
    public function folder_permission_tree_distinguishes_direct_grant_from_inherited_descendant(): void
    {
        $tenant = $this->getTenant();
        $dept = Folder::factory()->for($tenant)->create(['title' => 'DirectGrantDept']);
        $daily = Folder::factory()->for($tenant)->create(['title' => 'InheritedDaily']);
        $daily->appendToNode($dept)->save();

        $target = User::factory()->create();
        $role = Role::create(['name' => 'direct-vs-inherited-role']);
        $target->assignRole($role);
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $dept->id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $target->id,
        ]);

        $this->actingAs($target);

        $this->get(ViewEffectivePermissions::getUrl(['user' => $target->id]))
            ->assertOk()
            ->assertSee(__('ledger.effective_permissions.direct_grant_hint'))
            ->assertSee(__('ledger.effective_permissions.granting_folder', ['folder' => 'DirectGrantDept']));
    }

    /**
     * 同一ロール・同一権限レベルが複数の祖先フォルダで付与されていても、
     * groupContributions() が1つにまとめ、付与元フォルダをすべて保持することを確認する（#338）。
     */
    #[Test]
    public function group_contributions_merges_same_role_and_level_across_multiple_granting_folders(): void
    {
        $tenant = $this->getTenant();
        $rootGrantingFolder = Folder::factory()->for($tenant)->create(['title' => 'RootGrant']);
        $deptGrantingFolder = Folder::factory()->for($tenant)->create(['title' => 'DeptGrant']);
        $role = Role::create(['name' => 'grouping-role']);

        $contributions = [
            ['role' => $role, 'level' => FolderPermissionType::READ, 'granting_folder' => $rootGrantingFolder, 'sources' => []],
            ['role' => $role, 'level' => FolderPermissionType::READ, 'granting_folder' => $deptGrantingFolder, 'sources' => []],
        ];

        $target = User::factory()->create();
        $this->actingAs($target);

        $grouped = Livewire::test(ViewEffectivePermissions::class, ['user' => $target->id])
            ->instance()
            ->groupContributions($contributions);

        $this->assertCount(1, $grouped, '同一ロール・同一レベルは1つのグループにまとめられること');
        $this->assertSame($role->id, $grouped[0]['role']->id);
        $this->assertSame(FolderPermissionType::READ, $grouped[0]['level']);
        $this->assertEquals(
            ['RootGrant', 'DeptGrant'],
            $grouped[0]['granting_folders']->pluck('title')->all(),
            '複数の付与元フォルダがすべて保持されること'
        );
    }

    /**
     * 上位の複数階層で同じロールに同じ権限が付与されている場合、
     * ツリー上のバッジ表示が1つに集約され、ツールチップに複数の付与元がまとまることを確認する（#338）。
     */
    #[Test]
    public function folder_permission_tree_collapses_duplicate_role_level_badges_from_multiple_ancestors(): void
    {
        $tenant = $this->getTenant();
        $root = Folder::factory()->for($tenant)->create(['title' => 'MultiGrantRoot']);
        $dept = Folder::factory()->for($tenant)->create(['title' => 'MultiGrantDept']);
        $dept->appendToNode($root)->save();
        $daily = Folder::factory()->for($tenant)->create(['title' => 'MultiGrantDaily']);
        $daily->appendToNode($dept)->save();

        $target = User::factory()->create();
        $role = Role::create(['name' => 'multi-grant-role']);
        $target->assignRole($role);

        // 同じロールに同じ権限レベル(READ)を、祖先2階層（root と dept）へ重ねて付与する。
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $root->id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $target->id,
        ]);
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $dept->id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $target->id,
        ]);

        $this->actingAs($target);

        $response = $this->get(ViewEffectivePermissions::getUrl(['user' => $target->id]))
            ->assertOk();

        $badgeText = e($role->name.' ('.FolderPermissionType::READ->getLabel().')');
        $occurrences = substr_count($response->getContent(), $badgeText);

        // daily 自身に加え、root・dept 自身の行にも同ロールのバッジが表示されるため、
        // 「daily 行で重複しない」ことを担保するには合計出現数がノード数(3: root/dept/daily)以下であることを見る。
        $this->assertLessThanOrEqual(3, $occurrences, '同一ロール・同一レベルのバッジが子孫展開で重複表示されないこと');
        $response->assertSee(__('ledger.effective_permissions.granting_folders', [
            'folders' => 'MultiGrantRoot、MultiGrantDept',
        ]));
    }
}
