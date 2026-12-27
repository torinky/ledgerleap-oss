<?php

namespace Tests\Feature\Console;

use App\Console\Commands\BackfillNotificationTenantId;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * NAV-16: notifications.tenant_id バックフィルコマンドのテスト。
 *
 * @see BackfillNotificationTenantId
 */
#[CoversClass(BackfillNotificationTenantId::class)]
class BackfillNotificationTenantIdCommandTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected bool $tenancy = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
    }

    private function insertLegacyNotification(array $payload, ?string $type = null): string
    {
        $id = (string) Str::uuid();

        \DB::table('notifications')->insert([
            'id' => $id,
            'type' => $type ?? 'App\\Notifications\\GenericNotification',
            'notifiable_type' => User::class,
            'notifiable_id' => User::factory()->create()->id,
            'data' => json_encode(['payload' => $payload]),
            'tenant_id' => null,
            'read_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    #[Test]
    public function it_backfills_tenant_id_from_ledger_subject(): void
    {
        $tenant = $this->getTenant();
        $folder = Folder::factory()->create(['tenant_id' => $tenant->id]);
        $ledgerDefine = LedgerDefine::factory()->create(['tenant_id' => $tenant->id, 'folder_id' => $folder->id]);
        $ledger = Ledger::factory()->create(['tenant_id' => $tenant->id, 'ledger_define_id' => $ledgerDefine->id, 'content' => []]);

        $notificationId = $this->insertLegacyNotification([
            'subject_type' => Ledger::class,
            'subject_id' => $ledger->id,
        ]);

        $exitCode = Artisan::call('ledgerleap:backfill-notification-tenant-id');
        $this->assertSame(0, $exitCode);

        $updated = DatabaseNotification::find($notificationId);
        $this->assertSame($tenant->id, $updated->tenant_id);
    }

    #[Test]
    public function it_backfills_tenant_id_from_ledger_diff_subject(): void
    {
        $tenant = $this->getTenant();
        $folder = Folder::factory()->create(['tenant_id' => $tenant->id]);
        $ledgerDefine = LedgerDefine::factory()->create(['tenant_id' => $tenant->id, 'folder_id' => $folder->id]);
        $ledger = Ledger::factory()->create(['tenant_id' => $tenant->id, 'ledger_define_id' => $ledgerDefine->id, 'content' => []]);
        $diff = LedgerDiff::factory()->create([
            'tenant_id' => $tenant->id,
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $ledgerDefine->id,
            'content' => [],
            'column_define' => [],
        ]);

        $notificationId = $this->insertLegacyNotification([
            'subject_type' => LedgerDiff::class,
            'subject_id' => $diff->id,
        ]);

        Artisan::call('ledgerleap:backfill-notification-tenant-id');

        $updated = DatabaseNotification::find($notificationId);
        $this->assertSame($tenant->id, $updated->tenant_id);
    }

    #[Test]
    public function it_leaves_tenant_id_null_for_workflow_summary_notification(): void
    {
        $notificationId = $this->insertLegacyNotification([
            'message' => 'サマリー通知',
        ], 'App\\Notifications\\WorkflowSummaryNotification');

        Artisan::call('ledgerleap:backfill-notification-tenant-id');

        $updated = DatabaseNotification::find($notificationId);
        $this->assertNull($updated->tenant_id);
    }

    #[Test]
    public function it_leaves_tenant_id_null_when_subject_no_longer_exists(): void
    {
        $notificationId = $this->insertLegacyNotification([
            'subject_type' => Ledger::class,
            'subject_id' => 999999999,
        ]);

        Artisan::call('ledgerleap:backfill-notification-tenant-id');

        $updated = DatabaseNotification::find($notificationId);
        $this->assertNull($updated->tenant_id);
    }

    #[Test]
    public function it_does_not_touch_notifications_that_already_have_tenant_id(): void
    {
        $tenant = $this->getTenant();
        $folder = Folder::factory()->create(['tenant_id' => $tenant->id]);
        $ledgerDefine = LedgerDefine::factory()->create(['tenant_id' => $tenant->id, 'folder_id' => $folder->id]);
        $ledger = Ledger::factory()->create(['tenant_id' => $tenant->id, 'ledger_define_id' => $ledgerDefine->id, 'content' => []]);

        $id = (string) Str::uuid();
        \DB::table('notifications')->insert([
            'id' => $id,
            'type' => 'App\\Notifications\\GenericNotification',
            'notifiable_type' => User::class,
            'notifiable_id' => User::factory()->create()->id,
            'data' => json_encode(['payload' => ['subject_type' => Ledger::class, 'subject_id' => $ledger->id]]),
            'tenant_id' => 'already-set-tenant',
            'read_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Artisan::call('ledgerleap:backfill-notification-tenant-id');

        $updated = DatabaseNotification::find($id);
        $this->assertSame('already-set-tenant', $updated->tenant_id);
    }
}
