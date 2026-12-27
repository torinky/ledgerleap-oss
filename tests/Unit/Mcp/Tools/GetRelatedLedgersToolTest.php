<?php

namespace Tests\Unit\Mcp\Tools;

use App\Enums\WorkflowStatus;
use App\Mcp\Tools\GetRelatedLedgersTool;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\Ledger\RelatedLedgerService;
use Laravel\Mcp\Request;
use Mockery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\GrantsLedgerRead;
use Tests\Traits\RefreshDatabaseWithTenant;

#[CoversClass(GetRelatedLedgersTool::class)]
class GetRelatedLedgersToolTest extends TestCase
{
    use GrantsLedgerRead, RefreshDatabaseWithTenant;

    private GetRelatedLedgersTool $tool;

    private User $user;

    private Folder $folder;

    private LedgerDefine $ledgerDefine;

    private WritableFolderRepository $folderRepository;

    private RelatedLedgerService $relatedLedgerService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->relatedLedgerService = Mockery::mock(RelatedLedgerService::class);

        $this->user = User::factory()->create();
        $token = $this->user->createToken('test-token', ['mcp:*']);
        putenv('MCP_AUTH_TOKEN='.$token->plainTextToken);

        $this->folderRepository = Mockery::mock(WritableFolderRepository::class);
        $this->folderRepository->allows()->clearAllCache(Mockery::any())->andReturnNull();
        $this->folderRepository->allows()->refreshAllCache(Mockery::any())->andReturnNull();
        $this->app->instance(WritableFolderRepository::class, $this->folderRepository);

        $this->folder = Folder::factory()->create();
        $this->ledgerDefine = LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'workflow_enabled' => false,
        ]);

        $this->grantLedgerRead($this->user, $this->folder);

        $this->tool = new GetRelatedLedgersTool($this->relatedLedgerService);
    }

    protected function tearDown(): void
    {
        putenv('MCP_AUTH_TOKEN=');
        Mockery::close();

        parent::tearDown();
    }

    private function makeLedger(string $title): Ledger
    {
        return Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'status' => WorkflowStatus::NONE,
            'version' => 1,
            'content' => [0 => $title],
            'content_attached' => [0 => []],
        ])->load(['define', 'define.folder', 'define.folder.ancestors']);
    }

    /** @param  list<array<string, mixed>>  $items */
    private function discovery(array $items, array $weak = [], array $clues = [], string $order = RelatedLedgerService::ORDER_RELEVANCE): array
    {
        return [
            'clues' => $clues,
            'items' => $items,
            'weak' => $weak,
            'counts' => ['items' => count($items), 'weak' => count($weak)],
            'rag_available' => true,
            'last_error' => '',
            'order' => $order,
        ];
    }

    private function allowRead(): void {}

    #[Test]
    public function it_returns_clues_hits_and_weak_ledgers_in_summary_format(): void
    {
        $source = $this->makeLedger('設備点検記録');
        $related = $this->makeLedger('保守依頼');
        $weak = $this->makeLedger('語 1 つだけ');
        $this->allowRead();

        $this->relatedLedgerService->expects()
            ->discover(Mockery::on(fn ($l) => $l instanceof Ledger && $l->id === $source->id), Mockery::type(User::class), true, true, true, RelatedLedgerService::ORDER_RELEVANCE)
            ->andReturn($this->discovery(
                [['ledger' => $related, 'rrf' => 0.03, 'hits' => [
                    ['kind' => 'num', 'value' => 'EQ-001', 'column' => '管理番号', 'score' => null],
                    ['kind' => 'sem', 'value' => null, 'column' => null, 'score' => 0.82],
                ]]],
                [['ledger' => $weak, 'rrf' => 0.01, 'hits' => [['kind' => 'word', 'value' => 'ポンプ', 'column' => '件名', 'score' => null]]]],
                [['kind' => 'num', 'value' => 'EQ-001', 'column' => '管理番号', 'source' => 'auto_number']],
            ));
        $this->relatedLedgerService->allows()->belongsToSourceTenant(Mockery::any(), Mockery::any())->andReturn(true);
        $this->relatedLedgerService->expects()
            ->discloseRelatedIdentities(Mockery::type(Ledger::class), Mockery::type(User::class), 'mcp', 0, null, false, false, Mockery::type(\ArrayObject::class))
            ->andReturn(['rows' => collect(), 'limited' => false, 'expired' => false, 'charged' => true, 'total' => 0, 'capped' => false, 'offset' => 0, 'limit' => 20]);
        $this->relatedLedgerService->expects()
            ->countUnreadableByDefine(Mockery::type(Ledger::class), Mockery::type(User::class), 'mcp', Mockery::type(\ArrayObject::class), false)
            ->andReturn(['defines' => [], 'words_used' => [], 'limited' => false, 'expired' => false]);

        $response = $this->tool->handle(new Request(['ledger_id' => $source->id, 'format' => 'summary']));

        $this->assertFalse($response->isError());
        $content = json_decode($response->content(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('__summary__', $content);
        $this->assertSame(1, $content['total_count']);
        $this->assertSame(1, $content['weak_count']);
        $this->assertSame('設備点検記録', $content['source_ledger']['title']);
        $this->assertSame([['kind' => 'num', 'kind_label' => '番号', 'value' => 'EQ-001', 'column' => '管理番号', 'source' => 'auto_number']], $content['clues']);
        $this->assertSame(['num', 'sem'], $content['related_ledgers'][0]['matched_kinds']);
        $this->assertSame('EQ-001', $content['related_ledgers'][0]['hits'][0]['value']);
        $this->assertSame('82.0%', $content['related_ledgers'][0]['score_label']);
        $this->assertSame($weak->id, $content['weak_related_ledgers'][0]['id']);
        $this->assertArrayNotHasKey('reason', $content['related_ledgers'][0], '旧の 2 種類の理由は返さない');
    }

    #[Test]
    public function it_passes_the_switches_and_order_and_warns_when_no_clue_exists(): void
    {
        $source = $this->makeLedger('メモ');
        $this->allowRead();

        $this->relatedLedgerService->expects()
            ->discover(Mockery::type(Ledger::class), Mockery::type(User::class), false, true, false, RelatedLedgerService::ORDER_RECENT)
            ->andReturn($this->discovery([], [], [], RelatedLedgerService::ORDER_RECENT));
        $this->relatedLedgerService->allows()->belongsToSourceTenant(Mockery::any(), Mockery::any())->andReturn(true);
        // 番号と名前を切ったら識別の行は引かない。件数は語の分だけ数える
        $this->relatedLedgerService->shouldNotReceive('discloseRelatedIdentities');
        $this->relatedLedgerService->expects()
            ->countUnreadableByDefine(Mockery::type(Ledger::class), Mockery::type(User::class), 'mcp', Mockery::type(\ArrayObject::class), false)
            ->andReturn(['defines' => [], 'words_used' => [], 'limited' => false, 'expired' => false]);

        $response = $this->tool->handle(new Request([
            'ledger_id' => $source->id, 'format' => 'raw', 'include_identifier' => false, 'include_semantic' => false, 'order' => 'recent',
        ]));

        $content = json_decode($response->content(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('recent', $content['order']);
        $this->assertSame(['include_identifier' => false, 'include_words' => true, 'include_semantic' => false], $content['filters']);
        $this->assertContains(__('ledger.v2_related.note_none'), $content['warnings']);
    }

    #[Test]
    public function it_does_not_touch_the_unreadable_side_when_the_user_does_not_belong_to_the_tenant(): void
    {
        $source = $this->makeLedger('設備点検記録');
        $this->allowRead();

        $this->relatedLedgerService->expects()->discover(Mockery::any(), Mockery::any(), true, true, true, RelatedLedgerService::ORDER_RELEVANCE)->andReturn($this->discovery([]));
        $this->relatedLedgerService->expects()->belongsToSourceTenant(Mockery::type(Ledger::class), Mockery::type(User::class))->andReturn(false);
        $this->relatedLedgerService->shouldNotReceive('discloseRelatedIdentities');
        $this->relatedLedgerService->shouldNotReceive('countUnreadableByDefine');

        $content = json_decode($this->tool->handle(new Request(['ledger_id' => $source->id, 'format' => 'raw']))->content(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame([], $content['disclosed_identities']);
        $this->assertSame([], $content['unreadable_counts']);
        $this->assertFalse($content['identity_limited']);
    }

    #[Test]
    public function paging_reuses_the_remembered_rows_and_reads_counts_only_from_the_cache(): void
    {
        $source = $this->makeLedger('設備点検記録');
        $this->allowRead();

        $this->relatedLedgerService->expects()->discover(Mockery::any(), Mockery::any(), true, true, true, RelatedLedgerService::ORDER_RELEVANCE)->andReturn($this->discovery([]));
        $this->relatedLedgerService->allows()->belongsToSourceTenant(Mockery::any(), Mockery::any())->andReturn(true);
        $this->relatedLedgerService->expects()
            ->discloseRelatedIdentities(Mockery::type(Ledger::class), Mockery::type(User::class), 'mcp', 20, 5, true, false, Mockery::type(\ArrayObject::class))
            ->andReturn(['rows' => collect(), 'limited' => false, 'expired' => false, 'charged' => false, 'total' => 22, 'capped' => false, 'offset' => 20, 'limit' => 5]);
        $this->relatedLedgerService->expects()
            ->countUnreadableByDefine(Mockery::type(Ledger::class), Mockery::type(User::class), 'mcp', Mockery::type(\ArrayObject::class), true)
            ->andReturn(['defines' => [], 'words_used' => [], 'limited' => false, 'expired' => true]);

        $content = json_decode($this->tool->handle(new Request(['ledger_id' => $source->id, 'format' => 'raw', 'identity_offset' => 20, 'identity_limit' => 5]))->content(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(22, $content['identity_total']);
        $this->assertSame(20, $content['identity_offset']);
        $this->assertTrue($content['unreadable_counts_expired'], '件数の覚えが切れたら 0 件と区別する');
    }

    #[Test]
    public function it_rejects_unreadable_related_ledger_requests(): void
    {
        $sourceLedger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'status' => WorkflowStatus::NONE,
            'content' => [0 => '設備点検記録'],
            'content_attached' => [0 => []],
        ])->load(['define', 'define.folder', 'define.folder.ancestors']);

        $this->grantLedgerRead($this->user, null);

        $response = $this->tool->handle(new Request([
            'ledger_id' => $sourceLedger->id,
        ]));

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('アクセス権限がありません', $response->content());
    }

    #[Test]
    public function it_rejects_requests_when_both_search_axes_are_disabled(): void
    {
        $sourceLedger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'status' => WorkflowStatus::NONE,
            'content' => [0 => '設備点検記録'],
            'content_attached' => [0 => []],
        ])->load(['define', 'define.folder', 'define.folder.ancestors']);

        $response = $this->tool->handle(new Request([
            'ledger_id' => $sourceLedger->id,
            'include_identifier' => false,
            'include_words' => false,
            'include_semantic' => false,
        ]));

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('少なくとも 1 つを有効', $response->content());
    }

    #[Test]
    public function it_rejects_requests_for_missing_ledger(): void
    {
        $response = $this->tool->handle(new Request([
            'ledger_id' => 999999,
        ]));

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('台帳', $response->content());
    }
}
