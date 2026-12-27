<?php

namespace Tests\Feature\Exports;

use App\Enums\WorkflowStatus;
use App\Exports\LedgerExport;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Synonym\TechnicalTermGroup;
use App\Models\User;
use App\Services\Config\SynonymServiceConfig;
use App\Services\Ledger\SearchContext;
use App\Services\SynonymService;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\DatabaseMigrationsOnce;

/**
 * CSV 出力の対象が、同じ条件の台帳一覧と一致することを確かめる（#485）。
 *
 * 一覧の対象は、`RecordsTable` の通常検索と同じく `Ledger::listFilters()` で求める。
 * 両者が同じスコープを通ることで一致するので、期待する ID も固定で確かめ、スコープ自体の意味を押さえる。
 */
#[CoversClass(LedgerExport::class)]
#[Group('database-migrations')]
class LedgerExportSearchParityTest extends TestCase
{
    use DatabaseMigrationsOnce;

    protected bool $tenancy = true;

    protected User $user;

    protected LedgerDefine $define;

    protected function setUp(): void
    {
        parent::setUp();

        // LedgerObserver が dispatch する RAG ジョブを止め、Embedding コンテナへの接続を防ぐ。
        Queue::fake();

        $this->setUpDatabaseMigrationsOnce();
        $this->tenant = static::$sharedTenantForMigrationsOnce;

        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $folder = Folder::factory()->create(['title' => 'Export Parity Folder']);
        $this->define = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'folder_id' => $folder->id,
            'column_define' => [
                new ColumnDefine(0, '本文', 'text', 1, [], false, false, 1, '', [], 1, null),
            ],
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownDatabaseMigrationsOnce();
        parent::tearDown();
    }

    #[Test]
    public function export_requires_every_keyword_like_the_list(): void
    {
        $match = $this->createLedger('ポンプ 交換');
        $this->createLedger('ポンプ 点検');
        $this->createLedger('配管 交換');

        $this->assertExportMatchesList('ポンプ 交換', [$match->id]);
    }

    #[Test]
    public function export_does_not_match_a_discarded_fragment_of_a_japanese_keyword(): void
    {
        $match = $this->createLedger('部品を発注する');
        $this->createLedger('月次点検をする');

        $this->assertExportMatchesList('発注する', [$match->id]);
    }

    #[Test]
    public function export_includes_a_ledger_written_with_a_technical_term_synonym(): void
    {
        TechnicalTermGroup::create([
            'synonyms' => ['ParityBaseTerm485', 'ParityExpandedTerm485'],
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);
        $match = $this->createLedger('ParityExpandedTerm485 の記録');
        $this->createLedger('無関係な記録');

        $this->assertExportMatchesList('ParityBaseTerm485', [$match->id]);

        // 専門用語の展開を切った一覧では当たらない。CSV 出力も同じく当たらない。
        $this->assertExportMatchesList('ParityBaseTerm485', [], useTechnicalTerm: false);
    }

    #[Test]
    public function export_applies_the_workflow_status_filter_like_the_list(): void
    {
        $approved = $this->createLedger('状態 確認485', WorkflowStatus::APPROVED);
        $this->createLedger('状態 確認485', WorkflowStatus::DRAFT);

        $this->assertExportMatchesList('確認485', [$approved->id], filterStatus: WorkflowStatus::APPROVED->value);
    }

    private function createLedger(string $body, WorkflowStatus $status = WorkflowStatus::NONE): Ledger
    {
        return Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => $body],
            'status' => $status,
        ]);
    }

    /**
     * 一覧と同じ組み立てで対象を求め、CSV 出力の対象と比べる。
     *
     * wordnet（sqlite）への問い合わせを避けるため、同義語の展開は切る。
     *
     * @param  array<int, int>  $expectedIds
     */
    private function assertExportMatchesList(
        string $search,
        array $expectedIds,
        bool $useTechnicalTerm = true,
        string $filterStatus = '',
    ): void {
        $searchContext = new SearchContext(new SynonymService(new SynonymServiceConfig([
            'useSynonym' => false,
            'useTechnicalTerm' => $useTechnicalTerm,
        ])));
        $searchContext->setSearch($search);

        $listIds = Ledger::where('ledger_define_id', $this->define->id)
            ->listFilters($searchContext, [], $filterStatus)
            ->pluck('id')
            ->sort()
            ->values()
            ->all();

        $export = new LedgerExport(
            $this->define->id,
            $searchContext->keywords,
            [],
            (object) $this->define->column_define,
            useSynonym: false,
            useTechnicalTerm: $useTechnicalTerm,
            filterStatus: $filterStatus,
        );
        $exportIds = $export->query()->pluck('id')->sort()->values()->all();

        sort($expectedIds);
        $this->assertSame($expectedIds, $listIds, '一覧の対象が想定と違う');
        $this->assertSame($listIds, $exportIds, 'CSV 出力の対象が一覧と違う');
    }
}
