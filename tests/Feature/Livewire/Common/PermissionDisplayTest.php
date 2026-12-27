<?php

namespace Tests\Feature\Livewire\Common;

use App\Enums\FolderPermissionType;
use App\Livewire\Common\PermissionDisplay;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Organization;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class PermissionDisplayTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected bool $tenancy = true;

    protected User $user;

    protected Folder $folder;

    protected Role $role;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->user = User::factory()->create();
        $this->role = Role::firstOrCreate(['name' => 'TestRole_'.uniqid(), 'guard_name' => 'web']);
        $this->folder = Folder::factory()->create();
    }

    #[Test]
    public function renders_successfully_for_folder()
    {
        $this->actingAs($this->user);

        $accessibleUser = User::factory()->create();
        $accessibleUser->assignRole($this->role);

        RoleFolderPermission::create([
            'role_id' => $this->role->id,
            'folder_id' => $this->folder->id,
            'permission' => FolderPermissionType::READ->value,
            'modifier_id' => $this->user->id,
        ]);

        Livewire::test(PermissionDisplay::class, [
            'resourceId' => $this->folder->id,
            'resourceType' => 'Folder',
        ])
            ->assertStatus(200)
            ->assertSee(__('ledger.access_and_permissions.overview'))
            ->assertSee(__('ledger.access_and_permissions.no_direct_access'))
            ->assertSee(__('ledger.access_and_permissions.roles_with_access'))
            ->assertSee(__('ledger.access_and_permissions.filters'))
            ->assertSee($this->role->name)
            ->assertSee(__('ledger.access_and_permissions.your_access_level'));
    }

    #[Test]
    public function filter_options_start_from_ten_like_the_search()
    {
        // #584: 全件を載せると組織の数だけ HTML と状態が膨らむ。検索と同じ 10 件から始める
        $this->actingAs($this->user);
        Organization::factory()->count(12)->create();
        foreach (range(1, 11) as $i) {
            Role::firstOrCreate(['name' => "OptionRole{$i}_".uniqid(), 'guard_name' => 'web']);
        }

        $component = Livewire::test(PermissionDisplay::class, [
            'resourceId' => $this->folder->id,
            'resourceType' => 'Folder',
        ]);

        $this->assertCount(10, $component->get('organizationOptions'));
        $this->assertCount(10, $component->get('roleOptions'));

        $target = Organization::orderBy('name', 'desc')->first();
        $component->call('organizationSearch', $target->name);
        $this->assertContains($target->id, collect($component->get('organizationOptions'))->pluck('id')->all());
    }

    #[Test]
    public function access_users_paginator_uses_permission_user_page_name()
    {
        // Arrange
        $this->actingAs($this->user);
        $this->user->assignRole($this->role);

        RoleFolderPermission::create([
            'role_id' => $this->role->id,
            'folder_id' => $this->folder->id,
            'permission' => FolderPermissionType::READ->value,
            'modifier_id' => $this->user->id,
        ]);

        // Act
        $component = Livewire::test(PermissionDisplay::class, [
            'resourceId' => $this->folder->id,
            'resourceType' => 'Folder',
        ]);

        // accessUsers プロパティ（ページネーター）の pageName を確認
        $paginator = $component->instance()->getAccessUsersProperty();
        $this->assertSame('permission_user_page', $paginator->getPageName());
    }

    #[Test]
    public function resets_page_when_search_user_query_is_updated()
    {
        // Arrange: 11件ユーザーを作成しページ2に遷移
        $this->actingAs($this->user);
        User::factory()->count(11)->create();

        $component = Livewire::withQueryParams(['permission_user_page' => 2])
            ->test(PermissionDisplay::class, [
                'resourceId' => $this->folder->id,
                'resourceType' => 'Folder',
            ]);

        // Act: 検索クエリを変更
        $component->set('searchUserQuery', 'test');

        // Assert: ページが1にリセットされる
        $paginator = $component->instance()->getAccessUsersProperty();
        $this->assertSame(1, $paginator->currentPage());
    }

    #[Test]
    public function resets_page_when_filter_by_role_id_is_updated()
    {
        $this->actingAs($this->user);
        User::factory()->count(11)->create();

        $component = Livewire::withQueryParams(['permission_user_page' => 2])
            ->test(PermissionDisplay::class, [
                'resourceId' => $this->folder->id,
                'resourceType' => 'Folder',
            ]);

        // Act: ロールフィルタを変更
        $component->set('filterByRoleId', $this->role->id);

        // Assert: ページが1にリセットされる
        $paginator = $component->instance()->getAccessUsersProperty();
        $this->assertSame(1, $paginator->currentPage());
    }

    #[Test]
    public function reset_filters_resets_page_to_one()
    {
        $this->actingAs($this->user);

        $component = Livewire::withQueryParams(['permission_user_page' => 2])
            ->test(PermissionDisplay::class, [
                'resourceId' => $this->folder->id,
                'resourceType' => 'Folder',
            ]);

        $component->call('resetFilters');

        $paginator = $component->instance()->getAccessUsersProperty();
        $this->assertSame(1, $paginator->currentPage());
    }

    #[Test]
    public function renders_successfully_for_ledger_define()
    {
        $this->actingAs($this->user);
        $sourceRoot = Folder::factory()->create(['title' => 'SourceRoot_'.uniqid()]);
        $sourceFolder = Folder::factory()->create([
            'title' => 'SourceFolder_'.uniqid(),
            'parent_id' => $sourceRoot->id,
        ]);
        $leafFolder = Folder::factory()->create([
            'title' => 'LeafFolder_'.uniqid(),
            'parent_id' => $sourceFolder->id,
        ]);
        $define = LedgerDefine::factory()->create(['folder_id' => $leafFolder->id]);

        RoleFolderPermission::create([
            'role_id' => $this->role->id,
            'folder_id' => $sourceFolder->id,
            'permission' => FolderPermissionType::READ->value,
            'modifier_id' => $this->user->id,
        ]);

        // 継承元フォルダの行は、設定を開ける人（FolderPolicy::update）にだけリンクにする（#576 X12）
        Gate::before(fn ($user, $ability) => $ability === 'update' ? true : null);

        Livewire::test(PermissionDisplay::class, [
            'resourceId' => $define->id,
            'resourceType' => 'LedgerDefine',
        ])
            ->assertStatus(200)
            ->assertSeeHtml($this->tenantRoute('folder.edit', ['folder' => $sourceRoot->id]))
            ->assertSeeHtml($this->tenantRoute('folder.edit', ['folder' => $sourceFolder->id]))
            ->assertSee($sourceRoot->title)
            ->assertSee($sourceFolder->title);
    }

    #[Test]
    public function renders_successfully_for_ledger()
    {
        $this->actingAs($this->user);
        $define = LedgerDefine::factory()->create(['folder_id' => $this->folder->id]);
        $ledger = Ledger::factory()->create(['ledger_define_id' => $define->id]);

        Livewire::test(PermissionDisplay::class, [
            'resourceId' => $ledger->id,
            'resourceType' => 'Ledger',
        ])->assertStatus(200);
    }

    #[Test]
    public function returns_no_permission_view_for_unauthenticated_user()
    {
        Livewire::test(PermissionDisplay::class, [
            'resourceId' => $this->folder->id,
            'resourceType' => 'Folder',
        ])->assertSee(__('ledger.access_and_permissions.title'));
    }

    #[Test]
    public function role_folder_permissions_are_read_once_per_render()
    {
        // #587: ロールごとに権限を引くと、デモの環境で 33 本の同じ問い合わせが出ていた。
        // 対象のフォルダと祖先の権限は 1 度だけ読み、ロールの数だけ問い合わせない。
        $this->actingAs($this->user);

        $root = Folder::factory()->create(['title' => 'QueryRoot_'.uniqid()]);
        $leaf = Folder::factory()->create([
            'title' => 'QueryLeaf_'.uniqid(),
            'parent_id' => $root->id,
        ]);

        foreach (range(1, 4) as $i) {
            $role = Role::firstOrCreate(['name' => "QueryRole{$i}_".uniqid(), 'guard_name' => 'web']);
            foreach ([$root, $leaf] as $folder) {
                RoleFolderPermission::create([
                    'role_id' => $role->id,
                    'folder_id' => $folder->id,
                    'permission' => FolderPermissionType::READ->value,
                    'modifier_id' => $this->user->id,
                ]);
            }
        }

        DB::enableQueryLog();
        Livewire::test(PermissionDisplay::class, [
            'resourceId' => $leaf->id,
            'resourceType' => 'Folder',
        ])->assertStatus(200);
        $queries = collect(DB::getQueryLog())
            ->pluck('query')
            // 対象のフォルダと祖先の権限をまとめて読む問い合わせ（ChangeContactService の問い合わせとは別）
            ->filter(fn (string $query) => str_contains($query, 'select `folder_id`, `role_id`, `permission` from `role_folder_permissions`'))
            ->values();
        DB::disableQueryLog();

        $this->assertCount(1, $queries, 'フォルダーの権限は、フォルダの並びごとに 1 度だけ読む: '.$queries->implode(' | '));
        $this->assertStringContainsString('`folder_id` in (', $queries->first());
    }

    private function tenantRoute(string $name, array $parameters = []): string
    {
        return route($name, array_merge(['tenant' => tenant('id')], $parameters));
    }
}
