<?php

namespace Tests\Feature\Ledger;

use App\Livewire\Ledger\V2\FolderTree;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 新一覧のフォルダドロワーのツリー表（#514、App\Livewire\Ledger\V2\FolderTree）。
 *
 * モック v15 のツリー表のうち、サーバが決める値（行、件数、最新、★、対象の三状態、
 * 名前で探すの索引）を確かめる。開閉と照合は Alpine 側なのでここでは扱わない。
 */
class LedgerListV2FolderTreeTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    protected User $user;

    protected Folder $root;

    protected Folder $child;

    protected LedgerDefine $defineA;

    protected LedgerDefine $defineB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        // この群はフラグ false の回帰を固定する。既定が ON（2026-10-18）になっても、
        // ここで明示して、止めたときの挙動を守る。
        config(['ledgerleap.features.ledger_v2_scope_exclave' => false]);

        $this->tenant = Tenant::factory()->create(['id' => 'test-tenant-'.uniqid('', true), 'name' => 'Test Tenant']);

        $this->tenant->run(function () {
            $this->user = User::factory()->create([
                'email' => 'v2-tree-'.uniqid('', true).'@example.com',
                'password' => bcrypt('password'),
            ]);

            $this->root = Folder::factory()->create([
                'title' => 'Root',
                'parent_id' => null,
                'creator_id' => $this->user->id,
                'modifier_id' => $this->user->id,
            ]);

            $this->child = Folder::factory()->create([
                'title' => 'Child',
                'parent_id' => $this->root->id,
                'creator_id' => $this->user->id,
                'modifier_id' => $this->user->id,
            ]);

            $this->defineA = LedgerDefine::factory()->create([
                'title' => 'Define A',
                'folder_id' => $this->child->id,
                'creator_id' => $this->user->id,
                'modifier_id' => $this->user->id,
            ]);

            $this->defineB = LedgerDefine::factory()->create([
                'title' => 'Define B',
                'folder_id' => $this->child->id,
                'creator_id' => $this->user->id,
                'modifier_id' => $this->user->id,
            ]);

            Ledger::factory()->count(3)->create([
                'ledger_define_id' => $this->defineA->id,
                'creator_id' => $this->user->id,
                'modifier_id' => $this->user->id,
            ]);

            Folder::fixTree();
        });

        tenancy()->initialize($this->tenant);
    }

    #[Test]
    public function it_renders_folder_and_define_rows_with_counts(): void
    {
        $this->actingAs($this->user);

        $component = Livewire::test(FolderTree::class, [
            'currentFolderId' => $this->root->id,
            'selectedLedgerDefineIds' => [$this->defineA->id, $this->defineB->id],
        ]);

        $component->assertStatus(200);
        $component->assertSee('Child');
        $component->assertSee('Define A');
        $component->assertSee('Define B');

        // 対象 n/m 台帳。いまは全台帳を対象にしている。
        $component->assertSee('2/2');
        // Define A の記録件数。
        $component->assertSeeHtml('>3</span>');

        // 行の識別はフォルダと台帳で別空間にする（同じ数値 ID でも衝突しない）。
        $component->assertSeeHtml('data-ll-key="f'.$this->root->id.'"');
        $component->assertSeeHtml('data-ll-key="d'.$this->defineA->id.'"');
        $component->assertSeeHtml("visible('f".$this->root->id."')");
    }

    #[Test]
    public function the_ledger_record_count_survives_a_later_request(): void
    {
        $this->actingAs($this->user);

        $component = Livewire::test(FolderTree::class, [
            'currentFolderId' => $this->root->id,
            'selectedLedgerDefineIds' => [$this->defineA->id, $this->defineB->id],
        ]);
        // 2 回目以降の往復。モデルの集合は、この往復で復元される。
        $component->call('selectAllDefines');

        $component->assertSeeHtml('>3</span>');
    }

    #[Test]
    public function it_shows_the_target_checkbox_in_three_states(): void
    {
        $this->actingAs($this->user);

        Livewire::test(FolderTree::class, [
            'currentFolderId' => $this->root->id,
            'selectedLedgerDefineIds' => [],
        ])->assertSeeHtml('aria-checked="false"');

        Livewire::test(FolderTree::class, [
            'currentFolderId' => $this->root->id,
            'selectedLedgerDefineIds' => [$this->defineA->id, $this->defineB->id],
        ])->assertSeeHtml('aria-checked="true"');

        Livewire::test(FolderTree::class, [
            'currentFolderId' => $this->root->id,
            'selectedLedgerDefineIds' => [$this->defineA->id],
        ])->assertSeeHtml('aria-checked="mixed"');
    }

    #[Test]
    public function it_exposes_the_tri_state_map_for_the_optimistic_check(): void
    {
        $this->actingAs($this->user);

        $component = Livewire::test(FolderTree::class, [
            'currentFolderId' => $this->root->id,
            'selectedLedgerDefineIds' => [$this->defineA->id],
        ]);

        // 画面側（$wire.triMap）が楽観表示の元にする三状態。root と child は部分選択で mixed。
        $triMap = $component->get('triMap');
        $this->assertSame('mixed', $triMap['f'.$this->root->id]);
        $this->assertSame('mixed', $triMap['f'.$this->child->id]);
        $this->assertSame('true', $triMap['d'.$this->defineA->id]);
        $this->assertSame('false', $triMap['d'.$this->defineB->id]);
    }

    #[Test]
    public function it_embeds_the_name_search_index_and_the_breadcrumb(): void
    {
        $this->actingAs($this->user);

        $component = Livewire::test(FolderTree::class, [
            'currentFolderId' => $this->child->id,
            'selectedLedgerDefineIds' => [],
        ]);

        // 名前で探すは Alpine が受ける。照合に使う正規化名（小文字）を埋め込む。
        $component->assertSeeHtml('ledgerV2FolderTree(');
        $component->assertSeeHtml('define a');

        // 今いるフォルダのパンくずに、祖先と現在地が出る。
        $component->assertSeeHtml('ll-v2-tree-crumb');
        $component->assertSee('Child');
    }

    #[Test]
    public function it_dispatches_selection_and_navigation_events(): void
    {
        $this->actingAs($this->user);

        $component = Livewire::test(FolderTree::class, [
            'currentFolderId' => $this->root->id,
            'selectedLedgerDefineIds' => [],
        ]);

        $component->call('toggleFolder', $this->child->id)
            ->assertDispatched('folderIdToggled', folderId: $this->child->id);

        $component->call('toggleDefine', $this->defineA->id)
            ->assertDispatched('ledgerDefineIdToggled', ledgerDefineId: $this->defineA->id);

        $component->call('navigateTo', $this->child->id)
            ->assertDispatched('currentFolderChangeRequested', newFolderId: $this->child->id);

        $component->call('selectAllDefines')
            ->assertDispatched('ledgerScopeAllRequested');

        $component->call('selectDirectDefinesOnly')
            ->assertDispatched('ledgerScopeDirectRequested', folderId: $this->root->id);

        // 操作の往復（ハイドレート）のあとも、入れ子の行が描けていること。
        $component->assertSee('Child');
        $component->assertSee('Define A');
        $component->assertSee('Define B');
    }

    #[Test]
    public function it_shows_the_favorites_section_with_matching_folders(): void
    {
        $this->actingAs($this->user);

        $component = Livewire::test(FolderTree::class, [
            'currentFolderId' => $this->root->id,
            'selectedLedgerDefineIds' => [],
        ]);

        // お気に入りが無ければ節を出さない（モックは favs.length が条件）。
        $component->assertDontSeeHtml('data-ll-fav-section');

        $component->call('toggleFavorite', $this->child->id);

        // お気に入り節と、続くすべてのフォルダ節が出る。
        $component->assertSeeHtml('data-ll-fav-section')
            ->assertSee(__('ledger.v2_tree.favorites_section'))
            ->assertSee(__('ledger.v2_tree.all_folders_section'));

        // 外すと節ごと消える。
        $component->call('toggleFavorite', $this->child->id)
            ->assertDontSeeHtml('data-ll-fav-section');
    }

    #[Test]
    public function it_opens_the_folder_permission_and_activity_modals_for_the_current_folder(): void
    {
        $this->actingAs($this->user);

        $component = Livewire::test(FolderTree::class, [
            'currentFolderId' => $this->child->id,
            'selectedLedgerDefineIds' => [],
        ]);

        // 旧一覧のフォルダ見出しと同じ形（種別 Folder、ID、名前）で、親のモーダルを頼む。
        $component->assertSeeHtml('data-ll-folder-permission')->assertSeeHtml('data-ll-folder-activity');
        $component->call('openFolderPermission')
            ->assertDispatched('openPermissionModal', resourceType: 'Folder', resourceId: $this->child->id, title: (string) $this->child->title);
        $component->call('openFolderActivity')
            ->assertDispatched('openActivityModal', resourceType: 'Folder', resourceId: $this->child->id, title: (string) $this->child->title);
    }
}
