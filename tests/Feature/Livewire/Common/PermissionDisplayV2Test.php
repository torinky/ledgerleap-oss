<?php

namespace Tests\Feature\Livewire\Common;

use App\Enums\FolderPermissionType;
use App\Livewire\Common\V2\PermissionDisplay;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\UserService;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * アクセスと権限 v2（#668）。閲覧のみの人に、読める人全員の名前とメールが届かないこと（CM-P55）、
 * 3 つの呼び出し先（tab、dialog、sheet）で同じ出し分けになること、設定を開く入口が新しいタブであること（CM-P54）。
 */
class PermissionDisplayV2Test extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    private Folder $parent;

    private Folder $folder;

    private LedgerDefine $define;

    private Ledger $ledger;

    private User $reader;

    private User $writer;

    private User $admin;

    private User $bystander;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $names = ['view_folders', 'update_folders', 'view_ledgers', 'view_ledger_defines', 'update_ledger_defines'];
        foreach ($names as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $readRole = Role::findOrCreate('c668-read', 'web')->givePermissionTo(['view_folders', 'view_ledgers']);
        $writeRole = Role::findOrCreate('c668-write', 'web')->givePermissionTo(['view_folders', 'view_ledgers']);
        $adminRole = Role::findOrCreate('c668-admin', 'web')->givePermissionTo($names);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->owner = User::factory()->create(['name' => 'Owner Person', 'email' => 'owner-person@example.test']);
        $this->reader = User::factory()->create(['name' => 'Reader Only', 'email' => 'reader-only@example.test'])->assignRole($readRole);
        $this->writer = User::factory()->create(['name' => 'Writer Person', 'email' => 'writer-person@example.test'])->assignRole($writeRole);
        $this->admin = User::factory()->create(['name' => 'Admin Person', 'email' => 'admin-person@example.test'])->assignRole($adminRole);
        $this->bystander = User::factory()->create(['name' => 'Bystander Reader', 'email' => 'bystander-reader@example.test'])->assignRole($readRole);

        $this->parent = tap(Folder::make(['title' => 'P668', 'tenant_id' => $this->tenant->id, 'creator_id' => $this->owner->id, 'modifier_id' => $this->owner->id]))->saveAsRoot();
        $this->folder = Folder::make(['title' => 'F668', 'tenant_id' => $this->tenant->id, 'creator_id' => $this->owner->id, 'modifier_id' => $this->owner->id]);
        $this->folder->appendToNode($this->parent)->save();

        foreach ([[$readRole, FolderPermissionType::READ], [$writeRole, FolderPermissionType::WRITE], [$adminRole, FolderPermissionType::ADMIN]] as [$role, $level]) {
            RoleFolderPermission::create(['role_id' => $role->id, 'folder_id' => $this->folder->id, 'permission' => $level->value, 'modifier_id' => $this->owner->id]);
        }

        // 管理の人は親フォルダーの設定も開ける（親の行に入口が出る）
        RoleFolderPermission::create(['role_id' => $adminRole->id, 'folder_id' => $this->parent->id, 'permission' => FolderPermissionType::ADMIN->value, 'modifier_id' => $this->owner->id]);

        $this->define = LedgerDefine::factory()->create(['folder_id' => $this->folder->id, 'creator_id' => $this->owner->id, 'modifier_id' => $this->owner->id]);
        $this->ledger = Ledger::factory()->create(['ledger_define_id' => $this->define->id, 'creator_id' => $this->owner->id, 'modifier_id' => $this->owner->id]);

        app(UserService::class)->flushAllUserPermissionsCache();
        app(UserService::class)->clearFolderPermissionCache();
    }

    protected function getTablesToTruncate(): array
    {
        return ['folders', 'ledger_defines'];
    }

    /** @return list<array{0: string, 1: int, 2: string}> */
    private function surfaces(): array
    {
        return [
            ['Ledger', $this->ledger->id, 'tab'],
            ['LedgerDefine', $this->define->id, 'dialog'],
            ['Folder', $this->folder->id, 'sheet'],
        ];
    }

    private function open(User $user, string $type, int $id, string $surface)
    {
        $this->actingAs($user);

        return Livewire::test(PermissionDisplay::class, ['resourceId' => $id, 'resourceType' => $type, 'surface' => $surface]);
    }

    #[Test]
    public function 閲覧のみの人には_全員の名前とメールが_どの呼び出し先でも届かない(): void
    {
        foreach ($this->surfaces() as [$type, $id, $surface]) {
            $c = $this->open($this->reader, $type, $id, $surface);

            // 見えるのは情報オーナーだけ。一覧の案内の 1 文が出る。
            // フォルダーの設定の中では、フォルダーを作っただけの人は出さない（管理か書き込みを持っていれば出る）
            $type === 'Folder' ? $c->assertDontSee('Owner Person') : $c->assertSee('Owner Person');
            $c->assertSee(__('ledger.access_v2.list_note'))
                ->assertDontSee('bystander-reader@example.test')
                ->assertDontSee('Bystander Reader')
                // 書き込みの人は情報オーナー（フォルダーの管理の枠）として出る。読める人の一覧のデータとは別
                ->assertDontSee('reader-only@example.test')
                ->assertDontSee('data-ll-access-list-toggle', false);

            // 手で開く印を付けても、データは渡らない（畳むのは見た目だけ）
            $c->set('showList', true)->assertDontSee('bystander-reader@example.test')->assertDontSee('data-ll-access-users', false);
            $this->assertCount(0, $c->instance()->getAccessUsersProperty());
            $this->assertCount(0, $c->instance()->getAccessRolesProperty());
            $this->assertCount(0, $c->instance()->getAccessOrganizationsProperty());
            $this->assertStringNotContainsString('bystander-reader@example.test', json_encode($c->snapshot));
            $this->assertFalse($c->instance()->listVisible());
        }
    }

    #[Test]
    public function 書き込みの人には_畳んだ一覧が出て_開くと全員が見える(): void
    {
        foreach ($this->surfaces() as [$type, $id, $surface]) {
            $c = $this->open($this->writer, $type, $id, $surface);
            $c->assertSee('data-ll-access-list-toggle', false)
                ->assertDontSee('bystander-reader@example.test')
                ->assertDontSee(__('ledger.access_v2.list_note'));

            $c->call('toggleList')->assertSee('bystander-reader@example.test')->assertSee('Bystander Reader');
        }
    }

    #[Test]
    public function 設定を開く入口は_フォルダーを変えられる人にだけ出て_新しいタブで開く(): void
    {
        // 権限を書き換えるのは管理画面のロールの権限の欄だけ。フォルダーの設定（folder.edit）は読むだけなので、そこへは送らない
        $href = route('filament.admin.resources.folders.edit', ['tenant' => $this->tenant->id, 'record' => $this->parent->id, 'relation' => '2']);

        // 管理の人: 親フォルダーの権限は、管理画面を新しいタブで開くリンク（CM-P54。開いているフォームを離れない）
        $html = $this->open($this->admin, 'Folder', $this->folder->id, 'dialog')->html();
        $this->assertStringContainsString('data-ll-access-open', $html);
        $this->assertMatchesRegularExpression('/<a [^>]*target="_blank"[^>]*data-ll-access-open|<a [^>]*data-ll-access-open[^>]*target="_blank"/', $html);
        $this->assertStringContainsString('href="'.e($href).'"', $html);
        $this->assertStringNotContainsString('href="'.route('folder.edit', ['tenant' => $this->tenant->id, 'folder' => $this->parent->id]).'"', $html);

        // 閲覧のみと書き込みの人: 入口も、設定を開けない理由の 1 行も出ない（頼む先は、上の情報オーナーに出ている）
        foreach ([$this->reader, $this->writer] as $user) {
            $this->open($user, 'Folder', $this->folder->id, 'dialog')
                ->assertDontSee('data-ll-access-open', false)
                ->assertDontSee(__('ledger.access_v2.open_blocked'))
                ->assertSee(__('ledger.access_v2.owner_title'));
        }

        $this->assertStringNotContainsString('wire:click="openFolder', $html);
    }

    #[Test]
    public function フォルダーの設定のシートの中では_いま開いている設定にボタンを出さない(): void
    {
        $sheet = $this->open($this->admin, 'Folder', $this->folder->id, 'sheet');
        $sheet->assertSee(__('ledger.access_v2.place_here'));
        $this->assertSame(1, substr_count($sheet->html(), 'data-ll-access-here'));
        // 親の行だけが入口を持つ
        $this->assertSame(1, substr_count($sheet->html(), 'data-ll-access-open'));

        $dialog = $this->open($this->admin, 'Folder', $this->folder->id, 'dialog');
        $dialog->assertDontSee('data-ll-access-here', false);
        $this->assertSame(2, substr_count($dialog->html(), 'data-ll-access-open'));
    }

    #[Test]
    public function 対象を読めない人には開かせない(): void
    {
        $stranger = User::factory()->create();
        $this->actingAs($stranger);

        Livewire::test(PermissionDisplay::class, ['resourceId' => $this->folder->id, 'resourceType' => 'Folder'])->assertStatus(403);
    }

    #[Test]
    public function 読める範囲の数は_閲覧のみの人にも出る(): void
    {
        $c = $this->open($this->reader, 'Folder', $this->folder->id, 'tab');
        $count = $c->instance()->reach()['users'];

        $this->assertGreaterThanOrEqual(4, $count);
        $c->assertSee(__('ledger.access_v2.reach_users_unit'))->assertSee((string) $count);
    }

    /** 管理の人を 25 人足す。名前は Many Admin 01 から 25（メールは many-admin-01@example.test）。 */
    private function addManyAdmins(int $count = 25): void
    {
        $adminRole = Role::findByName('c668-admin', 'web');
        foreach (range(1, $count) as $i) {
            $n = str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            User::factory()->create(['name' => 'Many Admin '.$n, 'email' => 'many-admin-'.$n.'@example.test'])->assignRole($adminRole);
        }
        app(UserService::class)->flushAllUserPermissionsCache();
    }

    private function holderRows(string $html): int
    {
        return substr_count($html, 'data-ll-person');
    }

    #[Test]
    public function 管理の人が多いときは_最初の描画に1ページぶんだけ入れ_つづきを読むと増える(): void
    {
        $this->addManyAdmins();

        $c = $this->open($this->reader, 'Folder', $this->folder->id, 'tab');
        $holders = collect($c->instance()->owners()['units'])->firstWhere('unit', 'folder')['holders'];
        $total = count($holders);
        $this->assertGreaterThan(25, $total);

        // 最初の描画: 1 ページ（10 人）だけ。11 人目以降の名前もメールも HTML に無い。人数の札は全員の数のまま。つづきの目印がある
        $html = $c->html();
        $this->assertSame(PermissionDisplay::HOLDER_PAGE, substr_count($html, 'data-ll-person>'));
        foreach ($holders->slice(PermissionDisplay::HOLDER_PAGE) as $h) {
            $this->assertStringNotContainsString($h->user->email, $html);
        }
        $this->assertStringContainsString('font-mono tabular-nums">'.$total.'</span>', $html);
        $this->assertStringContainsString('data-ll-holder-sentinel', $html);
        $this->assertStringNotContainsString(__('ledger.access_v2.holder_more', ['count' => 1]), $html);

        // つづきを読む: 次の 1 ページ。最後まで読むと目印が消え、全員が出る
        $c->call('loadMoreHolders');
        $this->assertSame(2 * PermissionDisplay::HOLDER_PAGE, substr_count($c->html(), 'data-ll-person>'));
        $c->call('loadMoreHolders')->call('loadMoreHolders');
        $html = $c->html();
        $this->assertSame($total, substr_count($html, 'data-ll-person>'));
        $this->assertStringNotContainsString('data-ll-holder-sentinel', $html);
        foreach ($holders as $h) {
            $this->assertStringContainsString($h->user->email, $html);
        }
    }

    #[Test]
    public function 検索の語は_サーバーで絞り_1ページ目から描き直す_0件の文も出る(): void
    {
        $this->addManyAdmins();
        $c = $this->open($this->reader, 'Folder', $this->folder->id, 'tab');
        $total = count(collect($c->instance()->owners()['units'])->firstWhere('unit', 'folder')['holders']);
        $c->call('loadMoreHolders')->call('loadMoreHolders');

        $c->set('holderQuery', 'many admin 2');   // 20 から 25 の 6 人
        $html = $c->html();
        $this->assertSame(6, substr_count($html, 'data-ll-person>'));
        $this->assertStringContainsString('many-admin-25@example.test', $html);
        $this->assertStringNotContainsString('many-admin-01@example.test', $html);
        $this->assertStringContainsString(__('ledger.access_v2.holder_showing', ['total' => $total, 'matched' => 6]), $html);
        $this->assertSame(PermissionDisplay::HOLDER_PAGE, $c->instance()->holderLimit);

        // 語を替えると、前に読んだぶんは持ち越さない。ロール名でも絞れる
        $c->set('holderQuery', 'c668-admin');
        $this->assertSame(PermissionDisplay::HOLDER_PAGE, substr_count($c->html(), 'data-ll-person>'));

        $c->set('holderQuery', 'まったく当たらない語');
        $html = $c->html();
        $this->assertSame(0, substr_count($html, 'data-ll-person>'));
        $this->assertStringContainsString('data-ll-holder-none', $html);
        $this->assertStringContainsString('data-ll-holder-search', $html);   // 絞り込みの欄は消えない

        $c->set('holderQuery', '')->assertDontSee(__('ledger.access_v2.holder_showing', ['total' => $total, 'matched' => 6]));
    }

    #[Test]
    public function 読み込み中の表現は_遅れを付けて_読み上げの印と一緒に出る(): void
    {
        $this->addManyAdmins();
        $html = $this->open($this->reader, 'Folder', $this->folder->id, 'tab')->html();

        // 長くかかったときだけ出す（delay）。枠は読み込み中に aria-busy を立てる
        $this->assertStringContainsString('wire:loading.attr.delay.longer="aria-busy"', $html);
        $this->assertStringContainsString('wire:loading.class.delay.longer="opacity-50"', $html);
        // 検索中は、欄の下端に細い線を出す。回る印は出さない
        $this->assertMatchesRegularExpression('/class="ll-busybar"[^>]*wire:loading\.delay\.longer\.block[^>]*wire:target="holderQuery"/', $html);
        $this->assertStringNotContainsString('loading-spinner', $html);
        // 次のページの読み込み中は、人の行と同じ形の骨組み 2 行。最初は隠れている。見える「読み込み中」の文字は無く、読み上げ用の文だけある
        $this->assertMatchesRegularExpression('/class="hidden"[^>]*wire:loading\.delay\.longer\.block[^>]*wire:target="loadMoreHolders"/', $html);
        $this->assertSame(2, substr_count($html, 'class="ll-person" aria-hidden="true"'));
        $this->assertMatchesRegularExpression('/class="sr-only" role="status">'.preg_quote(__('ledger.access_v2.holder_loading'), '/').'</', $html);
    }

    #[Test]
    public function 検索の語は_メールアドレスの一部にも当たる(): void
    {
        $this->addManyAdmins();
        $c = $this->open($this->reader, 'Folder', $this->folder->id, 'tab');

        // 名前にもロール名にも無い語（メールの一部）で当たる
        $c->set('holderQuery', 'many-admin-07@');
        $html = $c->html();
        $this->assertSame(1, substr_count($html, 'data-ll-person>'));
        $this->assertStringContainsString('many-admin-07@example.test', $html);

        // 出してよい人（変更の権限を持つ人）の中だけで探す。読むだけの人のメールには当たらない
        $c->set('holderQuery', 'reader-only@');
        $this->assertSame(0, substr_count($c->html(), 'data-ll-person>'));
        $this->assertStringNotContainsString('reader-only@example.test', $c->html());
    }

    #[Test]
    public function つづきの読み込みと絞り込みは_閲覧のみの人に_読める人の一覧を渡さない(): void
    {
        $this->addManyAdmins();
        $readRole = Role::findByName('c668-read', 'web');
        User::factory()->create(['name' => 'Another Reader', 'email' => 'another-reader@example.test'])->assignRole($readRole);
        app(UserService::class)->flushAllUserPermissionsCache();

        foreach ($this->surfaces() as [$type, $id, $surface]) {
            $c = $this->open($this->reader, $type, $id, $surface)
                ->call('loadMoreHolders')->call('loadMoreHolders')->call('loadMoreHolders')
                ->set('holderQuery', 'another')   // 読む人の名前で探しても、情報オーナーの中には当たらない
                ->set('showList', true);

            $c->assertDontSee('another-reader@example.test')->assertDontSee('bystander-reader@example.test');
            $this->assertCount(0, $c->instance()->getAccessUsersProperty());
            $this->assertStringNotContainsString('another-reader@example.test', json_encode($c->snapshot));
            $this->assertFalse($c->instance()->listVisible());

            // 全員を読み込んでも、出るのは情報オーナー（変更の権限を持つ人）だけ。読むだけの人は出ない
            $c->set('holderQuery', '')->call('loadMoreHolders')->call('loadMoreHolders')->call('loadMoreHolders');
            $c->assertDontSee('another-reader@example.test')->assertDontSee('bystander-reader@example.test')->assertDontSee('reader-only@example.test');
        }
    }

    #[Test]
    public function 読み込む人数は_クライアントから書き換えられない(): void
    {
        $this->addManyAdmins();

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $this->open($this->reader, 'Folder', $this->folder->id, 'tab')->set('holderLimit', 9999);
    }

    #[Test]
    public function 人数が多い一覧は_ページで区切り_件数と範囲を出す(): void
    {
        $readRole = Role::findByName('c668-read', 'web');
        foreach (range(1, 40) as $i) {
            User::factory()->create(['name' => 'Many Reader '.$i])->assignRole($readRole);
        }
        app(UserService::class)->flushAllUserPermissionsCache();

        $c = $this->open($this->writer, 'Folder', $this->folder->id, 'tab')->call('toggleList');

        $this->assertGreaterThan(30, $c->instance()->getAccessUsersProperty()->total());
        $c->assertSee(__('ledger.access_v2.page_of', ['page' => 1, 'pages' => $c->instance()->getAccessUsersProperty()->lastPage()]));
    }

    #[Test]
    public function モックと同じ部位の名前が_実画面に付く(): void
    {
        $html = $this->open($this->writer, 'Folder', $this->folder->id, 'tab')->html();

        foreach (['アクセス: 部品の枠', 'アクセス: 情報オーナー', 'アクセス: 聞く順'] as $part) {
            $this->assertStringContainsString('data-m="'.$part.'"', $html, $part);
        }
    }

    #[Test]
    public function フォルダーの設定では_作った人を情報オーナーに出さず_書き込みの人は札つきで出る(): void
    {
        $c = $this->open($this->writer, 'Folder', $this->folder->id, 'sheet');
        $c->assertDontSee('Owner Person')
            ->assertSee('Writer Person')
            ->assertSee('Admin Person');

        $units = $c->instance()->owners()['units'];
        $holders = collect($units)->firstWhere('unit', 'folder')['holders'];
        $this->assertSame(FolderPermissionType::WRITE, $holders->firstWhere('user.id', $this->writer->id)->level);
        $this->assertSame(FolderPermissionType::ADMIN, $holders->firstWhere('user.id', $this->admin->id)->level);
    }

    #[Test]
    public function 情報オーナーの並びは_管理を先に書き込みを後に_同じ権限の中は名前順_システム管理者を最後に_内部名は日本語の役割名で出す(): void
    {
        $superRole = Role::findOrCreate(Role::SUPER_ADMIN, 'web');
        $super = User::factory()->create(['name' => 'super_admin', 'email' => 'super-admin-c668@example.test'])->assignRole($superRole);
        $super->assignRole(Role::findOrCreate('c668-admin', 'web'));
        $early = User::factory()->create(['name' => 'Aaa First', 'email' => 'aaa-first@example.test'])->assignRole('c668-write');
        app(UserService::class)->flushAllUserPermissionsCache();
        app(UserService::class)->clearFolderPermissionCache();

        $holders = collect($this->open($this->writer, 'Folder', $this->folder->id, 'sheet')->instance()->owners()['units'])
            ->firstWhere('unit', 'folder')['holders'];

        $names = $holders->pluck('user.name')->all();
        $this->assertSame('super_admin', end($names), 'システム管理者は最後');
        $this->assertSame(['Admin Person', 'Aaa First', 'Writer Person'], array_slice($names, 0, 3), '管理を先に、書き込みは名前順で後に');

        $html = $this->open($this->writer, 'Folder', $this->folder->id, 'sheet')->html();
        $this->assertStringContainsString(__('ledger.owner.role_system'), $html);
        $this->assertStringNotContainsString('>super_admin<', $html, '役割の内部名を人名として出さない');
    }

    #[Test]
    public function あなたの権限は_持っている権限のうち一番上の1つだけを出す(): void
    {
        $html = $this->open($this->admin, 'Folder', $this->folder->id, 'tab')->html();
        preg_match('/data-ll-access-yours.*?<\/p>/s', $html, $m);
        $this->assertNotEmpty($m);
        $this->assertSame(1, substr_count($m[0], 'badge ll-tag'), '札は 1 つだけ');
        $this->assertStringContainsString(FolderPermissionType::ADMIN->getLabel(), $m[0]);
    }

    private function markDefine(LedgerDefine $define, string $columnName): void
    {
        $define->update(['column_define' => [
            new ColumnDefine((object) ['id' => 0, 'name' => $columnName, 'type' => 'text', 'order' => 1, 'disclose_identity' => true]),
            new ColumnDefine((object) ['id' => 1, 'name' => '印なしの列', 'type' => 'text', 'order' => 2]),
        ]]);
    }

    #[Test]
    public function 印の一覧は_フォルダーを管理する人にだけ_配下の定義の分まで出る(): void
    {
        $this->markDefine($this->define, '識別の列ABC');
        $child = Folder::make(['title' => 'Child668', 'tenant_id' => $this->tenant->id, 'creator_id' => $this->owner->id, 'modifier_id' => $this->owner->id]);
        $child->appendToNode($this->folder)->save();
        $childDefine = LedgerDefine::factory()->create(['folder_id' => $child->id, 'creator_id' => $this->owner->id, 'modifier_id' => $this->owner->id]);
        $this->markDefine($childDefine, '配下の列XYZ');
        // 親フォルダーの別の定義は、この断面の外
        $outside = LedgerDefine::factory()->create(['folder_id' => $this->parent->id, 'creator_id' => $this->owner->id, 'modifier_id' => $this->owner->id]);
        $this->markDefine($outside, '外の列QQQ');

        $html = $this->open($this->admin, 'Folder', $this->folder->id, 'sheet')->html();

        $this->assertStringContainsString('data-ll-access-marks', $html);
        $this->assertStringContainsString('識別の列ABC', $html);
        $this->assertStringContainsString('配下の列XYZ', $html);
        $this->assertStringNotContainsString('外の列QQQ', $html);
        $this->assertStringNotContainsString('印なしの列', $html);
    }

    #[Test]
    public function 印の一覧は_書き込みと閲覧のみの人には_描かれず_データも届かない(): void
    {
        $this->markDefine($this->define, '識別の列ABC');

        foreach ([$this->writer, $this->reader] as $user) {
            $c = $this->open($user, 'Folder', $this->folder->id, 'sheet');
            $this->assertStringNotContainsString('data-ll-access-marks', $c->html());
            $this->assertStringNotContainsString('識別の列ABC', $c->html());
            $this->assertCount(0, $c->instance()->disclosureMarks);
        }
    }

    #[Test]
    public function 印の一覧は_記録と台帳の断面には出さない(): void
    {
        $this->markDefine($this->define, '識別の列ABC');

        foreach ([['Ledger', $this->ledger->id, 'tab'], ['LedgerDefine', $this->define->id, 'dialog']] as [$type, $id, $surface]) {
            $this->assertStringNotContainsString('識別の列ABC', $this->open($this->admin, $type, $id, $surface)->html());
        }
    }

    #[Test]
    public function 印が無いときは_空の文を出す(): void
    {
        $this->open($this->admin, 'Folder', $this->folder->id, 'sheet')->assertSee(__('ledger.access_v2.marks_empty'));
    }
}
