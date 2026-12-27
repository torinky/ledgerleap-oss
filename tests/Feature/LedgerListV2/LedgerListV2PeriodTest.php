<?php

namespace Tests\Feature\LedgerListV2;

use App\Exports\LedgerExport;
use App\Livewire\Ledger\V2\IndexManager as IndexManagerV2;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Services\Ledger\ExportCacheService;
use App\Services\Ledger\LedgerListPeriod;
use App\Services\RagSearchService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\FakesUnavailableEmbeddingService;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 台帳リスト再設計 S5（#514）: 期間（記録の作成日で絞る）。
 * 一覧、台帳ごとの件数、CSV 出力、保存した検索が、同じ範囲（LedgerListPeriod::range()）で絞られることを確かめる。
 */
class LedgerListV2PeriodTest extends TestCase
{
    use FakesUnavailableEmbeddingService;
    use RefreshDatabaseWithTenant;

    private Folder $folder;

    private LedgerDefine $define;

    /** @var array<string, Ledger> */
    private array $records = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeUnavailableEmbeddingService();
        $this->setUpRefreshDatabaseWithTenant();
        Livewire::withoutLazyLoading();

        // 2026-10-15 を「今日」に固定する。今月 = 10 月、先月 = 9 月、直近 3 か月 = 7/15 以降。
        Carbon::setTestNow('2026-10-15 12:00:00');

        $user = User::factory()->create(['email' => 'period.'.Str::random(8).'@example.com']);
        $root = Folder::factory()->create(['parent_id' => null]);
        $this->folder = Folder::factory()->create(['parent_id' => $root->id]);
        $this->define = LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'column_define' => [
                ['id' => 0, 'name' => 'テキスト', 'type' => 'text', 'order' => 1, 'display_level' => 1],
            ],
        ]);

        $this->actingAs($user);
        foreach (['view_ledger_defines', 'ledgerView', 'view_auto_links'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        $user->givePermissionTo(['view_ledger_defines', 'ledgerView', 'view_auto_links']);

        $this->records = [
            'this_month' => $this->makeRecord('2026-10-02 09:00:00'),
            'last_month_start' => $this->makeRecord('2026-09-01 00:00:00'),
            'last_month_end' => $this->makeRecord('2026-09-30 23:59:59'),
            'three_months_ago' => $this->makeRecord('2026-07-15 00:00:00'),
            'four_months_ago' => $this->makeRecord('2026-06-10 09:00:00'),
        ];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function getTablesToTruncate(): array
    {
        return ['folders', 'ledgers', 'ledger_defines', 'auto_links', 'personal_access_tokens'];
    }

    private function makeRecord(string $createdAt): Ledger
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => 'record '.$createdAt],
            'tenant_id' => $this->getTenant()->id,
        ]);
        // created_at は fillable でない場合があるので、直接書き込む。
        Ledger::withoutTimestamps(fn () => Ledger::whereKey($ledger->id)->update(['created_at' => $createdAt]));

        return $ledger->refresh();
    }

    private function v2(array $extra = [])
    {
        $params = $extra + ['f' => [$this->folder->id], 'l' => [$this->define->id], 'cf' => $this->folder->id, 'pp' => 100, 'sh' => 'table'];

        return Livewire::withQueryParams($params)->test(IndexManagerV2::class, ['shape' => 'table']);
    }

    /** @return array<int, int> 一覧に載った記録の ID（昇順） */
    private function listedIds($component): array
    {
        return collect($component->instance()->listPage->records->items())->pluck('id')->sort()->values()->all();
    }

    private function ids(string ...$keys): array
    {
        return collect($keys)->map(fn ($key) => $this->records[$key]->id)->sort()->values()->all();
    }

    #[Test]
    public function the_range_is_computed_in_one_place(): void
    {
        $this->assertNull(LedgerListPeriod::range(''));
        $this->assertNull(LedgerListPeriod::range('bogus'));

        [$from, $to] = LedgerListPeriod::range('this_month');
        $this->assertSame('2026-10-01 00:00:00', $from->toDateTimeString());
        $this->assertSame('2026-10-15 12:00:00', $to->toDateTimeString());

        [$from, $to] = LedgerListPeriod::range('last_month');
        $this->assertSame('2026-09-01 00:00:00', $from->toDateTimeString());
        $this->assertSame('2026-09-30 23:59:59', $to->toDateTimeString());

        [$from] = LedgerListPeriod::range('last_3_months');
        $this->assertSame('2026-07-15 00:00:00', $from->toDateTimeString());
    }

    #[Test]
    public function the_period_narrows_the_list_and_the_per_define_counts(): void
    {
        $all = $this->v2();
        $this->assertCount(5, $this->listedIds($all));

        $component = $this->v2(['period' => 'this_month']);
        $this->assertSame($this->ids('this_month'), $this->listedIds($component));
        $this->assertSame(1, $component->instance()->listPage->defineCounts[$this->define->id]['hits']);
        $this->assertSame(1, $component->instance()->listPage->total);

        $component = $this->v2(['period' => 'last_month']);
        $this->assertSame($this->ids('last_month_start', 'last_month_end'), $this->listedIds($component));
        $this->assertSame(2, $component->instance()->listPage->defineCounts[$this->define->id]['hits']);

        $component = $this->v2(['period' => 'last_3_months']);
        $this->assertSame($this->ids('this_month', 'last_month_start', 'last_month_end', 'three_months_ago'), $this->listedIds($component));
        $this->assertSame(4, $component->instance()->listPage->total);
    }

    #[Test]
    public function changing_the_period_recounts_and_returns_to_the_first_page(): void
    {
        // 2 ページ目へ行ける件数にする（10 件ずつ、全 17 件）。
        for ($i = 0; $i < 12; $i++) {
            $this->makeRecord('2026-10-03 09:00:00');
        }

        $component = $this->v2(['pp' => 10]);
        $this->assertSame(17, $component->instance()->listPage->total);
        $component->call('gotoPage', 2);
        $this->assertSame(2, $component->instance()->getPage());

        // 直近 3 か月は 16 件で、2 ページ目も残る。署名が変わったから 1 ページ目へ戻る。
        $component->set('period', 'last_3_months');
        $this->assertSame(16, $component->instance()->listPage->total);
        $this->assertSame(1, $component->instance()->getPage());

        $component->set('period', 'this_month');
        $this->assertSame(13, $component->instance()->listPage->total);
        $this->assertSame(13, $component->instance()->listPage->defineCounts[$this->define->id]['hits']);
    }

    #[Test]
    public function the_csv_filename_changes_across_a_month_boundary_but_not_without_a_period(): void
    {
        $cache = new ExportCacheService;
        $name = fn (array $options) => $cache->buildFilename($this->define->id, [], [], $options);

        Carbon::setTestNow('2026-10-15 12:00:00');
        $october = $name(['period' => 'this_month']);
        $none = $name([]);

        Carbon::setTestNow('2026-11-15 12:00:00');
        $this->assertNotSame($october, $name(['period' => 'this_month']));
        // 同じ月の中なら変わらない（日付でなく範囲の端で決まる、直近 3 か月は日が変われば変わる）。
        $this->assertSame($name(['period' => 'this_month']), $name(['period' => 'this_month']));

        // 期間なしは period キーを渡さない旧の呼び出しと同じ。月が変わっても変わらない。
        $this->assertSame($none, $name([]));
        $this->assertSame($none, $name(['period' => '']));
    }

    #[Test]
    public function semantic_search_drops_records_outside_the_period(): void
    {
        config(['rag.enabled' => true]);
        $this->mock(RagSearchService::class)
            ->shouldReceive('searchLedgers')
            ->zeroOrMoreTimes()
            ->andReturn(collect($this->records)->map(fn ($r) => ['ledger_id' => $r->id, 'max_score' => 0.9])->values()->all());

        $component = $this->v2()->set('useSemanticSearch', true)->set('search', '類似');
        $this->assertCount(5, $this->listedIds($component));

        $component->set('period', 'last_month');
        $this->assertSame($this->ids('last_month_start', 'last_month_end'), $this->listedIds($component));
        $this->assertSame(2, $component->instance()->listPage->total);
    }

    #[Test]
    public function an_invalid_period_is_reset_to_none(): void
    {
        $this->v2(['period' => 'bogus'])->assertSet('period', '');

        $this->v2()->set('period', 'bogus')->assertSet('period', '');
        $this->v2()->set('period', 'last_month')->assertSet('period', 'last_month');
    }

    #[Test]
    public function the_export_options_carry_the_period_and_drop_invalid_values(): void
    {
        $this->v2(['period' => 'last_month'])->assertSet('period', 'last_month');
        $options = $this->v2(['period' => 'last_month'])->instance()->exportSearchOptions;
        $this->assertSame('last_month', $options['period']);

        $this->assertArrayNotHasKey('period', ExportCacheService::normalizeOptions(['period' => 'bogus']));
        $this->assertSame('', ExportCacheService::normalizeOptions(['period' => 'bogus'])['period'] ?? '');
        $this->assertSame('this_month', ExportCacheService::normalizeOptions(['period' => 'this_month'])['period']);

        // 期間はファイル名のハッシュに入る。指定なしの旧一覧の名前は変わらない。
        $cache = new ExportCacheService;
        $this->assertNotSame(
            $cache->buildFilename($this->define->id, [], [], ['period' => 'this_month']),
            $cache->buildFilename($this->define->id, [], [], []),
        );
        $this->assertSame(
            $cache->buildFilename($this->define->id, [], [], []),
            $cache->buildFilename($this->define->id, [], [], ['period' => 'bogus']),
        );
    }

    #[Test]
    public function the_csv_export_query_is_narrowed_by_the_period(): void
    {
        $columns = collect($this->define->column_define);
        $ids = fn (string $period) => (new LedgerExport($this->define->id, [], [], $columns, period: $period))
            ->query()->pluck('id')->sort()->values()->all();

        $this->assertCount(5, $ids(''));
        $this->assertSame($this->ids('last_month_start', 'last_month_end'), $ids('last_month'));
        $this->assertSame($this->ids('this_month'), $ids('this_month'));
        $this->assertCount(5, $ids('bogus'));
    }

    #[Test]
    public function a_saved_search_keeps_and_restores_the_period(): void
    {
        $component = $this->v2(['period' => 'last_month']);
        $conditions = (fn () => $this->currentSearchConditions())->call($component->instance());
        $this->assertSame('last_month', $conditions['period']);
        // canRestore() はフォルダの閲覧権限を見る。ここでは期間だけを確かめるので、範囲は外す。
        $conditions = ['f' => [], 'cf' => null, 'l' => []] + $conditions;

        // 別の条件を載せた状態から復元する。期間のキーが無い古い保存は指定なしになる。
        $other = $this->v2(['period' => 'this_month']);
        $other->call('applySearch', $conditions)->assertSet('period', 'last_month');
        unset($conditions['period']);
        $other->call('applySearch', $conditions)->assertSet('period', '');

        $other->call('applySearch', $conditions + ['period' => 'bogus'])->assertSet('period', '');
    }

    #[Test]
    public function clearing_all_conditions_resets_the_period(): void
    {
        $this->v2(['period' => 'last_month'])
            ->call('clearAllConditions')
            ->assertSet('period', '');
    }

    #[Test]
    public function the_period_select_and_badge_render(): void
    {
        $this->v2()
            ->assertSee(__('ledger.v2_search.period.label'))
            ->assertDontSeeHtml('data-ll-period-applied');

        $this->v2(['period' => 'last_month'])
            ->assertSeeHtml('data-ll-period-applied')
            ->assertSee(__('ledger.v2_search.period.options.last_month'));
    }
}
