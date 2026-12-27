<?php

namespace Tests\Feature\Services\Search;

use App\Enums\FolderPermissionType;
use App\Enums\SearchScopeKind;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tag;
use App\Models\User;
use App\Services\Search\SearchScopeCandidate;
use App\Services\Search\SearchScopeCandidateService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 検索範囲の候補生成（ADD-20b / Issue #360、設計 §2・§3・§7）。
 *
 * 強制点の検証を含む。境界は「権限外の候補を出さないこと」
 * （`docs/function/PersonaUseCaseScenario.md` §2.5 管理者シナリオ）。
 */
class SearchScopeCandidateServiceTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private SearchScopeCandidateService $service;

    private Folder $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->service = app(SearchScopeCandidateService::class);
        $this->root = Folder::factory()->create(['title' => 'ルート', 'parent_id' => null]);
    }

    /**
     * ルート直下にフォルダを作る。ルートフォルダは表示名がマスクされるため、
     * 名前で一致させたいフォルダは必ず子として作る。
     */
    private function folder(string $title, ?Folder $parent = null): Folder
    {
        return Folder::factory()->create([
            'title' => $title,
            'parent_id' => ($parent ?? $this->root)->id,
        ]);
    }

    private function tag(string $name, Folder $folder, ?LedgerDefine $define = null): Tag
    {
        $user = User::factory()->create();

        return Tag::create([
            'name' => $name,
            'folder_id' => $folder->id,
            'ledger_define_id' => $define?->id,
            'creator_id' => $user->id,
            'modifier_id' => $user->id,
        ]);
    }

    /**
     * 指定フォルダに READ 権限を持つ利用者を作る。
     */
    private function userWithReadAccess(Folder ...$folders): User
    {
        $user = User::factory()->create();
        $role = Role::create(['name' => 'reader-'.uniqid()]);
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
     * @return array<int, string>
     */
    private function labelsFor(array $groups, SearchScopeKind $kind): array
    {
        foreach ($groups as $group) {
            if ($group['kind'] === $kind) {
                return array_map(fn (SearchScopeCandidate $c) => $c->label, $group['items']);
            }
        }

        return [];
    }

    #[Test]
    public function 素の語でフォルダ名と台帳定義名とタグ名の候補が出る(): void
    {
        // 設計 §1 W-1: `#` を候補提示の条件にしない
        $folder = $this->folder('営業部');
        $define = LedgerDefine::factory()->create(['folder_id' => $folder->id, 'title' => '営業日報']);
        $this->tag('営業重点', $folder, $define);

        $user = $this->userWithReadAccess($folder);

        $groups = $this->service->candidateGroups($user, '営業');

        $this->assertSame(['営業部'], $this->labelsFor($groups, SearchScopeKind::Folder));
        $this->assertSame(['営業日報'], $this->labelsFor($groups, SearchScopeKind::LedgerDefine));
        $this->assertSame(['営業重点'], $this->labelsFor($groups, SearchScopeKind::Tag));
    }

    #[Test]
    public function 権限の無いフォルダの候補は出ない(): void
    {
        // 境界: PUCS §2.5 管理者シナリオ「権限外の候補を出さないこと」
        $readable = $this->folder('営業部');
        $hidden = $this->folder('営業秘匿');
        $hiddenDefine = LedgerDefine::factory()->create(['folder_id' => $hidden->id, 'title' => '営業機密台帳']);
        $this->tag('営業機密', $hidden, $hiddenDefine);

        $user = $this->userWithReadAccess($readable);

        $groups = $this->service->candidateGroups($user, '営業');

        $this->assertSame(['営業部'], $this->labelsFor($groups, SearchScopeKind::Folder));
        $this->assertSame([], $this->labelsFor($groups, SearchScopeKind::LedgerDefine));
        $this->assertSame([], $this->labelsFor($groups, SearchScopeKind::Tag));
    }

    #[Test]
    public function ルートフォルダは実タイトルで一致しない(): void
    {
        // Issue #339: 表示のマスクは派生データにも及ぶ。索引と同じ規則を候補にも適用する
        $this->root->update(['title' => '秘匿ルート名']);

        $user = $this->userWithReadAccess($this->root);

        $groups = $this->service->candidateGroups($user, '秘匿ルート名');

        $this->assertSame([], $this->labelsFor($groups, SearchScopeKind::Folder));
    }

    #[Test]
    public function ルートフォルダは表示名で一致する(): void
    {
        $this->root->update(['title' => '秘匿ルート名']);

        $user = $this->userWithReadAccess($this->root);

        $groups = $this->service->candidateGroups($user, __('ledger.folder.root'));

        $this->assertSame([__('ledger.folder.root')], $this->labelsFor($groups, SearchScopeKind::Folder));
    }

    #[Test]
    public function 並び順は前方一致が部分一致より上になる(): void
    {
        // 設計 §3 W-5: 件数の降順にはしない
        $a = $this->folder('月次報告');
        $b = $this->folder('営業月次');

        $user = $this->userWithReadAccess($a, $b);

        $groups = $this->service->candidateGroups($user, '月次');

        $this->assertSame(['月次報告', '営業月次'], $this->labelsFor($groups, SearchScopeKind::Folder));
    }

    #[Test]
    public function 同じ一致の仕方なら名前の短い順になる(): void
    {
        $folder = $this->folder('倉庫');
        LedgerDefine::factory()->create(['folder_id' => $folder->id, 'title' => '月次報告書一覧']);
        LedgerDefine::factory()->create(['folder_id' => $folder->id, 'title' => '月次報告']);

        $user = $this->userWithReadAccess($folder);

        $groups = $this->service->candidateGroups($user, '月次');

        $this->assertSame(['月次報告', '月次報告書一覧'], $this->labelsFor($groups, SearchScopeKind::LedgerDefine));
    }

    #[Test]
    public function 既定_5_件で畳み超過分を数える(): void
    {
        // 設計 §3: 各グループは既定で上位 5 件まで出し、超過分は `+N 件` へ畳む
        $folder = $this->folder('倉庫');

        foreach (range(1, 8) as $i) {
            LedgerDefine::factory()->create(['folder_id' => $folder->id, 'title' => "月次報告{$i}"]);
        }

        $user = $this->userWithReadAccess($folder);

        $groups = $this->service->candidateGroups($user, '月次');
        $defineGroup = collect($groups)->firstWhere('kind', SearchScopeKind::LedgerDefine);

        $this->assertCount(5, $defineGroup['items']);
        $this->assertSame(3, $defineGroup['overflow']);
        $this->assertSame(8, $defineGroup['total']);
    }

    #[Test]
    public function 一致が無い種類はグループごと出さない(): void
    {
        $folder = $this->folder('営業部');
        $user = $this->userWithReadAccess($folder);

        $groups = $this->service->candidateGroups($user, '営業');

        $this->assertCount(1, $groups);
        $this->assertSame(SearchScopeKind::Folder, $groups[0]['kind']);
    }

    #[Test]
    public function 空の入力語では候補を出さない(): void
    {
        $folder = $this->folder('営業部');
        $user = $this->userWithReadAccess($folder);

        $this->assertSame([], $this->service->candidateGroups($user, ''));
        $this->assertSame([], $this->service->candidateGroups($user, '   '));
    }

    #[Test]
    public function トークンをフォルダ名から台帳定義_id_へ解決する(): void
    {
        $folder = $this->folder('営業部');
        $define = LedgerDefine::factory()->create(['folder_id' => $folder->id, 'title' => '日報']);

        $user = $this->userWithReadAccess($folder);

        $this->assertSame([$define->id], $this->service->resolveDefineIds($user, '営業部'));
    }

    #[Test]
    public function トークンをタグ名から台帳定義_id_へ解決する(): void
    {
        $folder = $this->folder('倉庫');
        $tagged = LedgerDefine::factory()->create(['folder_id' => $folder->id, 'title' => '請求書']);
        $untagged = LedgerDefine::factory()->create(['folder_id' => $folder->id, 'title' => '納品書']);

        // Tag は ledger_define_id を持ち、LedgerDefine::tags() は hasMany である
        $this->tag('重要', $folder, $tagged);

        $user = $this->userWithReadAccess($folder);

        $resolved = $this->service->resolveDefineIds($user, '重要');

        $this->assertContains($tagged->id, $resolved);
        $this->assertNotContains($untagged->id, $resolved);
    }

    #[Test]
    public function フォルダ名の解決は部分木を含む(): void
    {
        $parent = $this->folder('営業本部');
        $child = $this->folder('第一課', $parent);
        $define = LedgerDefine::factory()->create(['folder_id' => $child->id, 'title' => '日報']);

        $user = $this->userWithReadAccess($parent, $child);

        $this->assertContains($define->id, $this->service->resolveDefineIds($user, '営業本部'));
    }

    #[Test]
    public function 権限の無いフォルダの台帳定義は解決されない(): void
    {
        $readable = $this->folder('営業部');
        $hidden = $this->folder('営業部秘');
        $hiddenDefine = LedgerDefine::factory()->create(['folder_id' => $hidden->id, 'title' => '機密']);

        $user = $this->userWithReadAccess($readable);

        $this->assertNotContains($hiddenDefine->id, $this->service->resolveDefineIds($user, '営業部'));
    }

    #[Test]
    public function 記録の絞り込み用の解決はフォルダ権限を課さない(): void
    {
        // 候補の提示は権限で絞るが、レコード検索の絞り込みに使う解決は既存クエリを
        // 狭めるだけで権限を広げない。ここで束縛を足すと、置き換え前の
        // `LedgerDefine::searchTags()` に無かった制限を持ち込むことになり、
        // フォルダ権限を経由せずに参照している利用者の結果が 0 件になる。
        // 実際に IndexManagerIntegrationTest がこの回帰を検出した（2026-08-04）。
        $folder = $this->folder('営業部');
        $define = LedgerDefine::factory()->create(['folder_id' => $folder->id, 'title' => '日報']);

        // フォルダ権限を一切持たない利用者
        $user = User::factory()->create();

        $this->assertSame(
            [],
            $this->service->resolveDefineIds($user, '営業部'),
            '候補向けの解決は権限で絞られる'
        );

        $this->assertSame(
            [$define->id],
            $this->service->resolveDefineIds($user, '営業部', respectFolderPermissions: false),
            '記録の絞り込み向けの解決は権限を課さない'
        );
    }

    #[Test]
    public function フォルダごとに台帳定義とそのタグを返す(): void
    {
        // ADD-20c: ツリーの絞り込み索引が使う逆引き。フォルダ名は含めない
        // （ツリー側が `FolderBranchIndexBuilder` でタイトルから直接組むため）。
        $folder = $this->folder('営業部');
        $define = LedgerDefine::factory()->create(['folder_id' => $folder->id, 'title' => '営業日報']);
        $this->tag('営業重点', $folder, $define);

        $user = $this->userWithReadAccess($folder);

        $index = $this->service->displayableScopeIndexByFolder($user);

        $this->assertCount(1, $index[$folder->id]);
        $this->assertSame('営業日報', $index[$folder->id][0]['name']);
        $this->assertSame(['営業重点'], $index[$folder->id][0]['tags']);
    }

    #[Test]
    public function 台帳定義ごとのレコード件数を返す(): void
    {
        // Phase 4: 絞り込み中の件数はこの値をクライアントで合算して出す。
        // 定義単位で持たないと、一致した定義だけの合計が求まらない。
        $folder = $this->folder('営業部');
        $define = LedgerDefine::factory()->create(['folder_id' => $folder->id, 'title' => '営業日報']);
        Ledger::factory()->count(3)->create(['ledger_define_id' => $define->id]);

        $user = $this->userWithReadAccess($folder);

        $index = $this->service->displayableScopeIndexByFolder($user);

        $this->assertSame(3, $index[$folder->id][0]['records']);
    }

    #[Test]
    public function 数え済みの件数を渡すと_レコードを数え直さない(): void
    {
        // #647: Mroonga の ledgers の件数は重い。マイポータルの木は自分で数えた値を渡す。
        $folder = $this->folder('営業部');
        $define = LedgerDefine::factory()->create(['folder_id' => $folder->id, 'title' => '営業日報']);
        Ledger::factory()->count(3)->create(['ledger_define_id' => $define->id]);

        $user = $this->userWithReadAccess($folder);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $index = $this->service->displayableScopeIndexByFolder($user, [$define->id => 7]);
        $counted = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'count(*)'))->count();
        DB::disableQueryLog();

        $this->assertSame(7, $index[$folder->id][0]['records']);
        $this->assertSame(0, $counted);
    }

    #[Test]
    public function タグは属する台帳定義にぶら下がる(): void
    {
        // `resolveDefineIds()` は「タグ名が一致 → そのタグを持つ台帳定義が対象」と定める。
        // タグをフォルダ単位に平らへ置くと、どの定義が対象かを索引の側で辿れなくなり、
        // 絞り込み中の件数が出せない。
        $folder = $this->folder('営業部');
        $defineA = LedgerDefine::factory()->create(['folder_id' => $folder->id, 'title' => '営業日報']);
        $defineB = LedgerDefine::factory()->create(['folder_id' => $folder->id, 'title' => '営業見積書']);
        $this->tag('月次', $folder, $defineA);
        $this->tag('日次', $folder, $defineB);

        $user = $this->userWithReadAccess($folder);

        $index = $this->service->displayableScopeIndexByFolder($user);

        $byName = collect($index[$folder->id])->keyBy('name');

        $this->assertSame(['月次'], $byName['営業日報']['tags']);
        $this->assertSame(['日次'], $byName['営業見積書']['tags']);
    }

    #[Test]
    public function 権限の無いフォルダは名前の逆引きに現れない(): void
    {
        // 境界: PUCS §2.5 管理者シナリオ「権限外の候補を出さないこと」。
        // ツリーの絞り込みが候補生成になったため、名前についてはこの境界が効く（ADD-20c）。
        $readable = $this->folder('営業部');
        LedgerDefine::factory()->create(['folder_id' => $readable->id, 'title' => '営業日報']);

        $hidden = $this->folder('営業秘匿');
        $hiddenDefine = LedgerDefine::factory()->create(['folder_id' => $hidden->id, 'title' => '営業機密台帳']);
        $this->tag('営業機密', $hidden, $hiddenDefine);

        $user = $this->userWithReadAccess($readable);

        $index = $this->service->displayableScopeIndexByFolder($user);

        $this->assertSame(['営業日報'], array_column($index[$readable->id], 'name'));
        $this->assertArrayNotHasKey($hidden->id, $index);
    }

    #[Test]
    public function 同一の台帳定義に付いた同名タグは一件にまとめる(): void
    {
        // tags は台帳定義ごとに行を持つ。同じ定義へ同じ名前が複数行あることがある。
        // 候補側（`matchesFor()` の unique）と数え方を揃える。
        // 定義をまたぐ重複はここでは潰さない。タグの総計を数える側が名前で潰す（§7.7）。
        $folder = $this->folder('営業部');
        $define = LedgerDefine::factory()->create(['folder_id' => $folder->id, 'title' => '営業日報']);
        $this->tag('月次', $folder, $define);
        $this->tag('月次', $folder, $define);

        $user = $this->userWithReadAccess($folder);

        $index = $this->service->displayableScopeIndexByFolder($user);

        $this->assertSame(['月次'], $index[$folder->id][0]['tags']);
    }

    #[Test]
    public function 総一致数を種類横断で数える(): void
    {
        $folder = $this->folder('月次倉庫');
        LedgerDefine::factory()->create(['folder_id' => $folder->id, 'title' => '月次報告']);
        LedgerDefine::factory()->create(['folder_id' => $folder->id, 'title' => '月次集計']);

        $user = $this->userWithReadAccess($folder);

        $this->assertSame(3, $this->service->totalMatchCount($user, '月次'));
    }
}
