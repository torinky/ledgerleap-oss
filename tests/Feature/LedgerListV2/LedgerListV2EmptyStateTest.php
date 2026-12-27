<?php

namespace Tests\Feature\LedgerListV2;

use App\Livewire\Ledger\V2\IndexManager as IndexManagerV2;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 新一覧の空の状態（#517、モック v15 の .emptybox）。
 * 対象を選んでいないときと、対象はあるのに条件に合う記録が 0 件のときで、出す案内を分ける。
 */
class LedgerListV2EmptyStateTest extends TestCase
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
    public function a_folder_without_any_define_says_so_instead_of_asking_to_pick_a_folder(): void
    {
        // 今いるフォルダー（指定が無ければ根）に読める枠組みが 0 件なら、未選択の案内（ツリーから選ぶ）とは別の案内を出す（DF-B05）。
        // この利用者は権限が無く、作成のボタンは出ない（出し分けは EntryNavigationX12Test が見る）。
        Livewire::test(IndexManagerV2::class, ['shape' => 'table'])
            ->assertSeeHtml('data-ll-empty="no-define"')
            ->assertSee(__('ledger.v2_grid.empty_nodefine_title'))
            ->assertSee(__('ledger.v2_grid.empty_nodefine_body_cannot'))
            ->assertDontSeeHtml('data-ll-empty="unselected"')
            ->assertDontSeeHtml('data-ll-empty="no-match"');
    }

    #[Test]
    public function a_keyword_that_matches_nothing_says_so_instead_of_asking_to_pick_a_folder(): void
    {
        // 検索の対象になる台帳があること（対象が 1 つも無ければ「選択」の案内になる）。
        LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'column_define' => [
                ['id' => 0, 'name' => 'テキスト', 'type' => 'text', 'order' => 1, 'display_level' => 1],
            ],
        ]);
        foreach (['view_ledger_defines', 'ledgerView', 'view_auto_links'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        auth()->user()->givePermissionTo(['view_ledger_defines', 'ledgerView', 'view_auto_links']);

        Livewire::test(IndexManagerV2::class, ['shape' => 'table'])
            ->call('applyKeywordSearch', 'zzqqxx該当なし')
            ->assertSeeHtml('data-ll-empty="no-match"')
            ->assertSee(__('ledger.v2_grid.empty_nomatch_title'))
            ->assertSee(__('ledger.v2_grid.empty_clear_conditions'))
            ->assertDontSeeHtml('data-ll-empty="unselected"');
    }

    #[Test]
    public function the_skeleton_says_it_is_loading(): void
    {
        Livewire::test(IndexManagerV2::class, ['shape' => 'table'])
            ->dispatch('folderIdToggled', folderId: $this->folder->id)
            ->assertSeeHtml('data-ll-loading-note')
            ->assertSee(__('ledger.v2_grid.records_loading'));
    }

    #[Test]
    public function closing_the_saved_search_delete_dialog_with_escape_leaves_it_closed(): void
    {
        // x-mary-modal は、Esc で閉じるときにモデルへ false を入れる。?int が 0 にして返すと、次の往復で名前が空のまま開いていた（#518）。
        Livewire::test(IndexManagerV2::class, ['shape' => 'table'])
            ->call('confirmDeleteSavedSearch', 5, '月次')
            ->assertSet('deletingSavedSearchId', 5)
            ->set('deletingSavedSearchId', false)
            ->assertSet('deletingSavedSearchId', null)
            ->assertSet('deletingSavedSearchName', '');
    }
}
