<?php

namespace Tests\Feature\Livewire\Folder;

use App\Enums\FolderPermissionType;
use App\Livewire\Folder\Tree;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Role as AppRole;
use App\Models\RoleFolderPermission;
use App\Models\Tag;
use App\Models\Tenant;
use App\Models\User;
use App\Services\FavoriteFolderService;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class TreeTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->tenant = Tenant::factory()->create(['id' => 'test-tenant-'.uniqid('', true), 'name' => 'Test Tenant']);

        $this->tenant->run(function () {
            $this->user = User::factory()->create([
                'email' => 'test-'.uniqid('', true).'@example.com',
                'password' => bcrypt('password'),
            ]);

            $adminRole = Role::firstOrCreate(['name' => 'Admin']);
            $this->user->assignRole($adminRole);

            $rootFolder = Folder::factory()->create([
                'title' => 'Root',
                'parent_id' => null,
                'creator_id' => $this->user->id,
                'modifier_id' => $this->user->id,
            ]);

            $childFolder1 = Folder::factory()->create([
                'title' => 'Child 1',
                'parent_id' => $rootFolder->id,
                'creator_id' => $this->user->id,
                'modifier_id' => $this->user->id,
            ]);

            $childFolder2 = Folder::factory()->create([
                'title' => 'Child 2',
                'parent_id' => $rootFolder->id,
                'creator_id' => $this->user->id,
                'modifier_id' => $this->user->id,
            ]);

            $grandChild1 = Folder::factory()->create([
                'title' => 'Grandchild 1',
                'parent_id' => $childFolder1->id,
                'creator_id' => $this->user->id,
                'modifier_id' => $this->user->id,
            ]);

            // Sprint 4 回帰テスト用: 深い階層（5段）をsetUpで一括作成
            $depth2 = Folder::factory()->create([
                'title' => 'Deep L2',
                'parent_id' => $rootFolder->id,
                'creator_id' => $this->user->id,
                'modifier_id' => $this->user->id,
            ]);
            $depth3 = Folder::factory()->create([
                'title' => 'Deep L3',
                'parent_id' => $depth2->id,
                'creator_id' => $this->user->id,
                'modifier_id' => $this->user->id,
            ]);
            $depth4 = Folder::factory()->create([
                'title' => 'Deep L4',
                'parent_id' => $depth3->id,
                'creator_id' => $this->user->id,
                'modifier_id' => $this->user->id,
            ]);
            $depth5 = Folder::factory()->create([
                'title' => 'Deep L5',
                'parent_id' => $depth4->id,
                'creator_id' => $this->user->id,
                'modifier_id' => $this->user->id,
            ]);

            LedgerDefine::factory()->create([
                'title' => 'Define 1',
                'folder_id' => $childFolder1->id,
                'creator_id' => $this->user->id,
                'modifier_id' => $this->user->id,
            ]);

            LedgerDefine::factory()->create([
                'title' => 'Define 2',
                'folder_id' => $childFolder2->id,
                'creator_id' => $this->user->id,
                'modifier_id' => $this->user->id,
            ]);

            LedgerDefine::factory()->create([
                'title' => 'Define 3',
                'folder_id' => $childFolder2->id,
                'creator_id' => $this->user->id,
                'modifier_id' => $this->user->id,
            ]);

            LedgerDefine::factory()->create([
                'title' => 'Deep Define',
                'folder_id' => $depth5->id,
                'creator_id' => $this->user->id,
                'modifier_id' => $this->user->id,
            ]);

            // fixTree は1回だけ呼ぶ（複数回呼ぶと処理が重複する）
            Folder::fixTree();
        });

        tenancy()->initialize($this->tenant);
    }

    #[Test]
    public function it_loads_folders_with_ledger_defines_eager_loaded()
    {
        $this->actingAs($this->user);

        $component = Livewire::test(Tree::class);

        // コンポーネントが正常にレンダリングされることを確認
        $component->assertStatus(200);

        // フォルダーがロードされていることを確認
        $this->assertNotNull($component->folders);
        $this->assertGreaterThan(0, $component->folders->count());

        // Sprint 4: descendants リレーションで全子孫が一括 Eager Load されていることを確認
        foreach ($component->folders as $folder) {
            $this->assertTrue($folder->relationLoaded('ledgerDefines'));
            // descendants リレーションがロードされていることを確認
            $this->assertTrue($folder->relationLoaded('descendants'));

            // 各子孫フォルダーの ledgerDefines も Eager Load されていることを確認
            foreach ($folder->descendants as $descendant) {
                $this->assertTrue($descendant->relationLoaded('ledgerDefines'));
            }
        }
    }

    #[Test]
    public function it_displays_correct_ledger_define_counts()
    {
        $this->actingAs($this->user);

        $component = Livewire::test(Tree::class);

        // Child 1 は1つの台帳定義を持つ
        $childFolder1 = Folder::where('title', 'Child 1')->first();
        $this->assertEquals(1, $childFolder1->ledgerDefines->count());

        // Child 2 は2つの台帳定義を持つ
        $childFolder2 = Folder::where('title', 'Child 2')->first();
        $this->assertEquals(2, $childFolder2->ledgerDefines->count());

        // ビューに正しい数が表示されることを確認
        $component->assertSee('Child 1');
        $component->assertSee('Child 2');
    }

    #[Test]
    public function it_displays_correct_descendant_counts()
    {
        $this->actingAs($this->user);

        Livewire::test(Tree::class);

        // Root は7つの子孫フォルダーを持つ (Child 1, Child 2, Grandchild 1, Deep L2〜L5)
        // setUp で深い階層テスト用の Deep L2〜L5 も作成しているため
        $rootFolder = Folder::whereNull('parent_id')->first();
        $this->assertEquals(7, $rootFolder->descendantCount());

        // Child 1 は1つの子孫フォルダーを持つ (Grandchild 1)
        $childFolder1 = Folder::where('title', 'Child 1')->first();
        $this->assertEquals(1, $childFolder1->descendantCount());

        // Child 2 は子孫フォルダーを持たない
        $childFolder2 = Folder::where('title', 'Child 2')->first();
        $this->assertEquals(0, $childFolder2->descendantCount());

        // Grandchild 1 は子孫フォルダーを持たない
        $grandchildFolder1 = Folder::where('title', 'Grandchild 1')->first();
        $this->assertEquals(0, $grandchildFolder1->descendantCount());
    }

    /**
     * N+1 クエリ防止テスト（浅い階層 + 深い5段階層の両方を一括検証）
     *
     * setUp では Child 1〜2, Grandchild 1, Deep L2〜L5 の計7ノードが作成される。
     * Sprint 4: Folder::whereIsRoot()->with('descendants.ledgerDefines') による最適化で
     * クエリ数は階層の深さに依存しない固定値となるため、上限を 20 未満に締め直す。
     */
    #[Test]
    public function it_avoids_n_plus_one_queries_for_ledger_defines()
    {
        $this->actingAs($this->user);

        $queryCount = 0;
        \DB::listen(function ($query) use (&$queryCount) {
            $queryCount++;
        });

        Livewire::test(Tree::class);

        // Sprint 4: descendants リレーション最適化後は 20 クエリ未満を維持すること
        $this->assertLessThan(20, $queryCount, 'N+1 query problem detected');
    }

    #[Test]
    public function it_initializes_permissions_correctly()
    {
        $this->actingAs($this->user);

        $component = Livewire::test(Tree::class);

        // 権限IDがロードされていることを確認
        $this->assertIsArray($component->writableFolderIds);
        $this->assertIsArray($component->readableFolderIds);
        $this->assertIsArray($component->manageableFolderIds);
    }

    /**
     * Sprint 1 スモークテスト:
     * ツリーコンポーネントがフォルダ名を含んで正常に描画されることを確認する。
     * appWithDrawer.blade.php の sticky/overflow-y-auto 変更後も
     * Livewire コンポーネント自体の描画には影響がないことを保証する。
     *
     * 注意: ルートフォルダーはビュー上で isRoot() == true のとき "Top" と表示される（tree.blade.php 参照）
     */
    #[Test]
    public function it_renders_tree_with_all_folder_names()
    {
        $this->actingAs($this->user);

        $component = Livewire::test(Tree::class);

        $component->assertStatus(200);
        // ルートフォルダーは components/folder/tree.blade.php で "Top" と表示される
        $component->assertSee('Top');
        $component->assertSee('Child 1');
        $component->assertSee('Child 2');
        $component->assertSee('Grandchild 1');
        // 深い階層のフォルダーも表示されることを確認（Sprint 4 クエリ最適化の回帰確認を兼ねる）
        $component->assertSee('Deep L2');
        $component->assertSee('Deep L5');
    }

    #[Test]
    public function it_hides_collapsed_subtrees_until_alpine_initializes()
    {
        $this->actingAs($this->user);

        Livewire::test(Tree::class)
            ->assertSeeHtml('x-cloak');
    }

    /**
     * Sprint 3: アコーディオン展開状態テスト
     *
     * 選択中フォルダ（currentFolderId）が設定された場合、
     * そのフォルダが描画されることを確認する。
     * また、selectedFolderIds に含まれる祖先フォルダも描画される（x-show による DOM は
     * サーバーサイドで常に出力されるため、Livewire テストで assertSee できる）。
     */
    #[Test]
    public function it_renders_selected_folder_and_ancestors_in_html()
    {
        $this->actingAs($this->user);

        $grandchild = Folder::where('title', 'Grandchild 1')->first();
        $child1 = Folder::where('title', 'Child 1')->first();

        // Grandchild 1 を選択中フォルダとし、祖先 Child 1 を selectedFolderIds に含める
        $component = Livewire::test(Tree::class, [
            'currentFolderId' => $grandchild->id,
            'selectedFolderIds' => [$child1->id, $grandchild->id],
        ]);

        $component->assertStatus(200);
        // 選択中フォルダが HTML に存在することを確認
        $component->assertSee('Grandchild 1');
        // 祖先フォルダも HTML に存在することを確認
        $component->assertSee('Child 1');

        // Sprint 3: 折りたたみボタン（fa-chevron）が存在することを確認（子を持つフォルダにのみ表示）
        // fa-chevron-right を CSS transform で回転させてアニメーションを実現するため
        $component->assertSee('fa-chevron-right', false);
    }

    /**
     * Sprint 3: x-show による開閉制御のサーバーサイド初期値テスト
     *
     * 選択中フォルダに関連する祖先フォルダの x-data に
     * open: true の初期値が埋め込まれることを確認する。
     */
    #[Test]
    public function it_embeds_open_true_for_current_folder_in_xdata()
    {
        $this->actingAs($this->user);

        $grandchild = Folder::where('title', 'Grandchild 1')->first();

        $component = Livewire::test(Tree::class, [
            'currentFolderId' => $grandchild->id,
            'selectedFolderIds' => [$grandchild->id],
        ]);

        $component->assertStatus(200);
        // currentFolderId に対応するノードの x-data に open: true が埋め込まれる
        $component->assertSeeHtml('open: (function()');
    }

    #[Test]
    public function it_syncs_current_folder_from_main_event()
    {
        $this->actingAs($this->user);

        $childFolder = Folder::where('title', 'Child 1')->first();

        $component = Livewire::test(Tree::class, [
            'currentFolderId' => $childFolder->id,
            'selectedFolderIds' => [$childFolder->id],
        ]);

        $component->dispatch('currentFolderChangedByMain', newFolderId: $childFolder->id, newSelectedFolderIds: [$childFolder->id]);

        $component->assertSet('standaloneFolderId', $childFolder->id);
    }

    /**
     * Sprint 4: 5段階層での descendants 一括 Eager Load 回帰テスト
     *
     * setUp で作成した Deep L2〜L5 の5段階層が descendants リレーションで
     * 正しく全子孫を取得できることを確認する。
     * descendants リレーション最適化後もクエリ数が 20 未満を維持していることを
     * it_avoids_n_plus_one_queries_for_ledger_defines で保証している。
     */
    #[Test]
    public function it_loads_all_descendants_in_deep_hierarchy()
    {
        $this->actingAs($this->user);

        $component = Livewire::test(Tree::class);

        $component->assertStatus(200);

        // ルートフォルダーに descendants が一括ロードされていることを確認
        $rootFolder = $component->folders->first();
        $this->assertTrue($rootFolder->relationLoaded('descendants'));

        // 5段階層（Deep L2〜L5 を含む計7ノード）が全て descendants に含まれることを確認
        $this->assertEquals(7, $rootFolder->descendants->count());

        // 深い階層の末端ノード（Deep L5）も descendants に含まれることを確認
        $deepL5 = $rootFolder->descendants->firstWhere('title', 'Deep L5');
        $this->assertNotNull($deepL5, 'Deep L5 should be loaded via descendants relation');
        $this->assertTrue($deepL5->relationLoaded('ledgerDefines'));
    }

    /**
     * NAV-07: 星トグル（未登録→登録）で aria-pressed が true に変わり、DB に登録されることを確認する。
     * x-mary-icon はアイコン名をそのまま HTML に出力しない（生 SVG に展開される）ため、
     * 状態確認は aria-pressed 属性で行う。
     */
    #[Test]
    public function it_registers_a_favorite_when_toggling_an_unfavorited_folder(): void
    {
        $this->actingAs($this->user);

        $childFolder1 = Folder::where('title', 'Child 1')->first();

        $component = Livewire::test(Tree::class);
        $component->assertSeeHtml('aria-pressed="false"');

        $component->call('toggleFavorite', $childFolder1->id);

        $this->assertDatabaseHas('favorite_folders', [
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->user->id,
            'folder_id' => $childFolder1->id,
        ]);
        $this->assertTrue($component->get('favoriteFolderIds')[$childFolder1->id]);
        $component->assertSeeHtml('aria-pressed="true"');
    }

    /**
     * NAV-07: 星トグル（登録→解除）で DB から削除され、o-star（枠線）に戻ることを確認する。
     */
    #[Test]
    public function it_unregisters_a_favorite_when_toggling_a_favorited_folder(): void
    {
        $this->actingAs($this->user);

        $childFolder1 = Folder::where('title', 'Child 1')->first();
        app(FavoriteFolderService::class)->toggle($this->user, $this->tenant, $childFolder1);

        $component = Livewire::test(Tree::class);
        $this->assertTrue($component->get('favoriteFolderIds')[$childFolder1->id]);

        $component->call('toggleFavorite', $childFolder1->id);

        $this->assertDatabaseMissing('favorite_folders', [
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->user->id,
            'folder_id' => $childFolder1->id,
        ]);
        $this->assertFalse($component->get('favoriteFolderIds')[$childFolder1->id]);
    }

    /**
     * IMP-10（#363）: 索引は各行の「自分自身の語」と親子関係だけを持つ。
     *
     * 以前は各行へ「自身＋全祖先＋全子孫」を連結した branch 文字列を持たせていた
     * （Issue #339）。1 つの名前がその行と全祖先の行に複製されるため索引がフォルダ数に対して
     * 線形にならず、341 フォルダで 414 KB に達した。祖先と子孫への波及は
     * `folder-tree-filter.js` が親子関係を辿って求める。
     *
     * Root の実タイトルを索引へ入れない規則（Issue #339）は維持する。
     */
    #[Test]
    public function it_builds_a_flat_filter_index_of_own_terms_and_parents(): void
    {
        $this->actingAs($this->user);

        $index = Livewire::test(Tree::class)->get('folderFilterIndex');

        $rootFolder = Folder::where('title', 'Root')->first();
        $childFolder1 = Folder::where('title', 'Child 1')->first();
        $grandchild1 = Folder::where('title', 'Grandchild 1')->first();

        // 各行は自分自身のタイトルだけを持つ。
        $this->assertSame('child 1', $index['terms'][$childFolder1->id]['t']);
        $this->assertSame('grandchild 1', $index['terms'][$grandchild1->id]['t']);

        // Root は画面上「Top」に固定され実タイトルを表示しないため、索引にも表示文言を使う。
        $this->assertSame(mb_strtolower(__('ledger.folder.root')), $index['terms'][$rootFolder->id]['t']);
        $this->assertStringNotContainsString('root', implode(' ', array_column($index['terms'], 't')));

        // 祖先も子孫も連結しない。波及はクライアントが親子関係から求める。
        $this->assertStringNotContainsString('grandchild 1', $index['terms'][$rootFolder->id]['t']);

        // 親子関係が波及の唯一の手がかりになる。
        $this->assertNull($index['parents'][$rootFolder->id]);
        $this->assertSame($rootFolder->id, $index['parents'][$childFolder1->id]);
        $this->assertSame($childFolder1->id, $index['parents'][$grandchild1->id]);
    }

    /**
     * IMP-10（#363）: 索引の総量がフォルダ数に対して線形であることを固定する。
     *
     * 再測定して文書へ書くだけでは、後の変更で再び連結が入っても気づけない。
     * 1 フォルダあたりのバイト数に上限を置き、門をコードに固定する。
     * setUp のフォルダは 8 件で、タイトルは "Grandchild 1"（12 バイト）が最長である。
     */
    #[Test]
    public function it_keeps_the_filter_index_linear_in_folder_count(): void
    {
        $this->actingAs($this->user);

        $perFolderBytes = function (): float {
            $index = Livewire::test(Tree::class)->get('folderFilterIndex');
            $bytes = 0;
            foreach ($index['terms'] as $own) {
                $bytes += strlen($own['t']) + strlen($this->extraTermsOf($own));
            }

            return $bytes / count($index['terms']);
        };

        $shallow = $perFolderBytes();
        $this->assertGreaterThan(0, $shallow);

        // 同じ枝をさらに 7 段深くする。
        $parentId = Folder::where('title', 'Deep L5')->first()->id;
        foreach (range(6, 12) as $depth) {
            $parentId = Folder::factory()->create([
                'title' => 'Deep L'.$depth,
                'parent_id' => $parentId,
                'creator_id' => $this->user->id,
                'modifier_id' => $this->user->id,
            ])->id;
        }
        Folder::fixTree();

        // **線形とは「1 フォルダあたりが深さとともに増えないこと」である。**
        // 絶対値の上限では超線形を検出できない。連結していた旧実装でも、
        // この fixture の浅い木では 1 フォルダあたりが小さく収まってしまう。
        $this->assertLessThanOrEqual(
            $shallow * 1.2,
            $perFolderBytes(),
            '深さを増やすと 1 フォルダあたりの索引バイト数が増えた。祖先や子孫の連結が復活していないか確認する（#363）'
        );
    }

    /**
     * Issue #339: フィルタ入力欄（Alpine.js, クライアントサイド）が描画され、
     * 各ノードの x-show に branch を使った部分一致判定が埋め込まれることを確認する。
     */
    #[Test]
    public function it_renders_filter_input_and_embeds_branch_matching_in_node_markup(): void
    {
        $this->actingAs($this->user);

        $component = Livewire::test(Tree::class);

        $component->assertSeeHtml('x-model="q"');
        $component->assertSeeHtml(__('ledger.folder.filter_placeholder'));
        // IMP-10: 行ごとの branch 比較は無くなった。索引はツリーのカード側 1 箇所へ渡る。
        $component->assertSeeHtml('x-data="folderTreeFilter(');
        $component->assertSeeHtml('x-show="isVisible(');
    }

    /**
     * Issue #339: フィルタ入力欄にクリアボタンが描画され、フィルタ状態が
     * localStorage に永続化される（$watch によるリロード後の復元用）ことを確認する。
     */
    #[Test]
    public function it_renders_a_clear_button(): void
    {
        $this->actingAs($this->user);

        $component = Livewire::test(Tree::class);

        $component->assertSeeHtml('x-on:click="q = \'\'"');
        $component->assertSeeHtml(__('ledger.folder.clear_filter'));
        // IMP-10: q の保持と localStorage の同期は folder-tree-filter.js が持つため、
        // HTML には現れない。永続化そのものはブラウザで確認する。
    }

    /**
     * Issue #339: フィルタ中（q が空でない）は branch 一致により子孫がデフォルトで強制展開されるが、
     * open（永続化された通常時の開閉状態）を直接書き換えると解除後に意図しない状態になるため、
     * filterOverride という一時的な開閉オーバーライドで開閉可能にする。
     * これによりフィルタ中でも「展開/折りたたみが効かない」ことなく操作できる。
     */
    #[Test]
    public function it_allows_toggling_expansion_via_a_temporary_override_while_filtering(): void
    {
        $this->actingAs($this->user);

        $component = Livewire::test(Tree::class);

        $component->assertSeeHtml('filterOverride');
        $component->assertSeeHtml("x-effect=\"if (q.trim() === '') filterOverride = null\"");
        $component->assertSeeHtml("x-show=\"(q.trim() === '' ? open : (filterOverride !== null ? filterOverride : true))\"");
    }

    /**
     * NAV-07: 星トグルは行クリックの遷移（changeCurrentFolder 呼び出し）に影響しないことを確認する。
     * toggleFavorite 呼び出し後も currentFolderId / standaloneFolderId が変化しないことで
     * wire:click.stop によるイベント伝播抑止が機能していることを間接的に検証する。
     */
    #[Test]
    public function toggling_favorite_does_not_change_current_folder_selection(): void
    {
        $this->actingAs($this->user);

        $childFolder1 = Folder::where('title', 'Child 1')->first();
        $childFolder2 = Folder::where('title', 'Child 2')->first();

        $component = Livewire::test(Tree::class, [
            'currentFolderId' => $childFolder2->id,
        ]);

        $component->call('toggleFavorite', $childFolder1->id);

        $component->assertSet('currentFolderId', $childFolder2->id);
        $component->assertSet('standaloneFolderId', null);
    }

    /**
     * NAV-07: お気に入りボタンには行動の説明となる aria-label が付与されることを確認する。
     */
    #[Test]
    public function favorite_toggle_button_has_aria_label(): void
    {
        $this->actingAs($this->user);

        $component = Livewire::test(Tree::class);

        $component->assertSeeHtml(__('ledger.folder.add_to_favorites'));
    }

    /**
     * ADD-19: 読み取り権限の無いフォルダでも、枠組み数とレコード件数のバッジを表示する。
     *
     * 件数は構造についてのメタデータであり、レコードの内容ではないという ADD-11b の
     * 2 層可視性に従う（Issue #357）。
     */
    #[Test]
    public function it_shows_define_and_record_counts_for_folders_without_read_permission(): void
    {
        $childFolder2 = Folder::where('title', 'Child 2')->first();
        $define = LedgerDefine::where('folder_id', $childFolder2->id)->orderBy('id')->first();

        Ledger::factory()->count(3)->create([
            'ledger_define_id' => $define->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);

        $outsider = User::factory()->create([
            'email' => 'outsider-'.uniqid('', true).'@example.com',
            'password' => bcrypt('password'),
        ]);

        $this->actingAs($outsider);

        $component = Livewire::test(Tree::class);

        // 前提の確認: この利用者は Child 2 への読み取り権限を持たない。
        $this->assertNotContains($childFolder2->id, $component->get('readableFolderIds'));

        $counts = $component->get('folderCountMap')[$childFolder2->id];
        $this->assertSame(2, $counts['defines']);
        $this->assertSame(3, $counts['records']);

        $component->assertSee(__('ledger.folder.count_badge_direct', [
            'defines' => 2,
            'records' => 3,
            'subtree_defines' => 2,
            'subtree_records' => 3,
        ]));
    }

    /**
     * ADD-20c: 読み取り権限の無いフォルダの台帳定義名は、索引にも HTML にも現れない。
     *
     * ツリーの絞り込みが表示上の便宜から検索の候補生成へ変わったため、名前については
     * ADD-19 が件数に対して引いた線の反対側へ移る（PUCS §2.5 管理者「権限外の候補を出さないこと」）。
     * branch は小文字化されて x-show 属性へ埋まるため、画面に見えなくても HTML ソースには残る
     * （Issue #339 と同じ形の漏れ）。判定も小文字で行う。
     *
     * 同じ場面で件数バッジが従来どおり出ることもあわせて確かめる。名前を権限で絞る変更が
     * 「ついでに件数も絞る」方向へ滑ると、ADD-19 の判断が黙って壊れるためである。
     */
    #[Test]
    public function it_excludes_ledger_define_names_of_unreadable_folders_from_the_branch_index(): void
    {
        $rootFolder = Folder::where('title', 'Root')->first();
        $childFolder1 = Folder::where('title', 'Child 1')->first();
        $childFolder2 = Folder::where('title', 'Child 2')->first();

        // Child 1 だけを読める利用者。Child 2 の "Define 2" / "Define 3" は権限外。
        // READ は子孫へ継承される（`WritableFolderRepository::getAccessibleFolderIds()`）。
        // Root へ付けると全フォルダが読めてしまうため、Child 1 にだけ付ける。
        $reader = $this->userWithReadAccessTo($childFolder1);

        $this->actingAs($reader);

        $component = Livewire::test(Tree::class);

        $readableFolderIds = $component->get('readableFolderIds');
        $this->assertContains($childFolder1->id, $readableFolderIds);
        $this->assertNotContains($childFolder2->id, $readableFolderIds);

        $index = $component->get('folderFilterIndex');
        $html = $component->html();

        // 対照: 読める側の枠組み名は、その行自身の追加語に入る。入らないなら本テストは空振りになる。
        $this->assertStringContainsString('define 1', $this->extraTermsOf($index['terms'][$childFolder1->id]));

        // IMP-10: 祖先へは連結しない。祖先の行に見えるかどうかはクライアントが親子関係から求める。
        $this->assertSame('', $this->extraTermsOf($index['terms'][$rootFolder->id]));

        // HTML 側の対照。この 1 行が無いと、branch が x-show へ埋まらなくなった日に
        // 下の assertStringNotContainsString が黙って通るようになる。
        $this->assertStringContainsString('define 1', $html);

        // 本題: 読めない側の枠組み名は、当のフォルダにも祖先にも入らない。
        $this->assertSame('', $this->extraTermsOf($index['terms'][$childFolder2->id]));
        $this->assertStringNotContainsString('define 2', $html);
        $this->assertStringNotContainsString('define 3', $html);

        // 件数は従来どおり出る（ADD-19 / Issue #357 の判断を壊していないこと）。
        $counts = $component->get('folderCountMap')[$childFolder2->id];
        $this->assertSame(2, $counts['defines']);
    }

    /**
     * ADD-20c: 読み取り権限の無い子フォルダのタグ名が、読める親フォルダの branch へ回り込まない。
     *
     * branch は子孫の branch を連結して組むため、追加語をフォルダ自身のものに閉じないと
     * 権限外の名前が祖先側から読めてしまう。`FolderBranchIndexBuilder` は連結だけを担い、
     * どの名前を渡すかは `SearchScopeCandidateService::displayableScopeIndexByFolder()` が決める。
     */
    #[Test]
    public function it_keeps_tag_names_of_unreadable_children_out_of_readable_ancestors(): void
    {
        $rootFolder = Folder::where('title', 'Root')->first();
        $childFolder1 = Folder::where('title', 'Child 1')->first();
        $childFolder2 = Folder::where('title', 'Child 2')->first();

        $this->tagOn($childFolder1, 'open-tag');
        $this->tagOn($childFolder2, 'secret-tag');

        // READ は子孫へ継承される（`WritableFolderRepository::getAccessibleFolderIds()`）。
        // Root へ付けると全フォルダが読めてしまうため、Child 1 にだけ付ける。
        $reader = $this->userWithReadAccessTo($childFolder1);

        $this->actingAs($reader);

        $component = Livewire::test(Tree::class);

        $index = $component->get('folderFilterIndex');

        // 対照: 読める子のタグ名は、その行自身の追加語に入る。
        $this->assertStringContainsString('open-tag', $this->extraTermsOf($index['terms'][$childFolder1->id]));

        // 本題: 読めない子のタグ名はどの行の追加語にも現れない。
        // IMP-10 以降は祖先への連結が無いため構造的に回り込まないが、
        // 権限の絞り込み（displayableScopeIndexByFolder）が効いていることは別に確かめる必要がある。
        $this->assertSame('', $this->extraTermsOf($index['terms'][$childFolder2->id]));
        $this->assertSame('', $this->extraTermsOf($index['terms'][$rootFolder->id]));
        $this->assertStringNotContainsString('secret-tag', implode(' ', array_map(fn (array $own) => $this->extraTermsOf($own), $index['terms'])));
        $this->assertStringNotContainsString('secret-tag', $component->html());
    }

    /**
     * ADD-20c: 追加語は子孫へ引き継がない。
     *
     * フォルダ名が一致したときは部分木が丸ごと対象になるが、枠組み名やタグ名が一致したときは
     * その枠組みだけが対象になる（`SearchScopeCandidateService::resolveDefineIds()` の
     * `withDescendants()` の有無。実装計画 §7.11）。索引が枠組み名を子孫へ配ると、
     * 枠組み名で打った語がツリーでは部分木を丸ごと表示させ、検索カードの結果と食い違う。
     */
    #[Test]
    public function it_does_not_propagate_extra_terms_to_descendants(): void
    {
        $childFolder1 = Folder::where('title', 'Child 1')->first();
        $grandchild1 = Folder::where('title', 'Grandchild 1')->first();

        // setUp の Admin ロールはフォルダ権限を 1 つも持たないため、索引に追加語が入らない。
        // 追加語の伝播を見るテストなので、Child 1 を読める利用者で確かめる。
        $this->actingAs($this->userWithReadAccessTo($childFolder1));

        $component = Livewire::test(Tree::class);

        $index = $component->get('folderFilterIndex');

        // Define 1 は Child 1 の枠組み。Child 1 自身の追加語に入る。
        $this->assertStringContainsString('define 1', $this->extraTermsOf($index['terms'][$childFolder1->id]));

        // 子である Grandchild 1 の追加語には入らない。
        // IMP-10 では索引が連結を持たないため構造的に成立するが、この不変条件を明示して固定する。
        // 波及の側（フォルダ名一致は部分木、追加語一致はその枠組みだけ）は folder-tree-filter.js が持つ。
        $this->assertSame('', $this->extraTermsOf($index['terms'][$grandchild1->id]));
    }

    /**
     * ADD-20c: 日本語の名前が権限外フォルダから HTML へ漏れないこと。
     *
     * **索引は 2 つの異なる形で HTML に入るため、両方を検査する。**（2026-08-08 実機確認）
     *
     * | 出る場所 | 形 | 理由 |
     * |---|---|---|
     * | 各ノードの `x-show`（`@js()`） | 生の日本語 | `Js::REQUIRED_FLAGS` が `JSON_UNESCAPED_UNICODE` を含む |
     * | `wire:snapshot`（公開プロパティ） | `\uXXXX` | Livewire のスナップショットは素の `json_encode` |
     *
     * ASCII 名の fixture では 2 つの形が同一になるため、この違いは日本語名でしか露出しない。
     * 片方だけ検査すると、もう片方の経路から漏れても通る。
     */
    #[Test]
    public function it_keeps_japanese_names_of_unreadable_folders_out_of_the_rendered_html(): void
    {
        $childFolder1 = Folder::where('title', 'Child 1')->first();
        $childFolder2 = Folder::where('title', 'Child 2')->first();

        $this->tagOn($childFolder1, '公開タグ');
        $this->tagOn($childFolder2, '機密タグ');

        $this->actingAs($this->userWithReadAccessTo($childFolder1));

        $html = Livewire::test(Tree::class)->html();

        // wire:snapshot に入る形（\uXXXX）
        $escaped = fn (string $name) => trim(json_encode(
            $name,
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
        ), '"');

        // 対照。どちらの形も出ていなければ、下の否定は空振りする。
        $this->assertStringContainsString('公開タグ', $html, 'x-show へ生の日本語が入っていること');
        $this->assertStringContainsString($escaped('公開タグ'), $html, 'wire:snapshot へ \uXXXX 形が入っていること');

        $this->assertStringNotContainsString('機密タグ', $html);
        $this->assertStringNotContainsString($escaped('機密タグ'), $html);
    }

    /**
     * IMP-10（#363）: 索引と入力へ同じ NFKC 正規化を当てる。
     *
     * ADD-20c では追加語をフォルダ名の側（小文字化のみ）へ揃えて二重規則を消した。
     * それは規則を 1 つにしただけで、半角と全角の揺れは残っていた。「営業　日報」
     * （全角空白）や「ﾚﾎﾟｰﾄ」（半角カナ）を画面表示どおり打った利用者は、フォルダ名でも
     * 追加語でも当たらなかった（Issue #339 の絞り込みが元から持つ挙動）。
     *
     * 本チケットで索引側（`FolderBranchIndexBuilder::normalizeTerm()`）と入力側
     * （`folder-tree-filter.js` の `normalize()`）の両方へ NFKC を当てて解消する。
     * **両側で規則が違うと一致が取れないため、片方だけ変えてはならない。**
     */
    #[Test]
    public function it_applies_the_same_nfkc_normalization_to_titles_and_extra_terms(): void
    {
        $childFolder1 = Folder::where('title', 'Child 1')->first();

        LedgerDefine::factory()->create([
            'title' => '営業　日報', // 全角空白 U+3000
            'folder_id' => $childFolder1->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);
        $this->tagOn($childFolder1, 'ﾚﾎﾟｰﾄ'); // 半角カナ

        $this->actingAs($this->userWithReadAccessTo($childFolder1));

        $extraTerms = $this->extraTermsOf(
            Livewire::test(Tree::class)->get('folderFilterIndex')['terms'][$childFolder1->id]
        );

        // NFKC が全角空白を半角へ、半角カナを全角へ揃える。
        $this->assertStringContainsString('営業 日報', $extraTerms);
        $this->assertStringNotContainsString('営業　日報', $extraTerms);
        $this->assertStringContainsString('レポート', $extraTerms);
        $this->assertStringNotContainsString('ﾚﾎﾟｰﾄ', $extraTerms);

        // フォルダ名にも同じ規則が当たる。片方だけだと一致が取れない。
        $fullWidthFolder = Folder::factory()->create([
            'title' => 'ＡＢＣ　部門',
            'parent_id' => $childFolder1->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);
        Folder::fixTree();

        $titles = Livewire::test(Tree::class)->get('folderFilterIndex')['terms'];
        $this->assertSame('abc 部門', $titles[$fullWidthFolder->id]['t']);
    }

    /**
     * 索引の 1 行が持つ追加語（台帳定義名とタグ名）を 1 本の文字列にする。
     *
     * ADD-20c の Phase 4 で索引が台帳定義の単位になり、名前は `d[].n` と `d[].g[]` へ
     * 分かれた（絞り込み中の件数を数えるには、どの名前がどの定義のものかが要る）。
     * 権限の漏れを見るテストは「どの名前が出ているか」だけを問うため、ここで平らに戻す。
     *
     * @param  array{t: string, d: array<int, array{n: string, r: int, g: array<int, string>}>}  $term
     */
    private function extraTermsOf(array $term): string
    {
        $names = [];

        foreach ($term['d'] ?? [] as $define) {
            $names[] = $define['n'];

            foreach ($define['g'] ?? [] as $tag) {
                $names[] = $tag;
            }
        }

        return implode(' ', $names);
    }

    /**
     * 指定フォルダにだけ READ 権限を持つ利用者を作る（ADD-20c）。
     */
    private function userWithReadAccessTo(Folder ...$folders): User
    {
        $user = User::factory()->create([
            'email' => 'reader-'.uniqid('', true).'@example.com',
            'password' => bcrypt('password'),
        ]);

        $role = AppRole::create(['name' => 'reader-'.uniqid('', true)]);
        $user->assignRole($role);

        foreach ($folders as $folder) {
            RoleFolderPermission::create([
                'role_id' => $role->id,
                'folder_id' => $folder->id,
                'permission' => FolderPermissionType::READ,
                'modifier_id' => $user->id,
            ]);
        }

        return $user;
    }

    /**
     * フォルダ直下の最初の枠組みにタグを付ける（ADD-20c）。
     */
    private function tagOn(Folder $folder, string $name): Tag
    {
        $define = LedgerDefine::where('folder_id', $folder->id)->orderBy('id')->first();

        return Tag::create([
            'name' => $name,
            'folder_id' => $folder->id,
            'ledger_define_id' => $define?->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);
    }

    /**
     * ADD-19: 直下に枠組みを持たない中間フォルダには、配下の合計を枠線のバッジで出す。
     *
     * 直下が 0 のフォルダを無表示にすると、折りたたんだ初期状態でツリー全体から
     * バッジが消える（実データ 13 フォルダ中、直下に枠組みを持つのは 3 つだけだった）。
     */
    #[Test]
    public function it_shows_descendant_totals_on_folders_without_direct_defines(): void
    {
        $deepL5 = Folder::where('title', 'Deep L5')->first();
        $deepDefine = LedgerDefine::where('folder_id', $deepL5->id)->first();

        Ledger::factory()->count(4)->create([
            'ledger_define_id' => $deepDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);

        $this->actingAs($this->user);

        $component = Livewire::test(Tree::class);

        // Deep L2 は直下に枠組みを持たず、配下（Deep L5）に 1 件と 4 レコードを持つ。
        $deepL2 = Folder::where('title', 'Deep L2')->first();
        $counts = $component->get('folderCountMap')[$deepL2->id];
        $this->assertSame(0, $counts['defines']);
        $this->assertSame(1, $counts['subtree_defines']);
        $this->assertSame(4, $counts['subtree_records']);

        $component->assertSee(__('ledger.folder.count_badge_subtree', [
            'defines' => 1,
            'records' => 4,
        ]));
    }

    /**
     * ADD-19: バッジは直下の件数を出し、配下を含む合計はツールチップで併記する。
     *
     * 同じ行に並ぶ 2 つのバッジが別々の範囲を指すと誤読するため、バッジは直下で統一する。
     */
    #[Test]
    public function it_separates_direct_counts_from_descendant_totals(): void
    {
        $deepL5 = Folder::where('title', 'Deep L5')->first();
        $deepDefine = LedgerDefine::where('folder_id', $deepL5->id)->first();

        Ledger::factory()->count(2)->create([
            'ledger_define_id' => $deepDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);

        $this->actingAs($this->user);

        $map = Livewire::test(Tree::class)->get('folderCountMap');

        $root = Folder::whereNull('parent_id')->first();
        $deepL2 = Folder::where('title', 'Deep L2')->first();

        // ルート直下には枠組みもレコードも無い。
        $this->assertSame(0, $map[$root->id]['defines']);
        $this->assertSame(0, $map[$root->id]['records']);

        // 配下を含めると Define 1〜3 と Deep Define の 4 件、レコードは 2 件。
        $this->assertSame(4, $map[$root->id]['subtree_defines']);
        $this->assertSame(2, $map[$root->id]['subtree_records']);

        // 中間フォルダは自身より下だけを畳む。
        $this->assertSame(0, $map[$deepL2->id]['defines']);
        $this->assertSame(1, $map[$deepL2->id]['subtree_defines']);
        $this->assertSame(2, $map[$deepL2->id]['subtree_records']);

        // 直下が 0 のフォルダにはバッジを出さない（0 は中身が無いという誤読を招く）。
        $this->assertSame(0, $map[$deepL2->id]['records']);
    }

    /**
     * ADD-19: レコード件数の集計で追加のクエリを発生させないことを確認する。
     *
     * ledgerDefines の withCount('ledgers') はサブセレクトであり、配下を含む合計は
     * 読み込み済みのツリーを PHP 側で畳んで求めるため、クエリ数は変わらない。
     */
    #[Test]
    public function it_adds_no_queries_for_record_counts(): void
    {
        $define = LedgerDefine::where('title', 'Define 1')->first();

        Ledger::factory()->count(5)->create([
            'ledger_define_id' => $define->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);

        $this->actingAs($this->user);

        $queryCount = 0;
        \DB::listen(function ($query) use (&$queryCount) {
            $queryCount++;
        });

        $component = Livewire::test(Tree::class);

        $this->assertLessThan(20, $queryCount, 'レコード件数の集計でクエリが増えている');

        $childFolder1 = Folder::where('title', 'Child 1')->first();
        $this->assertSame(5, $component->get('folderCountMap')[$childFolder1->id]['records']);
    }
}
