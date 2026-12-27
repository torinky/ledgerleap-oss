<?php

namespace Tests\Feature\LedgerListV2;

use App\Livewire\Ledger\V2\IndexManager as IndexManagerV2;
use App\Livewire\Ledger\V2\RelatedPanel;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 新一覧の関連案件のパネル（#514 §5-24、モック v15 の #relpanel）。
 * 関連の判定と権限の絞り込みは RelatedLedgerService::resolve() の責務で、ここは開く権限と見せ方を確かめる。
 */
class LedgerListV2RelatedPanelTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private User $user;

    private Ledger $record;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        Livewire::withoutLazyLoading();
        config(['rag.enabled' => false]);

        $this->user = User::factory()->create(['email' => 'rp.'.Str::random(8).'@example.com']);
        $root = Folder::factory()->create(['parent_id' => null]);
        $folder = Folder::factory()->create(['parent_id' => $root->id]);
        $define = LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'workflow_enabled' => false,
            'column_define' => [
                ['id' => 0, 'name' => '本文', 'type' => 'text', 'order' => 1, 'display_level' => 1],
            ],
        ]);
        $this->record = Ledger::factory()->create([
            'ledger_define_id' => $define->id,
            'content' => [0 => '記録の値'],
            'tenant_id' => $this->getTenant()->id,
        ]);

        $this->actingAs($this->user);
        foreach (['view_ledger_defines', 'ledgerView'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
    }

    protected function getTablesToTruncate(): array
    {
        return ['folders', 'ledgers', 'ledger_defines', 'auto_links', 'personal_access_tokens'];
    }

    #[Test]
    public function the_panel_opens_for_a_record_the_user_can_view(): void
    {
        $this->user->givePermissionTo(['view_ledger_defines', 'ledgerView']);

        Livewire::test(RelatedPanel::class)
            ->call('open', $this->record->id)
            ->assertSet('ledgerId', $this->record->id)
            ->assertSee('記録の値');
    }

    #[Test]
    public function a_record_without_any_clue_shows_one_empty_state_and_disables_the_switches(): void
    {
        $this->user->givePermissionTo(['view_ledger_defines', 'ledgerView']);
        $empty = Ledger::factory()->create([
            'ledger_define_id' => $this->record->ledger_define_id,
            'content' => [0 => ''],
            'tenant_id' => $this->getTenant()->id,
        ]);

        Livewire::test(RelatedPanel::class)
            ->call('open', $empty->id)
            ->assertSeeHtml('data-ll-relpanel-nothing')
            ->assertSee(__('ledger.v2_related.note_none'))
            ->assertDontSeeHtml('data-ll-relgroup=');
    }

    #[Test]
    public function the_panel_shows_the_clue_band_and_the_note_for_a_record_without_a_number(): void
    {
        $this->user->givePermissionTo(['view_ledger_defines', 'ledgerView']);
        Ledger::factory()->create([
            'ledger_define_id' => $this->record->ledger_define_id,
            'content' => [0 => '記録の値'],
            'tenant_id' => $this->getTenant()->id,
        ]);

        $c = Livewire::test(RelatedPanel::class)->call('open', $this->record->id);

        // 手がかりの帯（使った値）と注記。当たった行の札は、全文検索を使う RelatedDiscoveryU4Test で見る
        $c->assertSeeHtml('data-ll-related-tools')
            ->assertSeeHtml('data-ll-clue="name"')
            ->assertSee(__('ledger.v2_related.note_no_number'));
    }

    #[Test]
    public function the_panel_switches_reset_when_another_record_is_opened_and_the_weak_fold_toggles(): void
    {
        $this->user->givePermissionTo(['view_ledger_defines', 'ledgerView']);

        $c = Livewire::test(RelatedPanel::class)->call('open', $this->record->id)
            ->set('showWords', false)->set('order', 'recent')->call('toggleWeak')
            ->assertSet('showWeak', true);
        $c->call('open', $this->record->id)
            ->assertSet('showWords', true)->assertSet('order', 'relevance')->assertSet('showWeak', false);
    }

    #[Test]
    public function the_panel_refuses_a_record_the_user_cannot_view(): void
    {
        // 閲覧権限（ledgerView）が無ければ開かず、内容も出さない。
        Livewire::test(RelatedPanel::class)
            ->call('open', $this->record->id)
            ->assertSet('ledgerId', null)
            ->assertSeeHtml('data-ll-relpanel-empty')
            ->assertDontSee('記録の値');
    }

    #[Test]
    public function the_panel_closes_without_rendering(): void
    {
        $this->user->givePermissionTo(['view_ledger_defines', 'ledgerView']);

        Livewire::test(RelatedPanel::class)
            ->call('open', $this->record->id)
            ->call('close')
            ->assertSet('ledgerId', null);
    }

    #[Test]
    public function the_pane_button_and_the_panel_are_on_the_v2_list(): void
    {
        $this->user->givePermissionTo(['view_ledger_defines', 'ledgerView']);

        // 関連は行の操作の列から外し、読むパネルの見出しから開く（open-related を送る）。行には出さない。詳細の矢印は新しいタブで開く形で操作の列に戻した。
        Livewire::withQueryParams(['f' => [$this->record->define->folder_id], 'l' => [$this->record->ledger_define_id], 'cf' => $this->record->define->folder_id])
            ->test(IndexManagerV2::class, ['shape' => 'table'])
            ->assertSeeHtml('data-ll-readpane-related')
            ->assertDontSeeHtml('data-ll-related')
            ->assertSeeHtml("\$dispatch('open-related'")
            ->assertSeeHtml('data-ll-relpanel')
            // 外部リンクの行き先パネル。外部ホストへのリンクだけ移動の前に出す（内部の /l/ と同じホストは出さない）。
            ->assertSeeHtml('data-ll-linkpanel')
            ->assertSeeHtml('data-ll-linkpanel-go')
            ->assertSee(__('ledger.v2_link.external_note'));
    }

    #[Test]
    public function the_permission_and_activity_modals_check_the_resource_on_the_server(): void
    {
        // 受け口は #[On] の公開メソッドで、ブラウザから任意の種別と ID を送れる。権限が無ければ開かない。
        $component = Livewire::withQueryParams(['f' => [$this->record->define->folder_id], 'l' => [$this->record->ledger_define_id], 'cf' => $this->record->define->folder_id])
            ->test(IndexManagerV2::class, ['shape' => 'table']);

        $component->call('openPermissionModal', 'LedgerDefine', $this->record->ledger_define_id, 'x')->assertSet('showPermissionModal', false);
        $component->call('openActivityModal', 'LedgerDefine', $this->record->ledger_define_id, 'x')->assertSet('showActivityModal', false);
        $component->call('openPermissionModal', 'Folder', $this->record->define->folder_id, 'x')->assertSet('showPermissionModal', false);
        // 未知の種別は、権限があっても開かない。
        $this->user->givePermissionTo(['view_ledger_defines', 'ledgerView']);
        $component->call('openPermissionModal', 'Unknown', 1, 'x')->assertSet('showPermissionModal', false);

        // 閲覧できる台帳は開き、表示名はクライアントの値ではなくモデルの名前を使う。
        $component->call('openPermissionModal', 'LedgerDefine', $this->record->ledger_define_id, '偽の名前')
            ->assertSet('showPermissionModal', true)
            ->assertSet('modalTitle', $this->record->define->title.' '.__('ledger.access_and_permissions.title'));
    }
}
