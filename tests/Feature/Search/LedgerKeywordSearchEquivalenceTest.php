<?php

namespace Tests\Feature\Search;

use App\Enums\FolderPermissionType;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\RoleFolderPermission;
use App\Models\Synonym\TechnicalTermGroup;
use App\Models\Tenant;
use App\Models\User;
use App\Rules\UniqueColumnValue;
use App\Services\Config\SynonymServiceConfig;
use App\Services\Ledger\SearchContext;
use App\Services\LedgerService;
use App\Services\Search\MroongaQuery;
use App\Services\SynonymService;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tests\Traits\DatabaseMigrationsOnce;

/**
 * #479 スプリント1の前に固定する特性テスト。
 *
 * 計画 `内部の設計メモ` §4.1。
 * ここで固定した件数は、スプリント1（MroongaQuery への集約）でも
 * スプリント2（query() 構文への切り替え）でも変わってはならない。
 * 期待値は実装に合わせて書き換えない。落ちたら直すのは実装である。
 *
 * 記号を含む入力（計画 §4.2）はスプリント1で MroongaQuery を導入した後に足す
 * （今のコードでは例外や誤った件数になるため）。
 */
#[CoversNothing]
#[Group('database-migrations')]
class LedgerKeywordSearchEquivalenceTest extends TestCase
{
    use DatabaseMigrationsOnce;

    protected bool $tenancy = true;

    protected User $user;

    protected LedgerDefine $define;

    protected Folder $folder;

    protected function setUp(): void
    {
        parent::setUp();

        // Ledger::factory()->create() が LedgerObserver 経由で RAG ジョブを dispatch する。
        // Queue::fake() で実行を止め、Embedding コンテナへの接続を防ぐ（全文検索テストの責務外）。
        Queue::fake();

        $this->setUpDatabaseMigrationsOnce();

        // テナントは DatabaseMigrationsOnce が共有テナントを作成・初期化済み。
        $this->tenant = static::$sharedTenantForMigrationsOnce;

        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        Permission::findOrCreate('view_ledgers', 'web');
        $role = Role::findOrCreate('equivalence-tester', 'web')->givePermissionTo('view_ledgers');
        $this->user->assignRole($role);

        $this->folder = Folder::factory()->create(['title' => 'Equivalence Folder']);
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $this->folder->id,
            'permission' => FolderPermissionType::ADMIN,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);

        // 計画 §4.1 のとおり：0 = テキスト、1 = 添付（files）、2 = テキスト。
        $this->define = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'folder_id' => $this->folder->id,
            'column_define' => [
                new ColumnDefine(0, 'タイトル', 'text', 1, [], false, false, 1, '', [], 1, null),
                new ColumnDefine(1, '添付', 'files', 2, [], false, false, 2, '', [], 1, null),
                new ColumnDefine(2, '備考', 'text', 3, [], false, false, 3, '', [], 1, null),
            ],
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownDatabaseMigrationsOnce();
        parent::tearDown();
    }

    /**
     * 計画 §4.1 の添付テスト台帳を作る。
     * 添付の文字は `content_attached[1]['spec.pdf']['meta']['content']` に置く。
     */
    private function createLedgerWithAttachedText(string $attachedText, ?string $bodyText = null): Ledger
    {
        return Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => $bodyText ?? '本文だけ', 1 => 'spec.pdf', 2 => ''],
            'content_attached' => [0 => [], 1 => ['spec.pdf' => ['meta' => ['content' => $attachedText]]]],
        ])->fresh();
    }

    // ================================================================
    // 本文だけに語がある → 1件
    // ================================================================

    #[Test]
    public function keyword_matches_when_term_only_in_content(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => '本文キーワードOnlyBody001', 1 => '', 2 => ''],
        ]);
        Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => '無関係', 1 => '', 2 => ''],
        ]);

        $results = Ledger::search('OnlyBody001')->get();

        $this->assertCount(1, $results);
        $this->assertTrue($results->contains('id', $ledger->id));
    }

    // ================================================================
    // 添付だけに語がある → 1件
    // ================================================================

    #[Test]
    public function keyword_matches_when_term_only_in_content_attached(): void
    {
        $ledger = $this->createLedgerWithAttachedText('添付ノミゴOnlyAttach002');

        $results = Ledger::search('OnlyAttach002')->get();

        $this->assertCount(1, $results);
        $this->assertTrue($results->contains('id', $ledger->id));
    }

    // ================================================================
    // 両方に語がある → 1件（重複しない）
    // ================================================================

    #[Test]
    public function keyword_matches_once_when_term_in_both_content_and_attached(): void
    {
        $ledger = $this->createLedgerWithAttachedText(
            'BothSidesTerm003 添付側',
            'BothSidesTerm003 本文側'
        );

        $results = Ledger::search('BothSidesTerm003')->get();

        $this->assertCount(1, $results);
        $this->assertTrue($results->contains('id', $ledger->id));
    }

    // ================================================================
    // 2語の OR（別々の台帳） → 2件
    // ================================================================

    #[Test]
    public function or_search_matches_two_separate_ledgers(): void
    {
        $ledgerA = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => 'OrTermAlpha004', 1 => '', 2 => ''],
        ]);
        $ledgerB = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => 'OrTermBeta004', 1 => '', 2 => ''],
        ]);
        Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => '無関係', 1 => '', 2 => ''],
        ]);

        $results = Ledger::search('OrTermAlpha004 OrTermBeta004')->get();

        $this->assertCount(2, $results);
        $this->assertTrue($results->contains('id', $ledgerA->id));
        $this->assertTrue($results->contains('id', $ledgerB->id));
    }

    // ================================================================
    // 同義語の展開（searchContext） → 展開後の語でヒット
    // ================================================================

    #[Test]
    public function search_context_hits_ledger_via_expanded_synonym(): void
    {
        // 英数字の語の場合。日本語の語は #484 のケース（japanese_synonym_* 以下）で確かめる。
        TechnicalTermGroup::create([
            'synonyms' => ['SynonymBaseTerm005', 'ExpandedSynonymTerm005'],
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);

        // wordnet(sqlite) への問い合わせを避けるため useSynonym は false にする。
        // useTechnicalTerm だけで展開を確認する（既存 SynonymServiceSearchTermsTest と同じ手法）。
        $synonymService = new SynonymService(new SynonymServiceConfig([
            'useSynonym' => false,
            'useTechnicalTerm' => true,
        ]));

        $searchContext = new SearchContext($synonymService);
        $searchContext->setSearch('SynonymBaseTerm005');

        // 展開後の語（ExpandedSynonymTerm005）だけを含み、元の語は含まない台帳。
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => 'ExpandedSynonymTerm005を含む本文', 1 => '', 2 => ''],
        ]);
        Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => '無関係', 1 => '', 2 => ''],
        ]);

        $results = Ledger::query()->searchContext($searchContext)->get();

        $this->assertTrue($results->contains('id', $ledger->id), '展開後の語でヒットすること');
    }

    // ================================================================
    // 日本語の同義語（#484） → 打った語の同義語と、名詞の検索語の同義語の両方で当たる
    //
    // 打った語 1 つを「経路 1（打った語かその同義語）OR 経路 2（名詞の検索語ごとに
    // 語かその同義語、検索語どうしは AND）」で探す。打った語どうしは AND のまま。
    // ================================================================

    /**
     * 技術用語を登録し、技術用語だけで展開する検索条件を作る。
     *
     * 一般の類義語辞書（wordnet）を使わないので、辞書の中身に結果が左右されない。
     * `technical_term_groups` はテストの後始末で空にならず、`synonyms` に一意制約がある。
     * そのため同じ組が既にあれば登録しない（JSON 列なので `firstOrCreate()` の等値比較は当たらない）。
     *
     * @param  array<int, array<int, string>>  $groups
     */
    private function searchContextWithTechnicalTerms(string $search, array $groups): SearchContext
    {
        foreach ($groups as $synonyms) {
            if (TechnicalTermGroup::whereJsonContains('synonyms', $synonyms)->exists()) {
                continue;
            }

            TechnicalTermGroup::create([
                'synonyms' => $synonyms,
                'creator_id' => $this->user->id,
                'modifier_id' => $this->user->id,
            ]);
        }

        $searchContext = new SearchContext(new SynonymService(new SynonymServiceConfig([
            'useSynonym' => false,
            'useTechnicalTerm' => true,
        ])));
        $searchContext->setSearch($search);

        return $searchContext;
    }

    private function createLedgerWithBody(string $body): Ledger
    {
        return Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => $body, 1 => '', 2 => ''],
        ]);
    }

    #[Test]
    public function japanese_synonym_of_typed_word_hits_ledger_with_only_the_synonym(): void
    {
        $searchContext = $this->searchContextWithTechnicalTerms('総勘定元帳', [['総勘定元帳', 'GL台帳']]);
        $hit = $this->createLedgerWithBody('GL台帳の締め処理');
        $this->createLedgerWithBody('無関係の台帳');

        $ids = Ledger::query()->searchContext($searchContext)->pluck('id');

        $this->assertEquals([$hit->id], $ids->all(), '経路 1：打った語の同義語で当たること');
    }

    #[Test]
    public function japanese_synonym_of_noun_term_hits_ledger_through_the_noun_path(): void
    {
        $searchContext = $this->searchContextWithTechnicalTerms('発注する', [['発注', 'オーダー']]);
        $order = $this->createLedgerWithBody('オーダーを出した');
        $placed = $this->createLedgerWithBody('発注した');
        $this->createLedgerWithBody('無関係の台帳');

        $ids = Ledger::query()->searchContext($searchContext)->pluck('id')->sort()->values();

        $this->assertEquals([$order->id, $placed->id], $ids->all(), '経路 2：名詞の検索語の同義語で当たること');
    }

    #[Test]
    public function synonyms_of_a_discarded_verb_do_not_widen_the_search(): void
    {
        $searchContext = $this->searchContextWithTechnicalTerms('発注する', [['発注', 'オーダー'], ['する', '行う']]);
        $this->createLedgerWithBody('月次点検を行う');

        $this->assertSame(0, Ledger::query()->searchContext($searchContext)->count(), '動詞は検索語にしないこと');
    }

    #[Test]
    public function prefix_stays_attached_to_the_following_noun(): void
    {
        $searchContext = $this->searchContextWithTechnicalTerms('未承認', []);
        $unapproved = $this->createLedgerWithBody('未承認の申請');
        $this->createLedgerWithBody('承認済み');

        $ids = Ledger::query()->searchContext($searchContext)->pluck('id');

        $this->assertEquals([$unapproved->id], $ids->all(), '接頭詞を捨てて「承認」の検索にしないこと');
    }

    #[Test]
    public function typed_words_stay_combined_with_and(): void
    {
        $searchContext = $this->searchContextWithTechnicalTerms('総勘定元帳 締め', [['総勘定元帳', 'GL台帳']]);
        $hit = $this->createLedgerWithBody('GL台帳の締め処理');
        $this->createLedgerWithBody('GL台帳のみ');

        $ids = Ledger::query()->searchContext($searchContext)->pluck('id');

        $this->assertEquals([$hit->id], $ids->all(), '打った語どうしは AND のままであること');
    }

    // ================================================================
    // exclude_q の1語と2語 → 除外した残りの件数
    // ================================================================

    #[Test]
    public function exclude_q_with_one_word_removes_matching_ledger(): void
    {
        $keep = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => 'ExcludeBase006 KeepThis006', 1 => '', 2 => ''],
        ]);
        Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => 'ExcludeBase006 DropThis006', 1 => '', 2 => ''],
        ]);

        /** @var LedgerService $service */
        $service = app(LedgerService::class);
        $result = $service->searchLedgersForApi($this->user, [
            'q' => 'ExcludeBase006',
            'exclude_q' => 'DropThis006',
        ]);

        $this->assertSame(1, $result['total']);
        $this->assertTrue($result['ledgers']->contains('id', $keep->id));
    }

    #[Test]
    public function exclude_q_with_two_words_removes_both_matching_ledgers(): void
    {
        $keep = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => 'ExcludeBase007 KeepThis007', 1 => '', 2 => ''],
        ]);
        Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => 'ExcludeBase007 DropWordA007', 1 => '', 2 => ''],
        ]);
        Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => 'ExcludeBase007 DropWordB007', 1 => '', 2 => ''],
        ]);

        /** @var LedgerService $service */
        $service = app(LedgerService::class);
        $result = $service->searchLedgersForApi($this->user, [
            'q' => 'ExcludeBase007',
            'exclude_q' => 'DropWordA007 DropWordB007',
        ]);

        $this->assertSame(1, $result['total']);
        $this->assertTrue($result['ledgers']->contains('id', $keep->id));
    }

    // ================================================================
    // 列の絞り込みで、指定列にある場合と別の列にある場合 → 1件と0件
    // ================================================================

    #[Test]
    public function contents_filter_matches_only_when_term_in_specified_column(): void
    {
        Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => 'ColumnOnly008', 1 => '', 2 => 'ColumnFilterTerm008'],
        ]);

        $matchingQuery = Ledger::query();
        $matchingQuery->contentsFilter([2 => 'ColumnFilterTerm008']);
        $this->assertSame(1, $matchingQuery->count(), '指定した列にある場合は1件');

        $nonMatchingQuery = Ledger::query();
        $nonMatchingQuery->contentsFilter([0 => 'ColumnFilterTerm008']);
        $this->assertSame(0, $nonMatchingQuery->count(), '別の列を指定した場合は0件');
    }

    // ================================================================
    // 列の絞り込みで、添付の同じ列にある場合 → 1件
    // ================================================================

    #[Test]
    public function contents_filter_matches_attached_column_with_same_index(): void
    {
        $ledger = $this->createLedgerWithAttachedText('添付列フィルタ009');

        $query = Ledger::query();
        $query->contentsFilter([1 => '添付列フィルタ009']);

        $results = $query->get();
        $this->assertCount(1, $results);
        $this->assertTrue($results->contains('id', $ledger->id));
    }

    // ================================================================
    // キーワード + 列の絞り込み + 除外語 → 3条件を満たす件数
    // ================================================================

    #[Test]
    public function keyword_column_filter_and_exclusion_combine_with_and_semantics(): void
    {
        // 3条件すべてを満たす。
        $matching = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => 'ComboKeyword010', 1 => '', 2 => 'ComboColumnValue010'],
        ]);
        // キーワード条件を満たさない。
        Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => '無関係', 1 => '', 2 => 'ComboColumnValue010'],
        ]);
        // 列の絞り込みを満たさない。
        Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => 'ComboKeyword010', 1 => '', 2 => '別の値010'],
        ]);
        // 除外語を含む。
        Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => 'ComboKeyword010 ComboExcludeWord010', 1 => '', 2 => 'ComboColumnValue010'],
        ]);

        // exclude_q は LedgerService だけが持つ機能のため、その実装（MroongaQuery::whereNoTerm()）
        // をそのままこのテストに写して組み合わせを確かめる。AGAINST の組み立ては
        // MroongaQuery に集約する（#479 計画 §2.4）ため、ここでも直接 whereRaw で
        // AGAINST を書かない。#479 の後もこの3条件の組み合わせ方（AND）自体は変えない（計画 §2.7）。
        $query = Ledger::search('ComboKeyword010');
        $query->contentsFilter([2 => 'ComboColumnValue010']);
        MroongaQuery::whereNoTerm($query, ['ComboExcludeWord010'], Ledger::FULLTEXT_INDEX_COLUMNS);

        $results = $query->get();
        $this->assertCount(1, $results);
        $this->assertTrue($results->contains('id', $matching->id));
    }

    // ================================================================
    // 重複候補の検索（MroongaSearchableColumn） → 同じ列の同じ値だけ
    // ================================================================

    #[Test]
    public function duplicate_candidate_search_matches_only_same_column_same_value(): void
    {
        Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => 'DupValue011', 1 => '', 2 => ''],
        ]);
        // 同じ値だが別の列にある台帳。列0を対象にした検証ではヒットしてはならない。
        Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => '', 1 => '', 2 => 'DupValue011'],
        ]);

        $rule = new UniqueColumnValue($this->define->id, 0);

        $failedSameColumn = false;
        $rule->validate('content.0', 'DupValue011', function () use (&$failedSameColumn) {
            $failedSameColumn = true;
        });
        $this->assertTrue($failedSameColumn, '同じ列・同じ値は重複として検出されること');

        $failedDifferentValue = false;
        $rule->validate('content.0', 'NotMatchingValue011', function () use (&$failedDifferentValue) {
            $failedDifferentValue = true;
        });
        $this->assertFalse($failedDifferentValue, '異なる値は重複として検出されないこと');
    }

    // ================================================================
    // 別テナントに同じ語がある → 自テナント分だけ
    // ================================================================

    #[Test]
    public function search_returns_only_current_tenant_ledgers(): void
    {
        $ownLedger = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => 'CrossTenantTerm012', 1 => '', 2 => ''],
        ]);

        $foreignTenant = Tenant::factory()->create(['id' => 'tenant_479_foreign_'.uniqid()]);
        tenancy()->initialize($foreignTenant);

        $foreignFolder = Folder::factory()->create();
        $foreignDefine = LedgerDefine::factory()->create([
            'tenant_id' => $foreignTenant->id,
            'folder_id' => $foreignFolder->id,
            'column_define' => [
                new ColumnDefine(0, 'タイトル', 'text', 1, [], false, false, 1, '', [], 1, null),
            ],
        ]);
        Ledger::factory()->create([
            'ledger_define_id' => $foreignDefine->id,
            'content' => [0 => 'CrossTenantTerm012'],
        ]);

        // 元のテナントへ戻す。
        tenancy()->initialize($this->tenant);

        $results = Ledger::search('CrossTenantTerm012')->get();

        $this->assertCount(1, $results, '自テナント分だけがヒットすること');
        $this->assertTrue($results->contains('id', $ownLedger->id));
    }

    // ================================================================
    // 記号を含む入力（計画 §4.2） → 例外にならず、本文に同じ文字列を持つ台帳だけを返す
    //
    // MroongaQuery 導入前は、この記号の一部（`'`を含む scopeContentsFilter など）が
    // 例外や誤った件数の原因になる（計画 §3 末尾）。MroongaQuery 導入後のスプリント1で
    // このケースを足す。
    // ================================================================

    public static function symbolInputProvider(): array
    {
        return [
            '記号・引用符・バックスラッシュ・括弧' => ['記号"引用\\逃げ)括弧'],
            'コロンを含む時刻表記' => ['10:00'],
            'コロンを含む疑似演算子' => ['id:1'],
            'ハイフンを含む型番' => ['ABC-123'],
            'SQL断片に見える文字列' => ["' OR 1=1"],
        ];
    }

    #[Test]
    #[DataProvider('symbolInputProvider')]
    public function search_with_symbol_input_returns_only_ledger_with_exact_body(string $input): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => $input, 1 => '', 2 => ''],
        ]);
        Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => '無関係の台帳', 1 => '', 2 => ''],
        ]);

        $results = Ledger::search($input)->get();

        $this->assertCount(1, $results, "入力「{$input}」で例外にならず、本文が一致する台帳だけを返すこと");
        $this->assertTrue($results->contains('id', $ledger->id));
    }

    #[Test]
    #[DataProvider('symbolInputProvider')]
    public function contents_filter_with_symbol_input_returns_only_ledger_with_exact_value(string $input): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => '本文', 1 => '', 2 => $input],
        ]);
        Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => '本文', 1 => '', 2 => '無関係の値'],
        ]);

        $query = Ledger::query();
        $query->contentsFilter([2 => $input]);

        $results = $query->get();

        $this->assertCount(1, $results, "入力「{$input}」で例外にならず、値が一致する台帳だけを返すこと");
        $this->assertTrue($results->contains('id', $ledger->id));
    }

    // ================================================================
    // scopeContentsFilter() に ' を含む値を渡しても、AGAINST が1個のバインドになること
    // （以前は $filterStr を SQL 文字列へ直接埋め込んでおり、SQL インジェクションだった）
    // ================================================================

    #[Test]
    public function contents_filter_binds_value_containing_single_quote_as_one_parameter(): void
    {
        // withoutGlobalScopes() で BelongsToTenant の tenant_id バインドを外し、
        // contentsFilter() 自身が足すバインドだけを見る。
        $query = Ledger::query()->withoutGlobalScopes();

        $query->contentsFilter([0 => "O'Brien"]);

        $bindings = $query->getBindings();

        // スプリント2から、content / content_attached の2索引列を query() の中で || でつなぎ、
        // MATCH は1つだけ足す（計画 §2.2, §2.7）。バインドも1個になる。
        $this->assertCount(1, $bindings);
        $this->assertStringContainsString("O'Brien", $bindings[0]);

        // SQL 文字列自体には値がそのまま埋め込まれておらず、プレースホルダのみであること。
        $this->assertStringNotContainsString("O'Brien", $query->toSql());
    }
}
