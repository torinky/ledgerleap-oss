<?php

namespace App\Console;

use App\Console\Commands\SendWorkflowSummaryNotification;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // $schedule->command('inspire')->hourly();

        // --- Workflow Summary Notification ---
        $schedule->command(SendWorkflowSummaryNotification::class)
            // ->hourly(); // 毎時実行
            ->daily(); // または毎日実行
        //            ->everyMinute(); // デバッグ用

        // --- Scoring System (Phase 1.5: Step 1.8) ---
        // 環境変数から頻度を取得（デフォルト: daily）
        $frequency = config('ledgerleap.scoring.schedule_frequency', 'daily');

        $command = $schedule->command('scoring:calculate');

        // 頻度に応じた設定
        match ($frequency) {
            'everyMinute' => $command->everyMinute(),           // デバッグ用のみ
            'everyFiveMinutes' => $command->everyFiveMinutes(), // 開発・デモ推奨
            'everyTenMinutes' => $command->everyTenMinutes(),   // 開発・デモ
            'hourly' => $command->hourly(),                     // アクティブな本番
            'daily' => $command->daily(),                       // 通常の本番（デフォルト）
            'weekly' => $command->weekly(),                     // 大規模環境
            default => $command->daily(),
        };

        // --- Phase5: VLM/OCR Parallel Processing Finalization ---
        $schedule->command('ledger:finalize-processing')
            ->everyMinute()                    // 毎分実行
            ->withoutOverlapping(10)           // 重複実行防止（10分タイムアウト）
            ->onOneServer()                    // 複数サーバー環境で1サーバーのみ実行
            ->runInBackground();               // バックグラウンド実行

        // --- Issue #283: 添付処理ハングの監視（検知・通知・自動リカバリ）---
        // --monitor は通知と再投入を有効にし、検出件数にかかわらず終了コード 0 を返す。
        // 検出はスケジュール実行の失敗ではなく日常的な出来事として扱うため、監視モードに分離する。
        $schedule->command('attached-files:detect-stuck', ['--monitor'])
            ->everyThirtyMinutes()
            ->withoutOverlapping(10)
            ->onOneServer()
            ->runInBackground();

        // --- IMP-06b: BI 連携の監査ログ転送 取りこぼしの検知（設計書 §8.7 段階 6、§5.5）---
        $schedule->command('bi:check-activity-log-transfer-gap')
            ->dailyAt('00:00')
            ->withoutOverlapping(10)
            ->onOneServer();

        // --- IMP-06b 追補: 期限切れの activity_transfer ログを削除せず gzip 圧縮して保管する ---
        // gzopen()/unlink() を伴うため、多重起動での競合を防ぐ withoutOverlapping が必須。
        // 取りこぼし検知（上）と同時刻にすると、複数サーバー構成では glob() 直後に
        // 圧縮・削除が走る過渡的な競合の余地があるため、時刻をずらす。
        $schedule->command('bi:archive-activity-transfer-logs')
            ->dailyAt('00:15')
            ->withoutOverlapping(10)
            ->onOneServer();

        // --- #493: 途中で止まった台帳レコードの削除を続きから完了させる（ADR 7）---
        // 未完了のアーカイブ行が残ると、BI 転送の削除の口がその手前で止まり続ける。
        // 同じ ledger_deletions を読む ledger-define:restore は手動実行だけで、スケジュールに競合は無い。
        $schedule->command('ledger:recover-interrupted-deletions')
            ->hourly()
            ->withoutOverlapping(60)
            ->onOneServer();

        // --- #633: 期限（1 時間）を過ぎた、取り込み前の確認結果の CSV を消す ---
        // 既存のレコードの値を含むので、期限のあとに長く残さない。置き場を分けた構成でも消えるよう、サーバーごとに動かす。
        $schedule->command('ledger:prune-import-checks')
            ->everyFiveMinutes()
            ->withoutOverlapping(10);
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
