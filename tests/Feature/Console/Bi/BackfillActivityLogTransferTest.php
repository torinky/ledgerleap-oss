<?php

namespace Tests\Feature\Console\Bi;

use App\Models\CustomActivity;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Stancl\Tenancy\Tenancy;
use Tests\Support\ThrowingOnceOnInitializeTenancy;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * IMP-06b 設計書 §8.7 段階 5: 過去分を流し込む。
 *
 * activity_transfer チャンネル導入前に溜まっていた行を想定し、
 * 一度ログファイルを消してからコマンドを実行し、activity_log の件数分だけ
 * 行が書き戻されることを検証する。
 */
class BackfillActivityLogTransferTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private string $logFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->app[Kernel::class]->bootstrap();

        $this->logFile = storage_path('logs/activity-transfer-'.now()->format('Y-m-d').'.log');
        if (file_exists($this->logFile)) {
            unlink($this->logFile);
        }
    }

    protected function tearDown(): void
    {
        if (file_exists($this->logFile)) {
            unlink($this->logFile);
        }
        parent::tearDown();
    }

    #[Test]
    public function backfills_existing_activity_log_rows_into_the_transfer_channel(): void
    {
        $folder = Folder::factory()->create();
        $define = LedgerDefine::factory()->create(['folder_id' => $folder->id]);
        $user = User::factory()->create();

        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $define->id,
            'creator_id' => $user->id,
        ]);

        $expectedCount = CustomActivity::withoutTenancy()->count();
        $this->assertGreaterThan(0, $expectedCount);

        // 導入前に溜まっていた状態を再現するため、ここまでに書かれたファイルを消す
        if (file_exists($this->logFile)) {
            unlink($this->logFile);
        }
        $this->assertFileDoesNotExist($this->logFile);

        $exitCode = Artisan::call('bi:backfill-activity-log-transfer');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode, $output);
        $this->assertFileExists($this->logFile);

        $lines = array_values(array_filter(explode("\n", file_get_contents($this->logFile))));
        $this->assertCount($expectedCount, $lines);

        $matched = false;
        foreach ($lines as $line) {
            $decoded = json_decode($line, true);
            $this->assertIsArray($decoded);
            if (($decoded['context']['subject_type'] ?? null) === Ledger::class
                && ($decoded['context']['subject_id'] ?? null) === $ledger->id) {
                $matched = true;
            }
        }
        $this->assertTrue($matched, 'Backfilled lines should include the pre-existing Ledger creation activity');
    }

    #[Test]
    public function writes_rows_outside_any_tenant_exactly_once(): void
    {
        // テナントに属さないモデル（権限、ロール、組織）の記録は tenant_id が NULL になる。
        // 通常の転送（created フック）はこれも書くので、バックフィルも書かないと、
        // bi:check-activity-log-transfer-gap（全行を数える）が欠けを報告する。
        tenancy()->end();
        $withoutTenant = CustomActivity::withoutTenancy()->forceCreate([
            'log_name' => 'permission',
            'description' => 'permission created',
            'event' => 'created',
        ]);
        $orphan = CustomActivity::withoutTenancy()->forceCreate([
            'log_name' => 'default',
            'description' => 'row of a deleted tenant',
            'event' => 'created',
        ]);
        DB::table('activity_log')->where('id', $orphan->id)->update(['tenant_id' => 'tenant-that-no-longer-exists']);
        $this->assertNull($withoutTenant->fresh()?->tenant_id);

        $inTenant = Tenant::factory()->create();
        tenancy()->initialize($inTenant);
        $folder = Folder::factory()->create();
        $define = LedgerDefine::factory()->create(['folder_id' => $folder->id]);
        $ledger = Ledger::factory()->create(['ledger_define_id' => $define->id, 'creator_id' => User::factory()->create()->id]);
        tenancy()->end();

        if (file_exists($this->logFile)) {
            unlink($this->logFile);
        }

        $exitCode = Artisan::call('bi:backfill-activity-log-transfer');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('Outside tenants: wrote', $output);

        $ids = array_map(
            fn (string $line) => json_decode($line, true)['context']['activity_id'] ?? null,
            array_values(array_filter(explode("\n", file_get_contents($this->logFile)))),
        );
        $counts = array_count_values(array_map('strval', $ids));

        // どの行も 1 回だけ。テナント内の行と、テナントの外の行が二重にならない。
        $this->assertSame([], array_filter($counts, fn (int $n) => $n !== 1), 'an activity must be written exactly once');
        $this->assertArrayHasKey((string) $withoutTenant->id, $counts, 'a row with tenant_id NULL must be written');
        $this->assertArrayHasKey((string) $orphan->id, $counts, 'a row of a tenant that no longer exists must be written');
        $this->assertSame(CustomActivity::withoutTenancy()->count(), count($ids), 'every activity_log row must be written once');
        $this->assertNotNull($ledger);
    }

    #[Test]
    public function continues_to_the_next_tenant_when_initialize_throws_for_one(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();

        tenancy()->initialize($tenantA);
        $folderA = Folder::factory()->create();
        $defineA = LedgerDefine::factory()->create(['folder_id' => $folderA->id]);
        $userA = User::factory()->create();
        Ledger::factory()->create(['ledger_define_id' => $defineA->id, 'creator_id' => $userA->id]);
        tenancy()->end();

        tenancy()->initialize($tenantB);
        $folderB = Folder::factory()->create();
        $defineB = LedgerDefine::factory()->create(['folder_id' => $folderB->id]);
        $userB = User::factory()->create();
        $ledgerB = Ledger::factory()->create(['ledger_define_id' => $defineB->id, 'creator_id' => $userB->id]);
        tenancy()->end();

        // 導入前に溜まっていた状態を再現するため、ここまでに書かれたファイルを消す
        if (file_exists($this->logFile)) {
            unlink($this->logFile);
        }

        $this->app->instance(Tenancy::class, new ThrowingOnceOnInitializeTenancy((string) $tenantA->getTenantKey()));

        try {
            $exitCode = Artisan::call('bi:backfill-activity-log-transfer');
            $output = Artisan::output();

            $this->assertSame(Command::FAILURE, $exitCode, 'a tenant-level failure must surface as a non-zero exit code');
            $this->assertStringContainsString("Tenant {$tenantA->id}: aborted", $output);

            $this->assertFileExists($this->logFile, 'tenant B must still be processed even though tenant A failed to initialize');
            $lines = array_values(array_filter(explode("\n", file_get_contents($this->logFile))));

            $decodedLines = array_map(fn (string $line) => json_decode($line, true), $lines);

            $matchesTenantB = false;
            foreach ($decodedLines as $decoded) {
                $this->assertNotSame($tenantA->id, $decoded['context']['tenant_id'] ?? null, 'tenant A failed to initialize, so none of its activities may have been written');

                if (($decoded['context']['tenant_id'] ?? null) === $tenantB->id
                    && ($decoded['context']['subject_id'] ?? null) === $ledgerB->id) {
                    $matchesTenantB = true;
                }
            }
            $this->assertTrue($matchesTenantB, 'tenant B must still be processed even though tenant A (processed earlier in the loop) failed');
        } finally {
            $this->app->instance(Tenancy::class, new Tenancy);
            tenancy()->end();
        }
    }
}
