<?php

namespace Tests\Feature\Console;

use App\Enums\LedgerImportAttachmentStatus;
use App\Enums\LedgerImportMode;
use App\Enums\LedgerImportStatus;
use App\Models\AttachedFile;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerImportAttachment;
use App\Models\LedgerImportRun;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `ledger-import:attach-files` のテナント境界テスト（#498 スプリント 4c）。
 *
 * 2 つの独立したテナントをまたぐため DatabaseMigrations を使う
 * （database-migrations-test-optimization スキルの決定木）。
 */
#[Group('database-migrations')]
class AttachImportFilesTenantBoundaryTest extends TestCase
{
    use DatabaseMigrations;

    #[Test]
    public function 別のテナントを指定しても取り込みと置き場のフォルダを読まない(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        Bus::fake();

        $tenantA = Tenant::create(['id' => 'attach-tenant-a']);
        $tenantB = Tenant::create(['id' => 'attach-tenant-b']);

        [$importId, $pendingId] = $tenantA->run(function () use ($tenantA) {
            $user = User::factory()->create();
            $define = LedgerDefine::factory()->create();
            $ledger = Ledger::factory()->create(['ledger_define_id' => $define->id]);
            $run = LedgerImportRun::create([
                'tenant_id' => $tenantA->id,
                'ledger_define_id' => $define->id,
                'user_id' => $user->id,
                'mode' => LedgerImportMode::OVERWRITE,
                'original_filename' => 'a.csv',
                'stored_path' => 'imports/csv/dummy.csv',
                'status' => LedgerImportStatus::COMPLETED,
            ]);
            $pending = LedgerImportAttachment::create([
                'tenant_id' => $tenantA->id,
                'ledger_import_id' => $run->id,
                'ledger_id' => $ledger->id,
                'column_id' => 0,
                'filename' => 'a.pdf',
                'status' => LedgerImportAttachmentStatus::PENDING,
                'attached_file_id' => 0,
            ]);

            return [$run->id, $pending->id];
        });

        // 置き場はテナント A の下にあり、テナント B の下には無い。
        Storage::disk('local')->put('imports/attach/'.$tenantA->id.'/'.$importId.'/a.pdf', 'tenant-a-bytes');
        // テナント B の同じ番号の置き場にも置く（テナントを取り違えるとここを読む）。
        Storage::disk('local')->put('imports/attach/'.$tenantB->id.'/'.$importId.'/a.pdf', 'tenant-b-bytes');

        // テナント B を指定して、テナント A の取り込み番号を片付けようとする。
        $exit = Artisan::call('ledger-import:attach-files', [
            'tenant' => $tenantB->id,
            'import' => (string) $importId,
            '--by' => 'test-operator',
        ]);

        $this->assertSame(1, $exit, Artisan::output());

        $tenantA->run(function () use ($pendingId) {
            $this->assertSame(
                LedgerImportAttachmentStatus::PENDING,
                LedgerImportAttachment::findOrFail($pendingId)->status
            );
            $this->assertSame(0, AttachedFile::count());
        });
    }
}
