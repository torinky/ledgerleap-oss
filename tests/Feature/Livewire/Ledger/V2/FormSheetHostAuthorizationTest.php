<?php

namespace Tests\Feature\Livewire\Ledger\V2;

use App\Enums\FolderPermissionType;
use App\Livewire\Ledger\V2\FormSheetHost;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * #530 F8 S2: サイドシートの入れ物（FormSheetHost::resolve）の認可。
 * URL の ?sheet= は誰でも書けるので、別テナント、権限なし、存在しない対象は、シートを開かずに一覧だけを残す。
 */
class FormSheetHostAuthorizationTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    protected Folder $folder;

    protected LedgerDefine $define;

    protected Ledger $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();

        $owner = User::factory()->create();
        $this->folder = Folder::create(['title' => 'F8', 'tenant_id' => $this->tenant->id, 'creator_id' => $owner->id, 'modifier_id' => $owner->id]);
        $this->define = $this->makeDefine($this->tenant, $this->folder);
        $this->ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'tenant_id' => $this->tenant->id,
            'content' => [0 => '', 1 => '受変電設備'],
        ]);
    }

    private function makeDefine(Tenant $tenant, Folder $folder): LedgerDefine
    {
        return LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'tenant_id' => $tenant->id,
            'workflow_enabled' => false,
            'column_define' => [new ColumnDefine((object) [
                'id' => 1, 'name' => '設備名', 'type' => 'text', 'order' => 1, 'required' => true,
                'unique' => false, 'options' => [], 'group' => '対象設備', 'file' => null, 'sort_index' => null,
            ])],
        ]);
    }

    /** 実際のロールとフォルダ権限を持つ利用者。 */
    private function userWith(FolderPermissionType $folderPermission, array $spatie): User
    {
        $user = User::factory()->create();
        $role = Role::create(['name' => 'f8-role-'.uniqid(), 'guard_name' => 'web']);
        foreach ($spatie as $name) {
            $role->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $user->assignRole($role);
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $this->folder->id,
            'permission' => $folderPermission,
            'modifier_id' => $user->id,
        ]);
        app(UserService::class)->flushAllUserPermissionsCache();
        app(TenantAccessService::class)->clearAllCache();

        return $user;
    }

    private function editor(): User
    {
        return $this->userWith(FolderPermissionType::WRITE, ['view_ledgers', 'update_ledgers', 'create_ledgers']);
    }

    #[Test]
    public function an_editor_opens_edit_and_create_in_this_tenant(): void
    {
        $this->actingAs($this->editor());

        Livewire::test(FormSheetHost::class)
            ->call('openSheet', 'edit:'.$this->ledger->id)
            ->assertSet('sheet', 'edit:'.$this->ledger->id)
            ->call('openSheet', 'create:'.$this->define->id)
            ->assertSet('sheet', 'create:'.$this->define->id);
    }

    #[Test]
    public function a_record_of_another_tenant_does_not_open_even_by_url(): void
    {
        $this->actingAs($this->editor());
        $other = Tenant::factory()->create();
        [$otherLedger, $otherDefine] = $other->run(function () use ($other) {
            $folder = Folder::create(['title' => 'other', 'tenant_id' => $other->id, 'creator_id' => 1, 'modifier_id' => 1]);
            $define = $this->makeDefine($other, $folder);
            $ledger = Ledger::factory()->create(['ledger_define_id' => $define->id, 'tenant_id' => $other->id, 'content' => [0 => '', 1 => 'x']]);

            return [$ledger, $define];
        });
        tenancy()->initialize($this->tenant);

        Livewire::withQueryParams(['sheet' => 'edit:'.$otherLedger->id])->test(FormSheetHost::class)
            ->assertOk()->assertSet('sheet', null)->assertDontSeeHtml('data-ll-form="edit"');
        Livewire::test(FormSheetHost::class)
            ->call('openSheet', 'edit:'.$otherLedger->id)->assertSet('sheet', null)
            ->call('openSheet', 'create:'.$otherDefine->id)->assertSet('sheet', null);
    }

    #[Test]
    public function a_user_who_cannot_update_does_not_open_edit(): void
    {
        $reader = $this->userWith(FolderPermissionType::READ, ['view_ledgers']);
        $this->actingAs($reader);
        $this->assertFalse($reader->can('update', $this->ledger));

        Livewire::withQueryParams(['sheet' => 'edit:'.$this->ledger->id])->test(FormSheetHost::class)
            ->assertSet('sheet', null)->assertDontSeeHtml('data-ll-form="edit"')
            ->call('openSheet', 'edit:'.$this->ledger->id)->assertSet('sheet', null);
    }

    #[Test]
    public function create_needs_the_create_permission_and_a_definition_in_this_tenant(): void
    {
        // 書き込み権限のフォルダはあるが、create_ledgers が無い
        $this->actingAs($this->userWith(FolderPermissionType::WRITE, ['view_ledgers', 'update_ledgers']));
        Livewire::test(FormSheetHost::class)
            ->call('openSheet', 'create:'.$this->define->id)->assertSet('sheet', null);

        // create_ledgers はあるが、台帳定義がテナントの外
        $this->actingAs($this->editor());
        $other = Tenant::factory()->create();
        $otherDefine = $other->run(function () use ($other) {
            $folder = Folder::create(['title' => 'other', 'tenant_id' => $other->id, 'creator_id' => 1, 'modifier_id' => 1]);

            return $this->makeDefine($other, $folder);
        });
        tenancy()->initialize($this->tenant);
        Livewire::test(FormSheetHost::class)
            ->call('openSheet', 'create:'.$otherDefine->id)->assertSet('sheet', null);
    }

    #[Test]
    public function a_missing_record_does_not_open_and_tells_the_user(): void
    {
        $this->actingAs($this->editor());

        Livewire::test(FormSheetHost::class)
            ->call('openSheet', 'edit:999999')->assertSet('sheet', null)
            ->call('openSheet', 'create:999999')->assertSet('sheet', null);
    }

    #[Test]
    public function a_sheet_that_cannot_open_from_the_url_tells_the_user(): void
    {
        $this->actingAs($this->editor());

        // Mary のトーストは JS の呼び出しで出し、同じ文をセッションにも残す
        Livewire::withQueryParams(['sheet' => 'edit:999999'])->test(FormSheetHost::class)
            ->assertSet('sheet', null);
        $this->assertSame(__('ledger.form_v2.sheet_unavailable'), session('mary.toast.title'));
    }

    #[Test]
    public function the_host_is_placed_in_the_list_when_the_single_v2_flag_is_on(): void
    {
        // 台帳 v2 のフラグは 1 つ（#533）。ON で新一覧とサイドシートの入れ物が出る。OFF では新一覧そのものが出ない。
        $this->actingAs($this->editor());

        config(['ledgerleap.features.ledger_v2' => true]);
        $this->get(route('ledgerV2.index', ['tenant' => $this->tenant->id]))
            ->assertOk()->assertSeeHtml('data-ll-form-sheet-host');

        config(['ledgerleap.features.ledger_v2' => false]);
        $this->get(route('ledgerV2.index', ['tenant' => $this->tenant->id]))
            ->assertNotFound();
    }
}
