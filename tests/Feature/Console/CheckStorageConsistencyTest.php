<?php

namespace Tests\Feature\Console;

use App\Models\AttachedFile;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class CheckStorageConsistencyTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected bool $fakeQueue = true;

    private string $tempDiskRoot;

    protected function setUp(): void
    {
        parent::setUp();

        // Bootstrap console kernel FIRST so runtime config overrides persist.
        // Kernel::bootstrap() calls LoadConfiguration which replaces the
        // entire config Repository. Any Config::set() before bootstrap is lost.
        $this->app[Kernel::class]->bootstrap();

        // Prevent tenancy filesystem bootstrapper from modifying any disk
        Config::set('tenancy.filesystem.disks', []);

        $this->setUpRefreshDatabaseWithTenant();

        // Use a real temp directory instead of Storage::fake()
        // Storage::fake('public') creates a FakeLocalDisk that is tied to the
        // FilesystemManager instance. When Artisan::call() re-bootstraps the
        // console kernel, RegisterFacades clears resolved instances and creates
        // a fresh FilesystemManager, losing the fake disk.
        // A real temp directory persists across FilesystemManager instances.
        $this->tempDiskRoot = sys_get_temp_dir().'/ledgerleap-test-'.uniqid();
        Config::set('filesystems.disks.public', [
            'driver' => 'local',
            'root' => $this->tempDiskRoot,
        ]);
    }

    protected function tearDown(): void
    {
        // Clean up temp directory
        if ($this->tempDiskRoot && is_dir($this->tempDiskRoot)) {
            $this->rmdirRecursive($this->tempDiskRoot);
        }
        parent::tearDown();
    }

    private function rmdirRecursive(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir.'/'.$file;
            is_dir($path) ? $this->rmdirRecursive($path) : unlink($path);
        }
        rmdir($dir);
    }

    #[Test]
    public function reports_success_when_all_records_have_files(): void
    {
        $folder = Folder::factory()->create();
        $ledgerDefine = LedgerDefine::factory()->create(['folder_id' => $folder->id]);
        $user = User::factory()->create();
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $ledgerDefine->id,
            'creator_id' => $user->id,
            'modifier_id' => $user->id,
        ]);

        $filePath = 'tenants/'.tenant('id')."/Ledger/Attachments/{$ledgerDefine->id}/test_file.pdf";
        Storage::disk('public')->put($filePath, 'test content');

        AttachedFile::create([
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $ledgerDefine->id,
            'column_id' => 1,
            'filename' => 'test.pdf',
            'hashedbasename' => 'test_file.pdf',
            'mime' => 'application/pdf',
            'path' => $filePath,
            'size' => 1000,
            'status' => 'completed',
            'contain_content' => false,
            'optimized' => false,
            'creator_id' => $user->id,
            'modifier_id' => $user->id,
        ]);

        // 以前はここで DB::commit() を呼び、テストのトランザクションを確定させていた。
        // しかし tenancy()->initialize() はこのプロジェクトの設定では接続を切り替えない
        // （DatabaseTenancyBootstrapper は無効。テナントの表は mysql_testing 上にある）ため、
        // コマンドは未確定の行もそのまま読める。確定させると、このテストが作った
        // フォルダーやユーザーまで共有テナントへ残り、直列実行の後続テストを壊す（#610）。
        $exitCode = Artisan::call('attached-files:check-storage-consistency', ['--tenant' => tenant('id')]);
        $output = Artisan::output();

        // On CI, orphan records from other test classes may persist in the shared
        // tenant database (migrate:fresh is skipped). Instead of asserting zero
        // orphans globally, verify that OUR specific file+DB pair is consistent.
        $this->assertStringNotContainsString('test_file.pdf', $output, 'Our test file should not be reported as orphan');
        $this->assertStringContainsString('DB レコード → ストレージ実ファイルの確認...', $output, 'Command should have run the consistency check');
    }

    #[Test]
    public function detects_orphan_records_with_missing_files(): void
    {
        $folder = Folder::factory()->create();
        $ledgerDefine = LedgerDefine::factory()->create(['folder_id' => $folder->id]);
        $user = User::factory()->create();
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $ledgerDefine->id,
            'creator_id' => $user->id,
            'modifier_id' => $user->id,
        ]);

        AttachedFile::create([
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $ledgerDefine->id,
            'column_id' => 1,
            'filename' => 'missing.pdf',
            'hashedbasename' => 'missing_file.pdf',
            'mime' => 'application/pdf',
            'path' => 'tenants/'.tenant('id')."/Ledger/Attachments/{$ledgerDefine->id}/missing_file.pdf",
            'size' => 1000,
            'status' => 'completed',
            'contain_content' => false,
            'optimized' => false,
            'creator_id' => $user->id,
            'modifier_id' => $user->id,
        ]);

        $exitCode = Artisan::call('attached-files:check-storage-consistency', ['--tenant' => tenant('id')]);
        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('孤立レコード', Artisan::output());
    }

    #[Test]
    public function detects_orphan_files_without_db_records(): void
    {
        $folder = Folder::factory()->create();
        $ledgerDefine = LedgerDefine::factory()->create(['folder_id' => $folder->id]);
        $user = User::factory()->create();
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $ledgerDefine->id,
            'creator_id' => $user->id,
            'modifier_id' => $user->id,
        ]);

        $tid = tenant('id');
        Storage::disk('public')->put(
            "tenants/{$tid}/Ledger/Attachments/{$ledgerDefine->id}/orphan_file.pdf",
            'orphan content'
        );

        Storage::disk('public')->put(
            "tenants/{$tid}/Ledger/thumbs/orphan_thumb.jpg",
            'orphan thumb'
        );

        $exitCode = Artisan::call('attached-files:check-storage-consistency', ['--tenant' => tenant('id')]);
        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('孤立ファイル', Artisan::output());
    }

    #[Test]
    public function clean_option_removes_orphan_files(): void
    {
        $folder = Folder::factory()->create();
        $ledgerDefine = LedgerDefine::factory()->create(['folder_id' => $folder->id]);
        $user = User::factory()->create();
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $ledgerDefine->id,
            'creator_id' => $user->id,
            'modifier_id' => $user->id,
        ]);

        $orphanPath = 'tenants/'.tenant('id')."/Ledger/Attachments/{$ledgerDefine->id}/orphan_to_clean.pdf";
        Storage::disk('public')->put($orphanPath, 'orphan content');

        $this->assertTrue(Storage::disk('public')->exists($orphanPath));

        $exitCode = Artisan::call('attached-files:check-storage-consistency', ['--tenant' => tenant('id'), '--clean' => true]);
        $this->assertSame(1, $exitCode);

        $this->assertFalse(Storage::disk('public')->exists($orphanPath), 'Orphan file should be deleted');
    }

    #[Test]
    public function dry_run_does_not_delete_orphan_files(): void
    {
        $folder = Folder::factory()->create();
        $ledgerDefine = LedgerDefine::factory()->create(['folder_id' => $folder->id]);
        $user = User::factory()->create();
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $ledgerDefine->id,
            'creator_id' => $user->id,
            'modifier_id' => $user->id,
        ]);

        $orphanPath = 'tenants/'.tenant('id')."/Ledger/Attachments/{$ledgerDefine->id}/keep_orphan.pdf";
        Storage::disk('public')->put($orphanPath, 'keep me');

        $this->assertTrue(Storage::disk('public')->exists($orphanPath));

        $exitCode = Artisan::call('attached-files:check-storage-consistency', [
            '--tenant' => tenant('id'),
            '--clean' => true,
            '--dry-run' => true,
        ]);
        $this->assertSame(1, $exitCode);

        $this->assertTrue(Storage::disk('public')->exists($orphanPath), 'Orphan file should remain in dry-run');
    }
}
