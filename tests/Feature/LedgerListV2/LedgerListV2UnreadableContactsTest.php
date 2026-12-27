<?php

namespace Tests\Feature\LedgerListV2;

use App\Enums\FolderPermissionType;
use App\Livewire\Ledger\V2\IndexManager;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\UserService;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 読めない台帳でも、変更を頼む人は名前まで出す（SC6、2026-11-07 の決定）。
 * 開く口は openChangeContacts で、openPermissionModal の ledgerView は緩めない。
 * 理由の文は、フォルダーを読めないときと、台帳を見る機能の権限が無いときで分ける。
 */
class LedgerListV2UnreadableContactsTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    private Folder $readable;

    private Folder $hidden;

    private LedgerDefine $hiddenDefine;

    private LedgerDefine $readableDefine;

    private User $viewer;

    private User $noFeature;

    private Role $managerRole;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        Livewire::withoutLazyLoading();
        $this->tenant = $this->getTenant();
        config(['ledgerleap.features.ledger_v2' => true]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['view_folders', 'view_ledgers', 'view_ledger_defines', 'update_ledger_defines'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $this->managerRole = Role::findOrCreate('uc-manager', 'web')->givePermissionTo(['view_folders', 'view_ledgers', 'view_ledger_defines', 'update_ledger_defines']);
        $viewerRole = Role::findOrCreate('uc-viewer', 'web')->givePermissionTo(['view_folders', 'view_ledgers', 'view_ledger_defines']);
        $noFeatureRole = Role::findOrCreate('uc-nofeature', 'web')->givePermissionTo(['view_folders', 'view_ledger_defines']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $manager = User::factory()->create(['name' => 'Mgr Hanako'])->assignRole($this->managerRole);
        $creator = User::factory()->create(['name' => 'Cre Ichiro']);
        $modifier = User::factory()->create(['name' => 'Mod Jiro']);
        $this->viewer = User::factory()->create(['name' => 'View Saburo'])->assignRole($viewerRole);
        $this->noFeature = User::factory()->create(['name' => 'NoFeat Shiro'])->assignRole($noFeatureRole);

        $mk = fn (string $title, ?Folder $parent) => tap(Folder::make(['title' => $title, 'tenant_id' => $this->tenant->id, 'creator_id' => $creator->id, 'modifier_id' => $modifier->id]), fn ($f) => $parent ? $f->appendToNode($parent)->save() : $f->saveAsRoot());
        $root = $mk('Root', null);
        $this->readable = $mk('Readable', $root);
        $this->hidden = $mk('Hidden', $root);

        foreach ([$this->readable, $this->hidden] as $folder) {
            RoleFolderPermission::create(['role_id' => $this->managerRole->id, 'folder_id' => $folder->id, 'permission' => FolderPermissionType::WRITE->value, 'modifier_id' => $manager->id]);
        }
        // 閲覧者は Readable だけ読める。機能権限の無い人も Readable は読める（理由を機能の側へ寄せるため）
        foreach ([$viewerRole, $noFeatureRole] as $role) {
            RoleFolderPermission::create(['role_id' => $role->id, 'folder_id' => $this->readable->id, 'permission' => FolderPermissionType::READ->value, 'modifier_id' => $manager->id]);
        }

        $attrs = ['creator_id' => $creator->id, 'modifier_id' => $modifier->id];
        $this->hiddenDefine = LedgerDefine::factory()->create($attrs + ['folder_id' => $this->hidden->id]);
        $this->readableDefine = LedgerDefine::factory()->create($attrs + ['folder_id' => $this->readable->id]);

        foreach ([$this->hiddenDefine, $this->readableDefine] as $define) {
            Ledger::factory()->create(['ledger_define_id' => $define->id, 'content' => [0 => 'record'], 'tenant_id' => $this->tenant->id]);
        }

        app(UserService::class)->flushAllUserPermissionsCache();
        app(UserService::class)->clearFolderPermissionCache();
    }

    protected function getTablesToTruncate(): array
    {
        return ['folders', 'ledger_defines', 'ledgers'];
    }

    private function page(User $user, Folder $folder, LedgerDefine $define)
    {
        $this->actingAs($user);

        return Livewire::withQueryParams(['f' => [$folder->id], 'l' => [$define->id], 'cf' => $folder->id, 'sh' => 'table'])
            ->test(IndexManager::class, ['shape' => 'table']);
    }

    #[Test]
    public function 読めない閲覧者が頼む先を_作成者_直近の変更者_権限を持つ人の順に名前で取れる(): void
    {
        $component = $this->page($this->viewer, $this->hidden, $this->hiddenDefine);

        $this->assertStringContainsString('data-ll-define-ask-noread', $component->html());

        $component->call('openChangeContacts', $this->hiddenDefine->id)
            ->assertSet('showChangeContactsModal', true)
            ->assertSeeHtml('data-pd-contacts')
            ->assertSeeInOrder(['Cre Ichiro', 'Mod Jiro', 'Mgr Hanako'])
            // 役割ごとの権限、活動履歴は出さない
            ->assertDontSeeHtml('data-pd-roles')
            ->assertDontSee(__('ledger.access_and_permissions.roles_with_access'))
            ->assertDontSeeLivewire('common.v2.permission-display')
            ->assertDontSeeLivewire('common.activity-history-display');
    }

    #[Test]
    public function 別のテナントの定義の_id_を同じ口に送ると拒否され何も返らない(): void
    {
        $tenantB = Tenant::create(['id' => 'tenant-b-'.uniqid(), 'name' => 'B']);
        $userB = User::factory()->create(['email' => 'other-tenant-uc@example.com'])->assignRole($this->managerRole);
        $defineBId = $tenantB->run(fn () => LedgerDefine::factory()->create(['folder_id' => Folder::factory()->create()->id])->id);
        app(UserService::class)->flushAllUserPermissionsCache();

        // 第 2 のテナントの文脈で A の定義の ID を送る（TenantScope が外す）
        tenancy()->initialize($tenantB);
        $this->actingAs($userB);
        $component = Livewire::test(IndexManager::class)->call('openChangeContacts', $this->hiddenDefine->id);
        $component->assertSet('showChangeContactsModal', false);
        $this->assertNull($component->instance()->changeContactsForModal());
        tenancy()->end();

        // A の利用者は、アクセスの無い B の文脈では、B 自身の定義も開けない（テナントへのアクセスの検査）
        tenancy()->initialize($tenantB);
        $this->actingAs($this->viewer);
        $other = Livewire::test(IndexManager::class)->call('openChangeContacts', $defineBId);
        $other->assertSet('showChangeContactsModal', false);
        $this->assertNull($other->instance()->changeContactsForModal());
        tenancy()->end();
    }

    #[Test]
    public function 読めない閲覧者が_open_permission_modal_を呼んでも今までどおり拒否される(): void
    {
        $this->page($this->viewer, $this->hidden, $this->hiddenDefine)
            ->call('openPermissionModal', 'LedgerDefine', $this->hiddenDefine->id, 'x')
            ->assertSet('showPermissionModal', false)
            ->call('openActivityModal', 'LedgerDefine', $this->hiddenDefine->id, 'x')
            ->assertSet('showActivityModal', false);
    }

    #[Test]
    public function 理由の文はフォルダーを読めないときと機能の権限が無いときで別になる(): void
    {
        $folderCase = $this->page($this->viewer, $this->hidden, $this->hiddenDefine)->html();
        $this->assertStringContainsString('data-ll-define-noread="folder"', $folderCase);
        $this->assertStringContainsString(__('ledger.change_contacts.cannot_read'), $folderCase);
        $this->assertStringNotContainsString(__('ledger.change_contacts.cannot_read_feature'), $folderCase);

        $featureCase = $this->page($this->noFeature, $this->readable, $this->readableDefine)->html();
        $this->assertStringContainsString('data-ll-define-noread="feature"', $featureCase);
        $this->assertStringContainsString(__('ledger.change_contacts.cannot_read_feature'), $featureCase);
        $this->assertStringNotContainsString(__('ledger.change_contacts.cannot_read').'<', $featureCase);
    }

    #[Test]
    public function 読める人の今の挙動は変わらない(): void
    {
        $component = $this->page($this->viewer, $this->readable, $this->readableDefine);
        $html = $component->html();

        // 読める人は、アクセスと権限のダイアログで問い合わせ先を見る。添え書きがその場所を言う
        $this->assertStringContainsString('data-ll-define-change-note', $html);
        $this->assertStringNotContainsString('data-ll-define-ask', $html);
        $this->assertStringNotContainsString('data-ll-define-noread', $html);

        $component->call('openPermissionModal', 'LedgerDefine', $this->readableDefine->id, 'x')
            ->assertSet('showPermissionModal', true)
            ->assertSeeHtml('data-ll-access-owners');
    }

    #[Test]
    public function 利用者の判断により_いまの一覧の対象でない同じテナントの定義でも頼む先の名前だけが返る(): void
    {
        // 2026-11-07 の決定: 頼む先の名前は、同じテナントの利用者に見せる構造の情報として扱う。一覧の対象での絞りは足さない。
        $other = LedgerDefine::factory()->create(['folder_id' => $this->hidden->id, 'creator_id' => $this->hiddenDefine->creator_id, 'modifier_id' => $this->hiddenDefine->modifier_id]);
        $component = $this->page($this->viewer, $this->readable, $this->readableDefine);
        $this->assertNotContains($other->id, $component->instance()->listTargets()['ids']);

        $component->call('openChangeContacts', $other->id)
            ->assertSet('showChangeContactsModal', true)
            ->assertSeeInOrder(['Cre Ichiro', 'Mod Jiro', 'Mgr Hanako'])
            ->assertDontSee(__('ledger.access_and_permissions.roles_with_access'))
            ->assertDontSeeLivewire('common.v2.permission-display')
            ->assertDontSeeLivewire('common.activity-history-display');
    }
}
