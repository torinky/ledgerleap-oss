<?php

namespace Tests\Feature\Livewire\LedgerDefine;

use App\Enums\FolderPermissionType;
use App\Livewire\LedgerDefine\V2\DefineCreate;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\Organization;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ConfidentialityLevelService;
use App\Services\LedgerDefine\DefineCopySourceService;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Illuminate\Support\Facades\Cache;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 台帳定義の作成 v2 の X10（#574）: 作成のあと編集の画面へ移ること、置き場所は書き込めるフォルダーだけ、
 * 既存の台帳をもとに作るときの元の候補の範囲（Q16、Q17）、列の構造だけを写すこと、境界を越えられないこと。
 */
class DefineCreateV2Test extends TestCase
{
    use RefreshDatabaseWithTenant;

    private Folder $writable;

    private Folder $hidden;

    private LedgerDefine $readableSource;

    private LedgerDefine $hiddenSource;

    private Tenant $tenantB;

    private Tenant $tenantC;

    private LedgerDefine $otherPublic;

    private LedgerDefine $otherSecret;

    private LedgerDefine $strangerDefine;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $tenantA = $this->getTenant();
        $creator = User::factory()->create();

        $this->writable = Folder::factory()->create(['tenant_id' => $tenantA->id, 'creator_id' => $creator->id, 'title' => 'Writable']);
        $this->hidden = Folder::factory()->create(['tenant_id' => $tenantA->id, 'creator_id' => $creator->id, 'title' => 'Hidden']);

        $this->readableSource = LedgerDefine::factory()->create([
            'tenant_id' => $tenantA->id,
            'folder_id' => $this->writable->id,
            'title' => 'ReadableSource',
            'create_description' => '点検の前に止める',
            'column_define' => [
                new ColumnDefine((object) ['id' => 0, 'name' => '区分', 'type' => 'select', 'order' => 1, 'required' => true, 'hint' => '秘密のヒント', 'group' => 'G1',
                    'choices' => [
                        ['id' => 'a', 'label' => '良', 'description' => '説明A', 'retired' => false],
                        ['id' => 'b', 'label' => '旧', 'description' => '', 'retired' => true],
                    ]]),
                new ColumnDefine((object) ['id' => 1, 'name' => 'メモ', 'type' => 'text', 'order' => 2, 'hint' => 'ヒント', 'placeholder' => '例: 摩耗', 'disclose_identity' => true]),
            ],
        ]);
        $this->hiddenSource = LedgerDefine::factory()->create([
            'tenant_id' => $tenantA->id,
            'folder_id' => $this->hidden->id,
            'title' => 'HiddenSource',
            'confidentiality_level' => 'secret',
            'create_description' => '極秘の説明',
        ]);

        $this->tenantB = Tenant::create(['id' => 'tenant-b-'.uniqid(), 'name' => 'SpaceB']);
        $this->tenantC = Tenant::create(['id' => 'tenant-c-'.uniqid(), 'name' => 'SpaceC']);
        [$bFolder, $bOther] = $this->tenantB->run(fn () => [
            Folder::factory()->create(['title' => 'B member']),
            Folder::factory()->create(['title' => 'B other']),
        ]);
        $this->otherPublic = $this->tenantB->run(fn () => LedgerDefine::factory()->create(['folder_id' => $bOther->id, 'title' => 'OtherPublic', 'confidentiality_level' => 'public']));
        $this->otherSecret = $this->tenantB->run(fn () => LedgerDefine::factory()->create(['folder_id' => $bOther->id, 'title' => 'OtherSecret', 'confidentiality_level' => 'secret']));
        $this->strangerDefine = $this->tenantC->run(function () {
            $f = Folder::factory()->create(['title' => 'C folder']);

            return LedgerDefine::factory()->create(['folder_id' => $f->id, 'title' => 'StrangerPublic', 'confidentiality_level' => 'public']);
        });

        $this->user = User::factory()->create();
        Permission::findOrCreate('create_ledger_defines', 'web');
        Permission::findOrCreate('view_ledgers', 'web');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $role = Role::findOrCreate('define-creator-x10', 'web')->givePermissionTo(['create_ledger_defines', 'view_ledgers']);
        $this->user->assignRole($role);
        foreach ([$this->writable->id => FolderPermissionType::WRITE, $bFolder->id => FolderPermissionType::READ] as $folderId => $permission) {
            RoleFolderPermission::create(['role_id' => $role->id, 'folder_id' => $folderId, 'permission' => $permission->value, 'modifier_id' => $this->user->id]);
        }
        $userService = app(UserService::class);
        $userService->flushAllUserPermissionsCache();
        $userService->clearFolderPermissionCache();
        app(TenantAccessService::class)->clearAllCache();
        $this->actingAs($this->user);
    }

    private function screen(array $query = [])
    {
        return Livewire::withQueryParams($query + ['folder_id' => $this->writable->id])->test(DefineCreate::class);
    }

    #[Test]
    public function 空の枠から作ると_編集の画面へ移る(): void
    {
        $this->screen()
            ->set('title', 'Fresh')
            ->call('store')
            ->assertHasNoErrors()
            ->assertRedirect();

        $created = LedgerDefine::query()->where('title', 'Fresh')->firstOrFail();
        $this->assertSame($this->writable->id, $created->folder_id);
        $this->assertCount(0, $created->column_define);
    }

    #[Test]
    public function 公開範囲に候補に無い名前を追加して保存でき_候補と同じ名前は候補を選ぶ_p7(): void
    {
        $org = Organization::factory()->create(['name' => '営業部', 'abbreviation' => '営業']);
        Cache::flush();

        $component = $this->screen()
            ->assertSee(__('ledger.confidentiality.scope.placeholder_free'))
            ->assertSeeHtml("llChoicesLayer('addScopeText')")
            ->set('title', 'WithPartner')
            ->set('confidentialityLevel', 'internal')
            ->call('addScopeText', '　協力会社 A 社 ')
            ->call('addScopeText', '協力会社 A 社')
            ->call('addScopeText', '営業')
            ->call('addScopeText', '  ')
            ->assertSet('confidentialityScopes', ['text:協力会社 A 社', 'org:'.$org->id])
            // 追加した名前は選択欄の候補に入る（入らないと選択欄に出ない）
            ->assertSeeHtml('協力会社 A 社');

        $component->call('store')->assertHasNoErrors();

        $created = LedgerDefine::query()->where('title', 'WithPartner')->firstOrFail();
        $this->assertSame(['協力会社 A 社'], $created->confidentiality_scopes['texts']);
        $this->assertSame([$org->id], array_column($created->confidentiality_scopes['org_ids'], 'id'));
        $this->assertSame(['営業', '協力会社 A 社'], ConfidentialityLevelService::scopeLabels($created->confidentiality_scopes));
    }

    #[Test]
    public function フォルダーの選択肢の先頭は翻訳済みの文言で出る(): void
    {
        $this->screen()
            ->assertSee(__('ledger.define_v2.create.folder_pick'))
            ->assertDontSee('ledger.define_v2.create.folder_pick');
        $this->assertNotSame('ledger.define_v2.create.folder_pick', __('ledger.define_v2.create.folder_pick'));
    }

    #[Test]
    public function 書き込めないフォルダーには作れない(): void
    {
        $this->screen()->set('title', 'Nope')->set('parentFolderId', $this->hidden->id)->call('store')->assertHasErrors(['parentFolderId']);

        $this->assertFalse(LedgerDefine::query()->where('title', 'Nope')->exists());
    }

    #[Test]
    public function 候補は同じスペースなら閲覧できない元も出し_説明は閲覧できる元だけに付く(): void
    {
        $candidates = app(DefineCopySourceService::class)->candidates($this->user)->keyBy('title');

        $this->assertTrue($candidates['ReadableSource']['readable']);
        $this->assertSame('点検の前に止める', $candidates['ReadableSource']['description']);
        $this->assertTrue($candidates['ReadableSource']['same_space']);
        $this->assertFalse($candidates['HiddenSource']['readable'], '閲覧の権限が無くても選べる');
        $this->assertNull($candidates['HiddenSource']['description'], '閲覧できない元は説明を伏せる');
        $this->assertSame('secret', $candidates['HiddenSource']['level']);
        $this->assertSame('Hidden', $candidates['HiddenSource']['path']);
    }

    #[Test]
    public function 別のスペースの候補は_全体開示か閲覧できるものだけで_スペース名が付く(): void
    {
        $candidates = app(DefineCopySourceService::class)->candidates($this->user)->keyBy('title');

        $this->assertSame('SpaceB', $candidates['OtherPublic']['space']);
        $this->assertFalse($candidates['OtherPublic']['same_space']);
        $this->assertArrayNotHasKey('OtherSecret', $candidates->all(), '秘密区分が全体開示でなく閲覧もできない元は他のスペースへ届かない');
    }

    #[Test]
    public function 属さないスペースの定義は候補に出ず_i_dを推測しても選べない(): void
    {
        $this->assertArrayNotHasKey('StrangerPublic', app(DefineCopySourceService::class)->candidates($this->user)->keyBy('title')->all());

        $this->screen(['copy' => 1])
            ->call('selectSource', $this->tenantC->getTenantKey().':'.$this->strangerDefine->id)
            ->assertSet('sourceDefineId', null)
            ->assertHasErrors(['sourceDefineId'])
            ->set('title', 'Steal')
            ->call('store')
            ->assertHasErrors(['sourceDefineId']);
        $this->assertFalse(LedgerDefine::query()->where('title', 'Steal')->exists());
    }

    #[Test]
    public function 定義の複製では_権限が無くても見せる印を写さない_確認なしで付かないように(): void
    {
        $this->screen(['copy' => 1])
            ->call('selectSource', $this->readableSource->tenant_id.':'.$this->readableSource->id)
            ->call('store')
            ->assertHasNoErrors();

        $copy = LedgerDefine::query()->where('title', 'ReadableSource（コピー）')->firstOrFail();
        $this->assertFalse($copy->column_define[1]->disclose_identity, '元の印は、複製先で付け直す');
        $this->assertTrue(LedgerDefine::query()->findOrFail($this->readableSource->id)->column_define[1]->disclose_identity, '元は変えない');
        $this->assertSame(0, Activity::query()->where('subject_id', $copy->id)->where('event', 'column_disclosure_enabled')->count());
    }

    #[Test]
    public function 複製の画面は_元で印を付けていた列があるときだけ_写していないと知らせる(): void
    {
        $this->screen(['copy' => 1])
            ->call('selectSource', $this->readableSource->tenant_id.':'.$this->readableSource->id)
            ->assertSee('data-define="create-unmarked"', false)
            ->assertSee('は写していません。作成のあとで、列の編集から付け直せます。');

        $marked = $this->readableSource->column_define->filter(fn ($c) => $c->disclose_identity)->count();
        $this->assertGreaterThan(0, $marked);

        // 印の無い元には出さない
        $columns = $this->readableSource->column_define->map(fn ($c) => tap($c, fn ($c) => $c->disclose_identity = false))->toArray();
        $this->readableSource->update(['column_define' => $columns]);
        $this->screen(['copy' => 1])
            ->call('selectSource', $this->readableSource->tenant_id.':'.$this->readableSource->id)
            ->assertDontSee('data-define="create-unmarked"', false);
    }

    #[Test]
    public function 閲覧できない元からも列の構造だけを写し_説明の類は写さない(): void
    {
        $this->screen(['copy' => 1])
            ->call('selectSource', $this->readableSource->tenant_id.':'.$this->readableSource->id)
            ->assertSet('title', 'ReadableSource（コピー）')
            ->call('store')
            ->assertHasNoErrors()
            ->assertRedirect();

        $copy = LedgerDefine::query()->where('title', 'ReadableSource（コピー）')->firstOrFail();
        $this->assertNotSame($this->readableSource->id, $copy->id);
        $this->assertCount(2, $copy->column_define);
        $select = $copy->column_define[0];
        $this->assertSame('区分', $select->name);
        $this->assertTrue((bool) $select->required);
        $this->assertSame('G1', $select->group);
        $this->assertSame('', $select->hint, 'ヒントは写さない');
        $this->assertSame(['良'], array_column($select->choices, 'label'), '廃止した選択肢は写さない');
        $this->assertSame([''], array_column($select->choices, 'description'), '選択肢の説明は写さない');
        $this->assertSame('', $copy->column_define[1]->placeholder);
        $this->assertNull($copy->create_description, '説明 3 種は写さない');
        $this->assertNull($copy->confidentiality_level, '秘密区分は写さない');

        $log = Activity::query()->where('subject_type', LedgerDefine::class)->where('subject_id', $copy->id)->where('event', 'copied_from')->first();
        $this->assertNotNull($log, '誰がどの様式を写したかを残す');
        $this->assertSame($this->readableSource->id, $log->properties['source_define_id']);
    }

    #[Test]
    public function 閲覧の権限が無い同じスペースの元も_列の構造を写せる(): void
    {
        $this->screen(['copy' => 1])
            ->call('selectSource', $this->hiddenSource->tenant_id.':'.$this->hiddenSource->id)
            ->call('store')
            ->assertHasNoErrors();

        $this->assertTrue(LedgerDefine::query()->where('title', 'HiddenSource（コピー）')->exists());
    }

    #[Test]
    public function 別のスペースの元をもとに作ると_今のスペースに入る(): void
    {
        $this->screen(['copy' => 1])
            ->call('selectSource', $this->tenantB->getTenantKey().':'.$this->otherPublic->id)
            ->call('store')
            ->assertHasNoErrors();

        $copy = LedgerDefine::query()->where('title', 'OtherPublic（コピー）')->firstOrFail();
        $this->assertSame($this->getTenant()->id, $copy->tenant_id);
        $this->assertSame($this->writable->id, $copy->folder_id);
    }

    #[Test]
    public function 台帳の情報から開くと元が決まり_別の台帳にするで外せる(): void
    {
        $this->screen(['source' => $this->readableSource->id])
            ->assertSet('mode', 'copy')
            ->assertSet('sourceFixed', true)
            ->assertSet('sourceDefineId', $this->readableSource->id)
            ->assertSee('ReadableSource の列の構造を写します')
            ->call('clearSource')
            ->assertSet('sourceFixed', false)
            ->assertSet('sourceDefineId', null);
    }

    #[Test]
    public function 元を選ばずに保存すると何も作らない(): void
    {
        $this->screen(['copy' => 1])->set('title', 'NoSource')->call('store')->assertHasErrors(['sourceDefineId']);

        $this->assertFalse(LedgerDefine::query()->where('title', 'NoSource')->exists());
    }

    #[Test]
    public function 識別子の公開プロパティは書き換えられない(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);

        $this->screen(['copy' => 1])->set('sourceDefineId', $this->strangerDefine->id);
    }

    #[Test]
    public function 第2のテナントだけに属する利用者は_このスペースに作れない(): void
    {
        $other = User::factory()->create();
        $role = Role::findOrCreate('define-creator-b', 'web')->givePermissionTo(['create_ledger_defines', 'view_ledgers']);
        $other->assignRole($role);
        $bFolder = $this->tenantB->run(fn () => Folder::factory()->create(['title' => 'B only']));
        RoleFolderPermission::create(['role_id' => $role->id, 'folder_id' => $bFolder->id, 'permission' => FolderPermissionType::WRITE->value, 'modifier_id' => $other->id]);
        app(UserService::class)->flushAllUserPermissionsCache();
        app(UserService::class)->clearFolderPermissionCache();
        app(TenantAccessService::class)->clearAllCache();
        $this->actingAs($other);

        $this->screen()->set('title', 'Cross')->set('parentFolderId', $this->writable->id)->call('store')->assertHasErrors(['parentFolderId']);

        $this->assertFalse(LedgerDefine::query()->where('title', 'Cross')->exists());
    }

    #[Test]
    public function the_dialog_form_closes_by_event_and_keeps_its_opening_state_locked(): void
    {
        $component = Livewire::test(DefineCreate::class, ['modal' => true, 'folderId' => $this->writable->id, 'source' => $this->readableSource->id])
            ->assertSet('modal', true)
            ->assertSet('tenantId', tenant()->getTenantKey())
            ->assertSet('mode', 'copy')
            ->assertSet('sourceFixed', true)
            // ダイアログの「✕」は直接閉じず、入力があれば破棄の確認（tryClose）を通す（H4）
            ->assertSeeHtml('@click="tryClose()"')
            ->assertSeeHtml('ll-form')
            ->assertSeeHtml('data-density=')
            ->call('close')
            ->assertDispatched('close-define-create');

        try {
            $component->set('modal', false);
            $this->fail('modal must be locked');
        } catch (CannotUpdateLockedPropertyException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function the_dialog_does_not_accept_a_source_outside_the_candidates(): void
    {
        // 渡された ID は信用せず、候補の判定を通す。通らない元は固定されない。
        Livewire::test(DefineCreate::class, ['modal' => true, 'folderId' => $this->writable->id, 'source' => 999999])
            ->assertSet('sourceFixed', false)
            ->assertSet('sourceDefineId', null);
    }
    // ── 所属の注記の「フォルダーを作成」（#568 §6 の 9） ──────────────────

    #[Test]
    public function フォルダーを作る権限が無い人には_フォルダーを作成を出さず_開く操作も通さない(): void
    {
        $this->screen()
            ->assertDontSeeHtml('data-define="folder-create"')
            ->call('openFolderSheet')
            ->assertForbidden();
    }

    #[Test]
    public function フォルダーを作る権限のある人は_シートを重ねて開き_作ったフォルダーを所属に入れる(): void
    {
        Permission::findOrCreate('create_folders', 'web');
        Role::findByName('define-creator-x10', 'web')->givePermissionTo('create_folders');
        RoleFolderPermission::where('folder_id', $this->writable->id)->update(['permission' => FolderPermissionType::ADMIN->value]);
        $userService = app(UserService::class);
        $userService->flushAllUserPermissionsCache();
        $userService->clearFolderPermissionCache();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $component = $this->screen()
            ->set('title', '入力は残る')
            ->assertSeeHtml('data-define="folder-create"')
            ->assertSeeHtml('id="folder-sheet-define"')
            ->call('openFolderSheet')
            ->assertSet('showFolderSheet', true)
            ->assertSet('folderSheetParentId', $this->writable->id)
            ->assertSet('title', '入力は残る');

        $created = Folder::factory()->create(['tenant_id' => $this->writable->tenant_id, 'creator_id' => $this->user->id, 'title' => '[KB]新しい置き場']);
        $created->appendToNode($this->writable)->save();
        $userService->clearFolderPermissionCache();

        $component->dispatch('folderSavedAndRefreshList', folderId: $created->id)
            ->assertSet('parentFolderId', $created->id)
            ->assertSet('title', '入力は残る');

        // シートの中で削除すると、所属に削除済みのフォルダーを残さない
        $created->delete();
        $userService->clearFolderPermissionCache();
        $component->dispatch('folderSavedAndRefreshList')->assertSet('parentFolderId', null);

        $component->dispatch('close-folder-sheet')->assertSet('showFolderSheet', false);
    }

    #[Test]
    public function シートを開いていないときの保存の通知では_所属を変えない(): void
    {
        $this->screen()->dispatch('folderSavedAndRefreshList', folderId: $this->hidden->id)->assertSet('parentFolderId', $this->writable->id);
    }
}
