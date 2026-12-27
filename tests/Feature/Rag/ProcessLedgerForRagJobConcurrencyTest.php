<?php

namespace Tests\Feature\Rag;

use App\Jobs\ProcessLedgerBatchForRagJob;
use App\Jobs\ProcessLedgerForRagJob;
use App\Models\AttachedFile;
use App\Models\ColumnDefine;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Services\Embedding\RuriChunkFormatter;
use App\Services\EmbeddingService;
use App\Services\Ledger\LedgerArchiveService;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\DatabaseMigrationsOnce;

/**
 * 連続した CSV の取り込みで、同じ行の RAG の索引づけが重なる穴を塞いだことを確かめる。
 *
 * 索引は「古いチャンクを消す、本文を組む、埋め込む（遅い）、入れる」の順で動く。埋め込みの最中は
 * 別のジョブや書き込みが割り込める。ledger_chunks は Mroonga でトランザクションが効かないため、
 * 割り込みの順序を試験で作る。埋め込みの外部サービスは偽物に替え、割り込みはその中で起こす。
 *
 * 順序（前のジョブを A、次のジョブを B とする）:
 *   A が行を読む（旧版）→ A が埋め込む → その最中に行が新版へ書き換わり、B が先に終わる → A が入れる
 */
#[CoversClass(ProcessLedgerForRagJob::class)]
#[CoversClass(ProcessLedgerBatchForRagJob::class)]
#[Group('database-migrations')]
class ProcessLedgerForRagJobConcurrencyTest extends TestCase
{
    use DatabaseMigrationsOnce;

    protected bool $tenancy = true;

    protected LedgerDefine $ledgerDefine;

    protected function setUp(): void
    {
        parent::setUp();

        // 観測者が積む索引のジョブは動かさない。ジョブは試験が直接呼ぶ。
        Queue::fake();
        $this->setUpDatabaseMigrationsOnce();
        $this->tenant = static::$sharedTenantForMigrationsOnce;

        $this->actingAs(User::factory()->create());
        config(['rag.enabled' => true]);
        Cache::flush();

        $this->ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'column_define' => [
                new ColumnDefine(0, 'タイトル', 'text', 1, [], false, false, 1, '', [], 1, null),
            ],
        ]);
    }

    protected function getTablesToTruncateForMigrationsOnce(): array
    {
        return ['ledgers', 'ledger_diffs', 'ledger_deletions', 'ledger_chunks', 'attached_files', 'activity_log'];
    }

    protected function tearDown(): void
    {
        $this->tearDownDatabaseMigrationsOnce();
        parent::tearDown();
    }

    /**
     * 埋め込みを偽物に替える。最初の 1 回だけ $duringFirstEmbed を呼び、その中の埋め込みは素通しにする。
     */
    private function fakeEmbedding(?Closure $duringFirstEmbed = null): void
    {
        $calls = 0;
        $this->mock(EmbeddingService::class, function (MockInterface $mock) use (&$calls, $duringFirstEmbed) {
            $mock->shouldReceive('embed')->andReturnUsing(function (array $texts) use (&$calls, $duringFirstEmbed) {
                $calls++;
                if ($calls === 1 && $duringFirstEmbed !== null) {
                    $duringFirstEmbed();
                }

                return array_map(fn () => array_fill(0, 4, 0.5), $texts);
            });
        });
    }

    private function runJob(int $ledgerId): void
    {
        (new ProcessLedgerForRagJob($ledgerId))->handle(app(EmbeddingService::class), app(RuriChunkFormatter::class));
    }

    private function createLedger(string $title, int $version = 1): Ledger
    {
        return Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => $title],
            'version' => $version,
        ]);
    }

    private function chunkTexts(int $ledgerId): array
    {
        return DB::table('ledger_chunks')->where('ledger_id', $ledgerId)->pluck('chunk_text')->all();
    }

    #[Test]
    public function 埋め込みの最中に新版の索引が先に終わっても古い版のチャンクを残さない(): void
    {
        $ledger = $this->createLedger('OLDTITLE');

        $this->fakeEmbedding(function () use ($ledger) {
            Ledger::find($ledger->id)->update(['content' => [0 => 'NEWTITLE'], 'version' => 2]);
            $this->runJob($ledger->id); // 次のジョブ B が先に終わる
        });

        $this->runJob($ledger->id); // 前のジョブ A

        $texts = $this->chunkTexts($ledger->id);
        $this->assertCount(1, $texts, '同じ行のチャンクが重複している');
        $this->assertStringContainsString('NEWTITLE', $texts[0]);
        $this->assertStringNotContainsString('OLDTITLE', $texts[0], '古い版の本文が残っている');
    }

    #[Test]
    public function 埋め込みの最中にアーカイブされた行のチャンクを残さない(): void
    {
        $ledger = $this->createLedger('ARCHIVED');

        $this->fakeEmbedding(function () use ($ledger) {
            app(LedgerArchiveService::class)->archiveAndDelete(Ledger::find($ledger->id), 'import_replace');
        });

        $this->runJob($ledger->id);

        $this->assertSame([], $this->chunkTexts($ledger->id), '消えた行のチャンクが残っている');
    }

    #[Test]
    public function 同じ版の再実行では置き換えて重複させない(): void
    {
        $ledger = $this->createLedger('SAME');
        $this->fakeEmbedding();

        $this->runJob($ledger->id);
        $this->runJob($ledger->id);

        $this->assertCount(1, $this->chunkTexts($ledger->id));
    }

    #[Test]
    public function 埋め込みが失敗しても既存のチャンクは消さない(): void
    {
        $ledger = $this->createLedger('KEEP');
        $this->fakeEmbedding();
        $this->runJob($ledger->id);
        $before = $this->chunkTexts($ledger->id);

        $this->mock(EmbeddingService::class, function (MockInterface $mock) {
            $mock->shouldReceive('embed')->andThrow(new \RuntimeException('embedding down'));
        });

        try {
            $this->runJob($ledger->id);
            $this->fail('例外が出るはず');
        } catch (\RuntimeException) {
        }

        $this->assertSame($before, $this->chunkTexts($ledger->id), '失敗した実行が既存のチャンクを消した');
    }

    #[Test]
    public function バッチのジョブは前の取り込みが同じ版を索引済みなら埋め込まない(): void
    {
        $ledger = $this->createLedger('COSTLY');
        $embedCalls = 0;
        $this->mock(EmbeddingService::class, function (MockInterface $mock) use (&$embedCalls) {
            $mock->shouldReceive('embed')->andReturnUsing(function (array $texts) use (&$embedCalls) {
                $embedCalls++;

                return array_map(fn () => array_fill(0, 4, 0.5), $texts);
            });
        });

        $run = fn () => (new ProcessLedgerBatchForRagJob((string) $this->tenant->id, [$ledger->id]))
            ->handle(app(EmbeddingService::class), app(RuriChunkFormatter::class));

        $run(); // 前の取り込みのバッチ
        $run(); // 次の取り込みのバッチ（同じ版）
        $this->assertSame(1, $embedCalls, '同じ版を 2 回埋め込んだ（費用が二重にかかる）');

        Ledger::find($ledger->id)->update(['content' => [0 => 'COSTLY2'], 'version' => 2]);
        $run();
        $this->assertSame(2, $embedCalls, '版が変わったら埋め込み直す');
    }

    #[Test]
    public function 承認の操作でlatest_diff_idだけが変わっても本文のチャンクを捨てない(): void
    {
        $ledger = $this->createLedger('APPROVAL');

        // 申請、承認などは content を変えず latest_diff_id だけを更新し、観測者は索引を積み直さない。
        $this->fakeEmbedding(function () use ($ledger) {
            DB::table('ledgers')->where('id', $ledger->id)->update(['latest_diff_id' => 999]);
        });

        $this->runJob($ledger->id);

        $texts = $this->chunkTexts($ledger->id);
        $this->assertCount(1, $texts, '承認の操作で本文の索引が捨てられた');
        $this->assertStringContainsString('APPROVAL', $texts[0]);
    }

    #[Test]
    public function 行の版が変わっても添付のチャンクは捨てない(): void
    {
        $ledger = $this->createLedger('WITHFILE');
        $file = AttachedFile::factory()->create(['ledger_id' => $ledger->id, 'vlm_markdown' => 'ATTACHEDBODY']);

        // 添付の埋め込みの最中に、行の本文が書き換わる。添付のチャンクは行の版と関係がない。
        $this->fakeEmbedding(function () use ($ledger) {
            Ledger::find($ledger->id)->update(['content' => [0 => 'CHANGED'], 'version' => 2]);
        });

        (new ProcessLedgerForRagJob($ledger->id, $file->id))
            ->handle(app(EmbeddingService::class), app(RuriChunkFormatter::class));

        $texts = DB::table('ledger_chunks')->where('ledger_id', $ledger->id)->where('attached_file_id', $file->id)->pluck('chunk_text')->all();
        $this->assertCount(1, $texts, '行の版が変わって添付のチャンクが捨てられた');
        $this->assertStringContainsString('ATTACHEDBODY', $texts[0]);
    }
}
