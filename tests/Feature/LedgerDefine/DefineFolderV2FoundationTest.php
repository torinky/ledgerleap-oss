<?php

namespace Tests\Feature\LedgerDefine;

use App\Enums\FolderPermissionType;
use App\Jobs\Ledger\ArchiveLedgersForDefineJob;
use App\Livewire\Folder\FolderForm;
use App\Livewire\Folder\V2\FolderFormV2;
use App\Livewire\Ledger\V2\ViewSettingsMenu;
use App\Livewire\LedgerDefine\Create;
use App\Livewire\LedgerDefine\ModifyColumn;
use App\Livewire\LedgerDefine\V2\DefineCreate;
use App\Livewire\LedgerDefine\V2\DefineEdit;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\Folder\FolderTreeDataService;
use App\Services\UserService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\GrantsLedgerDefineEdit;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 台帳定義とフォルダ v2（#542 X4）の土台。
 * 1. フラグ ledger_v2 で、同じ URL に旧と新の画面を出し分ける。
 * 2. 同じ入力から、旧と新が同じ column_define と活動履歴を作る。
 * 3. 第 2 のテナントの利用者は、新の画面でも境界を越えられない。
 */
class DefineFolderV2FoundationTest extends TestCase
{
    use GrantsLedgerDefineEdit;
    use RefreshDatabaseWithTenant;

    private Folder $folder;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $tenant = $this->getTenant();
        $this->folder = Folder::factory()->create(['tenant_id' => $tenant->id, 'creator_id' => User::factory()->create()->id]);

        foreach (['view_ledger_defines', 'create_ledger_defines', 'update_ledger_defines', 'create_folders', 'update_folders'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $this->editor = User::factory()->create();
        $this->grantLedgerDefineEdit($this->editor, $this->folder);
        $this->editor->givePermissionTo(['view_ledger_defines', 'create_ledger_defines', 'create_folders', 'update_folders']);
        // フォルダの作成と編集は、置き場所の管理の段を要る。書き込みの段（定義の編集）を含む上位の段に上げる。
        RoleFolderPermission::query()->where('folder_id', $this->folder->id)->update(['permission' => FolderPermissionType::ADMIN->value]);
        app(UserService::class)->flushAllUserPermissionsCache();
        app(UserService::class)->clearFolderPermissionCache();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function makeDefine(string $title = 'D'): LedgerDefine
    {
        return LedgerDefine::factory()->create([
            'tenant_id' => $this->getTenant()->id,
            'folder_id' => $this->folder->id,
            'title' => $title,
            'modifier_id' => $this->editor->id,
            'column_define' => [
                new ColumnDefine((object) ['id' => 0, 'name' => 'A', 'type' => 'text', 'order' => 1, 'group' => 'G1']),
                new ColumnDefine((object) ['id' => 1, 'name' => 'B', 'type' => 'text', 'order' => 2, 'group' => 'G1']),
                new ColumnDefine((object) ['id' => 2, 'name' => 'C', 'type' => 'text', 'order' => 3, 'group' => 'G2']),
            ],
        ]);
    }

    private function url(string $path): string
    {
        return '/'.$this->getTenant()->id.$path;
    }

    // ── 台帳の削除（X13 DF-A08）、木の台帳の並び（DF-B09）、表示の設定（DF-H08）──

    #[Test]
    public function 削除の権限がある利用者にだけ_台帳を削除する_を出し_件数を数えて削除する(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $define = $this->makeDefine('削除する台帳');

        // 権限が無い編集者には、メニューも件数も削除も出ない
        Livewire::actingAs($this->editor)->test(DefineEdit::class, ['ledgerDefineId' => $define->id])
            ->assertDontSeeHtml('data-define="delete-open"')
            ->call('countLedgers')->assertForbidden();
        Livewire::actingAs($this->editor)->test(DefineEdit::class, ['ledgerDefineId' => $define->id])
            ->call('deleteDefine')->assertForbidden();
        $this->assertNotSoftDeleted('ledger_defines', ['id' => $define->id]);

        Permission::findOrCreate('delete_ledger_defines', 'web');
        $this->editor->givePermissionTo('delete_ledger_defines');
        app(UserService::class)->flushAllUserPermissionsCache();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Queue::fake();
        Livewire::actingAs($this->editor)->test(DefineEdit::class, ['ledgerDefineId' => $define->id])
            ->assertSeeHtml('data-define="delete-open"')
            ->assertSeeHtml('data-define="delete-ok"')
            ->call('countLedgers')->assertOk()
            ->call('deleteDefine')->assertRedirect();

        $this->assertSoftDeleted('ledger_defines', ['id' => $define->id]);
        Queue::assertPushed(ArchiveLedgersForDefineJob::class);
    }

    #[Test]
    public function 新しい一覧の木は台帳を題の昇順に並べる(): void
    {
        $this->makeDefine('ウ');
        $this->makeDefine('ア');
        $this->makeDefine('イ');

        tenancy()->initialize($this->getTenant());
        $titles = app(FolderTreeDataService::class)->loadFolders()
            ->flatMap(fn ($root) => collect([$root])->merge($root->descendants))
            ->first(fn ($f) => $f->id === $this->folder->id)
            ->ledgerDefines->pluck('title')->all();

        $this->assertSame(['ア', 'イ', 'ウ'], $titles);
    }

    #[Test]
    public function 定義とフォルダの単独画面の利用者メニューに_表示の設定の2項目を出す(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $define = $this->makeDefine();

        $this->actingAs($this->editor)->get($this->url('/ledgerDefine/edit/'.$define->id))
            ->assertOk()->assertSeeLivewire(ViewSettingsMenu::class)
            ->assertSee(__('ledger.view_options.density'))->assertSee(__('ledger.view_options.text_size'))
            ->assertDontSee(__('ledger.per_page'))
            ->assertSee(__('ledger.view_options.menu_title_screen'))
            ->assertDontSee(__('ledger.view_options.menu_title'));

        Livewire::actingAs($this->editor)->test(ViewSettingsMenu::class)
            ->set('density', 'glove')->assertDispatched('ll-view-prefs', density: 'glove', text: 'standard')
            ->set('density', 'bogus')->assertSet('density', 'standard');
    }

    // ── 出し分け ──────────────────────────────────────────────

    #[Test]
    public function フラグが切れていると定義の編集は旧の部品を出す(): void
    {
        config(['ledgerleap.features.ledger_v2' => false]);
        $define = $this->makeDefine();

        $this->actingAs($this->editor)->get($this->url('/ledgerDefine/edit/'.$define->id))
            ->assertOk()->assertSeeLivewire(ModifyColumn::class)->assertDontSeeLivewire(DefineEdit::class);
    }

    #[Test]
    public function フラグが入っていると同じ_ur_lで定義の編集は新の部品を出す(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $define = $this->makeDefine();

        $this->actingAs($this->editor)->get($this->url('/ledgerDefine/edit/'.$define->id))
            ->assertOk()->assertSeeLivewire(DefineEdit::class)->assertDontSeeLivewire(ModifyColumn::class)
            ->assertSee(__('ledger.define_v2.edit.save'))
            ->assertSee('id="ll-topbar"', false);
    }

    #[Test]
    public function 定義の作成は両方の_ur_lでフラグに従って出し分ける(): void
    {
        foreach ([$this->url('/ledgerDefine/create'), $this->url('/ledgerDefine/create/folder/'.$this->folder->id)] as $url) {
            config(['ledgerleap.features.ledger_v2' => false]);
            $this->actingAs($this->editor)->get($url)->assertOk()->assertSeeLivewire(Create::class)->assertDontSeeLivewire(DefineCreate::class);

            config(['ledgerleap.features.ledger_v2' => true]);
            $this->actingAs($this->editor)->get($url)->assertOk()->assertSeeLivewire(DefineCreate::class);
        }
    }

    #[Test]
    public function フォルダの作成と編集もフラグに従って出し分ける(): void
    {
        foreach ([$this->url('/folders/create'), $this->url('/folders/create/'.$this->folder->id), $this->url('/folders/'.$this->folder->id.'/edit')] as $url) {
            config(['ledgerleap.features.ledger_v2' => false]);
            $this->actingAs($this->editor)->get($url)->assertOk()->assertSeeLivewire(FolderForm::class)->assertDontSeeLivewire(FolderFormV2::class);

            config(['ledgerleap.features.ledger_v2' => true]);
            $this->actingAs($this->editor)->get($url)->assertOk()->assertSeeLivewire(FolderFormV2::class);
        }
    }

    // ── 同値 ──────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function saveAndCollect(string $component, LedgerDefine $define): array
    {
        Livewire::test($component, ['ledgerDefineId' => $define->id])
            ->set('columns.2.order', 1)->set('columns.0.order', 2)->set('columns.1.order', 3)
            ->set('columns.1.group', 'G9')->set('columns.0.name', 'A2')->set('columns.0.required', true)
            ->call('save');

        $fresh = $define->fresh();
        $log = Activity::query()->where('subject_type', LedgerDefine::class)->where('subject_id', $define->id)->latest('id')->first();

        return [
            'column_define' => json_encode($fresh->column_define),
            'version' => $fresh->version,
            'event' => $log?->event,
            'log_name' => $log?->log_name,
            'causer_id' => $log?->causer_id,
            'changes' => $log?->attribute_changes?->toArray(),
        ];
    }

    #[Test]
    public function 同じ入力から旧と新が同じcolumn_defineと活動履歴を作る(): void
    {
        $this->actingAs($this->editor);
        $old = $this->saveAndCollect(ModifyColumn::class, $this->makeDefine('OLD'));
        $new = $this->saveAndCollect(DefineEdit::class, $this->makeDefine('NEW'));

        $this->assertNotNull($old['event'], '旧の保存が活動履歴を残していること');
        $this->assertStringContainsString('"A2"', $new['column_define']);
        $this->assertStringContainsString('G9', $new['column_define']);
        $this->assertSame($old['column_define'], $new['column_define']);
        $this->assertSame($old['version'], $new['version']);
        $this->assertSame($old['event'], $new['event']);
        $this->assertSame($old['log_name'], $new['log_name']);
        $this->assertSame($old['causer_id'], $new['causer_id']);
        $this->assertSame($old['changes'], $new['changes']);
    }

    #[Test]
    public function 新の保存は旧と同じ権限の判定を通る(): void
    {
        $define = $this->makeDefine();
        $this->actingAs(User::factory()->create());

        Livewire::test(DefineEdit::class, ['ledgerDefineId' => $define->id])->assertForbidden();
    }

    // ── 境界 ──────────────────────────────────────────────────

    #[Test]
    public function 第2のテナントの利用者は新の画面でも他のテナントの定義とフォルダに届かない(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $define = $this->makeDefine('A-ONLY');
        $tenantA = $this->getTenant();
        $tenantB = Tenant::create(['id' => 'tenant-b-'.uniqid(), 'name' => 'B']);

        $roleB = Role::findOrCreate('tenant-b-admin', 'web')->givePermissionTo(['view_ledger_defines', 'update_ledger_defines', 'create_ledger_defines', 'update_folders', 'create_folders']);
        $userB = User::factory()->create()->assignRole($roleB);
        $tenantB->run(function () use ($roleB, $userB): void {
            $folderB = Folder::factory()->create(['title' => 'B folder']);
            RoleFolderPermission::create(['role_id' => $roleB->id, 'folder_id' => $folderB->id, 'permission' => FolderPermissionType::ADMIN, 'modifier_id' => $userB->id]);
        });
        app(UserService::class)->flushAllUserPermissionsCache();
        app(WritableFolderRepository::class)->clearAllCache($userB);

        // 画面（URL）。A のテナントの URL に B の利用者が入れても、新の部品の中身は返らない。
        foreach (['/ledgerDefine/edit/'.$define->id, '/folders/'.$this->folder->id.'/edit'] as $path) {
            $res = $this->actingAs($userB)->get('/'.$tenantA->id.$path);
            $this->assertContains($res->getStatusCode(), [403, 404], $path);
        }

        // 部品。権限の判定が定義の置き場所のフォルダで落ちる。
        $this->actingAs($userB);
        Livewire::test(DefineEdit::class, ['ledgerDefineId' => $define->id])->assertForbidden();
        $this->assertSame('A-ONLY', DB::table('ledger_defines')->where('id', $define->id)->value('title'));
    }

    #[Test]
    public function 新の部品の識別子はクライアントから書き換えられない(): void
    {
        $define = $this->makeDefine();
        $other = $this->makeDefine('OTHER');
        $this->actingAs($this->editor);

        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test(DefineEdit::class, ['ledgerDefineId' => $define->id])->set('ledgerDefineId', $other->id);
    }
}
