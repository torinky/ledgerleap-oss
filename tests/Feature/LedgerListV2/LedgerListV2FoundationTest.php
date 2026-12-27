<?php

namespace Tests\Feature\LedgerListV2;

use App\Livewire\Ledger\V2\IndexManager as IndexManagerV2;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Models\User;
use App\Services\UserService;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 台帳リスト再設計 S2（#511）: フラグで出し分ける新一覧の土台。
 * フラグ OFF で 404、ON で空の画面とナビのリンクが出ること。旧 ledger.index は影響を受けない。
 */
class LedgerListV2FoundationTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();
        $user = User::factory()->create();
        Folder::create(['title' => '/', 'creator_id' => $user->id, 'modifier_id' => $user->id]);
        $this->allowTenantAccess($this->tenant);
        $this->actingAs($user);
    }

    #[Test]
    public function flag_off_returns_404_for_every_v2_route(): void
    {
        config(['ledgerleap.features.ledger_v2' => false]);

        $this->get(route('ledgerV2.index', ['tenant' => $this->tenant->id]))->assertNotFound();
        $this->get(route('ledgerV2.byFolder', ['tenant' => $this->tenant->id, 'folderId' => 1]))->assertNotFound();
        $this->get(route('ledgerV2.byDefine', ['tenant' => $this->tenant->id, 'defineId' => 1]))->assertNotFound();
    }

    #[Test]
    public function missing_ledger_define_id_returns_404_not_500(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);

        $this->get(route('ledgerV2.byDefine', ['tenant' => $this->tenant->id, 'defineId' => 99999]))->assertNotFound();
        $this->followingRedirects()->get(route('ledgersByDefineId', ['tenant' => $this->tenant->id, 'defineId' => 99999]))->assertNotFound();
        $this->get(route('ledgerV2.index', ['tenant' => $this->tenant->id, 'defineId' => 99999]))->assertNotFound();
    }

    #[Test]
    public function non_integer_define_id_returns_404_not_500(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);

        $folder = Folder::first();
        $define = LedgerDefine::factory()->create(['folder_id' => $folder->id, 'creator_id' => 1, 'modifier_id' => 1]);
        $badValues = ['defineId[]='.$define->id, 'defineId=abc'];

        foreach (['ledgerV2.index', 'ledger.index'] as $routeName) {
            foreach ($badValues as $query) {
                $this->followingRedirects()->get(route($routeName, ['tenant' => $this->tenant->id]).'?'.$query)->assertNotFound();
            }
        }
    }

    #[Test]
    public function other_tenant_ledger_define_id_returns_404(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);

        $otherTenant = Tenant::factory()->create();
        tenancy()->initialize($otherTenant);
        $otherFolder = Folder::factory()->create(['tenant_id' => $otherTenant->id]);
        $otherDefine = LedgerDefine::factory()->create(['folder_id' => $otherFolder->id, 'creator_id' => 1, 'modifier_id' => 1]);
        tenancy()->end();
        tenancy()->initialize($this->tenant);

        $this->get(route('ledgerV2.byDefine', ['tenant' => $this->tenant->id, 'defineId' => $otherDefine->id]))->assertNotFound();
        $this->followingRedirects()->get(route('ledgersByDefineId', ['tenant' => $this->tenant->id, 'defineId' => $otherDefine->id]))->assertNotFound();
    }

    #[Test]
    public function flag_off_keeps_the_legacy_index_and_hides_the_nav_link(): void
    {
        config(['ledgerleap.features.ledger_v2' => false]);

        $this->get(route('ledger.index', ['tenant' => $this->tenant->id]))
            ->assertOk()
            ->assertDontSee(__('ledger.navigation.list_v2'))
            // 表示設定は新一覧の利用者メニューだけ。旧一覧には出さない
            ->assertDontSee(__('ledger.view_options.menu_title'))
            ->assertDontSee('wire:model.live="density"', false)
            ->assertDontSee('data-nav-exclusive-peer  wire:ignore.self', false);
    }

    #[Test]
    public function flag_on_renders_the_empty_screen_and_the_nav_link(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);

        $this->get(route('ledgerV2.index', ['tenant' => $this->tenant->id]))
            ->assertOk()
            ->assertSee(__('ledger.navigation.list_v2'))
            ->assertSeeHtml(route('ledgerV2.index', ['tenant' => $this->tenant->id]));
    }

    #[Test]
    public function flag_on_passes_route_parameters_to_the_shared_component(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $folder = Folder::factory()->create(['parent_id' => Folder::query()->first()->id]);

        Livewire::test(IndexManagerV2::class, ['folderId' => $folder->id])
            ->assertSet('currentFolderId', $folder->id)
            ->assertSet('drawerOpen', false)
            ->call('toggleDrawer')
            ->assertSet('drawerOpen', true);
    }

    #[Test]
    public function the_drawer_can_be_pinned_open(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);

        Livewire::test(IndexManagerV2::class)
            ->assertSet('drawerPinned', false)
            // 固定は画面側（Alpine）が drawerPinned と drawerOpen を書いて $commit で送る。
            ->set('drawerPinned', true)
            ->set('drawerOpen', true)
            ->assertSet('drawerPinned', true)
            // 固定中の閉じる操作は、閉じて固定も外す。
            ->call('toggleDrawer')
            ->assertSet('drawerPinned', false)
            ->assertSet('drawerOpen', false);
    }

    #[Test]
    public function the_collapsed_rail_shows_the_scope_counts_badge(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $folder = Folder::factory()->create(['parent_id' => Folder::query()->first()->id]);

        // 今いるフォルダがあるとき、対象アイコンに対象 n/m 台帳の印を出す（モック v15 の #miniScopeN）。
        // 台帳の無いフォルダでは 0/0。
        Livewire::test(IndexManagerV2::class, ['folderId' => $folder->id])
            ->assertSeeHtml('ll-rail-cnt')
            ->assertSeeHtml('0/0');
    }

    #[Test]
    public function the_folder_strip_shows_the_location_and_the_scope(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $folder = Folder::factory()->create(['parent_id' => Folder::query()->first()->id]);

        // 一覧の上端の帯に、今いるフォルダと「対象 n/m 台帳」を出す（モック v15 の .folderstrip）。外している台帳が無ければ「すべて含める」は出ない。
        Livewire::test(IndexManagerV2::class, ['folderId' => $folder->id])
            ->assertSeeHtml('data-ll-folderstrip')
            ->assertSeeHtml('data-ll-strip-location')
            ->assertSeeHtml('data-ll-strip-scope')
            ->assertDontSeeHtml('data-ll-strip-all');
    }

    #[Test]
    public function the_folder_strip_offers_create_from_existing_only_with_the_create_permission(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $folder = Folder::factory()->create(['parent_id' => Folder::query()->first()->id]);

        // 入口 1（#574）。X12（#576）で、今いるフォルダーのチップのメニューの中へ移した。
        Livewire::test(IndexManagerV2::class, ['folderId' => $folder->id])
            ->assertDontSeeHtml('data-ll-strip-copy-define');

        Permission::firstOrCreate(['name' => 'create_ledger_defines', 'guard_name' => 'web']);
        auth()->user()->givePermissionTo('create_ledger_defines');
        app(UserService::class)->flushAllUserPermissionsCache();

        Livewire::test(IndexManagerV2::class, ['folderId' => $folder->id])
            ->assertSeeHtml('data-ll-strip-copy-define')
            ->assertSeeHtml('copy=1');
    }

    #[Test]
    public function the_create_dialog_opens_over_the_list_for_a_user_with_the_create_permission_only(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $folder = Folder::factory()->create(['parent_id' => Folder::query()->first()->id]);

        // 権限が無ければ開けない（表示の有無ではなく、開く操作で拒否する）
        Livewire::test(IndexManagerV2::class, ['folderId' => $folder->id])
            ->call('openDefineCreate', true)
            ->assertForbidden();

        Permission::firstOrCreate(['name' => 'create_ledger_defines', 'guard_name' => 'web']);
        auth()->user()->givePermissionTo('create_ledger_defines');
        app(UserService::class)->flushAllUserPermissionsCache();

        Livewire::test(IndexManagerV2::class, ['folderId' => $folder->id])
            ->assertDontSeeHtml('data-define="create"')
            ->call('openDefineCreate', true)
            ->assertSet('showDefineCreate', true)
            ->assertSeeHtml('data-define="create"')
            ->assertSeeHtml('data-mode="copy"')
            // 閉じるボタンは部品の 1 つだけ（Mary の枠のものは隠す）
            ->assertSeeHtml('form]:hidden')
            ->assertSeeHtml('@click="tryClose()"')
            ->dispatch('close-define-create')
            ->assertSet('showDefineCreate', false)
            ->assertDontSeeHtml('data-define="create"');
    }

    #[Test]
    public function the_dialog_opening_state_cannot_be_rewritten_from_the_client(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);

        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test(IndexManagerV2::class)->set('defineCreateSource', 1);
    }

    #[Test]
    public function the_rail_favorites_icon_is_inactive_without_favorites(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);

        // お気に入りが無いと星は不活性で、件数の印も出ない。
        Livewire::test(IndexManagerV2::class)
            ->assertSee(__('ledger.v2_tree.favorites_none'))
            ->assertSet('drawerOpen', false);
    }

    #[Test]
    public function the_close_button_never_opens_the_drawer(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);

        // ホバーの一時展開中（drawerOpen は false）に × を押しても、開かずに閉じたまま（#514 の不具合）。
        Livewire::test(IndexManagerV2::class)
            ->assertSet('drawerOpen', false)
            ->call('closeDrawer')
            ->assertSet('drawerOpen', false)
            ->assertSet('drawerPinned', false)
            // 固定中の × は、閉じて固定も外す。
            ->set('drawerPinned', true)
            ->set('drawerOpen', true)
            ->call('closeDrawer')
            ->assertSet('drawerOpen', false)
            ->assertSet('drawerPinned', false)
            ->assertSeeHtml('wire:click="closeDrawer"')
            ->assertSeeHtml('data-ll-drawer-pin');
    }

    #[Test]
    public function the_shared_search_state_works_on_the_v2_component(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);

        Livewire::test(IndexManagerV2::class)
            ->assertSeeHtml('id="ll-searchband"')
            ->assertSeeHtml('wire:click="setDisplayLevel(2)"')
            ->set('search', '営業')
            ->assertSet('search', '営業')
            ->assertSeeHtml('data-ll-lexeme')
            ->assertSee(__('ledger.search_scope.clear_all'))
            ->call('setDisplayLevel', 3)
            ->assertSet('displayLevel', 3)
            ->call('clearAllConditions')
            ->assertSet('search', '');
    }

    #[Test]
    public function the_component_root_is_the_shell_not_a_leading_style_tag(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);

        // 先頭に <style> を置くと、Livewire の wire:id がそれに付いて本体 .ll-shell がルートの外へ出る。
        // その状態では $wire が効かず、検索サジェストの Alpine 初期化が落ちてツリーと一覧が出ない（#514）。
        $html = ltrim(Livewire::test(IndexManagerV2::class)->html());

        $this->assertStringStartsWith('<div', $html, 'コンポーネントの先頭は .ll-shell の div であること');
        $this->assertStringContainsString('class="ll-shell', $html);
    }
}
