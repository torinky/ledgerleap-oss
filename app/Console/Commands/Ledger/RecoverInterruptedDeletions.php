<?php

namespace App\Console\Commands\Ledger;

use App\Models\Ledger;
use App\Models\LedgerDeletion;
use App\Models\Tenant;
use App\Services\Ledger\ExportCacheService;
use App\Services\Ledger\LedgerArchiveService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 途中で止まった台帳レコードの削除を続きから完了させる（ADR 7、#493）。
 *
 * ledgers は Mroonga のストレージモードでトランザクションを持たないため、
 * LedgerArchiveService::archiveAndDelete() は途中で止まると未完了のアーカイブ行を残す。
 * LedgerTransferService::deletions() は最も小さい未完了の主キーの手前で止まるので、
 * 片付けないとそのテナントの削除は ETL へ届かなくなる。
 *
 * 削除のあとで同じ ID が CSV 取り込みで削除の後に版（ledger_diffs）ができた行は、
 * 本体を消さず完了だけ付ける（#498 S5）。
 *
 * 閾値より古い未完了行だけを対象にする。削除中の行を並走して触らないためであり、
 * 閾値は ArchiveLedgersForDefineJob のタイムアウト（3600 秒）に合わせる。
 *
 */
class RecoverInterruptedDeletions extends Command
{
    protected $signature = 'ledger:recover-interrupted-deletions
                            {--older-than=60 : 止まったとみなす経過時間（分）}
                            {--dry-run : 書き換えずに対象だけを表示する}';

    protected $description = '途中で止まった台帳レコードの削除（未完了のアーカイブ行）を続きから完了させる。';

    public function handle(LedgerArchiveService $archiveService, ExportCacheService $exportCacheService): int
    {
        $olderThan = (int) $this->option('older-than');

        if ($olderThan < 1) {
            $this->error('--older-than は 1 以上を指定してください。');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $threshold = now()->subMinutes($olderThan);
        $failed = 0;

        foreach (Tenant::all() as $tenant) {
            // テナント単位で例外を閉じ込め、1 テナントの障害で残りを止めない。
            try {
                $failed += $tenant->run(
                    fn () => $this->recoverTenant($tenant->id, $threshold, $dryRun, $archiveService, $exportCacheService)
                );
            } catch (Throwable $e) {
                $failed++;
                $this->error("テナント [{$tenant->id}] の処理に失敗しました: {$e->getMessage()}");
                Log::error('Interrupted ledger deletion recovery failed', [
                    'tenant_id' => $tenant->id,
                    'exception' => $e,
                ]);
            }
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * 1 テナント分の未完了行を片付け、失敗した件数を返す。
     */
    private function recoverTenant(
        string $tenantId,
        \DateTimeInterface $threshold,
        bool $dryRun,
        LedgerArchiveService $archiveService,
        ExportCacheService $exportCacheService,
    ): int {
        $stale = LedgerDeletion::query()
            ->whereNull('completed_at')
            ->where('deleted_at', '<', $threshold)
            ->orderBy('id')
            ->get(['id', 'tenant_id', 'ledger_id', 'ledger_define_id', 'deleted_reason', 'deleted_at']);

        if ($stale->isEmpty()) {
            return 0;
        }

        $this->info("テナント [{$tenantId}]: 止まった削除 {$stale->count()}件");

        if ($dryRun) {
            foreach ($stale as $deletion) {
                $keep = $archiveService->hasVersionAfterDeletion($deletion)
                    && Ledger::query()->whereKey($deletion->ledger_id)->exists();
                $action = $keep ? '残す（削除の後に版あり）' : '消す・完了させる';
                $this->line("  deletion_id={$deletion->id} ledger_id={$deletion->ledger_id} deleted_at={$deletion->deleted_at} → {$action}");
            }

            return 0;
        }

        $results = [];
        $failed = 0;
        $defineIds = [];

        foreach ($stale as $deletion) {
            try {
                // 取り出してから処理するまでに、利用者の削除し直しで完了した可能性がある。
                $current = LedgerDeletion::query()->whereKey($deletion->id)->whereNull('completed_at')->first();
                if (! $current) {
                    continue;
                }

                $results[$deletion->id] = $archiveService->recoverInterrupted($current);
                $defineIds[$deletion->ledger_define_id] = true;
            } catch (Throwable $e) {
                $failed++;
                $this->error("  deletion_id={$deletion->id} の処理に失敗しました: {$e->getMessage()}");
                Log::error('Interrupted ledger deletion recovery failed', [
                    'tenant_id' => $tenantId,
                    'deletion_id' => $deletion->id,
                    'ledger_id' => $deletion->ledger_id,
                    'exception' => $e,
                ]);
            }
        }

        // 出力ディレクトリ全体を走査するため、定義ごとに 1 回だけ呼ぶ。
        foreach (array_keys($defineIds) as $defineId) {
            $exportCacheService->clearByLedgerDefineId($defineId);
        }

        if ($results !== []) {
            // 止まった事実を運用者が後から追えるよう、片付けた行を残す。
            Log::warning('Recovered interrupted ledger deletions', [
                'tenant_id' => $tenantId,
                'results' => $results,
            ]);
            $this->info('  片付けた件数: '.count($results));

            $rewritten = array_keys(array_filter($results, fn ($r) => $r === 'rewritten'));
            if ($rewritten !== []) {
                $this->info('  削除の後に版ができていたため消さなかった件数: '.count($rewritten));
            }
        }

        return $failed;
    }
}
