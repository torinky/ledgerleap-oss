<?php

namespace Tests\Feature\Jobs\Ledger;

use App\Imports\LedgerImport;
use App\Jobs\Ledger\RunImportPreflightJob;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Services\Ledger\LedgerImportPreflightStore;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 取り込み前の確認を裏の処理で動かすジョブと、結果の置き場（#637）。
 *
 * 確認の中身（件数の数え方）は LedgerImportPreflightMatchesWriterTest が見る。ここは、ジョブが
 * テナントの中で確認を動かして結果を置くこと、失敗を置くこと、結果が結びつきの合う読み手にだけ見えること、
 * 専用キューへ載ることを見る。
 */
#[CoversClass(RunImportPreflightJob::class)]
#[CoversClass(LedgerImportPreflightStore::class)]
class RunImportPreflightJobTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected bool $fakeQueue = false;

    private User $user;

    private LedgerDefine $ledgerDefine;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
        $this->ledgerDefine = LedgerDefine::factory()->create(['tenant_id' => $this->tenant->id]);

        $this->path = tempnam(sys_get_temp_dir(), 'preflight-job-');
        file_put_contents($this->path, "\"[[[id]]]\",\"test_field\"\n\"\",\"a\"\n\"\",\"b\"\n\"\",\"c\"\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function binding(?LedgerDefine $define = null, ?User $user = null, int $mode = LedgerImport::MODE_INSERT, ?string $hash = null): array
    {
        return LedgerImportPreflightStore::binding(
            (string) $this->tenant->id,
            ($define ?? $this->ledgerDefine)->id,
            ($user ?? $this->user)->id,
            $mode,
            $hash ?? hash_file('sha256', $this->path),
        );
    }

    #[Test]
    public function 確認を動かして結果を結びつけて置く(): void
    {
        $store = app(LedgerImportPreflightStore::class);
        $binding = $this->binding();
        $store->begin('check-1', $binding);
        $this->assertSame('pending', $store->read('check-1', $binding)['status']);

        (new RunImportPreflightJob('check-1', $binding, $this->path))->handle($store);

        $record = $store->read('check-1', $binding);
        $this->assertSame('done', $record['status']);
        $this->assertSame(3, $record['result']['row_count']);
        $this->assertSame(3, $record['result']['counts']['created']);
        $this->assertSame([], $record['result']['duplicate_samples']);
    }

    #[Test]
    public function ファイルの中身が依頼のときと違えば失敗を置く(): void
    {
        $store = app(LedgerImportPreflightStore::class);
        $binding = $this->binding(hash: hash('sha256', 'ほかの中身'));
        $store->begin('check-2', $binding);

        (new RunImportPreflightJob('check-2', $binding, $this->path))->handle($store);

        $this->assertSame('failed', $store->read('check-2', $binding)['status']);
    }

    #[Test]
    public function 読めないファイルは失敗を置く(): void
    {
        $store = app(LedgerImportPreflightStore::class);
        $binding = $this->binding();
        $store->begin('check-3', $binding);

        (new RunImportPreflightJob('check-3', $binding, $this->path.'.missing'))->handle($store);

        $this->assertSame('failed', $store->read('check-3', $binding)['status']);
    }

    #[Test]
    public function 見つからない定義は失敗を置く(): void
    {
        $store = app(LedgerImportPreflightStore::class);
        $binding = $this->binding();
        $binding['ledger_define_id'] = 999999;
        $store->begin('check-4', $binding);

        (new RunImportPreflightJob('check-4', $binding, $this->path))->handle($store);

        $this->assertSame('failed', $store->read('check-4', $binding)['status']);
    }

    #[Test]
    public function ジョブが落ちたときのfailedは失敗を置く(): void
    {
        $store = app(LedgerImportPreflightStore::class);
        $binding = $this->binding();
        $store->begin('check-5', $binding);

        (new RunImportPreflightJob('check-5', $binding, $this->path))->failed(new \RuntimeException('killed'));

        $this->assertSame('failed', $store->read('check-5', $binding)['status']);
    }

    #[Test]
    public function 別の定義や利用者や取り込み方やファイルの結果は読めない(): void
    {
        $store = app(LedgerImportPreflightStore::class);
        $binding = $this->binding();
        $store->begin('check-6', $binding);
        (new RunImportPreflightJob('check-6', $binding, $this->path))->handle($store);
        $this->assertNotNull($store->read('check-6', $binding));

        $otherDefine = LedgerDefine::factory()->create(['tenant_id' => $this->tenant->id]);
        $otherUser = User::factory()->create();

        $this->assertNull($store->read('check-6', $this->binding(define: $otherDefine)), '別の定義');
        $this->assertNull($store->read('check-6', $this->binding(user: $otherUser)), '別の利用者');
        $this->assertNull($store->read('check-6', $this->binding(mode: LedgerImport::MODE_UPDATE)), '別の取り込み方');
        $this->assertNull($store->read('check-6', $this->binding(hash: hash('sha256', 'ほかの中身'))), '別のファイル');
        $this->assertNull($store->read('check-6', array_replace($binding, ['tenant_id' => 'other-tenant'])), '別のテナント');
        $this->assertNull($store->read('unknown-id', $binding), '知らない確認の ID');
    }

    #[Test]
    public function 結びつきが違う鍵に置かれた記録は結びつきの照合で捨てる(): void
    {
        // 鍵が同じになるよう細工しても、中の結びつきが読み手と違えば使わない（二重の防御）。
        $store = app(LedgerImportPreflightStore::class);
        $binding = $this->binding();
        $store->done('check-7', $binding, ['counts' => [], 'owner_change_samples' => [], 'duplicate_samples' => [], 'row_count' => 0]);

        $forged = array_replace($binding, ['mode' => LedgerImport::MODE_UPDATE]);
        $key = "import-preflight:{$binding['tenant_id']}:{$binding['ledger_define_id']}:{$binding['user_id']}:check-7";
        Cache::put($key, ['status' => 'done', 'binding' => $forged, 'result' => ['row_count' => 1]], 60);

        $this->assertNull($store->read('check-7', $binding));
    }

    #[Test]
    public function 専用キューと長い処理用の接続に載せる(): void
    {
        config(['ledgerleap.import.preflight_connection' => 'redis-long-running']);
        $job = new RunImportPreflightJob('check-8', $this->binding(), $this->path);

        $this->assertSame('redis-long-running', $job->connection);
        // 取り込みの締め（ledger-import）とは別のキュー。そのキューを見るワーカーは tests/Unit/Docker/QueueWorkersTest が確かめる。
        $this->assertSame('import-preflight', $job->queue);
        $this->assertSame(1, $job->tries);
        // retry_after は、ジョブの最大の実行時間より大きく取る。
        $this->assertGreaterThan($job->timeout, config('queue.connections.redis-long-running.retry_after'));
    }

    #[Test]
    public function 始めた印と上限を超えた行数の失敗を置く(): void
    {
        $store = app(LedgerImportPreflightStore::class);
        $binding = $this->binding();
        $store->running('check-9', $binding);
        $record = $store->read('check-9', $binding);
        $this->assertSame('running', $record['status']);
        $this->assertSame(now()->timestamp, $record['started_at']);

        // ジョブが数えた行数が上限を超えたら、結果を置かずに too_many_rows にする（上限は試験で 2 行に下げる）。
        config(['ledgerleap.import.max_rows' => 2]);
        $binding = $this->binding();
        $store->begin('check-10', $binding);

        (new RunImportPreflightJob('check-10', $binding, $this->path))->handle($store);

        $record = $store->read('check-10', $binding);
        $this->assertSame('failed', $record['status']);
        $this->assertSame('too_many_rows', $record['reason']);
    }
}
