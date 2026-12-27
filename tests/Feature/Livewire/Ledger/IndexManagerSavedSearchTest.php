<?php

namespace Tests\Feature\Livewire\Ledger;

use App\Enums\FolderPermissionType;
use App\Livewire\Ledger\IndexManager;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\SavedSearch;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class IndexManagerSavedSearchTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected bool $tenancy = false; // RefreshDatabaseWithTenant で管理するため false に戻す

    private User $user;

    private Folder $rootFolder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        if ($this->getTenant()) {
            tenancy()->initialize($this->getTenant());
        }

        Ledger::query()->delete();

        $this->user = User::factory()->create();

        Permission::firstOrCreate(['name' => 'ledgerView', 'guard_name' => 'web']);
        $this->user->givePermissionTo('ledgerView');
        Permission::firstOrCreate(['name' => 'view_ledger_defines', 'guard_name' => 'web']);
        $this->user->givePermissionTo('view_ledger_defines');

        $this->rootFolder = Folder::factory()->create(['parent_id' => null, 'title' => 'Root']);

        LedgerDefine::factory()->create([
            'folder_id' => $this->rootFolder->id,
            'title' => 'Test Ledger',
            'column_define' => [
                ['id' => 0, 'name' => 'Name', 'type' => 'text', 'order' => 1, 'display_level' => 1],
            ],
        ]);

        // scope 付き保存済み検索の canRestore() / list() 判定は WritableFolderRepository の
        // フォルダ読取権限に依存するため、ロール経由で rootFolder の READ 権限を付与しておく。
        $role = Role::findOrCreate('saved-search-test-role', 'web');
        $this->user->assignRole($role);
        $this->grantFolderRead($this->rootFolder);

        $this->be($this->user);

        Livewire::withoutLazyLoading();
    }

    private function grantFolderRead(Folder $folder): void
    {
        RoleFolderPermission::create([
            'role_id' => Role::findByName('saved-search-test-role', 'web')->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $this->user->id,
        ]);
    }

    #[Test]
    public function it_saves_current_conditions_with_a_name(): void
    {
        Livewire::test(IndexManager::class)
            ->set('currentFolderId', $this->rootFolder->id)
            ->set('search', '点検')
            ->set('showSaveSearchModal', true)
            ->set('saveSearchName', '月次点検')
            ->call('saveCurrentSearch')
            ->assertSet('showSaveSearchModal', false);

        $this->assertDatabaseHas('saved_searches', [
            'user_id' => $this->user->id,
            'name' => '月次点検',
        ]);
    }

    #[Test]
    public function it_does_not_save_when_conditions_are_empty(): void
    {
        Livewire::test(IndexManager::class)
            ->set('currentFolderId', $this->rootFolder->id)
            ->set('saveSearchName', '空条件')
            ->call('saveCurrentSearch');

        $this->assertDatabaseCount('saved_searches', 0);
    }

    #[Test]
    public function it_applies_a_saved_search(): void
    {
        $saved = SavedSearch::create([
            'user_id' => $this->user->id,
            'name' => '再実行対象',
            'conditions' => [
                'q' => '点検',
                'sort' => 'composite_score',
                'dir' => 'desc',
                'status' => '',
                'filter' => [],
                'l' => [],
                'f' => [],
                'cf' => null,
                'dl' => 1,
                'pp' => 100,
                'sem' => false,
                'syn' => true,
                'tt' => true,
            ],
        ]);

        Livewire::test(IndexManager::class)
            ->set('currentFolderId', $this->rootFolder->id)
            ->call('applySavedSearch', $saved->id)
            ->assertSet('search', '点検');

        $this->assertNotNull($saved->fresh()->last_used_at);
    }

    #[Test]
    public function it_applies_a_saved_search_from_the_ss_query_parameter_on_mount(): void
    {
        $saved = SavedSearch::create([
            'user_id' => $this->user->id,
            'name' => 'ナビから適用',
            'conditions' => [
                'q' => '点検',
                'sort' => 'composite_score',
                'dir' => 'desc',
                'status' => '',
                'filter' => [],
                'l' => [],
                'f' => [],
                'cf' => null,
                'dl' => 1,
                'pp' => 100,
                'sem' => false,
                'syn' => true,
                'tt' => true,
            ],
        ]);

        // NAV-08: ナビの保存済み検索リンク（?ss={id}）は mount で applySavedSearch へ委譲され、
        // 条件復元だけでなく適用中ラベル（activeSavedSearchId/Name）と markUsed まで成立する。
        Livewire::withQueryParams(['ss' => $saved->id])
            ->test(IndexManager::class)
            ->assertSet('search', '点検')
            ->assertSet('activeSavedSearchId', $saved->id)
            ->assertSet('activeSavedSearchName', 'ナビから適用');

        $this->assertNotNull($saved->fresh()->last_used_at);
    }

    #[Test]
    public function it_ignores_the_ss_query_parameter_for_another_users_saved_search(): void
    {
        $otherUser = User::factory()->create();
        $saved = SavedSearch::create([
            'user_id' => $otherUser->id,
            'name' => '他人の保存検索',
            'conditions' => ['q' => '秘密'],
        ]);

        Livewire::withQueryParams(['ss' => $saved->id])
            ->test(IndexManager::class)
            ->assertSet('search', '')
            ->assertSet('activeSavedSearchId', null)
            ->assertSet('activeSavedSearchName', '');
    }

    #[Test]
    public function it_deletes_a_saved_search(): void
    {
        $saved = SavedSearch::create([
            'user_id' => $this->user->id,
            'name' => '削除対象',
            'conditions' => ['q' => '点検'],
        ]);

        Livewire::test(IndexManager::class)
            ->set('currentFolderId', $this->rootFolder->id)
            ->call('deleteSavedSearch', $saved->id)
            ->assertSet('savedSearches', []);

        $this->assertDatabaseMissing('saved_searches', ['id' => $saved->id]);
    }

    #[Test]
    public function it_does_not_show_other_tenants_saved_searches(): void
    {
        SavedSearch::create([
            'user_id' => $this->user->id,
            'name' => 'テナントAの検索',
            'conditions' => ['q' => '点検'],
        ]);

        tenancy()->end();

        $tenantB = Tenant::factory()->create(['id' => 'tenant-b-'.uniqid()]);
        tenancy()->initialize($tenantB);

        $folderB = Folder::factory()->create(['parent_id' => null, 'title' => 'RootB']);
        LedgerDefine::factory()->create([
            'folder_id' => $folderB->id,
            'title' => 'Test Ledger B',
            'column_define' => [
                ['id' => 0, 'name' => 'Name', 'type' => 'text', 'order' => 1, 'display_level' => 1],
            ],
        ]);

        // 同一ユーザーがテナント B にも所属しているケース。BelongsToTenant の
        // グローバルスコープが user_id の一致に関わらずテナント A の行を
        // 隠すことを確認する（user_id フィルタだけに依存しない境界検証）。
        Livewire::test(IndexManager::class)
            ->set('currentFolderId', $folderB->id)
            ->assertSet('savedSearches', []);

        $this->assertDatabaseHas('saved_searches', ['name' => 'テナントAの検索']);
    }

    #[Test]
    public function it_persists_scope_when_save_include_scope_is_true(): void
    {
        $ledgerDefine = LedgerDefine::where('folder_id', $this->rootFolder->id)->firstOrFail();

        Livewire::test(IndexManager::class)
            ->set('currentFolderId', $this->rootFolder->id)
            ->set('selectedFolderIds', [$this->rootFolder->id])
            ->set('selectedLedgerDefineIds', [$ledgerDefine->id])
            ->set('search', '点検')
            ->set('saveSearchName', '範囲込み保存')
            ->set('saveIncludeScope', true)
            ->call('saveCurrentSearch')
            ->assertSet('saveIncludeScope', true);

        $saved = SavedSearch::where('name', '範囲込み保存')->firstOrFail();

        $this->assertTrue($saved->conditions['scope']);
        $this->assertSame([$ledgerDefine->id], $saved->conditions['l']);
        $this->assertSame([$this->rootFolder->id], $saved->conditions['f']);
        $this->assertSame($this->rootFolder->id, $saved->conditions['cf']);
    }

    #[Test]
    public function it_omits_scope_keys_when_save_include_scope_is_false(): void
    {
        $ledgerDefine = LedgerDefine::where('folder_id', $this->rootFolder->id)->firstOrFail();

        Livewire::test(IndexManager::class)
            ->set('currentFolderId', $this->rootFolder->id)
            ->set('selectedFolderIds', [$this->rootFolder->id])
            ->set('selectedLedgerDefineIds', [$ledgerDefine->id])
            ->set('search', '点検')
            ->set('saveSearchName', '範囲なし保存')
            ->set('saveIncludeScope', false)
            ->call('saveCurrentSearch');

        $saved = SavedSearch::where('name', '範囲なし保存')->firstOrFail();

        $this->assertFalse($saved->conditions['scope']);
        $this->assertArrayNotHasKey('l', $saved->conditions);
        $this->assertArrayNotHasKey('f', $saved->conditions);
        $this->assertArrayNotHasKey('cf', $saved->conditions);
        // q など、範囲以外の条件は通常通り残る。
        $this->assertSame('点検', $saved->conditions['q']);
    }

    #[Test]
    public function it_leaves_current_scope_untouched_when_applying_a_scope_false_saved_search(): void
    {
        $otherFolder = Folder::factory()->create(['parent_id' => null, 'title' => 'Other']);
        $otherLedgerDefine = LedgerDefine::factory()->create([
            'folder_id' => $otherFolder->id,
            'title' => 'Other Ledger',
            'column_define' => [
                ['id' => 0, 'name' => 'Name', 'type' => 'text', 'order' => 1, 'display_level' => 1],
            ],
        ]);

        $saved = SavedSearch::create([
            'user_id' => $this->user->id,
            'name' => '範囲なし復元対象',
            'conditions' => [
                'q' => '差戻し',
                'sort' => 'composite_score',
                'dir' => 'desc',
                'status' => '',
                'filter' => [],
                'dl' => 1,
                'pp' => 100,
                'sem' => false,
                'syn' => true,
                'tt' => true,
                'scope' => false,
            ],
        ]);

        // 復元前に「今表示中」の状態として別フォルダ・別台帳を選択させておく。
        Livewire::test(IndexManager::class)
            ->set('currentFolderId', $otherFolder->id)
            ->set('selectedFolderIds', [$otherFolder->id])
            ->set('selectedLedgerDefineIds', [$otherLedgerDefine->id])
            ->call('applySavedSearch', $saved->id)
            ->assertSet('search', '差戻し')
            ->assertSet('currentFolderId', $otherFolder->id)
            ->assertSet('selectedFolderIds', [$otherFolder->id])
            ->assertSet('selectedLedgerDefineIds', [$otherLedgerDefine->id]);
    }

    #[Test]
    public function it_restores_scope_when_applying_a_scope_true_or_legacy_saved_search(): void
    {
        $ledgerDefine = LedgerDefine::where('folder_id', $this->rootFolder->id)->firstOrFail();

        $savedWithScopeTrue = SavedSearch::create([
            'user_id' => $this->user->id,
            'name' => '範囲ありで明示',
            'conditions' => [
                'q' => '点検A',
                'sort' => 'composite_score',
                'dir' => 'desc',
                'status' => '',
                'filter' => [],
                'l' => [$ledgerDefine->id],
                'f' => [$this->rootFolder->id],
                'cf' => $this->rootFolder->id,
                'dl' => 1,
                'pp' => 100,
                'sem' => false,
                'syn' => true,
                'tt' => true,
                'scope' => true,
            ],
        ]);

        // scope キーが無い旧形式の保存済みレコードを模擬する。
        $legacySaved = SavedSearch::create([
            'user_id' => $this->user->id,
            'name' => '旧形式（scopeキー無し）',
            'conditions' => [
                'q' => '点検B',
                'sort' => 'composite_score',
                'dir' => 'desc',
                'status' => '',
                'filter' => [],
                'l' => [$ledgerDefine->id],
                'f' => [$this->rootFolder->id],
                'cf' => $this->rootFolder->id,
                'dl' => 1,
                'pp' => 100,
                'sem' => false,
                'syn' => true,
                'tt' => true,
            ],
        ]);

        Livewire::test(IndexManager::class)
            ->set('currentFolderId', $this->rootFolder->id)
            ->set('selectedFolderIds', [])
            ->set('selectedLedgerDefineIds', [])
            ->call('applySavedSearch', $savedWithScopeTrue->id)
            ->assertSet('search', '点検A')
            ->assertSet('currentFolderId', $this->rootFolder->id)
            ->assertSet('selectedFolderIds', [$this->rootFolder->id])
            ->assertSet('selectedLedgerDefineIds', [$ledgerDefine->id]);

        Livewire::test(IndexManager::class)
            ->set('currentFolderId', $this->rootFolder->id)
            ->set('selectedFolderIds', [])
            ->set('selectedLedgerDefineIds', [])
            ->call('applySavedSearch', $legacySaved->id)
            ->assertSet('search', '点検B')
            ->assertSet('currentFolderId', $this->rootFolder->id)
            ->assertSet('selectedFolderIds', [$this->rootFolder->id])
            ->assertSet('selectedLedgerDefineIds', [$ledgerDefine->id]);
    }

    #[Test]
    public function it_exposes_scope_label_reflecting_saved_scope(): void
    {
        $ledgerDefine = LedgerDefine::where('folder_id', $this->rootFolder->id)->firstOrFail();

        SavedSearch::create([
            'user_id' => $this->user->id,
            'name' => '範囲あり表示確認',
            'conditions' => [
                'q' => '点検',
                'l' => [$ledgerDefine->id],
                'f' => [$this->rootFolder->id],
                'cf' => $this->rootFolder->id,
                'scope' => true,
            ],
        ]);

        SavedSearch::create([
            'user_id' => $this->user->id,
            'name' => '範囲なし表示確認',
            'conditions' => [
                'q' => '点検',
                'scope' => false,
            ],
        ]);

        $component = Livewire::test(IndexManager::class)
            ->set('currentFolderId', $this->rootFolder->id);

        $savedSearches = collect($component->get('savedSearches'))->keyBy('name');

        $withScope = $savedSearches->get('範囲あり表示確認');
        $this->assertNotNull($withScope['scope_label']);
        $this->assertStringContainsString($this->rootFolder->name, $withScope['scope_label']);
        $this->assertStringContainsString($ledgerDefine->title, $withScope['scope_label']);

        $withoutScope = $savedSearches->get('範囲なし表示確認');
        $this->assertNull($withoutScope['scope_label']);
    }

    #[Test]
    public function it_rejects_duplicate_name_with_inline_error_and_toast(): void
    {
        SavedSearch::create([
            'user_id' => $this->user->id,
            'name' => '月次点検',
            'conditions' => ['q' => '別の検索語', 'scope' => true],
        ]);

        $component = Livewire::test(IndexManager::class)
            ->set('currentFolderId', $this->rootFolder->id)
            ->set('search', '別の検索語')
            ->set('showSaveSearchModal', true)
            ->set('saveSearchName', '月次点検')
            ->call('saveCurrentSearch')
            ->assertSet('showSaveSearchModal', true);

        $this->assertTrue($component->instance()->getErrorBag()->has('saveSearchName'));
        $this->assertDatabaseCount('saved_searches', 1);
    }

    #[Test]
    public function it_rejects_duplicate_conditions_with_inline_error_and_toast(): void
    {
        // 1回目: 正常保存
        Livewire::test(IndexManager::class)
            ->set('currentFolderId', $this->rootFolder->id)
            ->set('search', '点検')
            ->set('saveSearchName', '最初の保存')
            ->call('saveCurrentSearch');

        $this->assertDatabaseCount('saved_searches', 1);

        // 2回目: 同じ条件・別名で保存 → conditions_duplicated エラー
        $component = Livewire::test(IndexManager::class)
            ->set('currentFolderId', $this->rootFolder->id)
            ->set('search', '点検')
            ->set('showSaveSearchModal', true)
            ->set('saveSearchName', '別名で保存')
            ->call('saveCurrentSearch')
            ->assertSet('showSaveSearchModal', true);

        $this->assertTrue($component->instance()->getErrorBag()->has('saveSearchName'));
        $this->assertDatabaseCount('saved_searches', 1);
    }

    #[Test]
    public function it_keeps_modal_open_and_shows_error_when_validation_fails(): void
    {
        $component = Livewire::test(IndexManager::class)
            ->set('currentFolderId', $this->rootFolder->id)
            ->set('search', '点検')
            ->set('showSaveSearchModal', true)
            ->set('saveSearchName', '   ')
            ->call('saveCurrentSearch')
            ->assertSet('showSaveSearchModal', true);

        $this->assertTrue($component->instance()->getErrorBag()->has('saveSearchName'));
        $this->assertDatabaseCount('saved_searches', 0);
    }

    #[Test]
    public function it_opens_save_modal_and_syncs_search_value(): void
    {
        $component = Livewire::test(IndexManager::class)
            ->set('currentFolderId', $this->rootFolder->id)
            ->set('search', '')
            ->call('openSaveSearchModal', '新しいキーワード')
            ->assertSet('showSaveSearchModal', true);

        $instance = $component->instance();

        $this->assertStringContainsString('新しいキーワード', $instance->search);
    }

    #[Test]
    public function it_opens_save_modal_without_overwriting_existing_search(): void
    {
        $component = Livewire::test(IndexManager::class)
            ->set('currentFolderId', $this->rootFolder->id)
            ->set('search', '既存キーワード')
            ->call('openSaveSearchModal', '')
            ->assertSet('showSaveSearchModal', true);

        $instance = $component->instance();

        $this->assertStringContainsString('既存キーワード', $instance->search);
    }

    #[Test]
    public function it_saves_and_restores_the_scope_match_mode(): void
    {
        Livewire::test(IndexManager::class)
            ->set('currentFolderId', $this->rootFolder->id)
            ->set('search', '#urgent')
            ->set('useScopePartialMatch', true)
            ->set('showSaveSearchModal', true)
            ->set('saveSearchName', '部分一致で絞る')
            ->call('saveCurrentSearch');

        $saved = SavedSearch::where('name', '部分一致で絞る')->firstOrFail();

        $this->assertTrue($saved->conditions['sp']);

        Livewire::test(IndexManager::class)
            ->set('currentFolderId', $this->rootFolder->id)
            ->call('applySavedSearch', $saved->id)
            ->assertSet('useScopePartialMatch', true);
    }

    #[Test]
    public function it_restores_exact_match_for_saved_searches_without_the_sp_key(): void
    {
        // Issue #419 より前に保存されたレコードには `sp` が無い。既定の完全一致で復元する。
        $saved = SavedSearch::create([
            'user_id' => $this->user->id,
            'name' => '旧レコード',
            'conditions' => [
                'q' => '#urgent',
                'sort' => 'composite_score',
                'dir' => 'desc',
                'status' => '',
                'filter' => [],
                'l' => [],
                'f' => [],
                'cf' => null,
                'dl' => 1,
                'pp' => 100,
                'sem' => false,
                'syn' => true,
                'tt' => true,
            ],
        ]);

        Livewire::test(IndexManager::class)
            ->set('currentFolderId', $this->rootFolder->id)
            ->set('useScopePartialMatch', true)
            ->call('applySavedSearch', $saved->id)
            ->assertSet('useScopePartialMatch', false);
    }
}
