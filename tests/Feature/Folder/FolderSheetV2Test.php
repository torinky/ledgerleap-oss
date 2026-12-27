<?php

namespace Tests\Feature\Folder;

use App\Enums\FolderPermissionType;
use App\Livewire\Common\V2\PermissionDisplay;
use App\Livewire\Folder\V2\FolderFormV2;
use App\Livewire\Ledger\V2\IndexManager;
use App\Models\Folder;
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
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * フォルダの作成と編集のシート（#575 X11、DF-F01〜F10、A04、G06）。
 *
 * シートと全画面の出し分け、保存のあとの続き、削除の止め方、アクセスと権限は読むだけ、
 * 書き込みの操作で権限と境界を調べ直すこと、第 2 のテナントの利用者が越えられないこと。
 * 親の候補と保存の判定そのものは FolderPlacementBoundaryTest が新しい部品に向けて通している。
 *
 * 木: Root ─┬─ Managed ── Child
 *           └─ Other（権限なし）
 */
class FolderSheetV2Test extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    private User $manager;

    private User $editor;

    private Folder $root;

    private Folder $managed;

    private Folder $child;

    private Folder $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();
        config(['ledgerleap.features.ledger_v2' => true, 'tenancy.central_domains' => ['127.0.0.1']]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $names = ['view_folders', 'create_folders', 'update_folders', 'delete_folders', 'view_ledger_defines'];
        foreach ($names as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $managerRole = Role::findOrCreate('sheet-manager', 'web')->givePermissionTo($names);
        $editorRole = Role::findOrCreate('sheet-editor', 'web')->givePermissionTo(['view_folders', 'update_folders', 'view_ledger_defines']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->manager = User::factory()->create()->assignRole($managerRole);
        $this->editor = User::factory()->create()->assignRole($editorRole);

        $mk = fn (string $title, ?Folder $parent) => tap(Folder::make(['title' => $title, 'tenant_id' => $this->tenant->id, 'creator_id' => $this->manager->id, 'modifier_id' => $this->manager->id]), fn ($f) => $parent ? $f->appendToNode($parent)->save() : $f->saveAsRoot());
        $this->root = $mk('Root', null);
        $this->managed = $mk('Managed', $this->root);
        $this->child = $mk('Child', $this->managed);
        $this->other = $mk('Other', $this->root);

        foreach ([[$managerRole, FolderPermissionType::ADMIN], [$editorRole, FolderPermissionType::WRITE]] as [$role, $permission]) {
            RoleFolderPermission::create(['role_id' => $role->id, 'folder_id' => $this->managed->id, 'permission' => $permission->value, 'modifier_id' => $this->manager->id]);
        }
        app(UserService::class)->flushAllUserPermissionsCache();
        app(UserService::class)->clearFolderPermissionCache();
        if (! $this->tenant->domains()->where('domain', 'localhost')->exists()) {
            $this->tenant->domains()->create(['domain' => 'localhost']);
        }
    }

    private function sheet(array $params = [])
    {
        return Livewire::test(FolderFormV2::class, ['tenantId' => $this->tenant->id, 'modal' => true] + $params);
    }

    private function url(string $path): string
    {
        return '/'.$this->tenant->id.$path;
    }

    // ── シートと全画面 ────────────────────────────────────────

    #[Test]
    public function シートは余白の変数を持つ_ll_formと表示の段を付け閉じるボタンは1つ(): void
    {
        $this->actingAs($this->manager);

        $html = $this->sheet(['folderId' => $this->child->id])->assertSeeHtml('class="ll-form ')->assertSeeHtml('data-density="')->html();

        $this->assertSame(1, substr_count($html, 'data-folder="close"'));
    }

    #[Test]
    public function url_を直接開くと同じ部品が全画面で出て_ll_formは付けず閉じるボタンは1つ(): void
    {
        foreach (['/folders/'.$this->child->id.'/edit', '/folders/create/'.$this->managed->id] as $path) {
            $response = $this->actingAs($this->manager)->get($this->url($path))->assertOk()->assertSeeLivewire(FolderFormV2::class);
            $html = $response->getContent();
            $this->assertSame(1, substr_count($html, 'data-folder="close"'), $path);
            $this->assertStringNotContainsString('class="ll-form ', $html, $path);
        }
    }

    #[Test]
    public function シートは入力があれば捨てる確認を挟み_escは最前面の確認だけを閉じる(): void
    {
        $this->actingAs($this->manager);

        $html = $this->sheet(['folderId' => $this->child->id])->html();

        $this->assertStringContainsString('id="ll-sheet-discard"', $html);
        $this->assertStringContainsString('tryClose()', $html);
        // 入れ子の確認（削除、秘密区分）が開いている間の Esc は、確認だけを閉じてシートは残す。
        $this->assertStringContainsString('$wire.confirmingFolderDeletion = false', $html);
        $this->assertStringContainsString('$wire.confirmingConfidentialityLowering = false', $html);
    }

    #[Test]
    public function 開き方は利用者が書き換えられない(): void
    {
        $this->actingAs($this->manager);
        $component = $this->sheet(['folderId' => $this->child->id]);

        foreach (['modal' => false, 'folderId' => $this->other->id, 'isCreating' => true, 'justCreated' => true] as $property => $value) {
            try {
                $component->set($property, $value);
                $this->fail("{$property} は書き換えられてはならない");
            } catch (CannotUpdateLockedPropertyException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ── 一覧の上のシート ──────────────────────────────────────

    #[Test]
    public function 一覧から開く操作は管理できるフォルダーだけを通し_閉じると状態を捨てる(): void
    {
        $this->actingAs($this->manager);
        Livewire::test(IndexManager::class, ['folderId' => $this->managed->id])
            ->assertDontSeeHtml('data-folder="sheet"')
            ->call('openFolderSheet', $this->child->id)
            ->assertSet('showFolderSheet', true)
            ->assertSeeHtml('data-mode="edit"')
            ->assertSeeHtml('form]:hidden')
            ->dispatch('close-folder-sheet')
            ->assertSet('showFolderSheet', false)
            ->assertSet('folderSheetId', null)
            ->call('openFolderSheet', null, $this->managed->id)
            ->assertSeeHtml('data-mode="create"');

        Livewire::test(IndexManager::class, ['folderId' => $this->managed->id])
            ->call('openFolderSheet', $this->other->id)->assertForbidden();
        Livewire::test(IndexManager::class, ['folderId' => $this->managed->id])
            ->call('openFolderSheet', null, $this->other->id)->assertForbidden();
    }

    #[Test]
    public function 管理の段が無い利用者は編集のシートを開けない(): void
    {
        $this->actingAs($this->editor);

        Livewire::test(IndexManager::class, ['folderId' => $this->managed->id])
            ->call('openFolderSheet', $this->child->id)->assertForbidden();
    }

    #[Test]
    public function 保存すると一覧のフォルダーの木を作り直す(): void
    {
        $this->actingAs($this->manager);

        Livewire::test(IndexManager::class, ['folderId' => $this->managed->id])
            ->assertSet('folderTreeVersion', 0)
            ->dispatch('folderSavedAndRefreshList', folderId: $this->child->id)
            ->assertSet('folderTreeVersion', 1);
    }

    // ── 保存のあとの続き ──────────────────────────────────────

    #[Test]
    public function 公開範囲に候補に無い名前を追加して保存でき_選択欄は描き直しから外れている_p7(): void
    {
        $this->actingAs($this->manager);

        $this->sheet(['folderId' => $this->child->id])
            ->assertSeeHtml("llChoicesLayer('addScopeText')")
            ->assertSeeHtml('wire:ignore')
            ->assertSee(__('ledger.confidentiality.scope.free_hint'))
            ->set('confidentialityLevel', 'internal')
            ->call('addScopeText', '協力会社 B 社')
            ->assertReturned(['id' => 'text:協力会社 B 社', 'name' => '協力会社 B 社'])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(['協力会社 B 社'], $this->child->fresh()->confidentiality_scopes['texts']);
        // 保存した名前は、開き直したときの候補に入る（入らないと札が出ない）
        $this->sheet(['folderId' => $this->child->id])
            ->assertSet('confidentialityScopes', ['text:協力会社 B 社'])
            ->assertSeeHtml('text:協力会社 B 社');
    }

    #[Test]
    public function 作成のあとは_もう1つ作成_とこのフォルダーを編集_更新のあとは続けて編集を出す(): void
    {
        $this->actingAs($this->manager);

        $created = $this->sheet(['parentId' => $this->managed->id])
            ->set('title', '新しい部')
            ->call('save')
            ->assertSeeHtml('data-kind="created"')
            ->assertSee(__('ledger.folder_v2.next_create_another'))
            ->assertSee(__('ledger.folder_v2.next_edit'));
        $this->assertDatabaseHas('folders', ['title' => '新しい部', 'parent_id' => $this->managed->id]);

        $created->call('resetFormForNew')
            ->assertDontSeeHtml('data-folder="saved"')
            ->assertSet('isCreating', true)
            ->assertSet('folderId', null);

        $this->sheet(['folderId' => $this->child->id])
            ->set('title', 'Child 改')
            ->call('save')
            ->assertSeeHtml('data-kind="updated"')
            ->assertSee(__('ledger.folder_v2.next_continue'))
            ->assertDontSee(__('ledger.folder_v2.next_create_another'));
        $this->assertSame('Child 改', $this->child->fresh()->title);
    }

    #[Test]
    public function 点検と承認の必須ロールを保存できる(): void
    {
        $this->actingAs($this->manager);
        $inspector = Role::findOrCreate('sheet-inspector', 'web');
        $approver = Role::findOrCreate('sheet-approver', 'web');

        $this->sheet(['folderId' => $this->child->id])
            ->set('selectedInspectorRoleIds', [$inspector->id])
            ->set('selectedApproverRoleIds', [$approver->id])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame([$inspector->id], $this->child->fresh()->requiredInspectorRoles()->pluck('roles.id')->all());
        $this->assertSame([$approver->id], $this->child->fresh()->requiredApproverRoles()->pluck('roles.id')->all());
    }

    #[Test]
    public function シートの見出しは経路と全画面を持ち_足元は保存だけでキャンセルは無い_r_e01_r_e03_r_e09(): void
    {
        $this->actingAs($this->manager);

        $edit = $this->sheet(['folderId' => $this->child->id])
            ->assertSeeHtml('data-folder="path"')
            ->assertSee('Managed')
            ->assertSeeHtml('data-folder="fullscreen"')
            ->assertSeeHtml('href="'.route('folder.edit', ['tenant' => $this->tenant->id, 'folder' => $this->child->id]).'"')
            ->assertSeeHtml('data-folder="more-btn"')
            ->assertSeeHtml('data-folder="changed"')
            ->html();
        $this->assertSame(1, substr_count($edit, 'data-folder="submit"'));
        $bar = substr($edit, strpos($edit, 'data-folder="savebar"'), strpos($edit, 'id="ff-delete"') - strpos($edit, 'data-folder="savebar"'));
        $this->assertStringNotContainsString(__('ledger.folder_v2.cancel'), $bar);

        $this->sheet(['parentId' => $this->managed->id])
            ->assertSee(__('ledger.folder_v2.create_in', ['path' => __('ledger.folder.root').' / Managed']))
            ->assertSeeHtml('href="'.route('folder.create', ['tenant' => $this->tenant->id, 'parentId' => $this->managed->id]).'"');
    }

    #[Test]
    public function 全画面では全画面のボタンを出さない(): void
    {
        $html = $this->actingAs($this->manager)->get($this->url('/folders/'.$this->child->id.'/edit'))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-folder="fullscreen"', $html);
    }

    #[Test]
    public function 一覧のシートは_右から重ねる_native_dialogで開き_cancelでは閉じない(): void
    {
        $this->actingAs($this->manager);

        $html = view('livewire.partials.folder-sheet-dialog', ['dialogId' => 'folder-sheet-list', 'showFolderSheet' => false, 'folderSheetId' => null, 'folderSheetParentId' => null])->render();
        $this->assertStringContainsString('id="folder-sheet-list"', $html);
        $this->assertStringContainsString('modal-end', $html);
        $this->assertStringContainsString('sm:w-[32rem]', $html);
        $this->assertStringContainsString('showModal()', $html);
        $this->assertStringContainsString('@cancel.prevent', $html);
    }

    // ── 「全画面」で入力を持って移る（#568 R-E03） ──────────────────────

    #[Test]
    public function 全画面へ移ると入力が1回だけ引き継がれ_変更が無ければただ移る(): void
    {
        $this->actingAs($this->manager);
        $inspector = Role::findOrCreate('carry-inspector', 'web');

        $this->sheet(['folderId' => $this->child->id])
            ->set('title', '持ち越す名前')
            ->set('confidentialityLevel', 'internal')
            ->set('selectedInspectorRoleIds', [$inspector->id])
            ->call('openFullScreen', true)
            ->assertRedirect(route('folder.edit', ['tenant' => $this->tenant->id, 'folder' => $this->child->id]));

        $page = Livewire::test(FolderFormV2::class, ['tenantId' => $this->tenant->id, 'folderId' => $this->child->id]);
        $page->assertSet('title', '持ち越す名前')->assertSet('confidentialityLevel', 'internal')->assertSet('selectedInspectorRoleIds', [$inspector->id]);
        // 変更の基準は元の値のまま（引き継いだ値は変更に数える）。全画面には離れる確認の部品もある
        $page->assertSet('baseline.title', 'Child')->assertSet('baseline.confidentialityLevel', '')->assertSeeHtml('data-baseline=')->assertSeeHtml('id="ll-sheet-discard"');
        // 1 回で消える
        Livewire::test(FolderFormV2::class, ['tenantId' => $this->tenant->id, 'folderId' => $this->child->id])->assertSet('title', 'Child');

        // 変更が無ければ下書きを置かない
        $this->sheet(['folderId' => $this->child->id])->call('openFullScreen', false)->assertRedirect();
        Livewire::test(FolderFormV2::class, ['tenantId' => $this->tenant->id, 'folderId' => $this->child->id])->assertSet('title', 'Child');
    }

    #[Test]
    public function 下書きは別のフォルダーの画面には入らず_候補の外の親やロールは入らない(): void
    {
        $this->actingAs($this->manager);

        $this->sheet(['folderId' => $this->child->id])
            ->set('title', '子の下書き')
            ->call('openFullScreen', true);
        Livewire::test(FolderFormV2::class, ['tenantId' => $this->tenant->id, 'folderId' => $this->managed->id])->assertSet('title', 'Managed');

        // 作成は親で分ける。候補の外の親（権限の無い Other）と、無いロールは入らない
        $this->sheet(['parentId' => $this->managed->id])
            ->set('title', '作る名前')
            ->call('openFullScreen', true);
        session(['folder_sheet_draft.'.$this->manager->id.'.'.$this->tenant->id.'.new:'.$this->managed->id => [
            'title' => '作る名前', 'parentId' => $this->other->id, 'selectedApproverRoleIds' => [999999], 'confidentialityLevel' => 'bogus', 'confidentialityScopes' => ['org:999999', 'text:協力会社'],
        ]]);
        Livewire::test(FolderFormV2::class, ['tenantId' => $this->tenant->id, 'parentId' => $this->managed->id])
            ->assertSet('title', '作る名前')
            ->assertSet('parentId', $this->managed->id)
            ->assertSet('selectedApproverRoleIds', [])
            ->assertSet('confidentialityLevel', '')
            ->assertSet('confidentialityScopes', ['text:協力会社']);
    }

    #[Test]
    public function 全画面を開く操作は_シートでしか通さない(): void
    {
        $this->actingAs($this->manager);
        Livewire::test(FolderFormV2::class, ['tenantId' => $this->tenant->id, 'folderId' => $this->child->id])->call('openFullScreen', true)->assertForbidden();
    }

    // ── 削除 ──────────────────────────────────────────────────

    #[Test]
    public function 子か定義があると削除ボタンは出さず理由を出し_直接呼んでも消えない(): void
    {
        $this->actingAs($this->manager);

        $this->sheet(['folderId' => $this->managed->id])
            ->assertSeeHtml('data-folder="delete-blocked"')
            ->assertSeeHtml('aria-disabled="true"')
            ->assertDontSeeHtml('wire:click="confirmFolderDeletion"')
            ->assertSee(__('ledger.folder_v2.delete_blocked_children'))
            ->call('deleteFolder');
        $this->assertNotSoftDeleted('folders', ['id' => $this->managed->id]);

        LedgerDefine::factory()->create(['folder_id' => $this->child->id]);
        $this->sheet(['folderId' => $this->child->id])
            ->assertSee(__('ledger.folder_v2.delete_blocked_defines'))
            ->call('deleteFolder');
        $this->assertNotSoftDeleted('folders', ['id' => $this->child->id]);
    }

    #[Test]
    public function 空のフォルダーは削除でき_シートは閉じる(): void
    {
        $this->actingAs($this->manager);

        $this->sheet(['folderId' => $this->child->id])
            ->assertSeeHtml('data-folder="delete"')
            ->call('confirmFolderDeletion')
            ->assertSet('confirmingFolderDeletion', true)
            ->call('deleteFolder')
            ->assertDispatched('close-folder-sheet');
        $this->assertSoftDeleted('folders', ['id' => $this->child->id]);
    }

    #[Test]
    public function 削除の権限が無い利用者には削除ボタンを出さず_直接呼んでも消えない(): void
    {
        $this->manager->roles->first()->revokePermissionTo('delete_folders');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(UserService::class)->flushAllUserPermissionsCache();
        $this->actingAs($this->manager->fresh());

        $this->sheet(['folderId' => $this->child->id])
            ->assertDontSeeHtml('data-folder="delete"')
            ->call('deleteFolder');
        $this->assertNotSoftDeleted('folders', ['id' => $this->child->id]);
    }

    // ── アクセスと権限 ────────────────────────────────────────

    #[Test]
    public function アクセスと権限は読むだけで_権限を変える管理画面への道を出す(): void
    {
        $this->actingAs($this->manager);

        $component = $this->sheet(['folderId' => $this->managed->id])
            ->assertSeeHtml('data-folder="access"')
            ->assertSee('sheet-manager')
            ->assertSeeHtml('data-folder="access-admin"');
        $this->assertStringContainsString('/folders/'.$this->managed->id.'/edit', $component->html());
        // 開いたときに「フォルダー権限」の欄を選んでおく（Filament v5 の `relation` のクエリ）
        $this->assertStringContainsString('relation=2', $component->html());

        // 作成のシートには一覧を出さず、あとで付ける旨だけ出す
        $this->sheet(['parentId' => $this->managed->id])
            ->assertDontSeeHtml('data-folder="access-admin"')
            ->assertDontSee(__('ledger.folder_v2.access_note'))
            ->assertSee(__('ledger.folder_v2.access_after_create'));
    }

    #[Test]
    public function アクセスの概要の_すべて見る_で_一覧のチップと同じ部品が全件を出す(): void
    {
        $this->actingAs($this->manager);

        $this->sheet(['folderId' => $this->managed->id])
            ->assertSeeHtml('data-folder="access-all"')
            ->assertSeeHtml('data-folder="access-dialog"')
            ->assertDontSeeLivewire('common.v2.permission-display')
            ->set('showAccessModal', true)
            ->assertSeeLivewire('common.v2.permission-display');

        // 作成のシートには全件の入口が無い
        $this->sheet(['parentId' => $this->managed->id])
            ->assertDontSeeHtml('data-folder="access-all"')
            ->assertDontSeeHtml('data-folder="access-dialog"');
    }

    #[Test]
    public function シートの往復で開いたアクセスの部品も_テナントを覚える(): void
    {
        $this->actingAs($this->manager);

        // シートの「すべて見る」では、部品は /livewire/update の中で組み立てられ、ルートにテナントの ID が無い。
        // 覚えておかないと、続けて一覧を開いたり探したりした往復が 500 になる
        $access = Livewire::test(PermissionDisplay::class, ['resourceId' => $this->managed->id, 'resourceType' => 'Folder', 'surface' => 'sheet'])
            ->assertSet('tenantId', $this->tenant->id);

        tenancy()->end();
        $access->call('$refresh')->assertOk()->assertSee('mailto:', false);
    }

    // ── 第 2 のテナント ───────────────────────────────────────

    #[Test]
    public function 第2のテナントの利用者は自分のパスから別のスペースのフォルダーを開けない(): void
    {
        $tenantB = Tenant::create(['id' => 'tenant-b-'.uniqid(), 'name' => 'B']);
        $role = Role::findOrCreate('sheet-tenant-b', 'web')->givePermissionTo(['view_folders', 'create_folders', 'update_folders', 'delete_folders']);
        $userB = User::factory()->create()->assignRole($role);
        $tenantB->run(function () use ($role, $userB): void {
            $folderB = Folder::factory()->create(['title' => 'B folder']);
            RoleFolderPermission::create(['role_id' => $role->id, 'folder_id' => $folderB->id, 'permission' => FolderPermissionType::ADMIN, 'modifier_id' => $userB->id]);
        });
        app(UserService::class)->flushAllUserPermissionsCache();
        app(UserService::class)->clearFolderPermissionCache();

        $this->actingAs($userB)
            ->get('/'.$tenantB->id.'/folders/'.$this->child->id.'/edit')
            ->assertNotFound();
        $this->assertSame('Child', $this->child->fresh()->title);
    }
}
