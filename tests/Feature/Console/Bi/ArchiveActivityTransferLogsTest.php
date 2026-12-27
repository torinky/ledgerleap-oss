<?php

namespace Tests\Feature\Console\Bi;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ForcedGzipFailure;
use Tests\TestCase;

require_once __DIR__.'/../../../Support/gzwrite_override.php';

/**
 * IMP-06b 追補: 期限切れの activity_transfer ログを削除せず gzip 圧縮する。
 */
class ArchiveActivityTransferLogsTest extends TestCase
{
    /** @var string[] */
    private array $createdFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app[Kernel::class]->bootstrap();
        ForcedGzipFailure::$active = false;
    }

    protected function tearDown(): void
    {
        ForcedGzipFailure::$active = false;
        foreach ($this->createdFiles as $file) {
            foreach ([$file, $file.'.gz'] as $candidate) {
                if (file_exists($candidate)) {
                    unlink($candidate);
                }
            }
        }
        parent::tearDown();
    }

    private function createLogFile(string $date, string $content = "line-1\nline-2\n"): string
    {
        $path = storage_path("logs/activity-transfer-{$date}.log");
        file_put_contents($path, $content);
        $this->createdFiles[] = $path;

        return $path;
    }

    #[Test]
    public function compresses_files_older_than_the_retention_window_without_deleting_content(): void
    {
        config(['logging.channels.activity_transfer.archive_after_days' => 14]);

        $old = $this->createLogFile(now()->subDays(20)->format('Y-m-d'), "line-1\nline-2\n");

        $exitCode = Artisan::call('bi:archive-activity-transfer-logs');

        $this->assertSame(0, $exitCode);
        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($old.'.gz');
        $this->assertSame("line-1\nline-2\n", gzdecode(file_get_contents($old.'.gz')));
    }

    #[Test]
    public function does_not_touch_files_within_the_retention_window(): void
    {
        config(['logging.channels.activity_transfer.archive_after_days' => 14]);

        $recent = $this->createLogFile(now()->subDays(3)->format('Y-m-d'));

        Artisan::call('bi:archive-activity-transfer-logs');

        $this->assertFileExists($recent);
        $this->assertFileDoesNotExist($recent.'.gz');
    }

    #[Test]
    public function does_not_delete_the_original_file_it_only_compresses_it(): void
    {
        config(['logging.channels.activity_transfer.archive_after_days' => 0]);

        $old = $this->createLogFile(now()->subDays(1)->format('Y-m-d'), 'payload');

        $exitCode = Artisan::call('bi:archive-activity-transfer-logs');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($old.'.gz', 'compressed copy must exist — nothing may be deleted without an archived copy');
        $this->assertStringContainsString('Compressed 1 file(s).', $output);
    }

    #[Test]
    public function keeps_the_original_file_when_the_gzip_write_fails_midway(): void
    {
        config(['logging.channels.activity_transfer.archive_after_days' => 0]);

        $old = $this->createLogFile(now()->subDays(1)->format('Y-m-d'), str_repeat('x', 2048));

        ForcedGzipFailure::$active = true;

        $exitCode = Artisan::call('bi:archive-activity-transfer-logs');

        ForcedGzipFailure::$active = false;

        $this->assertSame(0, $exitCode, 'a per-file write failure must not fail the whole command run');
        $this->assertFileExists($old, 'the source file must survive a failed compression attempt');
        $this->assertFileDoesNotExist($old.'.gz', 'a broken/partial gzip output must not be left behind');
    }
}
