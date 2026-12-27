<?php

namespace Tests\Feature\Livewire\Ledger\V2;

use App\Enums\FolderPermissionType;
use App\Enums\WorkflowStatus;
use App\Livewire\Ledger\V2\FormCreate;
use App\Livewire\Ledger\V2\FormEdit;
use App\Livewire\Ledger\V2\FormSheetHost;
use App\Livewire\Ledger\V2\IndexManager;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\WorkflowService;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * #530 F8 S3: 保存後の行の更新（PM-H14）。
 *
 * シートの中の保存は、画面遷移せずに `ledgerStored` を同じ画面へ送り、シートを閉じる（下書き保存は留まる）。
 * 単独画面の保存は今の行き先のまま（BroadcastChannel の合図が足されるだけ）。
 * 一覧は `ledgerStored` を受けて、現在のページの記録を取り直す。
 */
class FormSheetSaveTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    protected User $user;

    protected Folder $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        Livewire::withoutLazyLoading();
        $this->tenant = $this->getTenant();
        $this->allowTenantAccess($this->tenant);

        $names = ['view_ledgers', 'create_ledgers', 'update_ledgers', 'view_ledger_defines', 'ledgerView', 'view_auto_links'];
        foreach ($names as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $role = Role::findOrCreate('f8-s3-editor', 'web');
        $role->givePermissionTo($names);
        $this->user = User::factory()->create();
        $this->user->assignRole($role);
        $this->actingAs($this->user);

        $this->folder = Folder::create([
            'title' => 'F8 S3', 'tenant_id' => $this->tenant->id,
            'creator_id' => $this->user->id, 'modifier_id' => $this->user->id,
        ]);
        RoleFolderPermission::create([
            'role_id' => $role->id, 'folder_id' => $this->folder->id,
            'permission' => FolderPermissionType::WRITE, 'modifier_id' => $this->user->id,
        ]);
    }

    private function makeDefine(bool $workflow): LedgerDefine
    {
        $define = LedgerDefine::create([
            'tenant_id' => $this->tenant->id,
            'folder_id' => $this->folder->id,
            'title' => 'F8 S3 台帳',
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'column_define' => [
                (object) ['id' => 0, 'name' => '設備名', 'type' => 'text', 'required' => true, 'group' => '対象', 'order' => 1, 'options' => [], 'file' => null, 'sort_index' => null, 'display_level' => 1],
            ],
        ]);
        DB::table('ledger_defines')->where('id', $define->id)->update(['workflow_enabled' => $workflow ? 1 : 0]);

        return $define->fresh();
    }

    private function draftLedger(LedgerDefine $define, string $name = '初期'): Ledger
    {
        return app(WorkflowService::class)->saveDraft(null, $define->id, [0 => $name], [], $this->user->id)['ledger'];
    }

    private function plainLedger(LedgerDefine $define, string $name = '初期'): Ledger
    {
        return Ledger::factory()->create([
            'ledger_define_id' => $define->id, 'tenant_id' => $this->tenant->id, 'content' => [0 => $name],
        ]);
    }

    #[Test]
    public function a_save_in_the_sheet_sends_ledger_stored_and_closes_the_sheet_without_a_redirect(): void
    {
        $define = $this->makeDefine(workflow: false);
        $ledger = $this->plainLedger($define);

        Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id, 'inSheet' => true, 'expectedTenantId' => $this->tenant->id])
            ->set('content.0', '直した値')
            ->call('saveDirectly')
            ->assertHasNoErrors()
            ->assertNoRedirect()
            ->assertDispatched('ledgerStored', ledgerId: $ledger->id, tenantId: $this->tenant->id)
            ->assertDispatched('ll-form-sheet-leave');

        $this->assertSame('直した値', $ledger->fresh()->content[0]);
    }

    #[Test]
    public function a_create_in_the_sheet_also_closes_it(): void
    {
        $define = $this->makeDefine(workflow: false);

        Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id, 'inSheet' => true, 'expectedTenantId' => $this->tenant->id])
            ->set('content.0', '新規の設備')
            ->call('saveDirectly')
            ->assertNoRedirect()
            ->assertDispatched('ledgerStored')
            ->assertDispatched('ll-form-sheet-leave');

        $this->assertSame(1, Ledger::where('ledger_define_id', $define->id)->count());
    }

    #[Test]
    public function save_and_continue_in_the_sheet_reopens_an_empty_create_form_instead_of_closing(): void
    {
        $define = $this->makeDefine(workflow: false);

        Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id, 'inSheet' => true, 'expectedTenantId' => $this->tenant->id])
            ->set('content.0', '続けて作る設備')
            ->set('confirmAction', 'continue')
            ->set('confirmingEdit', true)
            ->call('runConfirmedSave')
            ->assertNoRedirect()
            ->assertDispatched('ledgerStored')
            ->assertDispatched('ll-form-sheet-reopen')
            ->assertNotDispatched('ll-form-sheet-leave');

        $this->assertSame(1, Ledger::where('ledger_define_id', $define->id)->count());
    }

    #[Test]
    public function save_and_continue_with_workflow_reopens_exactly_once_and_advances_the_epoch_by_one(): void
    {
        $define = $this->makeDefine(workflow: true);

        $form = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id, 'inSheet' => true, 'expectedTenantId' => $this->tenant->id])
            ->set('content.0', 'ワークフローで続けて作る設備')
            ->set('confirmAction', 'continue')
            ->set('confirmingEdit', true)
            ->call('runConfirmedSave')
            ->assertNoRedirect()
            ->assertDispatched('ll-form-sheet-reopen')
            ->assertNotDispatched('ll-form-sheet-leave');

        $names = array_column($form->effects['dispatches'] ?? [], 'name');
        $this->assertCount(1, array_keys($names, 'll-form-sheet-reopen', true));

        $host = Livewire::test(FormSheetHost::class)->call('openSheet', 'create:'.$define->id);
        $before = $host->get('formEpoch');
        $host->dispatch('ll-form-sheet-reopen');
        $this->assertSame($before + 1, $host->get('formEpoch'));
    }

    #[Test]
    public function the_host_replaces_the_create_form_with_an_empty_one_on_reopen(): void
    {
        $define = $this->makeDefine(workflow: false);

        $host = Livewire::test(FormSheetHost::class)
            ->call('openSheet', 'create:'.$define->id);
        $this->assertSame(0, $host->get('formEpoch'));
        $host->dispatch('ll-form-sheet-reopen');
        $this->assertSame(1, $host->get('formEpoch'));
        $this->assertSame('create:'.$define->id, $host->get('sheet'));
    }

    #[Test]
    public function a_draft_save_in_the_sheet_stays_open_but_still_updates_the_row(): void
    {
        $define = $this->makeDefine(workflow: true);
        $ledger = $this->draftLedger($define);

        Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id, 'inSheet' => true, 'expectedTenantId' => $this->tenant->id])
            ->set('content.0', '下書きで直した')
            ->call('saveDraft')
            ->assertHasNoErrors()
            ->assertNoRedirect()
            ->assertDispatched('ledgerStored', ledgerId: $ledger->id, tenantId: $this->tenant->id)
            ->assertNotDispatched('ll-form-sheet-leave');

        $this->assertSame(WorkflowStatus::DRAFT, $ledger->fresh()->status);
    }

    #[Test]
    public function a_failed_save_in_the_sheet_neither_announces_nor_closes(): void
    {
        $define = $this->makeDefine(workflow: false);
        $ledger = $this->plainLedger($define);

        Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id, 'inSheet' => true, 'expectedTenantId' => $this->tenant->id])
            ->set('content.0', '')
            ->call('saveDirectly')
            ->assertHasErrors(['content.0'])
            ->assertNotDispatched('ledgerStored')
            ->assertNotDispatched('ll-form-sheet-leave');
    }

    #[Test]
    public function a_save_on_the_standalone_screen_keeps_its_destination_and_signals_other_tabs(): void
    {
        $define = $this->makeDefine(workflow: false);
        $ledger = $this->plainLedger($define);

        $component = Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('content.0', '単独画面で直した')
            ->call('saveDirectly')
            ->assertHasNoErrors()
            ->assertNotDispatched('ledgerStored')
            ->assertNotDispatched('ll-form-sheet-leave');

        // 行き先は今のまま（詳細画面へ）。画面遷移の前に、別タブの一覧へ合図を投げる。
        $this->assertStringContainsString('refresh', json_encode($component->effects['redirect'] ?? [], JSON_UNESCAPED_UNICODE));
        $js = json_encode($component->effects['xjs'] ?? [], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('llLedgerStored', $js);
        $this->assertStringContainsString((string) $ledger->id, $js);
    }

    #[Test]
    public function the_list_refetches_the_row_when_ledger_stored_arrives(): void
    {
        $define = $this->makeDefine(workflow: false);
        $ledger = $this->plainLedger($define, '保存前の設備名');

        $list = Livewire::withQueryParams(['f' => [$this->folder->id], 'l' => [$define->id], 'cf' => $this->folder->id, 'pp' => 10, 'sh' => 'table'])
            ->test(IndexManager::class, ['shape' => 'table'])
            ->assertSee('保存前の設備名');

        // 別の経路（シート、別タブ）で保存された。
        Ledger::where('id', $ledger->id)->first()->update(['content' => [0 => '保存後の設備名']]);

        $list->dispatch('ledgerStored', ledgerId: $ledger->id, tenantId: $this->tenant->id)
            ->assertSee('保存後の設備名')
            ->assertDontSee('保存前の設備名');
    }
}
