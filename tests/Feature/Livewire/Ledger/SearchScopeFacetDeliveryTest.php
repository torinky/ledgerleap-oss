<?php

namespace Tests\Feature\Livewire\Ledger;

use App\Enums\FolderPermissionType;
use App\Livewire\Ledger\IndexManager;
use App\Livewire\Ledger\RecordsTable;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tag;
use App\Models\User;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 結果集合のファセットが RecordsTable から IndexManager へ届くこと（ADD-20b / Issue #360）。
 *
 * 件数バッジの母集団は**本文にヒットしたレコードが属するタグ・フォルダ・台帳定義**である。
 * レコードのクエリは RecordsTable にしか無いため、そこで数えて IndexManager へ渡す。
 * IndexManager 側で別クエリを組むと、一覧とファセットで束縛が食い違う（Issue #348 と同じ形）。
 *
 * 配線は 2 段に分かれるため、テストも 2 段で固定する。
 * 1. RecordsTable が dispatch すること
 * 2. IndexManager がそれを受けてバッジを組み直すこと
 */
class SearchScopeFacetDeliveryTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private Folder $root;

    private User $user;

    private Role $role;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->root = Folder::factory()->create(['title' => 'ルート', 'parent_id' => null]);
        $this->user = User::factory()->create();
        $this->role = Role::create(['name' => 'reader-'.uniqid()]);
        $this->user->assignRole($this->role);
        $this->actingAs($this->user);
    }

    private function folder(string $title): Folder
    {
        $folder = Folder::factory()->create(['title' => $title, 'parent_id' => $this->root->id]);

        RoleFolderPermission::create([
            'role_id' => $this->role->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $this->user->id,
        ]);

        return $folder;
    }

    private function defineWithRecord(Folder $folder, string $title, string $body): LedgerDefine
    {
        $define = LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'title' => $title,
            'column_define' => [
                ['id' => 0, 'name' => 'Name', 'type' => 'text', 'order' => 1, 'display_level' => 1],
            ],
        ]);

        Ledger::factory()->create([
            'ledger_define_id' => $define->id,
            'content' => $define->normalizeByColumnDefine([0 => $body]),
        ]);

        return $define;
    }

    #[Test]
    public function records_table_dispatches_facets_for_the_matched_result_set(): void
    {
        $folder = $this->folder('作業フォルダ');
        $define = $this->defineWithRecord($folder, '点検記録', 'SagyouKeyword');

        Tag::create([
            'name' => '定期',
            'folder_id' => $folder->id,
            'ledger_define_id' => $define->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);

        // RecordsTable は #[Lazy] のため、素の test() ではプレースホルダしか描画されない
        Livewire::withoutLazyLoading();

        Livewire::test(RecordsTable::class, [
            'search' => 'SagyouKeyword',
            'selectedLedgerDefineIds' => [$define->id],
            'selectedFolderIds' => [$folder->id],
            'currentFolderId' => $folder->id,
            'tenantId' => tenant()->id,
            // 件数とファセットは 1 つのイベントで届く（skipRender の巻き添えを避けるため）
        ])->assertDispatched('ledger-records-count-updated', function (string $event, array $params) {
            return isset($params['facets']['tag'], $params['facets']['folder'], $params['facets']['ledger_define']);
        });
    }

    #[Test]
    public function index_manager_rebuilds_badges_from_the_received_facets(): void
    {
        // ヒットしたレコードが属するものを数えるため、名前が検索語を含まなくてもバッジは立つ。
        // これが「作業」で 0 ▸ 0 ▸ 0 ▸ 40 になっていた問題の反対側にあたる。
        $this->folder('倉庫');

        $component = Livewire::test(IndexManager::class)
            ->call('executeSearch', 'SagyouKeyword')
            ->call('handleSearchScopeFacets', [
                'tag' => ['total' => 2, 'overflow' => 0, 'items' => [
                    ['id' => 1, 'label' => '定期'],
                    ['id' => 2, 'label' => '重要'],
                ]],
                'folder' => ['total' => 1, 'overflow' => 0, 'items' => [
                    ['id' => 3, 'label' => '作業フォルダ'],
                ]],
                'ledger_define' => ['total' => 1, 'overflow' => 0, 'items' => [
                    ['id' => 4, 'label' => '点検記録'],
                ]],
            ]);

        $groups = $component->get('scopeCandidateGroups');

        $this->assertSame(2, $groups['tag']['total']);
        $this->assertSame(1, $groups['folder']['total']);
        $this->assertSame(1, $groups['ledger_define']['total']);
        $this->assertSame('定期', $groups['tag']['items'][0]['label']);
    }

    #[Test]
    public function badges_render_even_when_the_count_event_arrives_in_the_same_request(): void
    {
        // `receiveRecordsCount` は性能のため `skipRender()` を呼ぶ（#207 / IMP-01）。
        // ファセットも同じリクエストで届くため、素朴に実装すると
        // プロパティだけ更新されて DOM が再描画されない。実機で 0 のままだった原因。
        $this->folder('倉庫');

        $facets = [
            'tag' => ['total' => 2, 'overflow' => 0, 'items' => [['id' => 1, 'label' => '定期']]],
            'folder' => ['total' => 1, 'overflow' => 0, 'items' => [['id' => 2, 'label' => '作業フォルダ']]],
            'ledger_define' => ['total' => 1, 'overflow' => 0, 'items' => [['id' => 3, 'label' => '点検記録']]],
        ];

        $html = Livewire::test(IndexManager::class)
            ->call('executeSearch', 'SagyouKeyword')
            ->call('receiveRecordsCount', 40, $facets)
            ->html();

        $this->assertStringContainsString('data-search-scope-badge="tag"', $html);
        $this->assertStringContainsString('data-search-scope-region', $html);
    }

    #[Test]
    public function facets_survive_a_later_render_of_index_manager(): void
    {
        // 受け取ったファセットは公開プロパティに残るため、後続の再描画で 0 へ戻ってはならない。
        $this->folder('倉庫');

        Livewire::test(IndexManager::class)
            ->call('executeSearch', 'SagyouKeyword')
            ->call('handleSearchScopeFacets', [
                'tag' => ['total' => 3, 'overflow' => 0, 'items' => []],
                'folder' => ['total' => 0, 'overflow' => 0, 'items' => []],
                'ledger_define' => ['total' => 0, 'overflow' => 0, 'items' => []],
            ])
            ->call('toggleScopeKind', 'tag')
            ->assertSet('scopeCandidateGroups.tag.total', 3);
    }

    #[Test]
    public function 件数の再計算を省いた回は往復を起こさないイベントで返す(): void
    {
        // 件数カードは `wire:ignore` を持ち、イベントだけで値が変わる。
        // 署名が一致した回に黙ると、未確定へ落ちたバッジが待機表現のまま固まる（Issue #419）。
        //
        // ただし `ledger-records-count-updated` で返してはならない。あれには IndexManager 側に
        // `#[On]` リスナーが付いており、`render()` から送ると往復が自己再生する。
        // 送る → IndexManager が commit → `#[Reactive]` props で RecordsTable が同乗描画
        // → 条件不変につき再びキャッシュヒット → また送る、で無限に回る。
        // 実測では無操作のまま毎秒 1.7 往復が続き、利用者の操作がキューに埋もれた。
        $folder = $this->folder('作業フォルダ');
        $define = $this->defineWithRecord($folder, '点検記録', 'SagyouKeyword');

        Livewire::withoutLazyLoading();

        $component = Livewire::test(RecordsTable::class, [
            'search' => 'SagyouKeyword',
            'selectedLedgerDefineIds' => [$define->id],
            'selectedFolderIds' => [$folder->id],
            'currentFolderId' => $folder->id,
            'tenantId' => tenant()->id,
        ]);

        // 1 回目で署名が確定する。2 回目は再計算を省く経路へ入る。
        $component->call('$refresh')
            ->assertNotDispatched('ledger-records-count-updated')
            ->assertDispatched('ledger-records-count-settled', function (string $event, array $params) {
                return array_key_exists('total', $params);
            });
    }

    #[Test]
    public function 検索の実行は件数を未確定へ落とす合図を送る(): void
    {
        $this->folder('倉庫');

        Livewire::test(IndexManager::class)
            ->call('executeSearch', 'SagyouKeyword')
            ->assertDispatched('ledger-records-count-pending');
    }
}
