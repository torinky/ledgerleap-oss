<?php

namespace Tests\Feature\Ledger;

use App\Livewire\Ledger\V2\FolderTree;
use App\Livewire\Ledger\V2\IndexManager as IndexManagerV2;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Folder\FolderTreeDataService;
use App\Services\Ledger\ScopeExclaveResolver;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 新一覧のフォルダドロワーで、対象を今いるフォルダの外のフォルダにも広げる切替（#551）。
 *
 * 群 2。フラグを立てるテストは先頭で true にし、現行のままを固定するテストは false にする。
 * フラグが false の行と列の回帰は群 1（LedgerListV2FolderTreeTest）が受け持つ。
 * 計画は 内部の設計メモ。
 */
class LedgerListV2FolderTreeExclaveTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    protected User $user;

    protected Folder $root;

    /** 今いるフォルダ。 */
    protected Folder $child;

    /** 今いるフォルダの外（root のもう 1 つの子）。 */
    protected Folder $other;

    protected LedgerDefine $defineA;

    protected LedgerDefine $defineB;

    protected LedgerDefine $defineC;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->tenant = Tenant::factory()->create(['id' => 'test-tenant-'.uniqid('', true), 'name' => 'Test Tenant']);

        $this->tenant->run(function () {
            $this->user = User::factory()->create([
                'email' => 'v2-exclave-'.uniqid('', true).'@example.com',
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

            $this->other = Folder::factory()->create([
                'title' => 'Other',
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

            $this->defineC = LedgerDefine::factory()->create([
                'title' => 'Define C',
                'folder_id' => $this->other->id,
                'creator_id' => $this->user->id,
                'modifier_id' => $this->user->id,
            ]);

            Folder::fixTree();
        });

        tenancy()->initialize($this->tenant);
    }

    /**
     * 切り戻しの既定を固定する（S0。2026-10-18 に既定を ON へ変えた）。
     * assertTrue は厳密比較なので、値が false へ変わっても、null や文字列へ変わってもここで落ちる。
     * 止める道（env の false）は、群 1（フラグ false の回帰）と、下の false を明示する試験が固定する。
     */
    #[Test]
    public function scope_exclave_flag_defaults_to_true(): void
    {
        $this->assertTrue(config('ledgerleap.features.ledger_v2_scope_exclave'));
    }

    /**
     * フラグが false のとき、今いるフォルダの外のフォルダ行に対象のチェックは出ない（現行のまま。計画 §2.2）。
     */
    #[Test]
    public function it_hides_the_check_on_out_of_scope_rows_when_the_flag_is_off(): void
    {
        // 既定は true（2026-10-18）。止めたときの挙動は、ここで明示して守る。
        config(['ledgerleap.features.ledger_v2_scope_exclave' => false]);
        $this->actingAs($this->user);

        $html = Livewire::test(FolderTree::class, [
            'currentFolderId' => $this->child->id,
            'selectedLedgerDefineIds' => [],
        ])->html();

        // 今いるフォルダ（Child）には出る。
        $this->assertStringContainsString('ll-v2-tchk', $this->treeRowHtml($html, 'f'.$this->child->id));
        // 外のフォルダ（Other）と、その台帳（Define C）には出ない。
        $this->assertStringNotContainsString('ll-v2-tchk', $this->treeRowHtml($html, 'f'.$this->other->id));
        $this->assertStringNotContainsString('ll-v2-tchk', $this->treeRowHtml($html, 'd'.$this->defineC->id));
    }

    /**
     * フラグが true のとき、今いるフォルダの外のフォルダ行にも対象のチェックが出て、選択が三状態に反映する（S1）。
     */
    #[Test]
    public function it_shows_the_check_on_out_of_scope_folder_rows_when_the_flag_is_on(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);

        $component = Livewire::test(FolderTree::class, [
            'currentFolderId' => $this->child->id,
            'selectedLedgerDefineIds' => [$this->defineC->id],
        ]);

        // 外のフォルダ（Other）の行にもチェックが出て、配下の台帳をすべて選んでいるので true。
        $otherRow = $this->treeRowHtml($component->html(), 'f'.$this->other->id);
        $this->assertStringContainsString('ll-v2-tchk', $otherRow);
        $this->assertStringContainsString('aria-checked="true"', $otherRow);

        // 楽観表示が読む真値（triMap）にも入る。
        $this->assertSame('true', $component->get('triMap')['f'.$this->other->id]);
        // 台帳の行（Define C）にも、外のフォルダでは出ない（計画 §7 の決定。葉は今いるフォルダの外では押せない）。
        $this->assertStringNotContainsString('ll-v2-tchk', $this->treeRowHtml($component->html(), 'd'.$this->defineC->id));
    }

    /**
     * フラグが true のとき、お気に入りの節の行にも同じ対象のチェックが出る（S1）。
     */
    #[Test]
    public function it_shows_the_check_in_the_favorites_section_when_the_flag_is_on(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);

        $component = Livewire::test(FolderTree::class, [
            'currentFolderId' => $this->child->id,
            'selectedLedgerDefineIds' => [],
        ]);
        $component->call('toggleFavorite', $this->other->id);

        $html = $component->html();
        $this->assertStringContainsString('data-ll-fav-section', $html);

        // 外のフォルダをお気に入りにすると、その行にもチェックが出る。
        $favRow = $this->favoriteRowHtml($html, $this->other);
        $this->assertStringContainsString('ll-v2-tchk', $favRow);
        // 本表と同じ行キーを使うので、押したときの楽観表示も同じ値を見る。
        $this->assertStringContainsString("toggleCheck('f".$this->other->id."'", $favRow);
    }

    /**
     * フラグが false のとき、お気に入りの節の対象セルは空のまま（現行のまま。計画 §2.2）。
     */
    #[Test]
    public function it_hides_the_check_in_the_favorites_section_when_the_flag_is_off(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => false]);
        $this->actingAs($this->user);

        $component = Livewire::test(FolderTree::class, [
            'currentFolderId' => $this->child->id,
            'selectedLedgerDefineIds' => [],
        ]);
        $component->call('toggleFavorite', $this->other->id);

        $html = $component->html();
        $this->assertStringContainsString('data-ll-fav-section', $html);
        $this->assertStringNotContainsString('ll-v2-tchk', $this->favoriteRowHtml($html, $this->other));
    }

    /**
     * 薄く見せるのは、今いるフォルダの配下で対象に無いフォルダ行に限る（計画 §7 の決定）。
     * 外のフォルダは「外した」ではなく「まだ対象に無い」ので薄くしない。
     */
    #[Test]
    public function it_dims_only_in_scope_folders_that_are_not_targeted(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);

        $html = Livewire::test(FolderTree::class, [
            'currentFolderId' => $this->child->id,
            'selectedLedgerDefineIds' => [],
        ])->html();

        // 今いるフォルダ（Child）は、配下の台帳を対象にしていないので薄く見せる。
        $this->assertStringContainsString('data-ll-ex', $this->treeRowHtml($html, 'f'.$this->child->id));
        // 外のフォルダ（Other）は、まだ対象に無いだけなので薄くしない。
        $this->assertStringNotContainsString('data-ll-ex', $this->treeRowHtml($html, 'f'.$this->other->id));
    }

    /**
     * 飛地の解決（S2）。母集団は、今いるフォルダの部分木と、経路の外で対象を含む最上位の部分木の和集合になる。
     */
    #[Test]
    public function it_resolves_the_exclave_subtrees_as_the_scope(): void
    {
        $folders = app(FolderTreeDataService::class)->loadFolders();

        $scope = app(ScopeExclaveResolver::class)->resolve($folders, (int) $this->child->id, [(int) $this->defineC->id]);

        // 今いるフォルダ（Child）の A、B と、飛地（Other）の C。母集団は 3 で、そのうち 1 が対象。
        $this->assertSame(3, count($scope['defineIds']));
        $this->assertSame(1, $scope['included']);
        // 母集団の最上位は、今いるフォルダと飛地の 2 つ。
        $this->assertSame(
            [$this->child->id, $this->other->id],
            array_map(fn (Folder $folder) => $folder->id, $scope['roots']),
        );
    }

    /**
     * 経路の外の部分木に選んだ台帳が無ければ、飛地はできない（母集団は今いるフォルダの部分木だけ）。
     */
    #[Test]
    public function it_does_not_add_a_subtree_without_a_selected_define(): void
    {
        $folders = app(FolderTreeDataService::class)->loadFolders();

        $scope = app(ScopeExclaveResolver::class)->resolve($folders, (int) $this->child->id, [(int) $this->defineA->id]);

        $this->assertSame(2, count($scope['defineIds']));
        $this->assertSame(1, $scope['included']);
        $this->assertSame([$this->child->id], array_map(fn (Folder $folder) => $folder->id, $scope['roots']));
    }

    /**
     * 今いるフォルダが引けないときは母集団を空にする。
     * フラグ false の descendantsAndSelf と同じく 0 件にし、根の部分木へ吸い寄せない（S2）。
     */
    #[Test]
    public function it_returns_an_empty_scope_for_an_unknown_current_folder(): void
    {
        $folders = app(FolderTreeDataService::class)->loadFolders();

        $scope = app(ScopeExclaveResolver::class)->resolve($folders, 999999999, [(int) $this->defineC->id]);

        $this->assertSame([], $scope['roots']);
        $this->assertSame([], $scope['defineIds']);
        $this->assertSame(0, $scope['included']);
    }

    /**
     * フラグが true でも、「すべて」は飛地を捨てて今いるフォルダの配下へ戻す（§7 の決定。S2）。
     */
    #[Test]
    public function it_drops_the_exclave_when_restoring_the_whole_current_folder(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);

        Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedLedgerDefineIds', [(int) $this->defineC->id])
            ->call('selectAllInCurrentFolder')
            ->assertSet('selectedLedgerDefineIds', [$this->defineA->id, $this->defineB->id]);
    }

    /**
     * フラグが true のとき、要約は選択全体（飛地を含む）を数える（S2）。
     */
    #[Test]
    public function it_counts_the_summary_across_the_exclave_when_the_flag_is_on(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);

        $summary = Livewire::test(FolderTree::class, [
            'currentFolderId' => $this->child->id,
            'selectedLedgerDefineIds' => [$this->defineC->id],
        ])->viewData('summary');

        // 今いるフォルダ（Child）の A、B と、飛地（Other）の C。母集団は 3 で、そのうち 1 が対象。
        $this->assertSame(1, $summary['included']);
        $this->assertSame(3, $summary['total']);
        // 外しているのは、今いるフォルダで対象にしていない A、B。
        $this->assertSame(['Define A', 'Define B'], $summary['excluded']);
    }

    /**
     * フラグが false のとき、要約は今いるフォルダの配下だけを数える（現行のまま。S2 の回帰）。
     */
    #[Test]
    public function it_counts_the_summary_without_the_exclave_when_the_flag_is_off(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => false]);
        $this->actingAs($this->user);

        $summary = Livewire::test(FolderTree::class, [
            'currentFolderId' => $this->child->id,
            'selectedLedgerDefineIds' => [$this->defineC->id],
        ])->viewData('summary');

        // 今いるフォルダ（Child）の A、B だけ。外の C は数えない。
        $this->assertSame(0, $summary['included']);
        $this->assertSame(2, $summary['total']);
        $this->assertSame(['Define A', 'Define B'], $summary['excluded']);
    }

    /**
     * フラグが true のとき、畳んだレールの件数印も選択全体（飛地を含む）を数え、要約と一致する（S2、計画 §2.4）。
     */
    #[Test]
    public function it_counts_the_rail_badge_across_the_exclave_when_the_flag_is_on(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);
        // レールは読み取れるフォルダの台帳だけを数える。台帳を持つのは root の配下なので、root に読み取り権限を与える。
        $this->grantTenantAccess($this->user, $this->tenant);

        $html = Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedLedgerDefineIds', [$this->defineC->id])
            ->html();

        $this->assertSame('1/3', $this->railBadgeCount($html));
    }

    /**
     * フラグが false のとき、レールの件数印は今いるフォルダの配下だけを数える（現行のまま。S2 の回帰）。
     */
    #[Test]
    public function it_counts_the_rail_badge_without_the_exclave_when_the_flag_is_off(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => false]);
        $this->actingAs($this->user);
        // フラグが true のときのテストと同じ権限で数える（差がフラグだけになるようにする）。
        $this->grantTenantAccess($this->user, $this->tenant);

        $html = Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedLedgerDefineIds', [$this->defineC->id])
            ->html();

        $this->assertSame('0/2', $this->railBadgeCount($html));
    }

    /**
     * 対象が今いるフォルダーの配下すべて（既定）のときは、尋ねずに移る（S3、計画 §2.5）。
     */
    #[Test]
    public function it_moves_without_asking_when_the_target_is_the_whole_current_folder(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);

        $component = Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedFolderIds', [$this->child->id])
            ->set('selectedLedgerDefineIds', [$this->defineA->id, $this->defineB->id])
            ->call('changeCurrentFolder', $this->other->id);

        $component->assertSet('movePendingFolderId', null);
        $component->assertSet('currentFolderId', $this->other->id);
        // 対象は移動先の配下すべてへ戻る（現行と同じ）。
        $component->assertSet('selectedLedgerDefineIds', [$this->defineC->id]);
    }

    /**
     * 対象を一部だけ選んでいるとき（既定と違うとき）も尋ねる（2026-10-18。利用者の指摘）。
     * 台帳を持たないフォルダーを 1 つだけ選んだ場合も、黙って移ると選択が消えていた。
     */
    #[Test]
    public function it_asks_before_moving_when_only_part_of_the_current_folder_is_selected(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);

        // 今いるフォルダー（Child）の配下のフォルダーはそのままで、台帳 A だけを外した（三状態の mixed）。
        $component = Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedFolderIds', [$this->child->id])
            ->set('selectedLedgerDefineIds', [])
            ->call('changeCurrentFolder', $this->other->id);

        $component->assertSet('movePendingFolderId', $this->other->id);
        $component->assertSet('currentFolderId', $this->child->id);
    }

    /**
     * 「対象に足す」は、移す前の対象に移り先の配下を足す（2026-10-18。利用者の指摘）。
     * 移す前の対象をそのまま使うだけでは、押したフォルダーの配下が対象から漏れ、押してもチェックが付かない。
     * ここでは、対象に入れてあるフォルダー（Other）の台帳が、まだ選ばれていない状態から移る。
     */
    #[Test]
    public function it_adds_the_destination_subtree_to_the_target_when_choosing_to_add(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);

        $component = Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedFolderIds', [$this->child->id, $this->other->id])
            ->set('selectedLedgerDefineIds', [$this->defineA->id])
            ->call('changeCurrentFolder', $this->other->id)
            ->call('keepScopeAndMove');

        // 移す前の A は残り、移り先（Other）の台帳 C が足される。
        $component->assertSet('selectedLedgerDefineIds', [$this->defineA->id, $this->defineC->id]);
        // 対象のフォルダーの集合は、今いるフォルダー（Other）の部分木と、飛地（Child）の部分木。
        $component->assertSet('selectedFolderIds', [$this->child->id, $this->other->id]);
        $component->assertSet('currentFolderId', $this->other->id);
    }

    /**
     * 「対象に足す」で、台帳を持たないフォルダーのチェックが外れない（2026-10-18。利用者の指摘）。
     * 母集団の規則は台帳から部分木をたどるため、台帳を持たないフォルダーは母集団に出てこない。
     * 移す前に対象へ入れてあったフォルダーは、そのまま残す。
     */
    #[Test]
    public function it_keeps_a_checked_folder_without_ledgers_when_choosing_to_add(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);

        $empty = $this->makeEmptyFolder('台帳なし', $this->root);

        $component = Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedFolderIds', [$this->child->id, $empty->id])
            ->set('selectedLedgerDefineIds', [$this->defineA->id, $this->defineB->id])
            ->call('changeCurrentFolder', $this->other->id)
            ->call('keepScopeAndMove');

        $this->assertContains($empty->id, $component->get('selectedFolderIds'));
        $component->assertSet('selectedLedgerDefineIds', [$this->defineA->id, $this->defineB->id, $this->defineC->id]);
    }

    /**
     * 対象が今いるフォルダの外にもあるときは、移さずに 3 択を出す（S3、計画 §2.5）。
     */
    #[Test]
    public function it_asks_before_moving_when_the_target_is_outside_the_current_folder(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);

        $component = Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedLedgerDefineIds', [$this->defineC->id])
            ->call('changeCurrentFolder', $this->other->id);

        // 尋ねている間は、今いるフォルダも対象も動かさない。
        $component->assertSet('movePendingFolderId', $this->other->id);
        $component->assertSet('currentFolderId', $this->child->id);
        $component->assertSet('selectedLedgerDefineIds', [$this->defineC->id]);
    }

    /**
     * 「対象に足す」で、今いるフォルダだけが移り、対象は移す前のまま（S3、計画 §3 S3）。
     */
    #[Test]
    public function it_keeps_the_target_when_choosing_to_keep_the_exclave(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);

        $component = Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedLedgerDefineIds', [$this->defineA->id, $this->defineC->id])
            ->call('changeCurrentFolder', $this->other->id)
            ->call('keepScopeAndMove');

        $component->assertSet('movePendingFolderId', null);
        $component->assertSet('showMoveScopeModal', false);
        $component->assertSet('currentFolderId', $this->other->id);
        // 対象は移す前と同じ（今いるフォルダの A と、飛地の C）。
        $component->assertSet('selectedLedgerDefineIds', [$this->defineA->id, $this->defineC->id]);
        // 対象のフォルダの集合も、今いるフォルダの部分木（Other）と飛地の部分木（Child）に揃う。
        $component->assertSet('selectedFolderIds', [$this->child->id, $this->other->id]);
    }

    /**
     * 「対象を置き換える」で、対象は移動先の配下すべてへ戻る（現行と同じ。S3、計画 §3 S3）。
     */
    #[Test]
    public function it_resets_the_target_to_the_destination_when_choosing_to_discard_the_exclave(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);

        $component = Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedLedgerDefineIds', [$this->defineA->id, $this->defineC->id])
            ->call('changeCurrentFolder', $this->other->id)
            ->call('discardScopeAndMove');

        $component->assertSet('movePendingFolderId', null);
        $component->assertSet('showMoveScopeModal', false);
        $component->assertSet('currentFolderId', $this->other->id);
        // 今いるフォルダの A は捨て、移動先の配下の C だけが残る。
        $component->assertSet('selectedLedgerDefineIds', [$this->defineC->id]);
    }

    /**
     * 「やめる」で、今いるフォルダも対象も動かさない（S3）。
     */
    #[Test]
    public function it_changes_nothing_when_cancelling_the_move(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);

        $component = Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedLedgerDefineIds', [$this->defineA->id, $this->defineC->id])
            ->call('changeCurrentFolder', $this->other->id)
            ->call('cancelScopeMove');

        $component->assertSet('movePendingFolderId', null);
        $component->assertSet('showMoveScopeModal', false);
        $component->assertSet('currentFolderId', $this->child->id);
        $component->assertSet('selectedLedgerDefineIds', [$this->defineA->id, $this->defineC->id]);
    }

    /**
     * フラグが false のときは、外に対象があっても尋ねずに移る（現行のまま。S3 の回帰）。
     */
    #[Test]
    public function it_moves_without_asking_when_the_flag_is_off(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => false]);
        $this->actingAs($this->user);

        $component = Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedLedgerDefineIds', [$this->defineA->id])
            ->call('changeCurrentFolder', $this->other->id);

        $component->assertSet('movePendingFolderId', null);
        $component->assertSet('currentFolderId', $this->other->id);
        $component->assertSet('selectedLedgerDefineIds', [$this->defineC->id]);
    }

    /**
     * 今いるフォルダをもう一度押したときは、移り先が同じなので尋ねない（S3、計画 §3 S3）。
     */
    #[Test]
    public function it_does_not_ask_when_pressing_the_current_folder_again(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);

        $component = Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedLedgerDefineIds', [$this->defineC->id])
            ->call('changeCurrentFolder', $this->child->id);

        $component->assertSet('movePendingFolderId', null);
        $component->assertSet('currentFolderId', $this->child->id);
        $component->assertSet('selectedLedgerDefineIds', [$this->defineC->id]);
    }

    /**
     * 3 択のダイアログは、尋ねているときだけ開き、3 つの選択を持つ（S3）。
     * 部品は maryUI のモーダル（ほかの確認と同じ）なので、配線は常に画面にあり、開閉は値で決まる。
     */
    #[Test]
    public function it_renders_the_three_choices_only_while_asking(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);

        $component = Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedLedgerDefineIds', [$this->defineC->id]);

        // 尋ねていないときは開かない。
        $component->assertSet('showMoveScopeModal', false);

        $html = $component->html();
        $this->assertStringContainsString('wire:click="keepScopeAndMove"', $html);
        $this->assertStringContainsString('wire:click="discardScopeAndMove"', $html);
        $this->assertStringContainsString('wire:click="cancelScopeMove"', $html);

        $component->call('changeCurrentFolder', $this->other->id);

        $component->assertSet('showMoveScopeModal', true);
        $component->assertSet('movePendingFolderId', $this->other->id);
    }

    /**
     * ダイアログを閉じた（×、Esc、背景）ときは、尋ねている移動先も捨てる（#551）。
     * 残すと、次に別のフォルダーを押したときに古い移動先へ移ってしまう。
     */
    #[Test]
    public function it_drops_the_pending_move_when_the_dialog_is_closed(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);

        $component = Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedLedgerDefineIds', [$this->defineC->id])
            ->call('changeCurrentFolder', $this->other->id)
            ->set('showMoveScopeModal', false);

        $component->assertSet('movePendingFolderId', null);
        $component->assertSet('currentFolderId', $this->child->id);
    }

    /**
     * フラグが true のとき、読めないフォルダを対象へ足さない（S4、計画 §2.6）。
     */
    #[Test]
    public function it_does_not_add_an_unreadable_folder_when_the_flag_is_on(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);
        // 権限を与えないので、どのフォルダも読めない。

        $component = Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedFolderIds', [])
            ->set('selectedLedgerDefineIds', [])
            ->call('toggleFolderId', $this->other->id);

        $this->assertSame([], $component->get('selectedFolderIds'));
        $this->assertSame([], $component->get('selectedLedgerDefineIds'));
    }

    /**
     * フラグが true でも、読めるフォルダは対象へ足せる（S4。足す経路を塞いでいないこと）。
     */
    #[Test]
    public function it_adds_a_readable_folder_when_the_flag_is_on(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);
        // ツリーの根に読み取り権限を与えると、その配下（Child、Other）も読める。
        $this->grantTenantAccess($this->user, $this->tenant);

        $component = Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedFolderIds', [])
            ->set('selectedLedgerDefineIds', [])
            ->call('toggleFolderId', $this->other->id);

        $this->assertSame([$this->other->id], $component->get('selectedFolderIds'));
        $this->assertSame([$this->defineC->id], $component->get('selectedLedgerDefineIds'));
    }

    /**
     * フラグが false のときは、読めないフォルダも現行どおり足せる（S4 の回帰）。
     */
    #[Test]
    public function it_adds_an_unreadable_folder_when_the_flag_is_off(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => false]);
        $this->actingAs($this->user);

        $component = Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedFolderIds', [])
            ->set('selectedLedgerDefineIds', [])
            ->call('toggleFolderId', $this->other->id);

        $this->assertSame([$this->other->id], $component->get('selectedFolderIds'));
        $this->assertSame([$this->defineC->id], $component->get('selectedLedgerDefineIds'));
    }

    /**
     * フラグが true でも、対象から外す操作は権限を問わない（S4。片付けられるように）。
     */
    #[Test]
    public function it_still_removes_an_unreadable_folder_when_the_flag_is_on(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);

        $component = Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedFolderIds', [$this->other->id])
            ->set('selectedLedgerDefineIds', [$this->defineC->id])
            ->call('toggleFolderId', $this->other->id);

        $this->assertSame([], $component->get('selectedFolderIds'));
        $this->assertSame([], $component->get('selectedLedgerDefineIds'));
    }

    /**
     * フラグが true でも、ID 1（すべて）の選択を空にする操作は権限を問わない（S4）。
     * 基底の `$folderId == 1` の枝であり、足す経路ではない。
     */
    #[Test]
    public function it_still_clears_the_selection_with_id_1_when_the_flag_is_on(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);

        $component = Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedFolderIds', [$this->other->id])
            ->set('selectedLedgerDefineIds', [$this->defineC->id])
            ->call('toggleFolderId', 1);

        $this->assertSame([], $component->get('selectedFolderIds'));
        $this->assertSame([], $component->get('selectedLedgerDefineIds'));
    }

    /**
     * 公開プロパティを偽装しても、トグル経由で読めないフォルダを足せない（S4。Issue #321 の教訓）。
     * 「すでに対象」の枝は、基底でも外す枝にしか結びつかない。
     */
    #[Test]
    public function it_does_not_add_an_unreadable_folder_when_the_client_fakes_the_selected_folders(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);
        // 権限は与えない。クライアントが対象の状態を偽装した想定にする。

        $component = Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedFolderIds', [$this->child->id])
            ->set('selectedLedgerDefineIds', [])
            ->call('toggleFolderId', $this->other->id);

        // 読めない Other の台帳は足せない。
        $this->assertNotContains($this->defineC->id, $component->get('selectedLedgerDefineIds'));
        // 偽装した値は、外す枝にも入らないのでそのまま残る。
        $this->assertContains($this->child->id, $component->get('selectedFolderIds'));
    }

    /**
     * 台帳を持たないフォルダーでも、対象に入れれば行の印は残る（#551 の検証での指摘）。
     * 台帳の有無で三状態を決めると、押して対象に入れても外れたままに見え、応答の後に印が外れる。
     */
    #[Test]
    public function it_keeps_the_check_on_a_folder_without_ledgers_when_the_flag_is_on(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);

        $empty = $this->makeEmptyFolder('空のフォルダ');
        $unselected = $this->makeEmptyFolder('空のフォルダ 2');

        $component = Livewire::test(FolderTree::class, [
            'currentFolderId' => $this->child->id,
            'selectedLedgerDefineIds' => [],
            'selectedFolderIds' => [$empty->id],
        ]);

        // 対象に入れた台帳の無いフォルダーは true。
        $row = $this->treeRowHtml($component->html(), 'f'.$empty->id);
        $this->assertStringContainsString('aria-checked="true"', $row);
        $this->assertSame('true', $component->get('triMap')['f'.$empty->id]);

        // 対象に入れていない台帳の無いフォルダーは false のまま。
        $this->assertSame('false', $component->get('triMap')['f'.$unselected->id]);
    }

    /**
     * 台帳を持たないフォルダーの印は、続く往復でも残る（押した後に外れない）。
     */
    #[Test]
    public function it_keeps_the_check_on_a_folder_without_ledgers_after_a_later_request(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);

        $empty = $this->makeEmptyFolder('空のフォルダ');

        $component = Livewire::test(FolderTree::class, [
            'currentFolderId' => $this->child->id,
            'selectedLedgerDefineIds' => [],
            'selectedFolderIds' => [$this->child->id, $empty->id],
        ]);

        // 別の往復（お気に入りの切り替え）を挟んでも、印は true のまま。
        $component->call('toggleFavorite', $empty->id)->call('toggleFavorite', $empty->id);

        $this->assertSame('true', $component->get('triMap')['f'.$empty->id]);
        $this->assertStringContainsString('aria-checked="true"', $this->treeRowHtml($component->html(), 'f'.$empty->id));
    }

    /**
     * 台帳を持たないフォルダーのお気に入りの行も、本表と同じ印になる（S1 と同じ行を使う）。
     */
    #[Test]
    public function it_keeps_the_check_on_a_favorite_folder_without_ledgers(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);

        $empty = $this->makeEmptyFolder('空のフォルダ');

        $component = Livewire::test(FolderTree::class, [
            'currentFolderId' => $this->child->id,
            'selectedLedgerDefineIds' => [],
            'selectedFolderIds' => [$empty->id],
        ]);
        $component->call('toggleFavorite', $empty->id);

        $this->assertStringContainsString('aria-checked="true"', $this->favoriteRowHtml($component->html(), $empty));
    }

    /**
     * フラグが false でも、今いるフォルダーの配下の台帳を持たないフォルダーは、対象に入れれば印が残る。
     * 現行の見た目から変える唯一の点（計画 §7 の是正）。フラグは #551 の切替であり、この不具合の切替ではない。
     */
    #[Test]
    public function it_keeps_the_check_on_an_in_scope_folder_without_ledgers_when_the_flag_is_off(): void
    {
        $this->actingAs($this->user);

        // 今いるフォルダーの配下に、台帳を持たないフォルダーを作る。
        $empty = $this->makeEmptyFolder('空のフォルダ', $this->child);

        $component = Livewire::test(FolderTree::class, [
            'currentFolderId' => $this->child->id,
            'selectedLedgerDefineIds' => [],
            'selectedFolderIds' => [$empty->id],
        ]);

        $this->assertSame('true', $component->get('triMap')['f'.$empty->id]);
    }

    /**
     * 押した分をまとめて送ると、ツリーは 1 通のイベントにまとめ、押した順のまま親へ渡す（#551）。
     * 押すたびに 1 往復すると、複数入れるほど待ち時間が積み上がる。
     */
    #[Test]
    public function it_sends_the_buffered_toggles_in_one_event_in_the_order_pressed(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);

        $ops = [
            ['kind' => 'folder', 'id' => $this->other->id, 'on' => true],
            ['kind' => 'define', 'id' => $this->defineA->id, 'on' => false],
            ['kind' => 'folder', 'id' => $this->child->id, 'on' => true],
        ];

        Livewire::test(FolderTree::class, [
            'currentFolderId' => $this->child->id,
            'selectedLedgerDefineIds' => [],
            'selectedFolderIds' => [$this->child->id],
        ])
            ->call('requestScopeToggles', $ops)
            ->assertDispatched('scopeTogglesRequested', ops: $ops);
    }

    /**
     * 押した分を送る 1 通は描き直しを伴わない（#551）。押した回数だけ一覧を描き直さないためである。
     * 描き直しは renderScopeChanges の 1 通だけが行う。
     */
    #[Test]
    public function it_does_not_redraw_the_tree_when_sending_the_buffered_toggles(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);

        $component = Livewire::test(FolderTree::class, [
            'currentFolderId' => $this->child->id,
            'selectedLedgerDefineIds' => [],
            'selectedFolderIds' => [$this->child->id],
        ])->call('requestScopeToggles', [['kind' => 'folder', 'id' => $this->other->id, 'on' => true]]);

        $component->assertRenderSkipped();
    }

    /**
     * 押した分を適用する 1 通も描き直しを伴わない（#551）。
     */
    #[Test]
    public function it_does_not_redraw_the_list_when_applying_the_buffered_toggles(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);

        $component = Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedFolderIds', [$this->child->id])
            ->set('selectedLedgerDefineIds', [$this->defineA->id])
            ->call('applyScopeToggles', [['kind' => 'folder', 'id' => $this->other->id, 'on' => true]]);

        $component->assertRenderSkipped();
    }

    /**
     * 描き直しの 1 通は、ツリーと親の両方に届く（#551）。画面側は手が止まってから 1 回だけこれを呼ぶ。
     */
    #[Test]
    public function it_redraws_once_when_the_render_is_requested(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);

        Livewire::test(FolderTree::class, [
            'currentFolderId' => $this->child->id,
            'selectedLedgerDefineIds' => [],
            'selectedFolderIds' => [$this->child->id],
        ])
            ->call('renderScopeChanges')
            ->assertDispatched('scopeChangesRequested')
            ->assertRenderNotSkipped();

        Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->call('renderScopeChanges')
            ->assertRenderNotSkipped();
    }

    /**
     * まとめて送られた分は、親が 1 通で適用する（#551）。
     * 読めるフォルダーの追加（配下の台帳ごと）と、台帳 1 つの追加が、1 通で両方効く。
     */
    #[Test]
    public function it_applies_the_buffered_toggles_in_one_request(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);
        $this->grantTenantAccess($this->user, $this->tenant);

        $component = Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedFolderIds', [$this->child->id])
            ->set('selectedLedgerDefineIds', [$this->defineA->id])
            ->call('applyScopeToggles', [
                ['kind' => 'folder', 'id' => $this->other->id, 'on' => true],
                ['kind' => 'define', 'id' => $this->defineB->id, 'on' => true],
            ]);

        // 読める Other は配下の Define C ごと入り、続けて押した Define B も入る。
        $this->assertSame([$this->child->id, $this->other->id], $component->get('selectedFolderIds'));
        $this->assertSame([$this->defineA->id, $this->defineB->id, $this->defineC->id], $component->get('selectedLedgerDefineIds'));
        // 記録は後回しにする（骨組みを出し、次の往復で読む）。
        $this->assertTrue($component->get('recordsPending'));
    }

    /**
     * 押した後と同じ状態の行は、何度受けても何もしない（#551）。状態で受けるので、同じ 1 通を繰り返しても変わらない。
     * 変えるものが無いので、記録も描き直さない。
     */
    #[Test]
    public function it_does_nothing_for_rows_already_in_the_pressed_state(): void
    {
        $this->actingAs($this->user);

        $component = Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedFolderIds', [$this->child->id])
            ->set('selectedLedgerDefineIds', [$this->defineA->id])
            ->call('applyScopeToggles', [
                ['kind' => 'folder', 'id' => $this->child->id, 'on' => true],
                ['kind' => 'define', 'id' => $this->defineA->id, 'on' => true],
            ]);

        $this->assertSame([$this->child->id], $component->get('selectedFolderIds'));
        $this->assertSame([$this->defineA->id], $component->get('selectedLedgerDefineIds'));
        $this->assertFalse($component->get('recordsPending'));
    }

    /**
     * 親と子を続けて外したときに、子が戻らない（#551。状態で送る理由そのもの）。
     * 切り替えとして受けると、親を外した分で子はすでに外れているため、子の分が「外れている → 入れる」になり、
     * 押していないのに入り直す。台帳の行も同じで、親を外すと配下の台帳は外れているため、同じことが起きる。
     */
    #[Test]
    public function it_does_not_put_back_a_child_when_the_parent_and_child_are_pressed_off(): void
    {
        $this->actingAs($this->user);

        $grandchild = $this->makeEmptyFolder('孫のフォルダ', $this->other);

        $component = Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedFolderIds', [$this->child->id, $this->other->id, $grandchild->id])
            ->set('selectedLedgerDefineIds', [$this->defineA->id, $this->defineC->id])
            ->call('applyScopeToggles', [
                ['kind' => 'folder', 'id' => $this->other->id, 'on' => false],
                ['kind' => 'folder', 'id' => $grandchild->id, 'on' => false],
                ['kind' => 'define', 'id' => $this->defineC->id, 'on' => false],
            ]);

        $this->assertSame([$this->child->id], $component->get('selectedFolderIds'));
        $this->assertSame([$this->defineA->id], $component->get('selectedLedgerDefineIds'));
    }

    /**
     * まとめて送った中に読めないフォルダーがあっても、その 1 件だけを見送り、残りは適用する（S4、#551）。
     * すべて見送ったときは、変えるものが無いので記録も描き直さない。
     */
    #[Test]
    public function it_skips_an_unreadable_folder_in_a_batch_without_stopping_the_rest(): void
    {
        config(['ledgerleap.features.ledger_v2_scope_exclave' => true]);
        $this->actingAs($this->user);
        // 権限を与えないので、どのフォルダーも読めない。

        $component = Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedFolderIds', [$this->child->id])
            ->set('selectedLedgerDefineIds', [$this->defineA->id])
            ->call('applyScopeToggles', [
                ['kind' => 'folder', 'id' => $this->other->id, 'on' => true],
                ['kind' => 'define', 'id' => $this->defineB->id, 'on' => true],
            ]);

        // 読めない Other は入らないが、台帳 1 つの追加は効く。
        $this->assertSame([$this->child->id], $component->get('selectedFolderIds'));
        $this->assertSame([$this->defineA->id, $this->defineB->id], $component->get('selectedLedgerDefineIds'));

        // すべて見送ったときは、記録の描き直しを頼まない。
        $only = Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedFolderIds', [$this->child->id])
            ->set('selectedLedgerDefineIds', [$this->defineA->id])
            ->call('applyScopeToggles', [['kind' => 'folder', 'id' => $this->other->id, 'on' => true]]);

        $this->assertSame([$this->child->id], $only->get('selectedFolderIds'));
        $this->assertFalse($only->get('recordsPending'));
    }

    /**
     * 画面から来る値は信用しない。知らない種類、状態が真偽でない要素、0 以下の ID、配列でない要素は見送る（#551）。
     */
    #[Test]
    public function it_ignores_unknown_kinds_and_bad_values(): void
    {
        $this->actingAs($this->user);

        $component = Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->set('selectedFolderIds', [$this->child->id])
            ->set('selectedLedgerDefineIds', [$this->defineA->id])
            ->call('applyScopeToggles', [
                'not-an-array',
                ['kind' => 'folder', 'id' => 0, 'on' => true],
                ['kind' => 'folder', 'id' => -3, 'on' => true],
                // 正の整数だけを通す。文字列、小数、配列、真偽は、正の整数に見えても通さない。
                ['kind' => 'folder', 'id' => (string) $this->other->id, 'on' => true],
                ['kind' => 'folder', 'id' => (float) $this->other->id + 0.5, 'on' => true],
                ['kind' => 'folder', 'id' => [$this->other->id], 'on' => true],
                ['kind' => 'folder', 'id' => true, 'on' => true],
                ['kind' => 'folder', 'id' => $this->other->id],
                ['kind' => 'folder', 'id' => $this->other->id, 'on' => 'true'],
                ['kind' => 'unknown', 'id' => $this->other->id, 'on' => true],
                ['id' => $this->other->id, 'on' => true],
                ['kind' => 'define', 'id' => $this->defineB->id, 'on' => 1],
            ]);

        $this->assertSame([$this->child->id], $component->get('selectedFolderIds'));
        $this->assertSame([$this->defineA->id], $component->get('selectedLedgerDefineIds'));
        $this->assertFalse($component->get('recordsPending'));

        // 配列でない値が来ても落ちない。
        Livewire::test(IndexManagerV2::class, ['folderId' => $this->child->id])
            ->call('applyScopeToggles', 'not-an-array');
    }

    /**
     * 台帳を持たないフォルダーを作る（検証での指摘の再現に使う）。
     * 既定の親は今いるフォルダーの外（outer）にする。
     */
    private function makeEmptyFolder(string $title, ?Folder $parent = null): Folder
    {
        $folder = Folder::factory()->create([
            'title' => $title,
            'parent_id' => ($parent ?? $this->other)->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);

        Folder::fixTree();

        return $folder;
    }

    /**
     * ツリーの本表の 1 行を切り出す。
     */
    private function treeRowHtml(string $html, string $key): string
    {
        return $this->sliceRow($html, 'data-ll-key="'.$key.'"');
    }

    /**
     * お気に入りの節の 1 行を切り出す。
     */
    private function favoriteRowHtml(string $html, Folder $folder): string
    {
        return $this->sliceRow($html, 'data-ll-fav-key="f'.$folder->id.'"');
    }

    /**
     * 畳んだレールの対象アイコンの件数印（ll-rail-cnt）の中身を切り出す。
     * お気に入りの印も同じ class を使うため、対象（scope）のボタンに限って探す。
     */
    private function railBadgeCount(string $html): string
    {
        $scopeStart = strpos($html, "toggleRail('scope'");
        $this->assertNotFalse($scopeStart, 'scope のレールのボタンが見つからない');

        $buttonEnd = strpos($html, '</button>', $scopeStart);
        $this->assertNotFalse($buttonEnd, 'scope のレールのボタンの終わりが見つからない');

        $matched = preg_match('/class="ll-rail-cnt"[^>]*>([^<]+)</', substr($html, $scopeStart, $buttonEnd - $scopeStart), $matches);
        $this->assertSame(1, $matched, 'll-rail-cnt が見つからない');

        return $matches[1];
    }

    /**
     * 行の識別子から、その行の div の閉じまでを切り出す。
     * 行の div は入れ子の div を持たない（中身は span、i、button）ので、最初の閉じを終わりにする。
     */
    private function sliceRow(string $html, string $needle): string
    {
        $start = strpos($html, $needle);
        $this->assertNotFalse($start, "行が見つからない: {$needle}");
        $end = strpos($html, '</div>', $start);
        $this->assertNotFalse($end, "行の終わりが見つからない: {$needle}");

        return substr($html, $start, $end - $start);
    }
}
