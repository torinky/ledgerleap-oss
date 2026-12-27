<?php

namespace App\Console\Commands\Bi;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * IMP-06b 追補: 期限切れの activity_transfer ログを削除せず gzip 圧縮して保管する。
 *
 * `daily` ドライバは日付ごとに別ファイルを作るため、世代管理は既にファイル名で
 * 出来ている。ここで行うのは「古い世代を圧縮するだけ」であり、リネームや番号
 * 付けは行わない（`activity-transfer-*.log` という ETL 側の読み取りパターンを
 * 崩さないため。設計書 §8.7 段階 1・2）。
 *
 */
class ArchiveActivityTransferLogs extends Command
{
    protected $signature = 'bi:archive-activity-transfer-logs';

    protected $description = 'IMP-06b: 期限切れの activity_transfer ログを削除せず gzip 圧縮する。';

    public function handle(): int
    {
        $logDir = storage_path('logs');
        $files = glob($logDir.'/activity-transfer-*.log') ?: [];

        // 既定値は config/logging.php の activity_transfer.archive_after_days 側だけが持つ
        // （env('BI_ACTIVITY_TRANSFER_ARCHIVE_AFTER_DAYS', 14)）。ここでは二重管理を避ける。
        $keepDays = (int) config('logging.channels.activity_transfer.archive_after_days');
        $cutoff = now()->subDays($keepDays)->startOfDay();

        $compressed = 0;
        $skipped = 0;

        foreach ($files as $file) {
            $date = $this->extractDate($file);

            if ($date === null || ! $date->lt($cutoff)) {
                $skipped++;

                continue;
            }

            if ($this->compress($file)) {
                $compressed++;
            }
        }

        $this->info("Compressed {$compressed} file(s). Skipped {$skipped} file(s) within retention.");
        Log::info('IMP-06b: activity_transfer archive run', [
            'compressed' => $compressed,
            'skipped' => $skipped,
            'keep_days' => $keepDays,
        ]);

        return Command::SUCCESS;
    }

    private function extractDate(string $file): ?Carbon
    {
        if (! preg_match('/activity-transfer-(\d{4}-\d{2}-\d{2})\.log$/', $file, $matches)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $matches[1])->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    private function compress(string $file): bool
    {
        $target = $file.'.gz';

        $source = fopen($file, 'rb');
        if ($source === false) {
            Log::warning('IMP-06b: activity_transfer archive could not open source file', ['file' => $file]);

            return false;
        }

        $destination = gzopen($target, 'wb9');
        if ($destination === false) {
            fclose($source);
            Log::warning('IMP-06b: activity_transfer archive could not open gzip destination', ['file' => $file]);

            return false;
        }

        $writeFailed = false;
        while (! feof($source)) {
            $chunk = fread($source, 1024 * 1024);
            if ($chunk === false) {
                $writeFailed = true;
                break;
            }
            $written = gzwrite($destination, $chunk);
            if ($written === false || $written !== strlen($chunk)) {
                $writeFailed = true;
                break;
            }
        }

        fclose($source);
        $closed = gzclose($destination);

        if ($writeFailed || ! $closed || ! file_exists($target) || filesize($target) === 0) {
            Log::warning('IMP-06b: activity_transfer archive write failed, keeping source', ['file' => $file]);
            @unlink($target);

            return false;
        }

        unlink($file);

        return true;
    }
}
