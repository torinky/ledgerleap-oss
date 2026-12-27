<?php

namespace Tests\Feature\Ledger;

use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Services\Ledger\LedgerArchiveService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `ledger-define:restore` のテナント境界テスト（IMP-12 / #438）。
 *
 * 2 つの独立したテナントをまたぐため DatabaseMigrations を使う
 * （database-migrations-test-optimization スキルの決定木）。
 */
#[Group('database-migrations')]
class RestoreTenantBoundaryTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    #[Test]
    public function 他テナントの定義は復元できない(): void
    {
        $tenantA = Tenant::create(['id' => 'imp12-tenant-a']);
        $tenantB = Tenant::create(['id' => 'imp12-tenant-b']);

        $ledgerDefineId = $tenantA->run(function () {
            $ledgerDefine = LedgerDefine::factory()->create();
            $ledger = Ledger::factory()->create(['ledger_define_id' => $ledgerDefine->id]);

            app(LedgerArchiveService::class)->archiveAndDelete($ledger, 'define_cascade');
            $ledgerDefine->delete();

            return $ledgerDefine->id;
        });

        // テナント B を指定して、テナント A の定義 ID を復元しようとする。
        $exitCode = Artisan::call('ledger-define:restore', [
            'tenant' => $tenantB->id,
            'id' => $ledgerDefineId,
            '--by' => 'test-operator',
        ]);

        $this->assertSame(1, $exitCode);

        $tenantA->run(function () use ($ledgerDefineId) {
            $this->assertSoftDeleted('ledger_defines', ['id' => $ledgerDefineId]);
        });
    }

    #[Test]
    public function 復元した行にtenant_idが入る(): void
    {
        $tenantA = Tenant::create(['id' => 'imp12-tenant-c']);

        [$ledgerDefineId, $ledgerId] = $tenantA->run(function () {
            $ledgerDefine = LedgerDefine::factory()->create();
            $ledger = Ledger::factory()->create(['ledger_define_id' => $ledgerDefine->id]);
            $ledgerId = $ledger->id;

            app(LedgerArchiveService::class)->archiveAndDelete($ledger, 'define_cascade');
            $ledgerDefine->delete();

            return [$ledgerDefine->id, $ledgerId];
        });

        $exitCode = Artisan::call('ledger-define:restore', [
            'tenant' => $tenantA->id,
            'id' => $ledgerDefineId,
            '--by' => 'test-operator',
        ]);
        $this->assertSame(0, $exitCode, Artisan::output());

        $tenantA->run(function () use ($ledgerId, $tenantA) {
            $restoredTenantId = DB::table('ledgers')->where('id', $ledgerId)->value('tenant_id');
            $this->assertSame($tenantA->id, $restoredTenantId);
            $this->assertNotSame('', $restoredTenantId);
        });
    }
}
