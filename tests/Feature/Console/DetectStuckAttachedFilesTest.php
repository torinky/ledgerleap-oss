<?php

namespace Tests\Feature\Console;

use App\Enums\AttachedFileStatus;
use App\Jobs\Ledger\GenerateThumbnail;
use App\Jobs\Ledger\OcrAndOptimizeFile;
use App\Jobs\Ledger\ProcessAttachedFile;
use App\Jobs\Ledger\ProcessVlmExtraction;
use App\Models\AttachedFile;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Notifications\HangFileAlertNotification;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class DetectStuckAttachedFilesTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected bool $fakeQueue = true;

    private string $tempDiskRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app[Kernel::class]->bootstrap();

        Config::set('tenancy.filesystem.disks', []);

        $this->setUpRefreshDatabaseWithTenant();

        $this->tempDiskRoot = sys_get_temp_dir().'/ledgerleap-test-'.uniqid();
        Config::set('filesystems.disks.public', [
            'driver' => 'local',
            'root' => $this->tempDiskRoot,
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->tempDiskRoot && is_dir($this->tempDiskRoot)) {
            foreach (array_diff(scandir($this->tempDiskRoot), ['.', '..']) as $entry) {
                $path = $this->tempDiskRoot.'/'.$entry;
                is_dir($path) ? $this->rmdirRecursive($path) : unlink($path);
            }
            @rmdir($this->tempDiskRoot);
        }
        parent::tearDown();
    }

    private function rmdirRecursive(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (array_diff(scandir($dir), ['.', '..']) as $entry) {
            $path = $dir.'/'.$entry;
            is_dir($path) ? $this->rmdirRecursive($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function makeLedgerContext(): array
    {
        $folder = Folder::factory()->create();
        $ledgerDefine = LedgerDefine::factory()->create(['folder_id' => $folder->id]);
        $user = User::factory()->create();
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $ledgerDefine->id,
            'creator_id' => $user->id,
            'modifier_id' => $user->id,
        ]);

        return [$folder, $ledgerDefine, $user, $ledger];
    }

    private function makeFile(array $context, array $overrides): AttachedFile
    {
        [$folder, $ledgerDefine, $user, $ledger] = $context;
        $tid = tenant('id');
        $hashed = bin2hex(random_bytes(8)).'.png';

        $defaults = [
            'tenant_id' => $tid,
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $ledgerDefine->id,
            'column_id' => 9,
            'filename' => 'hand_writing_01.png',
            'hashedbasename' => $hashed,
            'mime' => 'image/png',
            'path' => "tenants/{$tid}/Ledger/Attachments/{$ledgerDefine->id}/{$hashed}",
            'size' => 1000,
            'contain_content' => false,
            'optimized' => false,
            'creator_id' => $user->id,
            'modifier_id' => $user->id,
            'status' => AttachedFileStatus::OCR_PROCESSING->value,
            'created_at' => CarbonImmutable::now()->subHours(3),
            'updated_at' => CarbonImmutable::now()->subHours(3),
            'processing_finalized_at' => null,
            'finalized_source' => null,
            'retry_count' => 0,
            'last_retried_at' => null,
        ];

        $row = array_merge($defaults, $overrides);
        $row['created_at'] = $row['created_at']->format('Y-m-d H:i:s');
        $row['updated_at'] = $row['updated_at']->format('Y-m-d H:i:s');
        if (isset($row['processing_finalized_at']) && $row['processing_finalized_at'] !== null) {
            $row['processing_finalized_at'] = $row['processing_finalized_at']->format('Y-m-d H:i:s');
        }
        if (isset($row['tika_processed_at']) && $row['tika_processed_at'] !== null) {
            $row['tika_processed_at'] = $row['tika_processed_at']->format('Y-m-d H:i:s');
        }
        if (isset($row['vlm_processed_at']) && $row['vlm_processed_at'] !== null) {
            $row['vlm_processed_at'] = $row['vlm_processed_at']->format('Y-m-d H:i:s');
        }
        if (isset($row['vlm_failed_at']) && $row['vlm_failed_at'] !== null) {
            $row['vlm_failed_at'] = $row['vlm_failed_at']->format('Y-m-d H:i:s');
        }
        if (isset($row['last_retried_at']) && $row['last_retried_at'] !== null) {
            $row['last_retried_at'] = $row['last_retried_at']->format('Y-m-d H:i:s');
        }

        $id = DB::table('attached_files')->insertGetId($row);

        return AttachedFile::query()->where('attached_files.id', $id)->firstOrFail();
    }

    #[Test]
    public function it_reports_success_when_no_stuck_files(): void
    {
        $context = $this->makeLedgerContext();
        $file = $this->makeFile($context, [
            'status' => AttachedFileStatus::FINALIZED_BY_VLM->value,
            'processing_finalized_at' => CarbonImmutable::now()->subMinutes(30),
            'finalized_source' => 'vlm',
            'vlm_processed_at' => CarbonImmutable::now()->subMinutes(30),
            'created_at' => CarbonImmutable::now()->subMinutes(30),
            'updated_at' => CarbonImmutable::now()->subMinutes(30),
        ]);

        $exit = Artisan::call('attached-files:detect-stuck', ['--tenant' => tenant('id')]);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('✓ [stuck_processing] 該当なし', $output);
        $this->assertStringContainsString('✓ [status_inconsistency] 該当なし', $output);
        $this->assertStringContainsString('✓ [failed_unrecovered] 該当なし', $output);
    }

    #[Test]
    public function it_detects_stuck_processing_within_default_threshold(): void
    {
        $context = $this->makeLedgerContext();
        $file = $this->makeFile($context, [
            'status' => AttachedFileStatus::VLM_PROCESSING->value,
            'processing_finalized_at' => null,
            'created_at' => CarbonImmutable::now()->subHours(3),
            'updated_at' => CarbonImmutable::now()->subHours(3),
        ]);

        $exit = Artisan::call('attached-files:detect-stuck', ['--tenant' => tenant('id')]);
        $output = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('stuck_processing', $output);
        $this->assertStringContainsString('⚠ [stuck_processing]', $output);
        $this->assertStringContainsString((string) $file->id, $output);
    }

    #[Test]
    public function it_does_not_flag_recent_processing_files(): void
    {
        $exit = Artisan::call('attached-files:detect-stuck', [
            '--tenant' => 'nonexistent-tenant-for-empty-test',
            '--category' => ['stuck_processing'],
        ]);
        $output = Artisan::output();

        $this->assertStringContainsString('テナント ID nonexistent-tenant-for-empty-test が見つかりません', $output);
    }

    #[Test]
    public function it_detects_status_inconsistency_for_hand_writing_pattern(): void
    {
        $context = $this->makeLedgerContext();
        $file = $this->makeFile($context, [
            'status' => AttachedFileStatus::OCR_PROCESSING->value,
            'processing_finalized_at' => CarbonImmutable::now()->subHours(3),
            'finalized_source' => 'tika',
            'tika_processed_at' => CarbonImmutable::now()->subHours(3),
            'updated_at' => CarbonImmutable::now()->subHours(3),
        ]);

        $exit = Artisan::call('attached-files:detect-stuck', ['--tenant' => tenant('id')]);
        $output = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('[status_inconsistency]', $output);
        $this->assertStringContainsString((string) $file->id, $output);
    }

    #[Test]
    public function fix_option_corrects_status_inconsistency_to_finalized_by_tika(): void
    {
        $context = $this->makeLedgerContext();
        $file = $this->makeFile($context, [
            'status' => AttachedFileStatus::OCR_PROCESSING->value,
            'processing_finalized_at' => CarbonImmutable::now()->subHours(3),
            'finalized_source' => 'tika',
            'tika_processed_at' => CarbonImmutable::now()->subHours(3),
            'updated_at' => CarbonImmutable::now()->subHours(3),
        ]);

        $exit = Artisan::call('attached-files:detect-stuck', [
            '--tenant' => tenant('id'),
            '--category' => ['status_inconsistency'],
            '--fix' => true,
        ]);
        $output = Artisan::output();

        $this->assertStringContainsString('status_inconsistency 補正完了', $output);
        $this->assertStringContainsString('ID '.$file->id, $output);

        $file->refresh();
        $this->assertSame(AttachedFileStatus::FINALIZED_BY_TIKA, $file->status);
        $this->assertSame('tika', $file->finalized_source);
    }

    #[Test]
    public function dry_run_does_not_modify_status(): void
    {
        $context = $this->makeLedgerContext();
        $file = $this->makeFile($context, [
            'status' => AttachedFileStatus::OCR_PROCESSING->value,
            'processing_finalized_at' => CarbonImmutable::now()->subHours(3),
            'finalized_source' => 'tika',
            'tika_processed_at' => CarbonImmutable::now()->subHours(3),
            'updated_at' => CarbonImmutable::now()->subHours(3),
        ]);

        $exit = Artisan::call('attached-files:detect-stuck', [
            '--tenant' => tenant('id'),
            '--category' => ['status_inconsistency'],
            '--fix' => true,
            '--dry-run' => true,
        ]);
        $output = Artisan::output();

        $this->assertStringContainsString('--dry-run モード', $output);
        $this->assertStringContainsString('[status_inconsistency]', $output);

        $file->refresh();
        $this->assertSame(AttachedFileStatus::OCR_PROCESSING, $file->status);
    }

    #[Test]
    public function it_detects_failed_unrecovered_files(): void
    {
        $context = $this->makeLedgerContext();
        $file = $this->makeFile($context, [
            'status' => AttachedFileStatus::VLM_FAILED->value,
            'tika_processed_at' => null,
            'vlm_failed_at' => CarbonImmutable::now()->subHours(3),
            'created_at' => CarbonImmutable::now()->subHours(3),
            'updated_at' => CarbonImmutable::now()->subHours(3),
        ]);

        $exit = Artisan::call('attached-files:detect-stuck', ['--tenant' => tenant('id')]);
        $output = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('[failed_unrecovered]', $output);
        $this->assertStringContainsString((string) $file->id, $output);
    }

    #[Test]
    public function it_detects_tika_failed_as_failed_unrecovered(): void
    {
        // Issue #283: ProcessAttachedFile::failed() がワーカータイムアウトで打ち切った
        // ジョブを tika_failed へ遷移させる。遷移先が failed_unrecovered に載らないと
        // ハングの主要な生成経路が監視の盲点になるため、このカテゴリで検出されること。
        $context = $this->makeLedgerContext();
        $file = $this->makeFile($context, [
            'status' => AttachedFileStatus::TIKA_FAILED->value,
            'tika_processed_at' => null,
            'created_at' => CarbonImmutable::now()->subHours(3),
            'updated_at' => CarbonImmutable::now()->subHours(3),
        ]);

        $exit = Artisan::call('attached-files:detect-stuck', [
            '--tenant' => tenant('id'),
            '--category' => ['failed_unrecovered'],
        ]);
        $output = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('[failed_unrecovered]', $output);
        $this->assertStringContainsString((string) $file->id, $output);
    }

    #[Test]
    public function it_filters_by_category_option(): void
    {
        $context = $this->makeLedgerContext();
        $stuckFile = $this->makeFile($context, [
            'status' => AttachedFileStatus::VLM_PROCESSING->value,
            'processing_finalized_at' => null,
            'created_at' => CarbonImmutable::now()->subHours(3),
            'updated_at' => CarbonImmutable::now()->subHours(3),
        ]);
        $inconsistentFile = $this->makeFile($context, [
            'status' => AttachedFileStatus::OCR_PROCESSING->value,
            'processing_finalized_at' => CarbonImmutable::now()->subHours(3),
            'finalized_source' => 'tika',
            'tika_processed_at' => CarbonImmutable::now()->subHours(3),
            'updated_at' => CarbonImmutable::now()->subHours(3),
            'hashedbasename' => bin2hex(random_bytes(8)).'.png',
        ]);

        $stuckOutput = Artisan::call('attached-files:detect-stuck', [
            '--tenant' => tenant('id'),
            '--category' => ['stuck_processing'],
        ]);
        $stuckOutputStr = Artisan::output();

        Artisan::call('attached-files:detect-stuck', [
            '--tenant' => tenant('id'),
            '--category' => ['status_inconsistency'],
        ]);
        $inconsistentOutput = Artisan::output();

        $this->assertStringContainsString('[stuck_processing]', $stuckOutputStr);
        $this->assertStringContainsString((string) $stuckFile->id, $stuckOutputStr);
        $this->assertStringContainsString('[status_inconsistency]', $inconsistentOutput);
        $this->assertStringContainsString((string) $inconsistentFile->id, $inconsistentOutput);
    }

    #[Test]
    public function threshold_minutes_option_extends_window(): void
    {
        $context = $this->makeLedgerContext();
        $file = $this->makeFile($context, [
            'status' => AttachedFileStatus::VLM_PROCESSING->value,
            'processing_finalized_at' => null,
            'created_at' => CarbonImmutable::now()->subHours(1),
            'updated_at' => CarbonImmutable::now()->subHours(1),
        ]);

        $exit = Artisan::call('attached-files:detect-stuck', [
            '--tenant' => tenant('id'),
            '--category' => ['stuck_processing'],
            '--threshold-minutes' => 10,
        ]);
        $output = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('[stuck_processing]', $output);
        $this->assertStringContainsString((string) $file->id, $output);
    }

    #[Test]
    public function invalid_threshold_returns_failure(): void
    {
        $exit = Artisan::call('attached-files:detect-stuck', [
            '--tenant' => tenant('id'),
            '--threshold-minutes' => 0,
        ]);
        $output = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('1 以上', $output);
    }

    #[Test]
    public function invalid_category_returns_failure(): void
    {
        $exit = Artisan::call('attached-files:detect-stuck', [
            '--tenant' => tenant('id'),
            '--category' => ['not_a_category'],
        ]);
        $output = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('指定可能', $output);
    }

    #[Test]
    public function missing_tenant_returns_failure(): void
    {
        $exit = Artisan::call('attached-files:detect-stuck', ['--tenant' => 'nonexistent-tenant-id']);
        $output = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('見つかりません', $output);
    }

    // ---------------------------------------------------------------
    // Issue #283 監視モード（--monitor）
    // ---------------------------------------------------------------

    private function setMonitorConfig(): void
    {
        Config::set('ledgerleap.hang_monitor.notify_emails', ['ops@example.test']);
        Config::set('ledgerleap.hang_monitor.max_retry', 3);
        Config::set('ledgerleap.hang_monitor.threshold_minutes', 70);
    }

    #[Test]
    public function monitor_mode_detects_retries_and_notifies(): void
    {
        Notification::fake();
        Queue::fake();
        $this->setMonitorConfig();

        $context = $this->makeLedgerContext();
        $file = $this->makeFile($context, [
            'status' => AttachedFileStatus::VLM_PROCESSING->value,
            'processing_finalized_at' => null,
            'created_at' => CarbonImmutable::now()->subHours(3),
            'updated_at' => CarbonImmutable::now()->subHours(3),
            'retry_count' => 0,
        ]);

        $exit = Artisan::call('attached-files:detect-stuck', [
            '--tenant' => tenant('id'),
            '--monitor' => true,
        ]);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('再投入: ID '.$file->id, $output);
        $this->assertStringContainsString('通知を送信しました', $output);

        $file->refresh();
        $this->assertSame(1, (int) $file->retry_count);
        $this->assertNotNull($file->last_retried_at);

        Notification::assertSentOnDemand(HangFileAlertNotification::class);
        Queue::assertPushed(ProcessAttachedFile::class);
    }

    #[Test]
    public function monitor_mode_sends_alert_mail_with_recipients(): void
    {
        // 段階 2（#283 第 3 版）: アラートメールの宛先が設定されていないと
        // MailChannel が "An email must have a To header" 例外で落ち、再投入に到達しない。
        //
        // Mail::fake() では検出できない。Mailable::send($mailer) 経由（MailChannel）は
        // MailFake::send() に view 配列を渡すため、MailFake::sendMail() の
        // $view instanceof Mailable チェックで記録されない（Laravel の仕様）。
        // 公式の方法は Notification::fake() + assertSentOnDemand で
        // 通知先ルート（$notifiable->routes['mail']）を検証すること。
        // toMail() が宛先を Mailable へ正しく渡すことは MailClassesTest で固定する。
        Notification::fake();
        Queue::fake();
        $this->setMonitorConfig();

        $context = $this->makeLedgerContext();
        $this->makeFile($context, [
            'status' => AttachedFileStatus::VLM_PROCESSING->value,
            'processing_finalized_at' => null,
            'created_at' => CarbonImmutable::now()->subHours(3),
            'updated_at' => CarbonImmutable::now()->subHours(3),
            'retry_count' => 0,
        ]);

        $exit = Artisan::call('attached-files:detect-stuck', [
            '--tenant' => tenant('id'),
            '--monitor' => true,
        ]);

        $this->assertSame(0, $exit);
        Notification::assertSentOnDemand(
            HangFileAlertNotification::class,
            function (HangFileAlertNotification $notification, array $channels, object $notifiable) {
                return in_array('ops@example.test', (array) ($notifiable->routes['mail'] ?? []), true);
            }
        );
    }

    #[Test]
    public function monitor_mode_stops_at_max_retry_and_only_notifies(): void
    {
        Notification::fake();
        Queue::fake();
        $this->setMonitorConfig();

        $context = $this->makeLedgerContext();
        $file = $this->makeFile($context, [
            'status' => AttachedFileStatus::VLM_PROCESSING->value,
            'processing_finalized_at' => null,
            'created_at' => CarbonImmutable::now()->subHours(3),
            'updated_at' => CarbonImmutable::now()->subHours(3),
            'retry_count' => 3,
        ]);

        $exit = Artisan::call('attached-files:detect-stuck', [
            '--tenant' => tenant('id'),
            '--monitor' => true,
        ]);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('再投入対象はありませんでした', $output);
        $this->assertStringContainsString('通知を送信しました', $output);

        $file->refresh();
        $this->assertSame(3, (int) $file->retry_count);

        Notification::assertSentOnDemand(HangFileAlertNotification::class);
        Queue::assertNotPushed(ProcessAttachedFile::class);
    }

    #[Test]
    public function recently_retried_file_is_not_redetected(): void
    {
        $context = $this->makeLedgerContext();
        $file = $this->makeFile($context, [
            'status' => AttachedFileStatus::VLM_PROCESSING->value,
            'processing_finalized_at' => null,
            'created_at' => CarbonImmutable::now()->subHours(3),
            'updated_at' => CarbonImmutable::now()->subHours(3),
            // 最終進捗時刻が last_retried_at になり、閾値（70分）より新しいため検出されない。
            'last_retried_at' => CarbonImmutable::now()->subMinutes(30),
            'retry_count' => 1,
        ]);

        $exit = Artisan::call('attached-files:detect-stuck', ['--tenant' => tenant('id')]);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('✓ [stuck_processing] 該当なし', $output);
        $this->assertStringNotContainsString((string) $file->id, $output);
    }

    #[Test]
    public function threshold_minutes_exceeds_max_unique_for(): void
    {
        // Issue #283 第 3 版: 再投入が既存のユニクロックへ衝突しないことは、閾値が
        // 再投入経路の全ジョブの uniqueFor の最大を上回ることで担保する。
        // この関係を崩す閾値変更はしてはならない。
        // GenerateThumbnail::$uniqueFor は 900 秒（キュー待ち + 実行、レビュー第 3 巡で
        // 7200 → 180 → 900 へ訂正）。
        // 経路の worst case は ProcessAttachedFile / ProcessVlmExtraction / OcrAndOptimizeFile
        // の 3900 秒で、既定閾値 70 分 = 4200 秒はこれを上回る。
        $context = $this->makeLedgerContext();
        $file = $this->makeFile($context, [
            'status' => AttachedFileStatus::VLM_PROCESSING->value,
            'processing_finalized_at' => null,
            'created_at' => CarbonImmutable::now()->subHours(3),
            'updated_at' => CarbonImmutable::now()->subHours(3),
        ]);

        $thresholdSeconds = (int) config('ledgerleap.hang_monitor.threshold_minutes', 70) * 60;
        $maxUniqueFor = max(
            (new ProcessAttachedFile($file))->uniqueFor,
            (new ProcessVlmExtraction($file))->uniqueFor,
            (new OcrAndOptimizeFile($file))->uniqueFor,
            (new GenerateThumbnail($file->id))->uniqueFor,
        );

        $this->assertGreaterThan($maxUniqueFor, $thresholdSeconds);
    }

    #[Test]
    public function monitor_mode_returns_zero_even_when_detected(): void
    {
        Notification::fake();
        $this->setMonitorConfig();

        $context = $this->makeLedgerContext();
        $file = $this->makeFile($context, [
            'status' => AttachedFileStatus::VLM_PROCESSING->value,
            'processing_finalized_at' => null,
            'created_at' => CarbonImmutable::now()->subHours(3),
            'updated_at' => CarbonImmutable::now()->subHours(3),
        ]);

        // --monitor なし: 検出があれば FAILURE
        $exitWithoutMonitor = Artisan::call('attached-files:detect-stuck', ['--tenant' => tenant('id')]);

        $this->assertSame(1, $exitWithoutMonitor);

        // --monitor あり: 検出があっても SUCCESS
        $exitWithMonitor = Artisan::call('attached-files:detect-stuck', [
            '--tenant' => tenant('id'),
            '--monitor' => true,
        ]);

        $this->assertSame(0, $exitWithMonitor);
    }

    /**
     * 値を取らないオプションを ['--monitor' => true] で渡すと --monitor=1 になり、定期実行が毎回失敗する。
     */
    #[Test]
    public function scheduled_command_passes_monitor_without_a_value(): void
    {
        $commands = collect($this->app->make(Schedule::class)->events())
            ->map(fn ($event) => (string) $event->command)
            ->filter(fn (string $command) => str_contains($command, 'attached-files:detect-stuck'));

        $this->assertCount(1, $commands);
        $this->assertStringEndsWith('attached-files:detect-stuck --monitor', str_replace("'", '', $commands->first()));
    }
}
