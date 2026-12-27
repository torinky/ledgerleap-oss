<?php

namespace Tests\Feature\Import;

use App\Enums\AttachedFileStatus;
use App\Enums\LedgerImportAttachmentStatus;
use App\Enums\LedgerImportMode;
use App\Enums\LedgerImportStatus;
use App\Imports\LedgerImport;
use App\Jobs\Ledger\FinalizeLedgerImportJob;
use App\Jobs\ProcessLedgerBatchForRagJob;
use App\Jobs\ProcessLedgerForRagJob;
use App\Models\AttachedFile;
use App\Models\ColumnDefine;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerImportAttachment;
use App\Models\LedgerImportRun;
use App\Models\User;
use App\Services\Ledger\ExportCacheService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Mockery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * #498 §2.7、§11: 締めのジョブがエクスポートのキャッシュを 1 回だけ破棄し、status を completed に
 * することを確かめる。RAG の索引は、取り込みの書き込み中は観測者の投入を止め（§11.2）、締めが
 * 版を作った行を 100 件ずつ専用キュー `rag-index` へ積む。締めは再配送されても副作用が 1 回で
 * 済むよう、進行中でなければ何もしない（§11.1）。
 */
#[CoversClass(FinalizeLedgerImportJob::class)]
class FinalizeLedgerImportJobTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected User $user;

    protected LedgerDefine $ledgerDefine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $this->ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'column_define' => [new ColumnDefine(0, '氏名', 'text', 1, [], false, false, 1, '', [], 1, null)],
        ]);

        config(['rag.enabled' => true]);
    }

    private function row(string $id, string $name): array
    {
        return [
            '[[[id]]]' => $id, '[[[updated_at]]]' => '', '[[[created_at]]]' => '',
            '[[[modifier_id]]]' => '', '[[[creator_id]]]' => '', '氏名' => $name,
        ];
    }

    #[Test]
    public function 取り込みの書き込み中は行ごとのragを積まない(): void
    {
        $changed = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id, 'content' => [0 => 'OLD']]);
        Queue::fake();

        $run = $this->runningRun();
        $redisKeys = array_map(fn ($k) => "ledger_import:{$run->id}:{$k}", ['row_seq', 'counts', 'seen_ids', 'created_ids', 'dedup_ids', 'dedupe_ids', 'versioned_ids']);

        try {
            $import = new LedgerImport($this->ledgerDefine, LedgerImport::MODE_UPDATE, $run->id, $this->user->id);
            $import->collection(collect([collect($this->row((string) $changed->id, 'NEW'))]));

            // 行ごとには積まず、締めが版を作った行をまとめて積む（§11.2）。
            Queue::assertNotPushed(ProcessLedgerForRagJob::class);
            $versioned = array_map('strval', Redis::smembers("ledger_import:{$run->id}:versioned_ids"));
            $this->assertContains((string) $changed->id, $versioned);
        } finally {
            Redis::del(...$redisKeys);
        }
    }

    #[Test]
    public function 締めは版を作った行を100件ずつ専用キューへ積む(): void
    {
        Bus::fake();
        $run = $this->runningRun();
        $versionedIdsKey = "ledger_import:{$run->id}:versioned_ids";
        Redis::sadd($versionedIdsKey, ...array_map('strval', range(1, 250)));

        try {
            app()->call([new FinalizeLedgerImportJob($run->id), 'handle']);

            // 250 件を 100 件ずつのバッチにして専用キューへ積む（§11.2）。
            // Bus::batch はバッチ側の接続とキューで流すため、そこを見る。
            Bus::assertBatched(fn ($batch) => $batch->jobs->count() === 3
                && $batch->connection() === 'redis-long-running'
                && $batch->queue() === 'rag-index');
        } finally {
            Redis::del($versionedIdsKey);
        }
    }

    /**
     * #498 スプリント4a レビュー F1: 複製は抽出をやり直さないため、複製元の抽出結果を写せた
     * 添付（AttachedFile.processing_finalized_at が非 null）は、誰も RAG の索引を積まない
     * （ProcessLedgerBatchForRagJob はレコード本文しか索引しない）。締めが、付け直しの控え
     * （source_attached_file_id が 0 でない、status が attached）から対象を割り出し、
     * ProcessLedgerForRagJob($ledgerId, $attachedFileId) を同じバッチへ積む。
     */
    #[Test]
    public function 締めは複製して抽出結果を写した添付ごとにragの索引を積む(): void
    {
        Bus::fake();
        $run = $this->runningRun();

        $target = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);
        $reusedFile = AttachedFile::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'ledger_id' => $target->id,
            'processing_finalized_at' => now(),
            'finalized_source' => 'tika',
        ]);
        LedgerImportAttachment::create([
            'ledger_import_id' => $run->id,
            'ledger_id' => $target->id,
            'column_id' => 0,
            'filename' => '元.pdf',
            'status' => LedgerImportAttachmentStatus::ATTACHED,
            'attached_file_id' => $reusedFile->id,
            'source_attached_file_id' => 999,
            'hashedbasename' => $reusedFile->hashedbasename,
        ]);

        $versionedIdsKey = "ledger_import:{$run->id}:versioned_ids";
        Redis::sadd($versionedIdsKey, (string) $target->id);

        try {
            app()->call([new FinalizeLedgerImportJob($run->id), 'handle']);

            Bus::assertBatched(function ($batch) use ($target, $reusedFile) {
                foreach ($batch->jobs as $job) {
                    if ($job instanceof ProcessLedgerForRagJob
                        && $job->ledgerId === $target->id
                        && $job->attachedFileId === $reusedFile->id) {
                        return true;
                    }
                }

                return false;
            });
        } finally {
            Redis::del($versionedIdsKey);
        }
    }

    /**
     * 再抽出に回した複製（processing_finalized_at が null のまま。ProcessAttachedFile →
     * VectorizeAttachedFile がいずれ自分で積む）には、締めから重ねて積まない。
     */
    #[Test]
    public function 再抽出に回した複製には締めから重ねてragを積まない(): void
    {
        Bus::fake();
        $run = $this->runningRun();

        $target = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);
        $reprocessingFile = AttachedFile::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'ledger_id' => $target->id,
            'processing_finalized_at' => null,
            'status' => AttachedFileStatus::UPLOADED->value,
        ]);
        LedgerImportAttachment::create([
            'ledger_import_id' => $run->id,
            'ledger_id' => $target->id,
            'column_id' => 0,
            'filename' => '元.pdf',
            'status' => LedgerImportAttachmentStatus::ATTACHED,
            'attached_file_id' => $reprocessingFile->id,
            'source_attached_file_id' => 999,
            'hashedbasename' => $reprocessingFile->hashedbasename,
        ]);

        $versionedIdsKey = "ledger_import:{$run->id}:versioned_ids";
        Redis::sadd($versionedIdsKey, (string) $target->id);

        try {
            app()->call([new FinalizeLedgerImportJob($run->id), 'handle']);

            Bus::assertBatched(function ($batch) use ($reprocessingFile) {
                foreach ($batch->jobs as $job) {
                    if ($job instanceof ProcessLedgerForRagJob && $job->attachedFileId === $reprocessingFile->id) {
                        return false;
                    }
                }

                return true;
            });
        } finally {
            Redis::del($versionedIdsKey);
        }
    }

    #[Test]
    public function 締めを2回呼んでも副作用は1回だけ(): void
    {
        Queue::fake();
        $run = $this->runningRun();

        app()->call([new FinalizeLedgerImportJob($run->id), 'handle']);
        app()->call([new FinalizeLedgerImportJob($run->id), 'handle']);

        $this->assertSame(1, DB::table('activity_log')
            ->where('event', 'imported')
            ->where('subject_id', $this->ledgerDefine->id)
            ->count());
    }

    #[Test]
    public function 締めは専用キューへ送る(): void
    {
        $job = new FinalizeLedgerImportJob(1);

        $this->assertSame('redis-long-running', $job->connection);
        $this->assertSame('ledger-import', $job->queue);
    }

    #[Test]
    public function 索引のバッチは2回まで試す(): void
    {
        // 埋め込みの一時障害で 100 行の窓が索引されないまま残るのを避ける（#498 §11.2）。
        $job = new ProcessLedgerBatchForRagJob('demo-tenant', [1]);

        $this->assertSame(2, $job->tries);
    }

    private function runningRun(): LedgerImportRun
    {
        return LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'user_id' => $this->user->id,
            'mode' => LedgerImportMode::OVERWRITE,
            'original_filename' => 'x.csv',
            'stored_path' => '/dev/null',
            'status' => LedgerImportStatus::RUNNING,
        ]);
    }

    #[Test]
    public function 締めのジョブでエクスポートのキャッシュが1回だけ破棄される(): void
    {
        $run = LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'user_id' => $this->user->id,
            'mode' => LedgerImportMode::OVERWRITE,
            'original_filename' => 'x.csv',
            'stored_path' => '/dev/null',
            'status' => LedgerImportStatus::RUNNING,
        ]);

        $mock = Mockery::mock(ExportCacheService::class);
        $mock->shouldReceive('clearByLedgerDefineId')->once()->with($this->ledgerDefine->id);
        $this->app->instance(ExportCacheService::class, $mock);

        app()->call([new FinalizeLedgerImportJob($run->id), 'handle']);

        $this->assertSame(LedgerImportStatus::COMPLETED, $run->fresh()->status);
    }

    #[Test]
    public function 取り込み1回の活動記録が残る(): void
    {
        $run = LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'user_id' => $this->user->id,
            'mode' => LedgerImportMode::OVERWRITE,
            'original_filename' => 'x.csv',
            'stored_path' => '/dev/null',
            'status' => LedgerImportStatus::RUNNING,
        ]);

        app()->call([new FinalizeLedgerImportJob($run->id), 'handle']);

        $this->assertDatabaseHas('activity_log', [
            'event' => 'imported',
            'subject_id' => $this->ledgerDefine->id,
            'causer_id' => $this->user->id,
        ]);
    }

    /**
     * #498 §2.8: 版を書く前に止まった行（この取り込みで作られ latest_diff_id が 0 のままの行）を
     * 締めのジョブが数え、warning の活動記録に残す。
     */
    #[Test]
    public function 版の無いまま残った行を活動記録に残す(): void
    {
        $orphan = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'ORPHAN'],
        ]);
        // Mroonga のストレージモードでは NULL は 0 になるため、版の無い行は latest_diff_id = 0 で表す。
        DB::table('ledgers')->where('id', $orphan->id)->update(['latest_diff_id' => 0]);

        $run = LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'user_id' => $this->user->id,
            'mode' => LedgerImportMode::OVERWRITE,
            'original_filename' => 'x.csv',
            'stored_path' => '/dev/null',
            'status' => LedgerImportStatus::RUNNING,
        ]);

        // 作成の時点で記録された ID を模す（チャンクの途中で止まっても残る）。
        $createdIdsKey = "ledger_import:{$run->id}:created_ids";
        Redis::sadd($createdIdsKey, (string) $orphan->id);

        try {
            app()->call([new FinalizeLedgerImportJob($run->id), 'handle']);

            $this->assertDatabaseHas('activity_log', [
                'event' => 'import_orphan_rows',
                'subject_id' => $this->ledgerDefine->id,
            ]);
        } finally {
            Redis::del($createdIdsKey);
        }
    }

    /**
     * キューのワーカーでは tenancy が初期化されないまま動いた（開発環境で発覚）。
     * そのままだと BelongsToTenant が ledger_diffs と activity_log の tenant_id を空で書き、
     * 履歴タブにも活動の画面にも出ない。ワーカーと同じく tenancy を終えた状態から呼んで確かめる。
     */
    #[Test]
    public function テナント未初期化のワーカーでも版と活動記録がテナントに属しtenancyを持ち越さない(): void
    {
        $run = LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'user_id' => $this->user->id,
            'mode' => LedgerImportMode::CREATE,
            'original_filename' => 'x.csv',
            'stored_path' => '/dev/null',
            'status' => LedgerImportStatus::RUNNING,
        ]);
        $keys = array_map(fn ($k) => "ledger_import:{$run->id}:{$k}", ['row_seq', 'counts', 'seen_ids', 'created_ids', 'dedupe_ids']);

        try {
            $import = new LedgerImport($this->ledgerDefine, LedgerImport::MODE_INSERT, $run->id, $this->user->id);
            tenancy()->end();

            $import->collection(collect([collect($this->row('', 'WORKER'))]));
            $this->assertFalse(tenancy()->initialized, 'チャンクの処理が tenancy を次のジョブへ持ち越している');

            app()->call([new FinalizeLedgerImportJob($run->id), 'handle']);
            $this->assertFalse(tenancy()->initialized, '締めのジョブが tenancy を次のジョブへ持ち越している');

            $diff = DB::table('ledger_diffs')->where('ledger_import_id', $run->id)->first();
            $this->assertNotNull($diff, '取り込みの版が書かれていない');
            $this->assertSame($this->tenant->id, $diff->tenant_id);
            $this->assertSame($this->tenant->id, DB::table('activity_log')->where('event', 'imported')->where('subject_id', $this->ledgerDefine->id)->value('tenant_id'));
        } finally {
            tenancy()->initialize($this->tenant);
            Redis::del(...$keys);
        }
    }
}
