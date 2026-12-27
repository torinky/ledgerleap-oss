<?php

namespace Tests\Feature\Notifications;

use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\NotificationType;
use App\Models\User;
use App\Notifications\Channels\TenantAwareDatabaseChannel;
use App\Notifications\GenericNotification;
use App\Notifications\WorkflowSummaryNotification;
use Illuminate\Notifications\DatabaseNotification;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * NAV-16: TenantAwareDatabaseChannel が実際の Notification::send() 経路で
 * notifications.tenant_id を書き込むことを、Notification::fake() を使わずに検証する。
 *
 * @see TenantAwareDatabaseChannel
 */
#[CoversClass(TenantAwareDatabaseChannel::class)]
class TenantAwareDatabaseChannelTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected bool $tenancy = true;

    /**
     * GenericNotification/WorkflowSummaryNotification は ShouldQueue のため、
     * 既定の Queue::fake()（$fakeQueue = true）だとジョブが実行されず notifications
     * テーブルへの実書き込みを検証できない。QUEUE_CONNECTION=sync（.env.testing）を
     * 使い、実際に TenantAwareDatabaseChannel を通したい本テストのみ無効化する。
     */
    protected bool $fakeQueue = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
    }

    #[Test]
    public function generic_notification_writes_tenant_id_column_on_real_send(): void
    {
        $folder = Folder::factory()->create();
        $ledgerDefine = LedgerDefine::factory()->create(['folder_id' => $folder->id]);
        $ledger = Ledger::factory()->create(['ledger_define_id' => $ledgerDefine->id, 'content' => []]);
        $notificationType = NotificationType::create([
            'name' => 'approved',
            'model' => Ledger::class,
            'event' => 'approved',
        ]);
        $user = User::factory()->create();

        $user->notify(new GenericNotification($notificationType->id, $ledger));

        $stored = DatabaseNotification::where('notifiable_id', $user->id)
            ->where('notifiable_type', User::class)
            ->firstOrFail();

        $this->assertSame($ledger->tenant_id, $stored->tenant_id);
        $this->assertNotNull($stored->tenant_id);
    }

    #[Test]
    public function workflow_summary_notification_writes_null_tenant_id_column_on_real_send(): void
    {
        $user = User::factory()->create();

        $user->notify(new WorkflowSummaryNotification(1, 1));

        $stored = DatabaseNotification::where('notifiable_id', $user->id)
            ->where('notifiable_type', User::class)
            ->firstOrFail();

        $this->assertNull($stored->tenant_id);
    }
}
