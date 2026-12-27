<?php

namespace App\Console\Commands\Bi;

use App\Models\CustomActivity;
use App\Models\Ledger;
use App\Models\Tenant;
use App\Services\Bi\ActivityTransferLogBuilder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * IMP-06b 設計書 §8.7 段階 5: 過去分を流し込む。
 *
 * activity_transfer チャンネルはこのコマンド導入以降の行しか持たないため、
 * 導入前に溜まっていた activity_log を一度だけ書き出す。
 * テナントごとに tenancy を初期化して subject / define などのテナントスコープ付き
 * リレーションを正しく解決してから、既存の created フックと同じ
 * ActivityTransferLogBuilder でフラットな行を組み立てる。
 *
 */
class BackfillActivityLogTransfer extends Command
{
    protected $signature = 'bi:backfill-activity-log-transfer {--chunk=200 : 1 回に処理する件数}';

    protected $description = 'IMP-06b: 導入前の activity_log を一度だけ activity_transfer チャンネルへ書き出す。';

    public function handle(ActivityTransferLogBuilder $builder): int
    {
        $chunkSize = (int) $this->option('chunk');
        $tenants = Tenant::all();
        $this->info("Found {$tenants->count()} tenant(s).");

        $totalWritten = 0;
        $totalFailed = 0;

        foreach ($tenants as $tenant) {
            $tenantWritten = 0;
            $tenantFailed = 0;

            // tenancy()->initialize() 自体（テナントDBへの接続切り替え）も含めて
            // テナント単位で例外を閉じ込める。chunkById() だけを保護すると、
            // initialize() 側の障害（DB接続断など）でループ全体が異常終了し、
            // 未処理テナントが残ったまま tenancy()->end() も呼ばれない。
            // 書き出し済みテナントの再実行=重複書き込みという運用手順を避けるため、
            // テナント単位で打ち切って次のテナントへ進む。重複行は
            // bi:check-activity-log-transfer-gap の突き合わせを恒常的に狂わせるため、
            // 単なる耐障害性ではなくこの検知の前提維持でもある。
            try {
                tenancy()->initialize($tenant);

                CustomActivity::query()
                    ->with(['causer', 'subject' => fn ($morphTo) => $morphTo->morphWith([
                        Ledger::class => ['define'],
                    ])])
                    ->orderBy('id')
                    ->chunkById($chunkSize, function ($activities) use ($builder, &$tenantWritten, &$tenantFailed) {
                        $this->writeActivities($builder, $activities, $tenantWritten, $tenantFailed);
                    });

                $this->info("Tenant {$tenant->id}: wrote {$tenantWritten}, failed {$tenantFailed}.");
            } catch (Throwable $e) {
                $tenantFailed++;
                $this->error("Tenant {$tenant->id}: aborted - {$e->getMessage()}");
                Log::error('IMP-06b: backfill aborted for tenant', [
                    'tenant_id' => $tenant->id,
                    'exception' => $e->getMessage(),
                ]);
            } finally {
                $totalWritten += $tenantWritten;
                $totalFailed += $tenantFailed;
                tenancy()->end();
            }
        }

        // テナントの外にある行（tenant_id が NULL、または存在しないテナントを指す）。
        // 権限、ロール、組織など、テナントに属さないモデルの記録がここに入る。
        // 通常の転送（created フック）はこれらも書くため、ここで書かないと、バックフィル後に
        // bi:check-activity-log-transfer-gap が「欠け」を報告する（あちらは全行を数える）。
        // テナントの初期化は終えているので、テナントのスコープは効かない。テナント内の行と
        // 二重にならないよう、上のループで書いた行は条件で外す。
        [$outsideWritten, $outsideFailed] = $this->backfillOutsideTenants($builder, $tenants->modelKeys(), $chunkSize);
        $totalWritten += $outsideWritten;
        $totalFailed += $outsideFailed;

        $this->info("Outside tenants: wrote {$outsideWritten}, failed {$outsideFailed}.");
        $this->info("Done. Total wrote {$totalWritten}, failed {$totalFailed}.");

        return $totalFailed === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @param  array<int, int|string>  $tenantIds
     * @return array{0: int, 1: int} [書いた件数, 失敗した件数]
     */
    private function backfillOutsideTenants(ActivityTransferLogBuilder $builder, array $tenantIds, int $chunkSize): array
    {
        $written = 0;
        $failed = 0;

        try {
            CustomActivity::withoutTenancy()
                ->where(fn ($query) => $query->whereNull('tenant_id')->orWhereNotIn('tenant_id', $tenantIds))
                ->with(['causer', 'subject' => fn ($morphTo) => $morphTo->morphWith([
                    Ledger::class => ['define'],
                ])])
                ->orderBy('id')
                ->chunkById($chunkSize, function ($activities) use ($builder, &$written, &$failed) {
                    $this->writeActivities($builder, $activities, $written, $failed);
                });
        } catch (Throwable $e) {
            $failed++;
            $this->error("Outside tenants: aborted - {$e->getMessage()}");
            Log::error('IMP-06b: backfill aborted for rows outside tenants', [
                'exception' => $e->getMessage(),
            ]);
        }

        return [$written, $failed];
    }

    /**
     * 1 チャンク分を書き出す。1 行の失敗は数えて次へ進む。
     *
     * @param  iterable<int, CustomActivity>  $activities
     */
    private function writeActivities(ActivityTransferLogBuilder $builder, iterable $activities, int &$written, int &$failed): void
    {
        foreach ($activities as $activity) {
            try {
                $payload = $builder->build($activity);
                Log::channel('activity_transfer')->info('activity_transfer', $payload);
                $written++;
            } catch (Throwable $e) {
                $failed++;
                Log::error('IMP-06b: backfill write failed', [
                    'activity_id' => $activity->id,
                    'tenant_id' => $activity->tenant_id,
                    'exception' => $e->getMessage(),
                ]);
            }
        }
    }
}
