<?php

namespace Tests\Feature\LedgerListV2;

use App\Livewire\Ledger\V2\IndexManager as IndexManagerV2;
use App\Models\Folder;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * ツリーの操作の応答では、ツリーの表示を先に返し、記録の描画を次の往復へ回す（#514 §5-21）。
 */
class LedgerListV2DeferRecordsTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    protected Folder $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();
        $user = User::factory()->create();
        $root = Folder::create(['title' => '/', 'creator_id' => $user->id, 'modifier_id' => $user->id]);
        $this->folder = Folder::factory()->create(['parent_id' => $root->id]);
        $this->allowTenantAccess($this->tenant);
        $this->actingAs($user);
        config(['ledgerleap.features.ledger_v2' => true]);
        // この群は「記録を後回しにする」仕組みそのものを見る。飛地のフラグ（既定 true）を切って、
        // フォルダーのトグルの前に読めるかの確認が入らないようにする（#551。入ると、読めないフォルダーは
        // 対象へ足さずに戻るため、後回しも起きない）。
        config(['ledgerleap.features.ledger_v2_scope_exclave' => false]);
    }

    #[Test]
    public function tree_operations_defer_the_records_and_load_records_restores_them(): void
    {
        $component = Livewire::test(IndexManagerV2::class, ['shape' => 'table'])
            ->assertSet('recordsPending', false)
            ->assertDontSeeHtml('data-ll-records-pending');

        // フォルダの対象の切り替えは、記録の描画を後回しにし、骨組みを出す。
        $component->dispatch('folderIdToggled', folderId: $this->folder->id)
            ->assertSet('recordsPending', true)
            ->assertSeeHtml('data-ll-records-pending');

        // 次の往復で記録を読む。
        $component->call('loadRecords')
            ->assertSet('recordsPending', false)
            ->assertDontSeeHtml('data-ll-records-pending');
    }

    #[Test]
    public function each_deferral_changes_the_skeleton_key_so_that_loading_always_runs(): void
    {
        $component = Livewire::test(IndexManagerV2::class, ['shape' => 'table'])
            ->dispatch('folderIdToggled', folderId: $this->folder->id);
        $first = $component->get('recordsPendingNonce');

        $component->dispatch('ledgerScopeAllRequested')->assertSet('recordsPending', true);
        $this->assertGreaterThan($first, $component->get('recordsPendingNonce'));
    }

    #[Test]
    public function the_drawer_toggle_does_not_defer_or_change_the_records(): void
    {
        Livewire::test(IndexManagerV2::class, ['shape' => 'table'])
            ->call('toggleDrawer')
            ->assertSet('drawerOpen', true)
            ->assertSet('recordsPending', false)
            ->set('drawerPinned', true)
            ->call('closeDrawer')
            ->assertSet('drawerOpen', false)
            ->assertSet('drawerPinned', false);
    }
}
