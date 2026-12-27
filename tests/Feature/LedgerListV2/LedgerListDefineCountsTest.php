<?php

namespace Tests\Feature\LedgerListV2;

use App\Enums\WorkflowStatus;
use App\Livewire\Ledger\V2\IndexManager as IndexManagerV2;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\User;
use App\Services\Ledger\LedgerDefineAggregates;
use App\Services\Ledger\LedgerDefineStatsService;
use App\Services\Ledger\LedgerListPreferences;
use App\Services\Ledger\LedgerListRecords;
use App\Services\Ledger\SearchContext;
use App\Services\RagSearchService;
use App\Services\SynonymService;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 台帳リスト再設計 S5（#514）: 新一覧の流れの土台になる、台帳定義ごとの件数とステータスの内訳。
 * 内訳はステータスを含む全条件の AND で数える。同じ台帳の記録を分けず、検索語があれば台帳を結果全体の平均スコア順
 * （通常は composite_score、意味検索は semantic_score）に並べる。
 * 旧一覧（byDefine なし）の結果は変えない。
 */
class LedgerListDefineCountsTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private Folder $folder;

    private LedgerDefine $defineA;

    private LedgerDefine $defineB;

    /** @var array<string, Ledger> */
    private array $ledgers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        Livewire::withoutLazyLoading();

        $tenant = $this->getTenant();
        $user = User::factory()->create(['email' => 'dc.'.Str::random(8).'@example.com']);
        $root = Folder::factory()->create(['parent_id' => null]);
        $this->folder = Folder::factory()->create(['parent_id' => $root->id]);
        $columns = [['id' => 0, 'name' => 'テキスト', 'type' => 'text', 'order' => 1, 'display_level' => 1]];
        $this->defineA = LedgerDefine::factory()->create(['folder_id' => $this->folder->id, 'column_define' => $columns]);
        $this->defineB = LedgerDefine::factory()->create(['folder_id' => $this->folder->id, 'column_define' => $columns]);

        $this->actingAs($user);
        foreach (['view_ledger_defines', 'ledgerView', 'view_auto_links'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        $user->givePermissionTo(['view_ledger_defines', 'ledgerView', 'view_auto_links']);

        // A は低い総合スコア、B は高い総合スコア。
        $rows = [
            'a1' => [$this->defineA, 'common-term a1', WorkflowStatus::APPROVED, 10],
            'a2' => [$this->defineA, 'common-term a2', WorkflowStatus::DRAFT, 10],
            'a3' => [$this->defineA, 'other a3', WorkflowStatus::APPROVED, 10],
            'b1' => [$this->defineB, 'common-term b1', WorkflowStatus::APPROVED, 90],
            'b2' => [$this->defineB, 'common-term b2', WorkflowStatus::PENDING_APPROVAL, 90],
        ];
        foreach ($rows as $key => [$define, $text, $status, $score]) {
            $this->ledgers[$key] = Ledger::factory()->create([
                'ledger_define_id' => $define->id,
                'content' => [0 => $text],
                'status' => $status,
                'tenant_id' => $tenant->id,
            ]);
            Ledger::query()->whereKey($this->ledgers[$key]->id)->update(['composite_score' => $score]);
        }
    }

    protected function getTablesToTruncate(): array
    {
        return ['folders', 'ledgers', 'ledger_defines', 'auto_links', 'personal_access_tokens'];
    }

    private function context(string $search = ''): SearchContext
    {
        $context = new SearchContext(app(SynonymService::class));
        $context->setSearch($search);
        $context->setFilter([]);

        return $context;
    }

    private function ids(): array
    {
        return [$this->defineA->id, $this->defineB->id];
    }

    #[Test]
    public function it_counts_records_and_statuses_per_define_in_define_order(): void
    {
        $counts = app(LedgerListRecords::class)->defineCounts($this->ids(), $this->context(), [], '');

        $this->assertSame([$this->defineA->id, $this->defineB->id], array_keys($counts));
        $this->assertSame(3, $counts[$this->defineA->id]['hits']);
        $this->assertSame(['approved' => 2, 'draft' => 1], $this->sorted($counts[$this->defineA->id]['statuses']));
        $this->assertSame(['approved' => 1, 'pending_approval' => 1], $this->sorted($counts[$this->defineB->id]['statuses']));
    }

    #[Test]
    public function the_status_filter_is_anded_with_the_keyword(): void
    {
        $counts = app(LedgerListRecords::class)->defineCounts($this->ids(), $this->context('common-term'), [], 'approved');

        $this->assertSame([$this->defineA->id => 1, $this->defineB->id => 1], array_map(fn ($c) => $c['hits'], $counts));
        $this->assertSame(['approved' => 1], $counts[$this->defineA->id]['statuses']);
    }

    #[Test]
    public function the_v2_list_takes_its_total_and_facets_from_the_define_counts(): void
    {
        $component = Livewire::withQueryParams(['f' => [$this->folder->id], 'l' => $this->ids(), 'cf' => $this->folder->id, 'status' => 'approved', 'sh' => 'table'])
            ->test(IndexManagerV2::class, ['shape' => 'table']);

        $component->assertSet('totalRecords', 3)
            ->assertSet('listDefineCounts', fn ($counts) => array_map(fn ($c) => $c['hits'], $counts) === [$this->defineA->id => 2, $this->defineB->id => 1]);
    }

    #[Test]
    public function a_semantic_search_keeps_each_define_together_in_average_score_order(): void
    {
        $this->mock(RagSearchService::class)->shouldReceive('searchLedgers')->zeroOrMoreTimes()->andReturn([
            ['ledger_id' => $this->ledgers['a1']->id, 'max_score' => 0.9],
            ['ledger_id' => $this->ledgers['b1']->id, 'max_score' => 0.8],
            ['ledger_id' => $this->ledgers['a2']->id, 'max_score' => 0.7],
            ['ledger_id' => $this->ledgers['b2']->id, 'max_score' => 0.1],
        ]);
        $fetch = fn (bool $byDefine) => app(LedgerListRecords::class)->fetch(
            targetDefineIds: $this->ids(), searchContext: $this->context('類似'), search: '類似', filter: [], status: '',
            orderBy: 'semantic_score', orderAsc: false, perPage: 2, semantic: true, user: auth()->user(), byDefine: $byDefine,
        );

        // A の関連度の平均は 0.8、B は 0.45。総合スコアは B のほうが高いが、意味検索は関連度で並べる。
        $grouped = $fetch(true);
        $this->assertSame([$this->ledgers['a1']->id, $this->ledgers['a2']->id], $grouped->records->pluck('id')->all());
        $this->assertSame([$this->defineA->id, $this->defineB->id], array_keys($grouped->defineCounts));
        $this->assertSame(2, $grouped->defineCounts[$this->defineB->id]['hits']);

        // 旧一覧は関連度の順のまま（台帳をまたいで並ぶ）。
        $legacy = $fetch(false);
        $this->assertSame([$this->ledgers['a1']->id, $this->ledgers['b1']->id], $legacy->records->pluck('id')->all());
        $this->assertNull($legacy->defineCounts);
    }

    #[Test]
    public function the_semantic_path_counts_a_returned_record_like_the_sql_path(): void
    {
        // a2（作成中）と a1（承認済み）の直近の履歴に差し戻し日時を付ける。差戻しに数えるのは作成中の a2 だけ。
        foreach (['a2', 'a1'] as $key) {
            $diff = LedgerDiff::factory()->create(['ledger_id' => $this->ledgers[$key]->id, 'ledger_define_id' => $this->defineA->id, 'returned_at' => now()]);
            Ledger::query()->whereKey($this->ledgers[$key]->id)->update(['latest_diff_id' => $diff->id]);
        }
        $this->mock(RagSearchService::class)->shouldReceive('searchLedgers')->zeroOrMoreTimes()->andReturn([
            ['ledger_id' => $this->ledgers['a1']->id, 'max_score' => 0.9],
            ['ledger_id' => $this->ledgers['a2']->id, 'max_score' => 0.8],
            ['ledger_id' => $this->ledgers['b1']->id, 'max_score' => 0.7],
        ]);

        $page = app(LedgerListRecords::class)->fetch(
            targetDefineIds: $this->ids(), searchContext: $this->context('類似'), search: '類似', filter: [], status: '',
            orderBy: 'semantic_score', orderAsc: false, perPage: 10, semantic: true, user: auth()->user(), byDefine: true,
        );

        $this->assertSame(1, $page->defineCounts[$this->defineA->id]['statuses']['returned']);
        $this->assertArrayNotHasKey('returned', $page->defineCounts[$this->defineB->id]['statuses']);
    }

    private function fetchNormal(string $search, ?int $knownTotal = null, ?array $knownDefineCounts = null, array $filter = [])
    {
        return app(LedgerListRecords::class)->fetch(
            targetDefineIds: $this->ids(), searchContext: $this->context($search), search: $search, filter: $filter, status: '',
            orderBy: 'default', orderAsc: true, perPage: 2, semantic: false, knownTotal: $knownTotal, byDefine: true,
            knownDefineCounts: $knownDefineCounts,
        );
    }

    #[Test]
    public function a_keyword_search_orders_the_flow_by_the_whole_result_average_score(): void
    {
        $page = $this->fetchNormal('common-term');

        // B の平均 composite_score（90）が A（10）より高いので、B の 2 件が 1 ページ目に出る。
        $this->assertSame([$this->defineB->id, $this->defineA->id], array_keys($page->defineCounts));
        $this->assertEqualsCanonicalizing([$this->ledgers['b1']->id, $this->ledgers['b2']->id], $page->records->pluck('id')->all());
        $this->assertSame(90.0, $page->defineCounts[$this->defineB->id]['score']);
    }

    #[Test]
    public function without_a_keyword_the_flow_follows_the_define_order(): void
    {
        $page = $this->fetchNormal('');

        $this->assertSame([$this->defineA->id, $this->defineB->id], array_keys($page->defineCounts));
        $this->assertSame([$this->defineA->id], $page->records->pluck('ledger_define_id')->unique()->values()->all());
    }

    #[Test]
    public function the_known_define_counts_decide_the_order_when_the_count_is_reused(): void
    {
        $known = [
            $this->defineB->id => ['hits' => 2, 'statuses' => [], 'score' => 90.0],
            $this->defineA->id => ['hits' => 3, 'statuses' => [], 'score' => 10.0],
        ];

        $page = $this->fetchNormal('', 5, $known);

        $this->assertFalse($page->counted);
        $this->assertNull($page->defineCounts);
        $this->assertSame(5, $page->total);
        $this->assertSame([$this->defineB->id], $page->records->pluck('ledger_define_id')->unique()->values()->all());
    }

    #[Test]
    public function the_grouped_count_matches_the_legacy_count_and_facets(): void
    {
        $filter = [0 => 'common'];
        $grouped = $this->fetchNormal('common-term', filter: $filter);
        $legacy = app(LedgerListRecords::class)->fetch(
            targetDefineIds: $this->ids(), searchContext: $this->context('common-term'), search: 'common-term', filter: $filter,
            status: '', orderBy: 'default', orderAsc: true, perPage: 2, semantic: false,
        );

        $this->assertSame($legacy->total, $grouped->total);
        $this->assertSame(4, $grouped->total);
        $this->assertEqualsCanonicalizing($legacy->facetDefineIds, $grouped->facetDefineIds);
    }

    #[Test]
    public function a_define_that_spans_two_pages_stays_before_the_next_define_on_screen(): void
    {
        // C は 9 件が 100、3 件が 10（平均 77.5）、D は 5 件が 50。流れは C の 12 件、D の 5 件の順。
        // 2 ページ目は C の残り（10 が 2 件）と D（50 が 5 件）。ページだけの平均なら D が先になるが、流れの順で C を先に出す。
        $columns = [['id' => 0, 'name' => 'テキスト', 'type' => 'text', 'order' => 1, 'display_level' => 1]];
        $defineC = LedgerDefine::factory()->create(['folder_id' => $this->folder->id, 'column_define' => $columns]);
        $defineD = LedgerDefine::factory()->create(['folder_id' => $this->folder->id, 'column_define' => $columns]);
        foreach ([[$defineC, 100, 9], [$defineC, 10, 3], [$defineD, 50, 5]] as [$define, $score, $times]) {
            foreach (range(1, $times) as $i) {
                $ledger = Ledger::factory()->create([
                    'ledger_define_id' => $define->id,
                    'content' => [0 => 'common-term flow '.$score.' '.$i],
                    'tenant_id' => $this->getTenant()->id,
                ]);
                // 台帳の中の並び（既定の並び順の値）を固定し、C の 10 点の記録を C の末尾に置く。
                Ledger::query()->whereKey($ledger->id)->update([
                    'composite_score' => $score,
                    'default_sort_value' => sprintf('%s-%02d', $score === 10 ? 'b' : 'a', $i),
                ]);
            }
        }

        $sections = function (string $html): array {
            preg_match_all('/data-ledger-define-section="(\d+)"/', $html, $m);

            return array_map('intval', $m[1]);
        };
        $params = ['f' => [$this->folder->id], 'l' => [$defineC->id, $defineD->id], 'cf' => $this->folder->id, 'q' => 'common-term', 'pp' => 10, 'sh' => 'table'];

        $pageTwo = Livewire::withQueryParams($params + ['page' => 2])->test(IndexManagerV2::class, ['shape' => 'table']);
        $this->assertSame([$defineC->id, $defineD->id], $sections($pageTwo->html()));

        // 台帳ヘッダの範囲と続きの案内、ページャの台帳数（モック v15）。
        $pageTwo->assertSee(__('ledger.flow.page_range', ['from' => 11, 'to' => 12]))
            ->assertSee(__('ledger.flow.prev', ['to' => 10]))
            ->assertSee(__('ledger.flow.page_range', ['from' => 1, 'to' => 5]))
            ->assertDontSeeHtml('data-ll-cont-next')
            ->assertSee('17件中11〜17件目')
            ->assertSee(__('ledger.pager.defines', ['count' => 2]));
        Livewire::withQueryParams($params)->test(IndexManagerV2::class, ['shape' => 'table'])
            ->assertSee(__('ledger.flow.page_range', ['from' => 1, 'to' => 10]))
            ->assertSee(__('ledger.flow.next', ['from' => 11, 'to' => 12]))
            ->assertDontSeeHtml('data-ll-cont-prev');

        // 1 ページ目から送ったとき（件数と台帳の順を使い回す経路）も同じ順で出る。
        $component = Livewire::withQueryParams($params)->test(IndexManagerV2::class, ['shape' => 'table']);
        $counts = $component->get('listDefineCounts');
        $component->call('nextPage', 'page');
        $this->assertEquals($counts, $component->get('listDefineCounts'));
        $this->assertSame([$defineC->id, $defineD->id], $sections($component->html()));
    }

    #[Test]
    public function the_ranges_follow_the_page_boundaries(): void
    {
        // E は 10 件でページの末尾ちょうどで終わる。F は 25 件で、3 ページ目は前後の両方へまたぐ。検索語なしなので台帳定義の順。
        $columns = [['id' => 0, 'name' => 'テキスト', 'type' => 'text', 'order' => 1, 'display_level' => 1]];
        $defineE = LedgerDefine::factory()->create(['folder_id' => $this->folder->id, 'column_define' => $columns]);
        $defineF = LedgerDefine::factory()->create(['folder_id' => $this->folder->id, 'column_define' => $columns]);
        foreach ([[$defineE, 10], [$defineF, 25]] as [$define, $times]) {
            foreach (range(1, $times) as $i) {
                Ledger::factory()->create(['ledger_define_id' => $define->id, 'content' => [0 => 'range '.$i], 'tenant_id' => $this->getTenant()->id]);
            }
        }
        $page = fn (int $n) => Livewire::withQueryParams([
            'f' => [$this->folder->id], 'l' => [$defineE->id, $defineF->id], 'cf' => $this->folder->id, 'pp' => 10, 'page' => $n, 'sh' => 'table',
        ])->test(IndexManagerV2::class, ['shape' => 'table']);

        $page(1)->assertSee(__('ledger.flow.page_range', ['from' => 1, 'to' => 10]))
            ->assertDontSeeHtml('data-ll-cont-next')->assertDontSeeHtml('data-ll-cont-prev');
        $page(2)->assertSee(__('ledger.flow.next', ['from' => 11, 'to' => 25]))
            ->assertDontSeeHtml('data-ll-cont-prev');
        $page(3)->assertSee(__('ledger.flow.page_range', ['from' => 11, 'to' => 20]))
            ->assertSee(__('ledger.flow.prev', ['to' => 10]))
            ->assertSee(__('ledger.flow.next', ['from' => 21, 'to' => 25]));
    }

    #[Test]
    public function the_pager_counts_folded_defines_on_the_first_render(): void
    {
        app(LedgerListPreferences::class)->save(auth()->user(), ['columns' => [$this->defineA->id => ['folded' => true]]]);

        Livewire::withQueryParams(['f' => [$this->folder->id], 'l' => $this->ids(), 'cf' => $this->folder->id, 'sh' => 'table'])
            ->test(IndexManagerV2::class, ['shape' => 'table'])
            ->assertSee(__('ledger.pager.defines', ['count' => 1]))
            ->assertSee(__('ledger.pager.folded', ['count' => 1, 'rows' => 3]));
    }

    #[Test]
    public function the_status_chips_narrow_the_whole_list_and_toggle_off(): void
    {
        LedgerDefine::query()->whereKey($this->ids())->update(['workflow_enabled' => true]);
        $component = Livewire::withQueryParams(['f' => [$this->folder->id], 'l' => $this->ids(), 'cf' => $this->folder->id, 'sh' => 'table'])
            ->test(IndexManagerV2::class, ['shape' => 'table']);

        // A は承認済み 2、作成中 1。B は承認済み 1、承認待ち 1。0 件のステータスのチップは出さない。
        $component->assertSeeHtml('data-ll-status-chips')
            ->assertSeeHtml('wire:click="toggleStatusFilter(\'approved\')"')
            ->assertDontSeeHtml('wire:key="ll-status-'.$this->defineA->id.'-pending_inspection"');

        // チップの件数は内訳の値（A の承認済みは 2、作成中は 1）。
        $chip = fn (string $html, string $status) => preg_match(
            '/wire:key="ll-status-'.$this->defineA->id.'-'.$status.'"[^>]*aria-pressed="(true|false)"[^>]*>.*?<span class="badge [^"]*badge-xs font-mono tabular-nums">(\d+)<\/span>/s', $html, $m
        ) ? [$m[1], (int) $m[2]] : null;
        $this->assertSame(['false', 2], $chip($component->html(), 'approved'));
        $this->assertSame(['false', 1], $chip($component->html(), 'draft'));

        $component->call('toggleStatusFilter', 'approved')
            ->assertSet('filterStatus', 'approved')
            ->assertSet('totalRecords', 3)
            ->assertSeeHtml('data-ll-status-applied');
        $this->assertSame(['true', 2], $chip($component->html(), 'approved'));

        $component->call('toggleStatusFilter', 'approved')->assertSet('filterStatus', '')->assertSet('totalRecords', 5);
        $this->assertSame(['false', 2], $chip($component->html(), 'approved'));
        $component->call('toggleStatusFilter', 'none')->assertSet('filterStatus', '');
    }

    #[Test]
    public function a_returned_record_is_a_draft_whose_latest_diff_has_a_return_date(): void
    {
        // a2 は作成中。直近の履歴に差し戻し日時を付けると差戻しになる。承認済みの a1 は、日時があっても差戻しではない。
        foreach (['a2', 'a1'] as $key) {
            $diff = LedgerDiff::factory()->create(['ledger_id' => $this->ledgers[$key]->id, 'ledger_define_id' => $this->defineA->id, 'returned_at' => now()]);
            Ledger::query()->whereKey($this->ledgers[$key]->id)->update(['latest_diff_id' => $diff->id]);
        }

        $counts = app(LedgerListRecords::class)->defineCounts($this->ids(), $this->context(), [], '');
        $this->assertSame(1, $counts[$this->defineA->id]['statuses']['returned']);
        $this->assertSame(1, $counts[$this->defineA->id]['statuses']['draft']);
        $this->assertArrayNotHasKey('returned', $counts[$this->defineB->id]['statuses']);

        $filtered = app(LedgerListRecords::class)->defineCounts($this->ids(), $this->context(), [], 'returned');
        $this->assertSame([$this->defineA->id => 1], array_map(fn ($c) => $c['hits'], $filtered));

        // 一覧の絞り込みも同じスコープ。チップの件数と、押したあとの件数が一致する。
        LedgerDefine::query()->whereKey($this->ids())->update(['workflow_enabled' => true]);
        Livewire::withQueryParams(['f' => [$this->folder->id], 'l' => $this->ids(), 'cf' => $this->folder->id, 'sh' => 'table'])
            ->test(IndexManagerV2::class, ['shape' => 'table'])
            ->assertSeeHtml('wire:click="toggleStatusFilter(\'returned\')"')
            ->call('toggleStatusFilter', 'returned')
            ->assertSet('filterStatus', 'returned')
            ->assertSet('totalRecords', 1);
    }

    #[Test]
    public function the_header_count_follows_the_conditions_not_the_whole_define(): void
    {
        LedgerDefine::query()->whereKey($this->ids())->update(['workflow_enabled' => true]);
        $component = Livewire::withQueryParams(['f' => [$this->folder->id], 'l' => $this->ids(), 'cf' => $this->folder->id, 'sh' => 'table'])
            ->test(IndexManagerV2::class, ['shape' => 'table']);

        $header = fn (string $html, int $defineId) => preg_match('/data-ledger-define-section="'.$defineId.'".*?data-ll-define-count.*?<span aria-hidden="true">([\d,]+)<\/span>/s', $html, $m) ? (int) $m[1] : null;
        $this->assertSame(3, $header($component->html(), $this->defineA->id));

        $component->call('toggleStatusFilter', 'approved');
        $this->assertSame(2, $header($component->html(), $this->defineA->id));
    }

    /** @param array<string, int> $statuses */
    #[Test]
    public function the_index_count_matches_the_group_by_count(): void
    {
        // 索引だけで数える経路（通常の一覧）と、GROUP BY の経路（期間つき）が、同じ件数、内訳、差戻し、スコアを返す（#516）。
        foreach (['a2', 'a1'] as $key) {
            $diff = LedgerDiff::factory()->create(['ledger_id' => $this->ledgers[$key]->id, 'ledger_define_id' => $this->defineA->id, 'returned_at' => now()]);
            Ledger::query()->whereKey($this->ledgers[$key]->id)->update(['latest_diff_id' => $diff->id]);
        }
        $records = app(LedgerListRecords::class);
        $wide = [now()->subYears(10), now()->addYears(10)];

        $fast = $records->defineCounts($this->ids(), $this->context(), [], '');
        $groupBy = $records->defineCounts($this->ids(), $this->context(), [], '', false, $wide);

        $this->assertEquals($groupBy, $fast);
        $this->assertSame(array_keys($groupBy), array_keys($fast));
        $this->assertSame(10.0, $fast[$this->defineA->id]['score']);
        $this->assertSame(90.0, $fast[$this->defineB->id]['score']);
    }

    #[Test]
    public function the_overall_stats_and_latest_update_come_from_the_indexes(): void
    {
        Ledger::query()->whereKey($this->ledgers['a3']->id)->update(['composite_score' => 0]);

        $stats = app(LedgerDefineStatsService::class)->computeOverallStats($this->ids(), $this->getTenant()->id, auth()->user());

        $this->assertSame(3, $stats[$this->defineA->id]['count']);
        $this->assertEquals(10.0, $stats[$this->defineA->id]['avg_score']);
        $this->assertEquals(10.0, $stats[$this->defineA->id]['max_score']);
        $this->assertEquals(0.0, $stats[$this->defineA->id]['min_score']);
        $this->assertTrue($stats[$this->defineB->id]['has_scores']);

        $latest = app(LedgerDefineAggregates::class)->latestUpdatedAt($this->ids());
        $expected = Ledger::query()->where('ledger_define_id', $this->defineA->id)->max('updated_at');
        $this->assertSame((string) $expected, $latest[$this->defineA->id]);
    }

    #[Test]
    public function the_large_path_returns_the_same_breakdown_and_scores_as_the_small_path(): void
    {
        // 件数の少ない経路（GROUP BY 1 本）と、件数の多い経路（台帳ごと、ステータスごとの COUNT(*)）が同じ値を返す（#516）。
        $small = app(LedgerDefineAggregates::class);
        $large = $small->withSmallLimit(0);

        $this->assertSame($small->statusBreakdown($this->ids()), $large->statusBreakdown($this->ids()));

        $smallScores = $small->scores($this->ids());
        $largeScores = $large->scores($this->ids());
        $this->assertEquals($smallScores[$this->defineA->id]['count'], $largeScores[$this->defineA->id]['count']);
        $this->assertEquals($smallScores[$this->defineB->id]['sum'], $largeScores[$this->defineB->id]['sum']);
        $this->assertEquals($smallScores[$this->defineB->id]['max'], $largeScores[$this->defineB->id]['max']);
        $this->assertEquals($smallScores[$this->defineB->id]['min'], $largeScores[$this->defineB->id]['min']);
    }

    private function sorted(array $statuses): array
    {
        ksort($statuses);

        return $statuses;
    }
}
