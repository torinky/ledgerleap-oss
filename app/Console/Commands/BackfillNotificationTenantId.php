<?php

namespace App\Console\Commands;

use App\Models\Ledger;
use App\Models\LedgerDiff;
use Illuminate\Console\Command;
use Illuminate\Notifications\DatabaseNotification;

/**
 * NAV-16: notifications.tenant_id が未設定（null）の既存レコードへ、
 * data.payload.subject_type / subject_id から解決した tenant_id を補完する。
 *
 * GenericNotification 由来のレコードは data.payload.subject_type /
 * data.payload.subject_id から Ledger / LedgerDiff を解決し、その tenant_id を採用する。
 * WorkflowSummaryNotification などテナント横断の通知や、subject が既に削除済みで
 * 解決できないレコードは tenant_id を null のまま残す（グローバル扱い）。
 *
 * `notifications.tenant_id` を足すマイグレーションはカラム追加のみを行い、バックフィルは本コマンドとして切り出すことでテスト可能にしている。
 */
class BackfillNotificationTenantId extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'ledgerleap:backfill-notification-tenant-id';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Backfills notifications.tenant_id for existing rows using payload subject_type/subject_id.';

    /**
     * 解決可能な subject モデルクラスと、tenant_id 解決用のクエリスコープ。
     *
     * @var array<class-string>
     */
    private const RESOLVABLE_SUBJECT_TYPES = [
        Ledger::class,
        LedgerDiff::class,
    ];

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $updated = 0;
        $skipped = 0;

        DatabaseNotification::query()
            ->whereNull('tenant_id')
            ->orderBy('id')
            ->chunkById(200, function ($notifications) use (&$updated, &$skipped) {
                foreach ($notifications as $notification) {
                    $tenantId = $this->resolveTenantId($notification);

                    if ($tenantId !== null) {
                        $notification->forceFill(['tenant_id' => $tenantId])->save();
                        $updated++;
                    } else {
                        $skipped++;
                    }
                }
            });

        $this->info("Backfilled tenant_id for {$updated} notification(s). Left null (unresolved/global): {$skipped}.");

        return Command::SUCCESS;
    }

    /**
     * 1 件の DatabaseNotification から tenant_id を解決する。
     *
     * data.payload.subject_type / subject_id（GenericNotification 形式）が
     * Ledger / LedgerDiff を指している場合のみ解決を試みる。
     * それ以外（WorkflowSummaryNotification 等、subject 情報を持たない通知）や
     * subject が既に削除済みの場合は null を返す。
     */
    public function resolveTenantId(DatabaseNotification $notification): ?string
    {
        $payload = $notification->data['payload'] ?? null;

        if (! is_array($payload)) {
            return null;
        }

        $subjectType = $payload['subject_type'] ?? null;
        $subjectId = $payload['subject_id'] ?? null;

        if (! $subjectType || ! $subjectId || ! in_array($subjectType, self::RESOLVABLE_SUBJECT_TYPES, true)) {
            return null;
        }

        /** @var Ledger|LedgerDiff|null $subject */
        $subject = $subjectType::withoutTenancy()->find($subjectId);

        return $subject?->tenant_id;
    }
}
