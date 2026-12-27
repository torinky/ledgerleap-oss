<?php

namespace Tests\Feature\Views;

use App\Filament\Resources\HangingAttachedFileResource;
use App\Livewire\Ledger\V2\IndexManager;
use App\Models\Folder;
use App\Models\Permission;
use App\Models\Tenant;
use App\Models\User;
use App\Repositories\WorkflowTaskRepository;
use App\Repositories\WritableFolderRepository;
use App\Services\FavoriteFolderService;
use App\Services\FolderViewHistoryService;
use App\Services\Ledger\SavedSearchService;
use App\Services\UserService;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

class DaisyuiNavigationTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->getTenant();

        $this->setUpRefreshDatabaseWithTenant();

        if (! $this->tenant) {
            $this->tenant = $this->getTenant();
        }

        // NAV-06: setUpRefreshDatabaseWithTenant() は初回のみ migrate:fresh を実行し
        // DB接続をワーカーDBへ張り直す。それより前にユーザーを作成すると、
        // migrate:fresh がテーブルごと洗い流し、$this->user がDB上に存在しない
        // 参照切れオブジェクトになる（FK制約のあるテーブルへの書き込みで顕在化する）。
        // createSharedData() 側は $this->user->id ?? 1 で未設定を許容している。
        $this->user = User::factory()->create();

        // ADD-16 (#352): テナントルートは EnsureAuthenticatedUserHasCurrentTenantAccess を
        // 通るようになった。どのテナントにも配属されていないユーザーでは 403 になる。
        //
        // ここで実際のロールとフォルダ権限を与えてはならない。このクラスはフォルダ権限に
        // よる表示絞り込みそのものを検証対象にしており、権限セットを増やす行為が被検証対象を
        // 書き換える。読み取り許可の唯一の出所は各テストの allowReadableFolders() に保つ。
        // 上位の関門である getAccessibleTenants() だけを差し替えれば配属は表現できる。
        $this->allowTenantAccess($this->tenant);
    }

    protected function createSharedData(): void
    {
        Folder::create([
            'title' => '/',
            'creator_id' => $this->user->id ?? 1,
            'modifier_id' => $this->user->id ?? 1,
        ]);
    }

    protected function setUpSettingsUser(): void
    {
        $permission = Permission::firstOrCreate(['name' => 'view_roles', 'guard_name' => 'web']);
        $this->user->givePermissionTo($permission);
        $permission2 = Permission::firstOrCreate(['name' => 'view_ledger_defines', 'guard_name' => 'web']);
        $this->user->givePermissionTo($permission2);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(UserService::class)->flushAllUserPermissionsCache();
    }

    /**
     * ADD-16 (#352): グローバル文脈のページを検証するテスト向けに、配属テナントを 0 件へ戻す。
     *
     * setUp は EnsureAuthenticatedUserHasCurrentTenantAccess を通すために現テナントを
     * 許可しているが、GlobalMyPortalController::index() は配属が 1 件のときそのテナントへ
     * リダイレクトする。グローバルポータル自体の描画を見るテストでは、許可を外さないと
     * ページに到達できない。
     */
    private function actAsUserWithoutTenantAssignment(): void
    {
        $this->allowTenantAccess();
        $this->actingAs($this->user);
    }

    #[Test]
    public function profile_menu_contains_version_link()
    {
        $this->actAsUserWithoutTenantAssignment();

        $response = $this->get(route('global.my-portal'));

        $response->assertOk();
        $response->assertSee(config('ledgerleap.version'));
    }

    #[Test]
    public function profile_menu_version_links_to_changelog()
    {
        $this->actAsUserWithoutTenantAssignment();

        $response = $this->get(route('global.my-portal'));

        $response->assertOk();
        $response->assertSee(
            'href="https://github.com/torinky/LedgerLeap-oss/blob/main/CHANGELOG.md"',
            false,
        );
    }

    #[Test]
    public function profile_menu_version_link_has_target_blank_and_rel_noopener()
    {
        $this->actAsUserWithoutTenantAssignment();

        $response = $this->get(route('global.my-portal'));

        $response->assertOk();
        $response->assertSee('target="_blank"', false);
        $response->assertSee('rel="noopener noreferrer"', false);
    }

    #[Test]
    public function profile_and_notification_settings_links_carry_tenant_param_in_tenant_context(): void
    {
        $this->actingAs($this->user);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertSee(
            route('profile.edit', ['tenant' => $this->tenant->id]),
            false,
        );
        $response->assertSee(
            route('notifications.settings', ['tenant' => $this->tenant->id]),
            false,
        );
    }

    #[Test]
    public function profile_and_notification_settings_links_omit_tenant_param_in_global_context(): void
    {
        tenancy()->end();
        $this->actAsUserWithoutTenantAssignment();

        $response = $this->get(route('global.my-portal'));

        $response->assertOk();
        $response->assertSee(
            'href="'.route('profile.edit').'"',
            false,
        );
        $response->assertSee(
            'href="'.route('notifications.settings').'"',
            false,
        );
    }

    #[Test]
    public function brand_link_has_btn_active_on_my_portal(): void
    {
        $this->actingAs($this->user);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertSee('btn-active', false);
    }

    #[Test]
    public function brand_link_has_btn_active_on_global_my_portal(): void
    {
        tenancy()->end();
        $this->actAsUserWithoutTenantAssignment();

        $response = $this->get(route('global.my-portal'));

        $response->assertOk();
        $response->assertSee('btn-active', false);
    }

    #[Test]
    public function ledger_index_activates_ledger_group_on_desktop(): void
    {
        $this->actingAs($this->user);

        $response = $this->get(route('ledgerV2.index', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertSee('btn-active', false);
    }

    #[Test]
    public function the_ledger_group_stays_active_after_the_new_list_updates_itself(): void
    {
        $this->actingAs($this->user);
        tenancy()->initialize($this->tenant);

        // 一覧の更新の要求では、ルート名が一覧のものでなくなる。
        Livewire::test(IndexManager::class)->call('$refresh')
            ->assertSeeHtml('btn btn-ghost btn-sm font-normal btn-active');
    }

    #[Test]
    public function ledger_index_activates_ledger_list_item_on_desktop(): void
    {
        $this->actingAs($this->user);

        $response = $this->get(route('ledgerV2.index', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $ledgerListUrl = route('ledgerV2.index', ['tenant' => $this->tenant->id]);
        $this->assertMatchesRegularExpression(
            '/href="'.preg_quote($ledgerListUrl, '/').'"\s+class="menu-active"/',
            $response->getContent()
        );
    }

    #[Test]
    public function ledger_index_opens_ledger_group_in_mobile_hamburger(): void
    {
        $this->actingAs($this->user);

        $response = $this->get(route('ledgerV2.index', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertSee('data-nav-group="ledger"', false);
    }

    #[Test]
    public function ledger_define_index_activates_ledger_define_item(): void
    {
        config(['ledgerleap.features.ledger_v2' => false]); // 旧の画面
        $this->setUpSettingsUser();
        $this->actingAs($this->user);

        $response = $this->get(route('ledgerDefine.index', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertSee('btn-active', false);
        $response->assertSee('menu-active', false);
    }

    #[Test]
    public function workflow_tasks_approval_type_activates_approval_item(): void
    {
        $this->actingAs($this->user);

        $response = $this->get(route('notifications.index', [
            'tab' => 'tasks',
            'type' => 'approval',
            'tenant' => $this->tenant->id,
        ]));

        $response->assertOk();
        $response->assertSee('btn-active', false);
        $response->assertSee('menu-active', false);
    }

    #[Test]
    public function workflow_tasks_inspection_type_activates_inspection_item(): void
    {
        $this->actingAs($this->user);

        $response = $this->get(route('notifications.index', [
            'tab' => 'tasks',
            'type' => 'inspection',
            'tenant' => $this->tenant->id,
        ]));

        $response->assertOk();
        $response->assertSee('menu-active', false);
    }

    #[Test]
    public function workflow_tasks_mine_type_activates_mine_item(): void
    {
        $this->actingAs($this->user);

        $response = $this->get(route('notifications.index', [
            'tab' => 'tasks',
            'type' => 'mine',
            'tenant' => $this->tenant->id,
        ]));

        $response->assertOk();
        $response->assertSee('menu-active', false);
    }

    #[Test]
    public function notifications_index_without_tasks_tab_does_not_open_workflow_group(): void
    {
        $this->actingAs($this->user);

        $response = $this->get(route('notifications.index', [
            'tenant' => $this->tenant->id,
        ]));

        $response->assertOk();
        $response->assertDontSee('data-nav-group="workflow" open', false);
    }

    #[Test]
    #[Group('database-migrations')]
    public function mobile_accordion_groups_carry_nav_group_and_state_key_attributes_for_state_persistence(): void
    {
        $this->setUpSettingsUser();
        $this->actingAs($this->user);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertSee('data-nav-group="ledger"', false);
        $response->assertSee('data-nav-group="workflow"', false);
        $response->assertSee('data-nav-group="management"', false);
        $response->assertSee('data-nav-state-key="'.$this->user->id.':'.$this->tenant->id.'"', false);
    }

    #[Test]
    public function no_active_state_when_not_on_matching_route(): void
    {
        $this->actingAs($this->user);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertDontSee('data-nav-group="ledger" open', false);
        $response->assertDontSee('data-nav-group="workflow" open', false);
    }

    #[Test]
    public function profile_menu_profile_link_has_active_on_profile_edit(): void
    {
        $this->actingAs($this->user);

        $response = $this->get(route('profile.edit'));

        $response->assertOk();
        $response->assertSee('menu-active', false);
    }

    /**
     * ADD-16 (#352): 指定したナビ群の内側の HTML だけを切り出す。
     *
     * フォルダ名の有無を応答全体に対する assertDontSee で見てはならない。テナント切替
     * ドロワーは配属テナントの全フォルダ名を列挙するためである（`TenantSwitcher::
     * initializeTenantsMenu()` の `Folder::get()` は権限で絞らない）。ロードマップ ADD-19
     * のとおりフォルダの構造自体は権限に関係なく見せる方針であり、ここで検証したいのは
     * 「最近見た / お気に入りの群に入らないこと」である。
     *
     * 以前これが応答全体で成立していたのは、フィクスチャのユーザーがどのテナントにも
     * 配属されておらず切替ドロワーの当該ブロックが描画されなかったからにすぎない。
     *
     * モバイルとデスクトップで同じ群が 2 回描画されるため、全出現を連結して返す。
     * 群が描画されていない場合は空文字を返す。
     *
     * 入れ子の `<details>` を深さで数えて対応する閉じタグを探す。正規表現の非貪欲マッチ
     * （`<details ...>.*?</details>`）を使ってはならない。`data-nav-group="ledger"` のように
     * 下位の群を内包する群（`ledger-recent` と `ledger-saved` を含む）へ適用したとき、
     * 内側の閉じタグで切り出しが途中終了する。切り出しが短くなる方向の誤りは
     * `assertStringNotContainsString` を偽陰性で通すため、権限漏れを黙って見逃す。
     */
    private function navGroupHtml(TestResponse $response, string $group): string
    {
        $html = (string) $response->getContent();
        $needle = 'data-nav-group="'.$group.'"';
        $sections = [];
        $offset = 0;

        while (($attrPos = strpos($html, $needle, $offset)) !== false) {
            $offset = $attrPos + strlen($needle);

            $start = strrpos(substr($html, 0, $attrPos), '<details');

            if ($start === false) {
                continue;
            }

            // 属性が当該 <details> の開始タグの内側にあることを確かめる。
            $tagEnd = strpos($html, '>', $start);

            if ($tagEnd === false || $tagEnd < $attrPos) {
                continue;
            }

            $section = $this->sliceBalancedDetails($html, $start);

            if ($section !== null) {
                $sections[] = $section;
            }
        }

        return implode("\n", $sections);
    }

    /**
     * `$start` の `<details>` から、対応する `</details>` までを深さを数えて切り出す。
     *
     * 閉じタグが見つからない場合は null を返す。
     */
    private function sliceBalancedDetails(string $html, int $start): ?string
    {
        $depth = 0;
        $cursor = $start;

        while (true) {
            $open = strpos($html, '<details', $cursor + 1);
            $close = strpos($html, '</details>', $cursor + 1);

            if ($close === false) {
                return null;
            }

            if ($open !== false && $open < $close) {
                $depth++;
                $cursor = $open;

                continue;
            }

            if ($depth === 0) {
                return substr($html, $start, $close + strlen('</details>') - $start);
            }

            $depth--;
            $cursor = $close;
        }
    }

    /**
     * WritableFolderRepository::getReadableFolderIds() を指定フォルダ ID のみ許可するように差し替える。
     * partialMock を使い、他メソッド（フォルダツリー描画等が使う可能性がある）は実装のまま残す。
     */
    private function allowReadableFolders(array $folderIds): void
    {
        $this->partialMock(WritableFolderRepository::class, function ($mock) use ($folderIds) {
            $mock->shouldReceive('getReadableFolderIds')->andReturn($folderIds);
        });
    }

    /**
     * NAV-16: ナビのワークフローバッジはテナント文脈で WorkflowTaskRepository::countPendingTasksForUser
     * を経由するようになったため、実タスクを大量に作らずに件数を差し替える。
     */
    private function mockPendingTaskCounts(int $inspection, int $approval): void
    {
        $this->partialMock(WorkflowTaskRepository::class, function ($mock) use ($inspection, $approval) {
            $mock->shouldReceive('countPendingTasksForUser')
                ->andReturn(['inspection' => $inspection, 'approval' => $approval]);
        });
    }

    #[Test]
    public function recent_folders_group_appears_with_parent_name_when_history_exists(): void
    {
        $parent = Folder::factory()->create(['title' => '親フォルダ']);
        $child = Folder::factory()->create(['title' => '子フォルダ', 'parent_id' => $parent->id]);
        $this->allowReadableFolders([$parent->id, $child->id]);

        app(FolderViewHistoryService::class)->record($this->user, $this->tenant, $child);
        $this->actingAs($this->user);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertSee('data-nav-group="ledger-recent"', false);
        $response->assertSee('子フォルダ');
        $response->assertSee('親フォルダ');
        $response->assertSee(__('ledger.navigation.recent_folders'));
    }

    #[Test]
    public function recent_folders_group_shows_at_most_three_newest_first(): void
    {
        $folders = collect(['フォルダ壱', 'フォルダ弐', 'フォルダ参', 'フォルダ四'])
            ->map(fn (string $title) => Folder::factory()->create(['title' => $title]));
        $this->allowReadableFolders($folders->pluck('id')->all());

        foreach ($folders as $folder) {
            app(FolderViewHistoryService::class)->record($this->user, $this->tenant, $folder);
            $this->travel(1)->minutes();
        }
        $this->actingAs($this->user);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $recent = $this->navGroupHtml($response, 'ledger-recent');
        $this->assertStringNotContainsString($folders[0]->title, $recent);
        $this->assertStringContainsString($folders[1]->title, $recent);
        $this->assertStringContainsString($folders[2]->title, $recent);
        $this->assertStringContainsString($folders[3]->title, $recent);
    }

    #[Test]
    public function recent_folders_group_hides_ledger_list_item_when_history_exists(): void
    {
        $folder = Folder::factory()->create();
        $this->allowReadableFolders([$folder->id]);

        app(FolderViewHistoryService::class)->record($this->user, $this->tenant, $folder);
        $this->actingAs($this->user);

        $ledgerListUrl = route('ledger.index', ['tenant' => $this->tenant->id]);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        // $ledgerListUrl（.../ledger）は ledgersByFolderId の URL（.../ledger/folder/{id}）の
        // 前方一致部分文字列でもあるため、href 属性としての完全一致で判定する。
        $response->assertDontSee('href="'.$ledgerListUrl.'"', false);
    }

    #[Test]
    public function ledger_list_item_shown_and_recent_group_hidden_when_no_history(): void
    {
        $this->actingAs($this->user);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertSee('data-nav-group="ledger-recent"', false);
        $response->assertSee(__('ledger.navigation.ledger_list'));
    }

    #[Test]
    public function recent_folders_excludes_folders_without_read_permission(): void
    {
        $readable = Folder::factory()->create(['title' => '閲覧可能フォルダ']);
        $unreadable = Folder::factory()->create(['title' => '閲覧不可フォルダ']);

        app(FolderViewHistoryService::class)->record($this->user, $this->tenant, $readable);
        $this->travel(1)->minutes();
        app(FolderViewHistoryService::class)->record($this->user, $this->tenant, $unreadable);

        // 権限フィルタ適用前に record() 済みなので、ここで初めて読み取り許可を限定する。
        $this->allowReadableFolders([$readable->id]);
        $this->actingAs($this->user);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $recent = $this->navGroupHtml($response, 'ledger-recent');
        $this->assertStringContainsString('閲覧可能フォルダ', $recent);
        $this->assertStringNotContainsString('閲覧不可フォルダ', $recent);
    }

    #[Test]
    public function recent_folder_link_has_menu_active_when_viewing_that_folder(): void
    {
        $folder = Folder::factory()->create(['title' => '対象フォルダ']);
        $this->allowReadableFolders([$folder->id]);

        app(FolderViewHistoryService::class)->record($this->user, $this->tenant, $folder);
        $this->actingAs($this->user);

        $folderUrl = route('ledgerV2.byFolder', ['tenant' => $this->tenant->id, 'folderId' => $folder->id]);

        $response = $this->get($folderUrl);

        $response->assertOk();
        // href と @class は Blade テンプレート上で改行を挟むため、間の空白を許容する正規表現で判定する。
        $this->assertMatchesRegularExpression(
            '/href="'.preg_quote($folderUrl, '/').'"\s+class="menu-active"/',
            $response->getContent()
        );
    }

    #[Test]
    public function favorite_folders_group_appears_between_recent_and_saved_with_parent_name(): void
    {
        $parent = Folder::factory()->create(['title' => '親フォルダ']);
        $child = Folder::factory()->create(['title' => '子フォルダ', 'parent_id' => $parent->id]);
        $this->allowReadableFolders([$parent->id, $child->id]);

        // ledger-recent（最近使ったフォルダ）と ledger-saved（保存済み検索）の間に
        // ledger-fav が配置される仕様（NAV-07）を検証するため、両方のグループも表示させる。
        app(FolderViewHistoryService::class)->record($this->user, $this->tenant, $child);
        app(FavoriteFolderService::class)->toggle($this->user, $this->tenant, $child);
        app(SavedSearchService::class)->save($this->user, '検索A', $this->savedSearchConditions());
        $this->actingAs($this->user);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertSee('data-nav-group="ledger-fav"', false);
        $response->assertSee('子フォルダ');
        $response->assertSee('親フォルダ');
        $response->assertSee(__('ledger.navigation.favorite_folders'));

        // 出現順で ledger-recent → ledger-fav → ledger-saved を検証する。
        $content = $response->getContent();
        $recentPos = strpos($content, 'data-nav-group="ledger-recent"');
        $favPos = strpos($content, 'data-nav-group="ledger-fav"');
        $savedPos = strpos($content, 'data-nav-group="ledger-saved"');
        $this->assertNotFalse($recentPos);
        $this->assertNotFalse($favPos);
        $this->assertNotFalse($savedPos);
        $this->assertLessThan($favPos, $recentPos);
        $this->assertLessThan($savedPos, $favPos);
    }

    #[Test]
    public function favorite_folders_group_shows_at_most_five_newest_first(): void
    {
        $folders = collect(['お気に入り壱', 'お気に入り弐', 'お気に入り参', 'お気に入り四', 'お気に入り伍', 'お気に入り六'])
            ->map(fn (string $title) => Folder::factory()->create(['title' => $title]));
        $this->allowReadableFolders($folders->pluck('id')->all());

        foreach ($folders as $folder) {
            app(FavoriteFolderService::class)->toggle($this->user, $this->tenant, $folder);
            $this->travel(1)->minutes();
        }
        $this->actingAs($this->user);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertSee('badge-sm badge-ghost">5<', false);
        $favorites = $this->navGroupHtml($response, 'ledger-fav');
        $this->assertStringNotContainsString($folders[0]->title, $favorites);
        foreach (range(1, 5) as $i) {
            $this->assertStringContainsString($folders[$i]->title, $favorites);
        }
    }

    #[Test]
    public function favorite_folders_group_hidden_when_no_favorites(): void
    {
        $this->actingAs($this->user);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertDontSee('data-nav-group="ledger-fav"', false);
    }

    #[Test]
    public function favorite_folders_excludes_folders_without_read_permission(): void
    {
        $readable = Folder::factory()->create(['title' => '閲覧可能お気に入り']);
        $unreadable = Folder::factory()->create(['title' => '閲覧不可お気に入り']);

        app(FavoriteFolderService::class)->toggle($this->user, $this->tenant, $readable);
        $this->travel(1)->minutes();
        app(FavoriteFolderService::class)->toggle($this->user, $this->tenant, $unreadable);

        // 権限フィルタ適用前に登録済みなので、ここで初めて読み取り許可を限定する。
        $this->allowReadableFolders([$readable->id]);
        $this->actingAs($this->user);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $favorites = $this->navGroupHtml($response, 'ledger-fav');
        $this->assertStringContainsString('閲覧可能お気に入り', $favorites);
        $this->assertStringNotContainsString('閲覧不可お気に入り', $favorites);
    }

    #[Test]
    public function favorite_folders_excludes_other_users_favorites(): void
    {
        $otherUser = User::factory()->create([
            'email' => 'other-fav.'.Str::random(10).'@example.com',
        ]);
        $folder = Folder::factory()->create(['title' => '他人のお気に入り']);
        $this->allowReadableFolders([$folder->id]);

        app(FavoriteFolderService::class)->toggle($otherUser, $this->tenant, $folder);

        $this->actingAs($this->user);
        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        // 群そのものが描画されないことが検証内容である。フォルダ名の不在は別途見ない。
        // このフォルダは読み取り可能であり、テナント切替ドロワーには正当に名前が出る。
        $response->assertDontSee('data-nav-group="ledger-fav"', false);
    }

    #[Test]
    public function favorite_folders_excludes_other_tenants_favorites(): void
    {
        $folder = Folder::factory()->create(['title' => '他テナントのお気に入り']);
        $this->allowReadableFolders([$folder->id]);

        $otherTenant = Tenant::create(['id' => 'nav07-'.Str::random(8)]);
        tenancy()->initialize($otherTenant);
        app(FavoriteFolderService::class)->toggle($this->user, $otherTenant, $folder);
        tenancy()->initialize($this->tenant);

        $this->actingAs($this->user);
        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        // 群そのものが描画されないことが検証内容である。フォルダ名の不在は別途見ない。
        // このフォルダは読み取り可能であり、テナント切替ドロワーには正当に名前が出る。
        $response->assertDontSee('data-nav-group="ledger-fav"', false);
    }

    /**
     * ADD-16 (#352): navGroupHtml() が入れ子の `<details>` を跨いで切り出せることを確かめる。
     *
     * `ledger` 群は `ledger-recent` を内包し、その閉じタグの後に `ledger-fav` が並ぶ。
     * 非貪欲マッチの正規表現で切り出すと `ledger-recent` の閉じタグで止まり、`ledger-fav` は
     * 範囲から外れる。範囲が短くなる誤りは `assertStringNotContainsString` を偽陰性で
     * 通すため、この性質が壊れるとフォルダ名の判定が黙って無効になる。
     */
    #[Test]
    public function nav_group_html_spans_nested_details_groups(): void
    {
        $folder = Folder::factory()->create(['title' => '入れ子検証フォルダ']);
        $this->allowReadableFolders([$folder->id]);
        app(FavoriteFolderService::class)->toggle($this->user, $this->tenant, $folder);

        $this->actingAs($this->user);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $ledgerGroup = $this->navGroupHtml($response, 'ledger');
        $this->assertStringContainsString('data-nav-group="ledger-recent"', $ledgerGroup);
        $this->assertStringContainsString('data-nav-group="ledger-fav"', $ledgerGroup);
        $this->assertStringContainsString('入れ子検証フォルダ', $ledgerGroup);
    }

    #[Test]
    public function favorite_folder_link_has_menu_active_when_viewing_that_folder(): void
    {
        $folder = Folder::factory()->create(['title' => 'お気に入り対象フォルダ']);
        $this->allowReadableFolders([$folder->id]);

        app(FavoriteFolderService::class)->toggle($this->user, $this->tenant, $folder);
        $this->actingAs($this->user);

        $folderUrl = route('ledgerV2.byFolder', ['tenant' => $this->tenant->id, 'folderId' => $folder->id]);

        $response = $this->get($folderUrl);

        $response->assertOk();
        $this->assertMatchesRegularExpression(
            '/href="'.preg_quote($folderUrl, '/').'"\s+class="menu-active"/',
            $response->getContent()
        );
    }

    /**
     * NAV-08: SavedSearchService::save() が要求する条件キー一式を最小構成で返す。
     * SavedSearchServiceTest::conditions() と同じ形式。
     */
    private function savedSearchConditions(array $overrides = []): array
    {
        return array_merge([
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
        ], $overrides);
    }

    #[Test]
    public function saved_searches_group_appears_with_count_badge_and_items_when_saved_searches_exist(): void
    {
        config(['ledgerleap.features.ledger_v2' => false]); // 旧の画面
        $this->actingAs($this->user);

        $conditionsA = $this->savedSearchConditions(['q' => '契約書']);
        $conditionsB = $this->savedSearchConditions(['q' => '承認待ち']);
        app(SavedSearchService::class)->save($this->user, '検索A', $conditionsA);
        $savedB = app(SavedSearchService::class)->save($this->user, '検索B', $conditionsB);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertSee('data-nav-group="ledger-saved"', false);
        $response->assertSee(__('ledger.navigation.saved_searches'));
        $response->assertSee('badge-sm badge-ghost">2<', false);
        $response->assertSee('検索A');
        $response->assertSee('検索B');

        // リンクは条件展開ではなく ?ss={id} の 1 パラメータ。IndexManager::mount() が
        // applySavedSearch() へ委譲することで、条件復元と適用中ラベルが同一経路で成立する。
        $expectedHref = e(route('ledger.index', ['tenant' => $this->tenant->id, 'ss' => $savedB->id]));
        $response->assertSee('href="'.$expectedHref.'"', false);
    }

    #[Test]
    public function saved_search_link_points_to_the_new_list_when_ledger_v2_is_on(): void
    {
        // G1 外枠（#628）: ledger_v2 が ON のとき、保存した検索の行き先は新一覧（?ss={id}）。
        config()->set('ledgerleap.features.ledger_v2', true);
        $this->actingAs($this->user);

        $saved = app(SavedSearchService::class)->save($this->user, '検索V2', $this->savedSearchConditions(['q' => '契約書']));

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertSee('href="'.e(route('ledgerV2.index', ['tenant' => $this->tenant->id, 'ss' => $saved->id])).'"', false);
        $response->assertDontSee('href="'.e(route('ledger.index', ['tenant' => $this->tenant->id, 'ss' => $saved->id])).'"', false);
    }

    #[Test]
    public function recent_folder_link_points_to_the_new_list_when_ledger_v2_is_on(): void
    {
        config()->set('ledgerleap.features.ledger_v2', true);
        $folder = Folder::factory()->create(['title' => '最近のフォルダ']);
        $this->allowReadableFolders([$folder->id]);

        app(FolderViewHistoryService::class)->record($this->user, $this->tenant, $folder);
        $this->actingAs($this->user);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        // マイポータルの本文のツリーは別の群（G3）で旧へ向くので、最近の群の中だけで見る。
        $recent = $this->navGroupHtml($response, 'ledger-recent');
        $this->assertStringContainsString('href="'.e(route('ledgerV2.byFolder', ['tenant' => $this->tenant->id, 'folderId' => $folder->id])).'"', $recent);
        $this->assertStringNotContainsString('href="'.e(route('ledgersByFolderId', ['tenant' => $this->tenant->id, 'folderId' => $folder->id])).'"', $recent);
    }

    #[Test]
    public function ledger_define_item_is_not_listed_beside_the_new_list_when_ledger_v2_is_on(): void
    {
        // G1-b（#629）: v2 では「台帳定義」の入口が新一覧と同じ行き先（/ledger-v2）になる。同じ行き先の項目を 2 つ並べない。
        $this->setUpSettingsUser();
        $this->actingAs($this->user);
        $label = __('ledger.ledger_define');

        config()->set('ledgerleap.features.ledger_v2', true);
        $on = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));
        $on->assertOk();
        $this->assertStringNotContainsString($label, $this->navGroupHtml($on, 'ledger'));

        config()->set('ledgerleap.features.ledger_v2', false);
        $off = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));
        $this->assertStringContainsString($label, $this->navGroupHtml($off, 'ledger'));
    }

    #[Test]
    public function saved_searches_group_hidden_when_no_saved_searches(): void
    {
        $this->actingAs($this->user);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertDontSee('data-nav-group="ledger-saved"', false);
    }

    #[Test]
    public function saved_searches_group_excludes_other_users_saved_searches(): void
    {
        $otherUser = User::factory()->create([
            'email' => 'other.'.Str::random(10).'@example.com',
        ]);
        app(SavedSearchService::class)->save($otherUser, '他人の検索', $this->savedSearchConditions());

        $this->actingAs($this->user);
        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertDontSee('data-nav-group="ledger-saved"', false);
        $response->assertDontSee('他人の検索');
    }

    #[Test]
    public function saved_searches_group_excludes_other_tenants_saved_searches(): void
    {
        $this->actingAs($this->user);

        $otherTenant = Tenant::create(['id' => 'nav08-'.Str::random(8)]);
        tenancy()->initialize($otherTenant);
        app(SavedSearchService::class)->save($this->user, '他テナントの検索', $this->savedSearchConditions());
        tenancy()->initialize($this->tenant);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertDontSee('data-nav-group="ledger-saved"', false);
        $response->assertDontSee('他テナントの検索');
    }

    #[Test]
    public function saved_searches_group_shows_at_most_five_newest_first(): void
    {
        $this->actingAs($this->user);

        foreach (range(1, 6) as $i) {
            app(SavedSearchService::class)->save(
                $this->user,
                "保存検索{$i}",
                $this->savedSearchConditions(['q' => "q{$i}"])
            );
        }

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertSee('badge-sm badge-ghost">5<', false);
        $response->assertDontSee('保存検索1');
        foreach (range(2, 6) as $i) {
            $response->assertSee("保存検索{$i}");
        }
    }

    #[Test]
    public function saved_search_link_url_restores_search_conditions_on_ledger_index(): void
    {
        $this->actingAs($this->user);

        $conditions = $this->savedSearchConditions(['q' => 'nav08keyword']);
        app(SavedSearchService::class)->save($this->user, 'NAV08検索', $conditions);

        $url = route('ledgerV2.index', array_merge(['tenant' => $this->tenant->id], $conditions));

        $response = $this->get($url);

        $response->assertOk();
        $response->assertSee('nav08keyword');
    }

    /**
     * NAV-09: デスクトップの QR アイコンボタンが navbar-end に表示される。
     */
    #[Test]
    public function desktop_qr_icon_button_visible_in_navbar_end(): void
    {
        $this->actingAs($this->user);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertSee(__('ledger.page_qr_code.modal_title'), false);
        $response->assertSee('aria-label="'.e(__('ledger.page_qr_code.modal_title')).'"', false);
        $response->assertSee('lg:inline-flex', false);
        $response->assertSee('x-data="{ qrLoading: false }"', false);
        $response->assertSee("window.dispatchEvent(new CustomEvent('open-page-qr-code'))", false);
    }

    /**
     * NAV-09: モバイルハンバーガーに QR 共有リンクが表示される。
     */
    #[Test]
    public function mobile_hamburger_has_qr_share_link(): void
    {
        $this->actingAs($this->user);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertSee(__('ledger.navigation.share_qr_link'), false);
        $response->assertSee("window.dispatchEvent(new CustomEvent('open-page-qr-code'))", false);
    }

    /**
     * NAV-09: PageQrCode コンポーネント（hideTrigger）がモーダル構造を含む。
     */
    #[Test]
    public function page_qr_code_component_renders_modal_structure_with_hide_trigger(): void
    {
        $this->actingAs($this->user);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertSee('z-80', false);
        $response->assertSee('z-70', false);
        $response->assertSee('x-on:open-page-qr-code.window', false);
    }

    /**
     * NAV-11: 設定権限を持たないユーザーには管理グループが表示されない。
     */
    #[Test]
    public function management_group_hidden_without_settings_permission(): void
    {
        $this->actingAs($this->user);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertDontSee('data-nav-group="management"', false);
    }

    /**
     * NAV-11: 設定権限を持つユーザーには管理グループが表示される。
     */
    #[Test]
    public function management_group_visible_with_settings_permission(): void
    {
        $this->setUpSettingsUser();
        $this->actingAs($this->user);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertSee('data-nav-group="management"', false);
    }

    /**
     * NAV-11: テナント文脈では台帳・ワークフローグループが表示され、状態キーはテナント ID になる。
     */
    #[Test]
    public function tenant_context_shows_ledger_and_workflow_groups(): void
    {
        $this->actingAs($this->user);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertSee('data-nav-group="ledger"', false);
        $response->assertSee('data-nav-group="workflow"', false);
        $response->assertSee('data-nav-state-key="'.$this->user->id.':'.$this->tenant->id.'"', false);
    }

    /**
     * NAV-11: グローバル文脈（テナントなし）ではテナント依存グループが非表示になり、状態キーは global になる。
     */
    #[Test]
    public function global_context_hides_tenant_dependent_groups(): void
    {
        tenancy()->end();
        $this->actAsUserWithoutTenantAssignment();

        $response = $this->get(route('global.my-portal'));

        $response->assertOk();
        $response->assertDontSee('data-nav-group="ledger"', false);
        $response->assertDontSee('data-nav-group="workflow"', false);
        $response->assertDontSee('data-nav-group="management"', false);
        $response->assertSee('data-nav-state-key="'.$this->user->id.':global"', false);
    }

    /**
     * NAV-11: ワークフロー未処理件数がある場合、グループ集計バッジと項目別バッジが表示される。
     */
    #[Test]
    public function workflow_badges_show_pending_counts(): void
    {
        // NAV-16: テナント文脈のバッジは WorkflowTaskRepository::countPendingTasksForUser 経由になった
        $this->mockPendingTaskCounts(2, 3);
        $this->actingAs($this->user);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        // グループ集計バッジ（点検 2 + 承認 3 = 5）
        $response->assertSee('badge badge-sm badge-warning">5', false);
        // 項目別バッジ（承認 3、点検 2）
        $response->assertSee('badge badge-sm badge-warning">3', false);
        $response->assertSee('badge badge-sm badge-warning">2', false);
        // 両項目とも 1 件以上のため ghost の 0 バッジは出ない
        $response->assertDontSee('badge badge-sm badge-ghost">0', false);
    }

    /**
     * NAV-11: ワークフロー未処理件数がゼロの場合、サブメニュー項目は 0 を ghost バッジで明示表示し、
     * グループトリガーの合算バッジは非表示のままにする（2026-07-18 方針確定）。
     */
    #[Test]
    public function workflow_submenu_badges_show_zero_in_ghost_when_no_pending_tasks(): void
    {
        $this->actingAs($this->user);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        // サブメニュー項目（承認待ち・点検待ち）は 0 を ghost で明示表示
        $response->assertSee('badge badge-sm badge-ghost">0', false);
        // グループトリガー合算バッジは 0 件時非表示を維持（warning バッジ自体が存在しない）
        $response->assertDontSee('badge badge-sm badge-warning', false);
    }

    /**
     * NAV-11: ワークフローバッジは 99 件超を 99+ に丸め、件数ゼロの項目は ghost で 0 を表示する。
     */
    #[Test]
    public function workflow_badges_cap_at_99_plus(): void
    {
        // NAV-16: テナント文脈のバッジは WorkflowTaskRepository::countPendingTasksForUser 経由になった
        $this->mockPendingTaskCounts(150, 0);
        $this->actingAs($this->user);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertSee('badge badge-sm badge-warning">99+', false);
        $response->assertDontSee('badge badge-sm badge-warning">150', false);
        // 承認待ち 0 件は ghost バッジで明示表示
        $response->assertSee('badge badge-sm badge-ghost">0', false);
    }

    /**
     * NAV-16: テナント文脈のバッジは users.pending_*_count（累積・全組織合算値）ではなく、
     * 現テナントの実件数（WorkflowTaskRepository::countPendingTasksForUser）を表示する。
     */
    #[Test]
    public function tenant_context_badge_uses_tenant_scoped_count_not_user_column_sum(): void
    {
        // user カラムには大きな値を入れておくが、テナント文脈ではこの値は使われないことを確認する
        $this->user->forceFill([
            'pending_inspection_count' => 99,
            'pending_approval_count' => 99,
        ])->save();
        $this->mockPendingTaskCounts(1, 0);
        $this->actingAs($this->user);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertSee('badge badge-sm badge-warning">1', false);
        $response->assertDontSee('badge badge-sm badge-warning">99', false);
    }

    /**
     * IMP-02c (#415): manage_attachments 権限を持つ運用者には、管理ドロップダウンの
     * システムオーナーセクションへハングファイル管理画面へのリンクが表示される。
     */
    #[Test]
    public function hanging_file_admin_link_visible_with_manage_attachments(): void
    {
        $this->setUpSettingsUser();

        $permission = Permission::firstOrCreate(['name' => 'manage_attachments', 'guard_name' => 'web']);
        $this->user->givePermissionTo($permission);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(UserService::class)->flushAllUserPermissionsCache();

        $this->actingAs($this->user);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertSee(
            'href="'.e(HangingAttachedFileResource::getUrl('index', ['tenant' => $this->tenant->id])).'"',
            false,
        );
    }

    /**
     * IMP-02c (#415): manage_attachments を持たないユーザーには、ハングファイル管理画面への
     * リンクは表示されない。
     */
    #[Test]
    public function hanging_file_admin_link_hidden_without_manage_attachments(): void
    {
        $this->setUpSettingsUser();
        $this->actingAs($this->user);

        $response = $this->get(route('my-portal', ['tenant' => $this->tenant->id]));

        $response->assertOk();
        $response->assertDontSee('hanging-attached-files', false);
    }
}
