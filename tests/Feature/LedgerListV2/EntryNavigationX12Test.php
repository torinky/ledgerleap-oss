<?php

namespace Tests\Feature\LedgerListV2;

use App\Enums\FolderPermissionType;
use App\Livewire\Common\PermissionDisplay;
use App\Livewire\Ledger\V2\FolderTree;
use App\Livewire\Ledger\V2\IndexManager;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\Organization;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ChangeContactService;
use App\Services\Ledger\LedgerShareUrlService;
use App\Services\UserService;
use App\Support\LedgerListUrl;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 入口と導線（#576 X12、DF-B01〜B06、C11、H01〜H06、H09）。
 *
 * 今いるフォルダーのチップのメニュー、変更の問い合わせ先（Policy との同値、並び、6 人を超えたら絞り込み、往復の重さ）、
 * アクセスと権限のパネルが閲覧だけの人にも開くこと、メニューの行き先、第 2 のテナントの利用者が越えられないこと。
 *
 * 木: Root ─┬─ Managed（manager が ADMIN、editor が WRITE、viewer が READ）
 *           └─ Other（権限なし）
 */
class EntryNavigationX12Test extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    private User $manager;

    private User $editor;

    private User $viewer;

    private Folder $root;

    private Folder $managed;

    private Folder $other;

    private Role $managerRole;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        Livewire::withoutLazyLoading();
        $this->tenant = $this->getTenant();
        config(['ledgerleap.features.ledger_v2' => true]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $names = ['view_folders', 'create_folders', 'update_folders', 'delete_folders', 'view_ledger_defines', 'create_ledger_defines', 'update_ledger_defines'];
        foreach ($names as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $this->managerRole = Role::findOrCreate('x12-manager', 'web')->givePermissionTo($names);
        $editorRole = Role::findOrCreate('x12-editor', 'web')->givePermissionTo(['view_folders', 'update_folders', 'view_ledger_defines', 'update_ledger_defines']);
        $viewerRole = Role::findOrCreate('x12-viewer', 'web')->givePermissionTo(['view_folders', 'view_ledger_defines']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->manager = User::factory()->create(['name' => 'Mgr Hanako'])->assignRole($this->managerRole);
        $this->editor = User::factory()->create(['name' => 'Edi Taro'])->assignRole($editorRole);
        $this->viewer = User::factory()->create(['name' => 'View Jiro'])->assignRole($viewerRole);

        $mk = fn (string $title, ?Folder $parent) => tap(Folder::make(['title' => $title, 'tenant_id' => $this->tenant->id, 'creator_id' => $this->editor->id, 'modifier_id' => $this->viewer->id]), fn ($f) => $parent ? $f->appendToNode($parent)->save() : $f->saveAsRoot());
        $this->root = $mk('Root', null);
        $this->managed = $mk('Managed', $this->root);
        $this->other = $mk('Other', $this->root);

        foreach ([[$this->managerRole, FolderPermissionType::ADMIN], [$editorRole, FolderPermissionType::WRITE], [$viewerRole, FolderPermissionType::READ]] as [$role, $permission]) {
            RoleFolderPermission::create(['role_id' => $role->id, 'folder_id' => $this->managed->id, 'permission' => $permission->value, 'modifier_id' => $this->manager->id]);
        }
        $this->flush();
    }

    protected function getTablesToTruncate(): array
    {
        return ['folders', 'ledger_defines'];
    }

    private function flush(): void
    {
        app(UserService::class)->flushAllUserPermissionsCache();
        app(UserService::class)->clearFolderPermissionCache();
    }

    private function menu(User $user, ?Folder $folder = null)
    {
        $this->actingAs($user);

        return Livewire::test(IndexManager::class, ['folderId' => ($folder ?? $this->managed)->id]);
    }

    // ── 今いるフォルダーのチップのメニュー ────────────────────────────

    #[Test]
    public function 管理の段を持つ人にはメニューに設定_アクセスと権限_活動履歴_作成の3つが並ぶ(): void
    {
        $html = $this->menu($this->manager)->html();

        foreach (['folder-setting', 'folder-access', 'folder-activity', 'folder-create', 'define-create', 'define-copy'] as $item) {
            $this->assertStringContainsString('data-ll-menu="'.$item.'"', $html, $item);
        }
        // 設定とこの中に作成は、同じ画面の上のシートとダイアログを開く（別タブへ出さない）
        $this->assertStringContainsString('openFolderSheet('.$this->managed->id.')', $html);
        $this->assertStringContainsString('openFolderSheet(null, '.$this->managed->id.')', $html);
        $this->assertStringContainsString('openDefineCreate(false)', $html);
        $this->assertStringContainsString('openDefineCreate(true)', $html);
        $this->assertStringNotContainsString('target="folderEdit_', $html);
    }

    #[Test]
    public function 書き込みの段だけの人にはフォルダーの設定と作成は出ず_アクセスと権限と活動履歴は出る(): void
    {
        $html = $this->menu($this->editor)->html();

        $this->assertStringNotContainsString('data-ll-menu="folder-setting"', $html);
        $this->assertStringNotContainsString('data-ll-menu="folder-create"', $html);
        $this->assertStringContainsString('data-ll-menu="folder-access"', $html);
        $this->assertStringContainsString('data-ll-menu="folder-activity"', $html);
    }

    #[Test]
    public function 閲覧だけの人にもアクセスと権限のパネルが開く_ad_r4(): void
    {
        $this->menu($this->viewer)
            ->call('openPermissionModal', 'Folder', $this->managed->id, 'Managed')
            ->assertSet('showPermissionModal', true)
            ->assertSet('modalResourceId', $this->managed->id)
            ->assertSeeHtml('data-ll-access-owners');
    }

    #[Test]
    public function メニューの操作は画面に出ていなくても開く操作で権限を調べ直す(): void
    {
        $this->menu($this->editor)->call('openFolderSheet', $this->managed->id)->assertForbidden();
        $this->menu($this->editor)->call('openFolderSheet', null, $this->managed->id)->assertForbidden();
        $this->menu($this->viewer)->call('openDefineCreate', false)->assertForbidden();
        // 権限の無いフォルダーのパネルは開けない
        $this->menu($this->viewer)->call('openPermissionModal', 'Folder', $this->other->id, 'Other')->assertSet('showPermissionModal', false);

        $this->menu($this->manager)->call('openFolderSheet', $this->managed->id)->assertSet('showFolderSheet', true)->assertSet('folderSheetId', $this->managed->id);
        $this->menu($this->manager)->call('openFolderSheet', null, $this->managed->id)->assertSet('showFolderSheet', true)->assertSet('folderSheetParentId', $this->managed->id);
    }

    // ── 台帳の枠組みが 0 件のフォルダーの案内（DF-B05） ────────────────

    /** 一覧の形を表に決めて開く（auto は骨組みを出すため、案内まで描かない） */
    private function emptyFolder(User $user)
    {
        $this->actingAs($user);

        return Livewire::test(IndexManager::class, ['folderId' => $this->managed->id, 'shape' => 'table']);
    }

    #[Test]
    public function 枠組みが空のフォルダーは未選択とは別の案内を出し_作れる人にだけ作成のボタンを置く(): void
    {
        $this->emptyFolder($this->manager)
            ->assertSeeHtml('data-ll-empty="no-define"')
            ->assertSee(__('ledger.v2_grid.empty_nodefine_title'))
            ->assertSee(__('ledger.v2_grid.empty_nodefine_body_can'))
            ->assertSee(__('ledger.v2_tree.menu_create_define'))
            ->assertSeeHtml('$wire.openDefineCreate(false)')
            ->assertDontSeeHtml('data-ll-empty="unselected"');
    }

    #[Test]
    public function 枠組みを作れない人には0件の案内の文だけを出し_ボタンは出さない(): void
    {
        $html = $this->emptyFolder($this->viewer)
            ->assertSeeHtml('data-ll-empty="no-define"')
            ->assertSee(__('ledger.v2_grid.empty_nodefine_body_cannot'))
            ->html();

        // 「⋯」メニューの作成と同じ判定。案内にも、メニューにも、作成の入口は出ない。
        $this->assertStringNotContainsString('$wire.openDefineCreate(false)', $html);
        $this->assertStringNotContainsString('data-ll-menu="define-create"', $html);
    }

    #[Test]
    public function 記録が0件の台帳でも_作れる人には新規追加を出す_590(): void
    {
        foreach (['view_ledgers', 'create_ledgers'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $this->managerRole->givePermissionTo(['view_ledgers', 'create_ledgers']);
        $define = LedgerDefine::factory()->create(['folder_id' => $this->managed->id]);
        $this->flush();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->actingAs($this->manager);
        Livewire::test(IndexManager::class, ['defineId' => $define->id, 'shape' => 'table'])
            ->assertSeeHtml('data-ll-empty="no-match"')
            ->assertSeeHtml('data-ll-empty-create')
            ->assertSeeHtml('target="ledgerCreate_'.$define->id.'"');

        // 閲覧だけの人には出さない（帯の「新規追加」と同じ ledgerCreate の判定）。
        $this->actingAs($this->viewer);
        Livewire::test(IndexManager::class, ['defineId' => $define->id, 'shape' => 'table'])
            ->assertDontSeeHtml('data-ll-empty-create');
    }

    #[Test]
    public function 枠組みのあるフォルダーには0件の案内を出さない(): void
    {
        LedgerDefine::factory()->create(['folder_id' => $this->managed->id]);
        $this->flush();

        $this->emptyFolder($this->manager)->assertDontSeeHtml('data-ll-empty="no-define"');
    }

    #[Test]
    public function 枠組みが空のフォルダーでドロワーの開閉が相乗りしても_作成のダイアログは描き直される(): void
    {
        // ドロワーの開閉は skipRender() する。開閉の値が次の往復に相乗りすると、同じ往復で開いたダイアログの描画も止まり、
        // 状態は true なのに中身の空のダイアログが開いていた。開く操作は skipRender を取り消す。
        $component = $this->menu($this->manager)->instance();
        $component->updatedDrawerOpen();
        $this->assertNotFalse(\Livewire\store($component)->get('skipRender', false), '前提: ドロワーの更新は描画を止める');

        $component->openDefineCreate(false);

        $this->assertTrue($component->showDefineCreate);
        $this->assertFalse((bool) \Livewire\store($component)->get('skipRender', false));
    }

    // ── 左のツリーの今いるフォルダの行 ──────────────────────────────

    #[Test]
    public function ツリーの行のメニューは帯のメニューと同じ出し分けで_親の操作を呼ぶ(): void
    {
        $tree = fn (User $u) => (function () use ($u) {
            $this->actingAs($u);

            return Livewire::test(FolderTree::class, ['currentFolderId' => $this->managed->id])->html();
        })();

        $manager = $tree($this->manager);
        foreach (['folder-setting', 'folder-create', 'define-create', 'define-copy'] as $item) {
            $this->assertStringContainsString('data-ll-tree-menu="'.$item.'"', $manager, $item);
        }
        $this->assertStringContainsString('$parent.openFolderSheet('.$this->managed->id.')', $manager);
        $this->assertStringContainsString('$parent.openFolderSheet(null, '.$this->managed->id.')', $manager);
        // アクセスと権限、履歴の 2 つは今までどおり並ぶ
        $this->assertStringContainsString('data-ll-folder-permission', $manager);
        $this->assertStringContainsString('data-ll-folder-activity', $manager);

        // 書き込みの段だけの人には設定と作成は出ない。メニューのボタン自体も無い（機能権限が無いため）
        $editor = $tree($this->editor);
        $this->assertStringNotContainsString('data-ll-tree-menu="folder-setting"', $editor);
        $this->assertStringNotContainsString('data-ll-tree-menu="folder-create"', $editor);

        $viewer = $tree($this->viewer);
        $this->assertStringNotContainsString('data-ll-folder-menu', $viewer);
        $this->assertStringContainsString('data-ll-folder-permission', $viewer);
    }

    // ── 行き先 ────────────────────────────────────────────────

    #[Test]
    public function 一覧の行き先はフラグで新旧に振り分ける(): void
    {
        $t = (string) $this->tenant->getTenantKey();
        $this->assertSame(route('ledgerV2.byFolder', ['tenant' => $t, 'folderId' => 5]), LedgerListUrl::byFolder(5, $t));
        $this->assertSame(route('ledgerV2.byDefine', ['tenant' => $t, 'defineId' => 7]), LedgerListUrl::byDefine(7, $t));
        $this->assertSame(route('ledgerV2.index', ['tenant' => $t]), LedgerListUrl::defineEntry($t));

        config(['ledgerleap.features.ledger_v2' => false]);
        $this->assertSame(route('ledgersByFolderId', ['tenant' => $t, 'folderId' => 5]), LedgerListUrl::byFolder(5, $t));
        $this->assertSame(route('ledgersByDefineId', ['tenant' => $t, 'defineId' => 7]), LedgerListUrl::byDefine(7, $t));
        $this->assertSame(route('ledgerDefine.index', ['tenant' => $t]), LedgerListUrl::defineEntry($t));
    }

    #[Test]
    public function 旧の一覧の_ur_lは_o_nのとき条件ごと新しい一覧へ送る(): void
    {
        $t = (string) $this->tenant->getTenantKey();
        $this->allowTenantAccess($this->tenant);
        $this->actingAs($this->manager);
        $query = ['q' => '点検', 'l' => ['7'], 'sort' => 'updated_at', 'openImportRun' => '3'];

        $this->get(route('ledger.index', ['tenant' => $t] + $query))
            ->assertRedirect(route('ledgerV2.index', ['tenant' => $t] + $query));
        $this->get(route('ledgersByDefineId', ['tenant' => $t, 'defineId' => 7] + ['q' => '点検']))
            ->assertRedirect(route('ledgerV2.byDefine', ['tenant' => $t, 'defineId' => 7, 'q' => '点検']));
        $this->get(route('ledgersByFolderId', ['tenant' => $t, 'folderId' => 5]))
            ->assertRedirect(route('ledgerV2.byFolder', ['tenant' => $t, 'folderId' => 5]));

        // 一度だけの知らせは、転送の後の画面まで残る。
        $this->withSession(['success' => '削除しました', '_flash' => ['new' => ['success'], 'old' => []]])
            ->get(route('ledger.index', ['tenant' => $t]))
            ->assertSessionHas('success', '削除しました');

        config(['ledgerleap.features.ledger_v2' => false]);
        $this->get(route('ledger.index', ['tenant' => $t]))->assertOk();
    }

    #[Test]
    public function 新しい一覧の共有の_ur_lは検索の条件を落とさない(): void
    {
        $t = (string) $this->tenant->getTenantKey();
        $url = app(LedgerShareUrlService::class)->canonicalize(route('ledgerV2.byFolder', [
            'tenant' => $t, 'folderId' => 5, 'q' => '点検', 'status' => 'draft', 'period' => 'this_month', 'mine' => 1, 'unknown' => 'x',
        ]));

        foreach (['q=', 'status=draft', 'period=this_month', 'mine=1'] as $kept) {
            $this->assertStringContainsString($kept, $url);
        }
        $this->assertStringNotContainsString('unknown', $url);
    }

    // ── 変更の問い合わせ先 ────────────────────────────────────────

    /** 母集団を Policy に直接聞いて得る人の ID。作成者と直近の変更者は先の段に出るので外す。 */
    private function policyHolders(Folder|LedgerDefine $subject): array
    {
        $skip = [$subject->creator_id, $subject->modifier_id];

        return User::query()->get()
            ->filter(fn (User $u) => Gate::forUser($u)->allows('update', $subject) && ! in_array($u->id, $skip, true))
            ->pluck('id')->sort()->values()->all();
    }

    private function serviceHolders(array $contacts): array
    {
        return $contacts['holders']->pluck('user.id')->sort()->values()->all();
    }

    #[Test]
    public function フォルダーの母集団は_folder_policy_updateと同じ人になる(): void
    {
        // 管理の段はあるが機能権限 update_folders が無いロール、組織経由で付与された人、別の枝の人を混ぜる
        $noFeature = Role::findOrCreate('x12-no-feature', 'web')->givePermissionTo(['view_folders']);
        RoleFolderPermission::create(['role_id' => $noFeature->id, 'folder_id' => $this->managed->id, 'permission' => 'admin', 'modifier_id' => $this->manager->id]);
        User::factory()->create(['name' => 'NoFeature'])->assignRole($noFeature);

        $org = Organization::factory()->create(['name' => '製造一課']);
        $viaOrg = User::factory()->create(['name' => 'ViaOrg']);
        $viaOrg->organizations()->attach($org);
        $org->assignRole($this->managerRole);

        $elsewhere = User::factory()->create(['name' => 'Elsewhere'])->assignRole($this->managerRole);
        RoleFolderPermission::query()->where('role_id', $this->managerRole->id)->delete();
        RoleFolderPermission::create(['role_id' => $this->managerRole->id, 'folder_id' => $this->other->id, 'permission' => 'admin', 'modifier_id' => $this->manager->id]);
        $this->flush();

        $contacts = app(ChangeContactService::class)->forFolder($this->managed);
        $expected = $this->policyHolders($this->managed);

        // managerRole は Other にだけ付けたので Managed の母集団は空になる（NoFeature は機能権限が無く、除かれる）
        $this->assertSame([], $expected);
        $this->assertSame($expected, $this->serviceHolders($contacts));

        // Managed に戻すと、直接の付与（manager、elsewhere）と組織経由（viaOrg）が入る
        RoleFolderPermission::query()->where('role_id', $this->managerRole->id)->delete();
        RoleFolderPermission::create(['role_id' => $this->managerRole->id, 'folder_id' => $this->managed->id, 'permission' => 'admin', 'modifier_id' => $this->manager->id]);
        $this->flush();

        $contacts = app(ChangeContactService::class)->forFolder($this->managed);
        $expected = $this->policyHolders($this->managed);
        $this->assertEqualsCanonicalizing([$this->manager->id, $viaOrg->id, $elsewhere->id], $expected);
        $this->assertSame($expected, $this->serviceHolders($contacts));
        $via = $contacts['holders']->firstWhere('user.id', $viaOrg->id)->via;
        $this->assertStringContainsString('製造一課', $via, '付与の元の組織を添える');
    }

    #[Test]
    public function 台帳の枠組みの母集団は_ledger_define_policy_updateと同じ人になる(): void
    {
        $define = LedgerDefine::factory()->create(['folder_id' => $this->managed->id, 'creator_id' => $this->viewer->id, 'modifier_id' => $this->viewer->id]);
        $this->flush();

        $contacts = app(ChangeContactService::class)->forLedgerDefine($define);

        $this->assertEqualsCanonicalizing([$this->manager->id, $this->editor->id], $this->policyHolders($define));
        $this->assertSame($this->policyHolders($define), $this->serviceHolders($contacts));
    }

    #[Test]
    public function 並びは作成者_直近の変更者_権限を持つ人の順で_上の段の人は重ねない(): void
    {
        $contacts = app(ChangeContactService::class)->forFolder($this->managed);

        $this->assertSame($this->editor->id, $contacts['creator']->id);
        $this->assertSame($this->viewer->id, $contacts['modifier']->id);
        $this->assertSame([$this->manager->id], $contacts['holders']->pluck('user.id')->all());

        // 作成者が管理の段も持つなら、権限を持つ人の段には重ねない
        $this->managed->forceFill(['creator_id' => $this->manager->id])->saveQuietly();
        $contacts = app(ChangeContactService::class)->forFolder($this->managed->fresh());
        $this->assertSame([], $contacts['holders']->all());
    }

    #[Test]
    public function 権限を持つ人が6人までは検索を出さず_超えたら検索と_ほか_n人_を出す(): void
    {
        $this->actingAs($this->viewer);
        $panel = fn () => Livewire::test(PermissionDisplay::class, ['resourceId' => $this->managed->id, 'resourceType' => 'Folder']);

        $html = $panel()->html();
        $this->assertStringContainsString('data-pd-contacts', $html);
        $this->assertStringNotContainsString('data-pd-contact-search', $html, '1 人なら検索は出ない');
        $this->assertStringContainsString('Mgr Hanako', $html);

        foreach (range(1, 5) as $i) {
            User::factory()->create(['name' => "Extra {$i}"])->assignRole($this->managerRole);
        }
        $this->flush();
        $this->assertStringNotContainsString('data-pd-contact-search', $panel()->html(), '6 人ちょうどなら出さない');

        User::factory()->create(['name' => 'Extra 6'])->assignRole($this->managerRole);
        $this->flush();
        $html = $panel()->html();
        $this->assertStringContainsString('data-pd-contact-search', $html, '6 人を超えたら出す');
        $this->assertStringContainsString('data-pd-contact-more', $html);
        $this->assertStringContainsString(__('ledger.change_contacts.more', ['count' => 4]), $html);
        $this->assertStringContainsString(__('ledger.change_contacts.search'), $html);
    }

    #[Test]
    public function 問い合わせ先の母集団を引く往復は人数に比例しすぎない(): void
    {
        $count = function (): int {
            $this->flush();
            DB::connection()->enableQueryLog();
            DB::connection()->flushQueryLog();
            app(ChangeContactService::class)->forFolder($this->managed->fresh());
            $n = count(DB::connection()->getQueryLog());
            DB::connection()->disableQueryLog();

            return $n;
        };

        $few = $count();
        foreach (range(1, 20) as $i) {
            User::factory()->create()->assignRole($this->managerRole);
        }
        $many = $count();

        fwrite(STDERR, "\n[X12 往復] 権限を持つ人 1 人: {$few} クエリ、21 人: {$many} クエリ（".round(($many - $few) / 20, 1)." 本/人）\n");
        // 機能権限の確認が人ごとに数本走る。Policy を人数分呼ぶより軽いこと、1 人あたりの上限を超えないことを押さえる
        $this->assertLessThanOrEqual($few + 20 * 8, $many);
    }

    // ── アクセスと権限のパネルの識別子 ─────────────────────────────

    #[Test]
    public function パネルの対象の識別子は_locked_で付け替えられない(): void
    {
        $this->actingAs($this->viewer);
        $panel = Livewire::test(PermissionDisplay::class, ['resourceId' => $this->managed->id, 'resourceType' => 'Folder']);

        foreach (['resourceId' => $this->other->id, 'resourceType' => 'LedgerDefine'] as $property => $value) {
            try {
                $panel->set($property, $value);
                $this->fail("{$property} を付け替えられた");
            } catch (CannotUpdateLockedPropertyException) {
                $this->assertTrue(true);
            }
        }
    }

    #[Test]
    public function パネルの継承元フォルダは設定を開けないと名前だけで_開けるとリンクになる(): void
    {
        $define = LedgerDefine::factory()->create(['folder_id' => $this->managed->id]);
        $this->flush();
        $link = '/folders/'.$this->managed->id.'/edit';
        $panel = fn () => Livewire::test(PermissionDisplay::class, ['resourceId' => $define->id, 'resourceType' => 'LedgerDefine']);

        $this->actingAs($this->viewer);
        $viewerHtml = $panel()->html();
        $this->assertStringNotContainsString($link, $viewerHtml, '閲覧だけの人に 403 になるリンクを出さない');

        $this->actingAs($this->manager);
        $managerHtml = $panel()->html();
        $this->assertStringContainsString($link, $managerHtml);
        $this->assertStringNotContainsString('target="', substr($managerHtml, (int) strpos($managerHtml, $link) - 10, 300), '同じタブで開く');
    }

    // ── 第 2 のテナント ───────────────────────────────────────

    #[Test]
    public function 第2のテナントの利用者は別のスペースのフォルダーのシートもパネルも開けない(): void
    {
        $tenantB = Tenant::create(['id' => 'tenant-b-'.uniqid(), 'name' => 'B']);
        $userB = User::factory()->create(['email' => 'other-tenant-x12@example.com'])->assignRole($this->managerRole);
        $tenantB->run(function () use ($userB): void {
            $folderB = Folder::factory()->create(['title' => 'B folder']);
            RoleFolderPermission::create(['role_id' => $this->managerRole->id, 'folder_id' => $folderB->id, 'permission' => 'admin', 'modifier_id' => $userB->id]);
        });
        $this->flush();

        // 第 2 のテナントの文脈で、A の管理対象のフォルダー ID を直接渡す
        tenancy()->initialize($tenantB);
        $this->actingAs($userB);
        Livewire::test(IndexManager::class)
            ->call('openFolderSheet', $this->managed->id)->assertForbidden();
        Livewire::test(IndexManager::class)
            ->call('openFolderSheet', null, $this->managed->id)->assertForbidden();
        Livewire::test(IndexManager::class)
            ->call('openPermissionModal', 'Folder', $this->managed->id, 'Managed')->assertSet('showPermissionModal', false);

        // 問い合わせ先は、他のスペースのフォルダーでは何も返さない
        $this->assertNull(Livewire::test(PermissionDisplay::class, ['resourceId' => $this->managed->id, 'resourceType' => 'Folder'])->instance()->changeContacts);
        tenancy()->end();
    }

    #[Test]
    public function 転送で受け取った完了の知らせを新しい一覧が出す(): void
    {
        $this->actingAs($this->manager);
        session()->flash('success', '削除しました');

        $xjs = Livewire::test(IndexManager::class, ['folderId' => $this->managed->id])->effects['xjs'] ?? [];

        // toast の JSON は日本語を \uXXXX で持つ。
        $this->assertStringContainsString(trim(json_encode('削除しました'), '"'), collect($xjs)->pluck('expression')->implode(''));
    }
}
