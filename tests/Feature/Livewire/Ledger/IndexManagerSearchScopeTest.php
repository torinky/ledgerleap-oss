<?php

namespace Tests\Feature\Livewire\Ledger;

use App\Enums\FolderPermissionType;
use App\Livewire\Ledger\IndexManager;
use App\Models\Folder;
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
 * 件数カードの検索範囲の一致と、3 層のリセット（ADD-20b / Issue #360）。
 *
 * 設計 `内部の設計メモ` §2・§6。
 */
/**
 * 用語の対応（ADD-20b / Issue #360）
 *
 * - `scopeCandidateGroups` = 件数バッジ。**結果集合のファセット**（本文にヒットした
 *   レコードが属するタグ・フォルダ・台帳定義）。`RecordsTable` から受け取る。
 * - `scopeNameMatchGroups` = **名前だけの一致**。本文にヒットが無くても名前で見つける
 *   ための候補で、正本 PUCS §2.5 の「断片だけ思い出せる」場面に対応する。
 *
 * 本テストは Livewire コンポーネント単体で動かすため `RecordsTable` が描画されず、
 * ファセットは空のままになる。名前一致の検証は `scopeNameMatchGroups` を見る。
 */
class IndexManagerSearchScopeTest extends TestCase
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

        // ルートには権限を与えない。フォルダ権限は配下へ継承されるため、ルートに READ を
        // 付けるとテナント内のすべてのフォルダが閲覧可能になり、権限の絞り込みを検証できない。
        $this->actingAs($this->user);
    }

    private function grantRead(Folder $folder): void
    {
        RoleFolderPermission::create([
            'role_id' => $this->role->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $this->user->id,
        ]);
    }

    private function folder(string $title, ?Folder $parent = null): Folder
    {
        $folder = Folder::factory()->create([
            'title' => $title,
            'parent_id' => ($parent ?? $this->root)->id,
        ]);

        $this->grantRead($folder);

        return $folder;
    }

    private function tag(string $name, Folder $folder, ?LedgerDefine $define = null): Tag
    {
        return Tag::create([
            'name' => $name,
            'folder_id' => $folder->id,
            'ledger_define_id' => $define?->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);
    }

    #[Test]
    public function 素の語で検索範囲の候補が出る(): void
    {
        // 設計 §1 W-1: `#` を候補提示の条件にしない
        $folder = $this->folder('営業部');
        $define = LedgerDefine::factory()->create(['folder_id' => $folder->id, 'title' => '営業日報']);
        $this->tag('営業重点', $folder, $define);

        $component = Livewire::test(IndexManager::class)
            ->call('executeSearch', '営業');

        $groups = $component->get('scopeNameMatchGroups');

        $this->assertSame(1, $groups['folder']['total']);
        $this->assertSame(1, $groups['ledger_define']['total']);
        $this->assertSame(1, $groups['tag']['total']);
        $this->assertSame(3, $component->get('scopeTotalMatches'));
    }

    #[Test]
    public function シャープ付きの語でも候補が出る(): void
    {
        // 設計 §1: `#` は候補提示の条件ではなく「名前だけに当てる」明示手段である。
        // 素の語で見えていた候補が `#` を付けた途端に消えるのは記号の意味と逆になる。
        // `#月次` が多数に一致する場面で、そこから 1 件へ絞る手段を残す。
        $folder = $this->folder('月次報告');
        LedgerDefine::factory()->create(['folder_id' => $folder->id, 'title' => '月次集計']);

        $component = Livewire::test(IndexManager::class)->call('executeSearch', '#月次');

        $labels = collect($component->get('scopeNameMatchGroups'))
            ->flatMap(fn ($g) => array_column($g['items'], 'label'))
            ->all();

        $this->assertContains('月次報告', $labels);
        $this->assertContains('月次集計', $labels);
    }

    #[Test]
    public function 既に条件へ入っている語も候補に残る(): void
    {
        // ADD-20c（2026-08-09）で契約を反転させた。ADD-20b は「押しても結果が変わらない」
        // ことを理由に落としていたが、その前提はチップが追加専用だったときのものである。
        // 押すと外れるトグルにした以上、落とすと**絞り込んだ場所で解除できない**。
        // 適用中かどうかの表示と押したときの動作は `search-scope-matches.blade.php` が持つ。
        $folder = $this->folder('月次報告');
        LedgerDefine::factory()->create(['folder_id' => $folder->id, 'title' => '月次報告書一覧']);

        $component = Livewire::test(IndexManager::class)->call('executeSearch', '#月次報告');

        $labels = collect($component->get('scopeNameMatchGroups'))
            ->flatMap(fn ($g) => array_column($g['items'], 'label'))
            ->all();

        $this->assertContains('月次報告', $labels, '適用中の語も候補に残る（押すと外せる）');
        $this->assertContains('月次報告書一覧', $labels);
        $this->assertContains('月次報告', $component->get('scopeActiveTokens'));
    }

    #[Test]
    public function 適用中のチップを押すとその語だけが外れる(): void
    {
        // 「絞り込んだ場所で解除できる」ことの固定（2026-08-09 の実機指摘）。
        $this->folder('営業部');
        $this->folder('経理部');

        $component = Livewire::test(IndexManager::class)
            ->call('executeSearch', '#営業部 #経理部')
            ->call('removeScopeToken', '営業部');

        $this->assertSame(['経理部'], $component->get('scopeActiveTokens'));
        $this->assertStringNotContainsString('#営業部', $component->get('search'));
        $this->assertStringContainsString('#経理部', $component->get('search'));
    }

    #[Test]
    public function 複数の素の語それぞれで候補が出る(): void
    {
        // 探索語を空白で連結して 1 つの文字列として当てると、どちらにも一致しなくなる
        $this->folder('営業部');
        $this->folder('経理部');

        $component = Livewire::test(IndexManager::class)->call('executeSearch', '営業 経理');

        $labels = collect($component->get('scopeNameMatchGroups'))
            ->flatMap(fn ($g) => array_column($g['items'], 'label'))
            ->all();

        $this->assertContains('営業部', $labels);
        $this->assertContains('経理部', $labels);
    }

    #[Test]
    public function 候補は権限で絞られる(): void
    {
        // 境界: PUCS §2.5 管理者シナリオ「権限外の候補を出さないこと」
        $readable = $this->folder('営業部');

        // grantRead を呼ばずに作る = 権限なし
        $hidden = Folder::factory()->create(['title' => '営業秘匿', 'parent_id' => $this->root->id]);
        LedgerDefine::factory()->create(['folder_id' => $hidden->id, 'title' => '営業機密台帳']);

        $component = Livewire::test(IndexManager::class)
            ->call('executeSearch', '営業');

        $labels = collect($component->get('scopeNameMatchGroups'))
            ->flatMap(fn ($g) => array_column($g['items'], 'label'))
            ->all();

        $this->assertContains('営業部', $labels);
        $this->assertNotContains('営業秘匿', $labels);
        $this->assertNotContains('営業機密台帳', $labels);
    }

    #[Test]
    public function チップのクリックはトークンを追加する(): void
    {
        // 設計 §2 W-2: 置換にすると打った素の語による本文検索が消える
        $this->folder('営業部');

        Livewire::test(IndexManager::class)
            ->call('executeSearch', '営業')
            ->call('applyScopeToken', '営業部')
            ->assertSet('search', '営業 #営業部');
    }

    #[Test]
    public function 追加したトークンが絞り込み中として出る(): void
    {
        $this->folder('営業部');

        Livewire::test(IndexManager::class)
            ->call('executeSearch', '営業 #営業部')
            ->assertSet('scopeActiveTokens', ['営業部']);
    }

    #[Test]
    public function and_構文は複数のトークンを保つ(): void
    {
        $this->folder('営業部');
        $this->folder('月次');

        Livewire::test(IndexManager::class)
            ->call('executeSearch', '#営業部 #月次')
            ->assertSet('scopeActiveTokens', ['営業部', '月次']);
    }

    #[Test]
    public function or_構文は両方のトークンを保つ(): void
    {
        $this->folder('月次');
        $this->folder('週次');

        Livewire::test(IndexManager::class)
            ->call('executeSearch', '#月次|#週次')
            ->assertSet('scopeActiveTokens', ['月次', '週次']);
    }

    #[Test]
    public function 除外構文のトークンも絞り込み中として出る(): void
    {
        $this->folder('完了');

        Livewire::test(IndexManager::class)
            ->call('executeSearch', '請求 -#完了')
            ->assertSet('scopeActiveTokens', ['完了']);
    }

    #[Test]
    public function チップの×は個別のトークンだけを外す(): void
    {
        // リセット第 1 層
        $this->folder('営業部');
        $this->folder('月次');

        Livewire::test(IndexManager::class)
            ->call('executeSearch', '請求 #営業部 #月次')
            ->call('removeScopeToken', '営業部')
            ->assertSet('search', '請求 #月次');
    }

    #[Test]
    public function グループの×は種類ごとにトークンを外す(): void
    {
        // リセット第 2 層
        $folder = $this->folder('経理');
        LedgerDefine::factory()->create(['folder_id' => $folder->id, 'title' => '月次報告']);

        Livewire::test(IndexManager::class)
            ->call('executeSearch', '請求 #経理 #月次報告')
            ->call('removeScopeKind', 'folder')
            ->assertSet('search', '請求 #月次報告');
    }

    #[Test]
    public function すべてクリアは検索語とフォルダと台帳の選択をまとめて戻す(): void
    {
        // リセット第 3 層。clearSearch() は search しか戻さない（設計 §6）
        $folder = $this->folder('営業部');
        $define = LedgerDefine::factory()->create(['folder_id' => $folder->id, 'title' => '日報']);

        Livewire::test(IndexManager::class)
            ->set('selectedFolderIds', [$folder->id])
            ->set('selectedLedgerDefineIds', [$define->id])
            ->set('filterStatus', 'draft')
            ->call('executeSearch', '請求 #営業部')
            ->call('clearAllConditions')
            ->assertSet('search', '')
            ->assertSet('selectedFolderIds', [])
            ->assertSet('selectedLedgerDefineIds', [])
            ->assertSet('filterStatus', '')
            ->assertSet('scopeActiveTokens', []);
    }

    #[Test]
    public function 既存の_clearsearch_はフォルダと台帳の選択を残す(): void
    {
        // 設計 §6 が指摘する穴。「すべてクリア」を作る理由なので、差分として固定する。
        $folder = $this->folder('営業部');

        Livewire::test(IndexManager::class)
            ->set('selectedFolderIds', [$folder->id])
            ->call('executeSearch', '請求')
            ->call('clearSearch')
            ->assertSet('search', '')
            ->assertSet('selectedFolderIds', [$folder->id]);
    }

    #[Test]
    public function 候補は既定_5_件で畳まれ超過分を数える(): void
    {
        $folder = $this->folder('倉庫');

        foreach (range(1, 8) as $i) {
            LedgerDefine::factory()->create(['folder_id' => $folder->id, 'title' => "月次報告{$i}"]);
        }

        $component = Livewire::test(IndexManager::class)->call('executeSearch', '月次');

        $group = $component->get('scopeNameMatchGroups')['ledger_define'];

        $this->assertCount(5, $group['items']);
        $this->assertSame(3, $group['overflow']);
        $this->assertSame(8, $group['total']);
    }

    #[Test]
    public function 検索中は一致_0_件の種類もバッジ用のキーを持つ(): void
    {
        // 「その種類には無い」ことと「まだ検索していない」ことを区別する
        $this->folder('営業部');

        $groups = Livewire::test(IndexManager::class)
            ->call('executeSearch', '営業')
            ->get('scopeCandidateGroups');

        $this->assertArrayHasKey('folder', $groups);
        $this->assertArrayHasKey('ledger_define', $groups);
        $this->assertArrayHasKey('tag', $groups);
        $this->assertSame(0, $groups['tag']['total']);
    }

    #[Test]
    public function バッジは種類ごとに開閉できる(): void
    {
        // 既存の件数バッジをトグルにして一致した名前を出す
        $this->folder('営業部');

        Livewire::test(IndexManager::class)
            ->call('executeSearch', '営業')
            ->assertSet('scopeExpandedKinds', [])
            ->call('toggleScopeKind', 'folder')
            ->assertSet('scopeExpandedKinds', ['folder'])
            ->call('toggleScopeKind', 'tag')
            ->assertSet('scopeExpandedKinds', ['folder', 'tag'])
            ->call('toggleScopeKind', 'folder')
            ->assertSet('scopeExpandedKinds', ['tag']);
    }

    #[Test]
    public function 未知の種類はトグルしない(): void
    {
        $this->folder('営業部');

        Livewire::test(IndexManager::class)
            ->call('executeSearch', '営業')
            ->call('toggleScopeKind', 'nonsense')
            ->assertSet('scopeExpandedKinds', []);
    }

    #[Test]
    public function 検索語が無ければ候補を出さない(): void
    {
        $this->folder('営業部');

        Livewire::test(IndexManager::class)
            ->call('executeSearch', '')
            ->assertSet('scopeCandidateGroups', [])
            ->assertSet('scopeTotalMatches', 0);
    }
}
