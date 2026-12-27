<?php

namespace App\Console\Commands\AttachedFiles;

use App\Enums\AttachedFileStatus;
use App\Models\AttachedFile;
use App\Models\Tenant;
use App\Notifications\HangFileAlertNotification;
use App\Services\AttachedFile\StuckAttachedFileFinder;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

class DetectStuckAttachedFiles extends Command
{
    protected $signature = 'attached-files:detect-stuck
                            {--tenant= : 特定のテナントIDのみを対象にする}
                            {--threshold-minutes= : 処理中とみなす経過時間（分、既定は config の値）}
                            {--category=* : 検出カテゴリ (stuck_processing, status_inconsistency, failed_unrecovered) — 未指定なら全カテゴリ}
                            {--fix : status_inconsistency カテゴリの status を finalized_source に合わせて補正する}
                            {--dry-run : 修正を実行せずに対象のみ表示する}
                            {--monitor : 通知と再投入を有効にし、検出件数にかかわらず終了コード 0 を返す}';

    protected $description = 'attached_files テーブルで処理中状態のまま停滞しているレコードを検出します。';

    private const CATEGORIES = [
        'stuck_processing',
        'status_inconsistency',
        'failed_unrecovered',
    ];

    /**
     * カテゴリごとの並び順の決定（finder は並び順を決めない）。
     * 最終進捗時刻で並べるのは 2 カテゴリ、updated_at で並べるのは status_inconsistency のみ。
     */
    private const SORT_BY_UPDATED_AT_CATEGORIES = [
        'status_inconsistency',
    ];

    private int $thresholdMinutes = 60;

    /**
     * @var array<string, int> category => 件数
     */
    private array $counts = [];

    /**
     * 検出したレコードの集約（通知と再投入で使う）。カテゴリ名をキーにする。
     *
     * @var array<string, Collection<int, AttachedFile>>
     */
    private array $allRows = [];

    public function handle(): int
    {
        $tenantOption = $this->option('tenant');
        $thresholdOption = $this->option('threshold-minutes');
        $this->thresholdMinutes = $thresholdOption !== null
            ? (int) $thresholdOption
            : (int) config('ledgerleap.hang_monitor.threshold_minutes', 70);

        if ($this->thresholdMinutes < 1) {
            $this->error('--threshold-minutes は 1 以上を指定してください。');

            return self::FAILURE;
        }

        $categories = $this->resolveCategories();
        if ($categories === []) {
            $this->error('--category が不正です。指定可能: '.implode(', ', self::CATEGORIES));

            return self::FAILURE;
        }

        $shouldFix = (bool) $this->option('fix');
        $dryRun = (bool) $this->option('dry-run');
        $monitor = (bool) $this->option('monitor');

        if ($tenantOption) {
            $tenants = [Tenant::find($tenantOption)];
            if (! $tenants[0]) {
                $this->error("テナント ID {$tenantOption} が見つかりません。");

                return self::FAILURE;
            }
        } else {
            $tenants = Tenant::all();
        }

        $threshold = CarbonImmutable::now()->subMinutes($this->thresholdMinutes);

        foreach ($categories as $category) {
            $this->counts[$category] = 0;
        }

        $this->allRows = [];

        $finder = new StuckAttachedFileFinder;

        $totalFixed = 0;

        foreach ($tenants as $tenant) {
            if (! $tenant) {
                continue;
            }

            tenancy()->initialize($tenant);
            $this->info("テナント [{$tenant->id}] をチェック中 (threshold={$this->thresholdMinutes}分)");

            foreach ($categories as $category) {
                $query = $finder->query([$category], $threshold, [$tenant->id]);

                if (in_array($category, self::SORT_BY_UPDATED_AT_CATEGORIES, true)) {
                    $query->orderBy('updated_at');
                } else {
                    $query->orderByRaw($finder->lastProgressExpression());
                }

                $rows = $query->get([
                    'id',
                    'tenant_id',
                    'ledger_id',
                    'column_id',
                    'filename',
                    'status',
                    'created_at',
                    'updated_at',
                    'processing_finalized_at',
                    'finalized_source',
                    'tika_processed_at',
                    'ocr_processed_at',
                    'vlm_processed_at',
                    'retry_count',
                    'last_retried_at',
                ]);

                if ($rows->isEmpty()) {
                    $this->line("  <fg=green>✓</> [{$category}] 該当なし");

                    continue;
                }

                $this->counts[$category] += $rows->count();
                $this->warn("  ⚠ [{$category}] {$rows->count()}件");
                $this->displayRows($rows);

                if (! isset($this->allRows[$category])) {
                    $this->allRows[$category] = collect();
                }
                $this->allRows[$category] = $this->allRows[$category]->merge($rows);

                if ($category === 'status_inconsistency' && $shouldFix && ! $dryRun) {
                    $totalFixed += $this->fixStatusInconsistencies($rows);
                }
            }

            tenancy()->end();
        }

        $this->newLine();
        $this->info('=== 集計 ===');
        foreach ($this->counts as $category => $count) {
            $this->line("{$category}: {$count}件");
        }

        if ($shouldFix && ! $dryRun) {
            $this->line("status_inconsistency 補正完了: {$totalFixed}件");
        }

        if ($dryRun) {
            $this->warn('--dry-run モードのため、実際の補正は行われませんでした。');
        }

        if ($monitor && ! $dryRun) {
            $this->runMonitorLayers();
        }

        $totalIssues = array_sum($this->counts);

        // Issue #283: 監視モードは検出件数を失敗として扱わない（スケジュール実行と両立させる）。
        if ($monitor) {
            return self::SUCCESS;
        }

        return $totalIssues > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * 監視モードの第 2 層（通知）と第 3 層（自動リカバリ）を実行する。
     * 通知を先に、再投入を後に行う。
     *
     * 通知先未設定のまま再投入を実行すると、運用者への連絡なしにステータスや
     * タイムスタンプが書き換えられるため、フェイルクローズで再投入を抑止する。
     */
    private function runMonitorLayers(): void
    {
        $all = collect($this->allRows)->flatten();

        if ($all->isEmpty()) {
            return;
        }

        $this->notify();

        if (empty(config('ledgerleap.hang_monitor.notify_emails', []))) {
            $this->warn('通知先未設定のため自動リカバリをスキップしました。');

            return;
        }

        $this->retry();
    }

    /**
     * 第 2 層 通知。テナントループの外で 1 回だけ集約して送る。
     */
    private function notify(): void
    {
        $notifyEmails = config('ledgerleap.hang_monitor.notify_emails', []);
        if (empty($notifyEmails)) {
            $this->warn('通知先メールが設定されていないため、通知をスキップしました。');

            return;
        }

        $maxListed = (int) config('ledgerleap.hang_monitor.max_listed', 20);

        $allRows = collect($this->allRows)->flatten();

        $freshRows = $allRows
            ->filter(function (AttachedFile $row) {
                // 重複防止: 通知済みレコードは本文から除外する（実行日を含めない）。
                return Cache::get("hang_monitor:notified:{$row->id}") === null;
            });

        if ($freshRows->isEmpty()) {
            $this->line('通知対象の新規レコードはありませんでした。');

            return;
        }

        $listed = $freshRows->take($maxListed);
        $hiddenCount = max(0, $freshRows->count() - $listed->count());

        // sendNow で同期送信する。キュー経由だと送信確認前に dedup を付与することになり、
        // メールワーカーが失敗した場合にアラート喪失 + 24 時間抑圧になる。
        Notification::sendNow(
            Notification::route('mail', $notifyEmails),
            new HangFileAlertNotification($this->counts, $listed, $hiddenCount),
        );

        foreach ($freshRows as $row) {
            Cache::put("hang_monitor:notified:{$row->id}", true, now()->addHours(24));
        }

        $this->line("通知を送信しました（{$listed->count()}件、隠れ {$hiddenCount}件）。");
        Log::info('[HangMonitor] Alert sent', [
            'listed' => $listed->count(),
            'hidden' => $hiddenCount,
            'emails' => $notifyEmails,
        ]);
    }

    /**
     * 第 3 層 自動リカバリ。max_retry 未満のレコードを再投入する。
     * status_inconsistency は表記不整合であり再投入しない（補正は --fix で行う）。
     *
     * Issue #283 第 3 版: 再投入が既存のユニクロックへ衝突しないことは、閾値が
     * 再投入経路の全ジョブの uniqueFor を上回ることで担保する。経路は
     * ProcessAttachedFile（3900 秒）、ProcessVlmExtraction（3900 秒）、
     * OcrAndOptimizeFile（3900 秒）、GenerateThumbnail（900 秒）で、worst case は 3900 秒。
     * 既定閾値 70 分 = 4200 秒はこれを上回る。個別の秒数をコメントへ焼き付けると
     * 値の変更に追随できないため、関係はテスト（threshold が全ジョブの max uniqueFor を
     * 上回る）で固定する。ロックの存在確認では代替できない（Cache::has は cache 接続、
     * ユニクロックは lock 接続にあり、別のデータベースである）。
     * 再投入の記録（retry_count と last_retried_at）は AttachedFile::retryProcessing() が
     * 持つ。上限の判定だけがここに残る。
     */
    private function retry(): void
    {
        $maxRetry = (int) config('ledgerleap.hang_monitor.max_retry', 3);

        // 再投入対象は stuck_processing と failed_unrecovered のみ。
        $candidates = collect()
            ->merge($this->allRows['stuck_processing'] ?? collect())
            ->merge($this->allRows['failed_unrecovered'] ?? collect())
            ->filter(function (AttachedFile $row) use ($maxRetry) {
                return (int) $row->retry_count < $maxRetry;
            });

        if ($candidates->isEmpty()) {
            $this->line('再投入対象はありませんでした。');

            return;
        }

        $retried = 0;
        foreach ($candidates as $row) {
            $tenant = Tenant::find($row->tenant_id);
            if (! $tenant) {
                continue;
            }

            tenancy()->initialize($tenant);

            $file = AttachedFile::query()->find($row->id);
            if (! $file) {
                tenancy()->end();

                continue;
            }

            try {
                $file->retryProcessing();
            } catch (\Throwable $e) {
                // 巻き戻し（retry_count / last_retried_at）は AttachedFile::retryProcessing() が
                // 自身で行うため、ここではログだけ出す。
                Log::error('[HangMonitor] Auto retry dispatch failed', [
                    'file_id' => $file->id,
                    'error' => $e->getMessage(),
                ]);
                tenancy()->end();

                continue;
            }

            activity()
                ->performedOn($file)
                ->withProperties([
                    'retry_count' => $file->retry_count,
                    'threshold_minutes' => $this->thresholdMinutes,
                ])
                ->log('attached_file_auto_retry');

            $this->line("  <fg=green>✓</> 再投入: ID {$file->id} (retry_count={$file->retry_count})");
            $retried++;

            tenancy()->end();
        }

        $this->line("再投入完了: {$retried}件");
        Log::info('[HangMonitor] Auto retry dispatched', ['count' => $retried]);
    }

    /**
     * @return array<int, string>
     */
    private function resolveCategories(): array
    {
        $requested = (array) $this->option('category');
        if ($requested === []) {
            return self::CATEGORIES;
        }

        return array_values(array_intersect($requested, self::CATEGORIES));
    }

    private function displayRows(Collection $rows): void
    {
        $headers = ['id', 'ledger_id', 'column_id', 'filename', 'status', 'last_progress', 'created_at', 'retry_count'];
        $tableRows = $rows->map(function (AttachedFile $row) {
            $candidates = array_filter([
                $row->last_retried_at,
                $row->tika_processed_at,
                $row->ocr_processed_at,
                $row->vlm_processed_at,
                $row->created_at,
            ]);
            $lastProgress = $candidates ? max($candidates) : null;

            return [
                $row->id,
                $row->ledger_id,
                $row->column_id,
                $row->filename,
                $row->status->value,
                optional($lastProgress)->format('Y-m-d H:i:s') ?? '-',
                optional($row->created_at)->format('Y-m-d H:i:s') ?? '-',
                (int) $row->retry_count,
            ];
        })->all();

        $this->table($headers, $tableRows);
    }

    /**
     * status_inconsistency カテゴリで検出したレコードの status を
     * finalized_source に対応する FINALIZED_BY_* に補正する。
     */
    private function fixStatusInconsistencies(Collection $rows): int
    {
        $fixed = 0;
        $target = [
            'tika' => AttachedFileStatus::FINALIZED_BY_TIKA,
            'ocr' => AttachedFileStatus::FINALIZED_BY_OCR,
            'vlm' => AttachedFileStatus::FINALIZED_BY_VLM,
        ];

        DB::transaction(function () use ($rows, $target, &$fixed) {
            foreach ($rows as $row) {
                $source = $row->finalized_source;
                if (! isset($target[$source])) {
                    continue;
                }
                $row->status = $target[$source];
                $row->save();
                $this->line("    <fg=green>✓</> ID {$row->id}: status → {$target[$source]->value} (source={$source})");
                $fixed++;
            }
        });

        return $fixed;
    }
}
