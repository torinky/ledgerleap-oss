<?php

namespace Tests\Feature\Services;

use App\Enums\LedgerImportMode;
use App\Enums\LedgerImportStatus;
use App\Livewire\Notifications\NotificationList;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\LedgerImportRun;
use App\Models\User;
use App\Services\Ledger\LedgerImportNotifier;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * CSV 取り込みの完了・失敗を実行者へベルの通知で残す処理を検証する（#498 §3 スプリント 3b 設計 5）。
 *
 * 通知はテナントの境界を守る。実行者本人だけへ送り、リンクは一覧を開いてモーダルを
 * その取り込みの結果の段で開く（openImportRun クエリ）。
 */
#[CoversClass(LedgerImportNotifier::class)]
class LedgerImportNotifierTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    /** GenericNotification は ShouldQueue のため、実キュー（sync）で database チャンネルまで流す。 */
    protected bool $fakeQueue = false;

    protected User $user;

    protected LedgerDefine $ledgerDefine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $folder = Folder::create([
            'title' => 'Notifier Folder',
            'tenant_id' => $this->tenant->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);

        $this->ledgerDefine = LedgerDefine::factory()->create([
            'title' => 'Notifier Define',
            'folder_id' => $folder->id,
            'tenant_id' => $this->tenant->id,
        ]);
    }

    private function makeRun(LedgerImportStatus $status = LedgerImportStatus::COMPLETED): LedgerImportRun
    {
        return LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'user_id' => $this->user->id,
            'mode' => LedgerImportMode::OVERWRITE,
            'original_filename' => 'notify.csv',
            'stored_path' => 'imports/csv/dummy.csv',
            'status' => $status,
            'finished_at' => now(),
        ]);
    }

    #[Test]
    public function 完了の通知を実行者へテナント付きで残す(): void
    {
        $run = $this->makeRun();

        app(LedgerImportNotifier::class)->notifyCompleted($run);

        $row = DB::table('notifications')->where('notifiable_id', $this->user->id)->first();
        $this->assertNotNull($row, '実行者への通知が作られていない');
        $this->assertSame((string) $this->tenant->id, (string) $row->tenant_id);

        $payload = json_decode($row->data, true)['payload'];
        $this->assertSame('import_completed', $payload['notification_type_name']);
        $this->assertSame('App\\Models\\LedgerImportRun', $payload['subject_type']);
        $this->assertSame($run->id, $payload['subject_id']);
        $this->assertSame(__('ledger.import_toast.completed', ['name' => $this->ledgerDefine->title]), $payload['message']);
        $this->assertStringContainsString('openImportRun='.$run->id, $payload['link']);
    }

    #[Test]
    public function 失敗の通知を実行者へ残す(): void
    {
        $run = $this->makeRun(LedgerImportStatus::FAILED);

        app(LedgerImportNotifier::class)->notifyFailed($run);

        $row = DB::table('notifications')->where('notifiable_id', $this->user->id)->first();
        $this->assertNotNull($row);

        $payload = json_decode($row->data, true)['payload'];
        $this->assertSame('import_failed', $payload['notification_type_name']);
        $this->assertSame(__('ledger.import_toast.failed', ['name' => $this->ledgerDefine->title]), $payload['message']);
    }

    #[Test]
    public function 通知は実行者以外へは作らない(): void
    {
        $other = User::factory()->create();
        $run = $this->makeRun();

        app(LedgerImportNotifier::class)->notifyCompleted($run);

        $this->assertSame(0, DB::table('notifications')->where('notifiable_id', $other->id)->count());
    }

    #[Test]
    public function 台帳名のhtmlは通知で実体参照になる(): void
    {
        // ベルの一覧は message を HTML として描く。台帳定義名は管理者が設定できる。
        $this->ledgerDefine->update(['title' => '<b>危険</b>']);
        $run = $this->makeRun();

        app(LedgerImportNotifier::class)->notifyCompleted($run);

        $row = DB::table('notifications')->where('notifiable_id', $this->user->id)->first();
        $message = json_decode($row->data, true)['payload']['message'];
        $this->assertStringNotContainsString('<b>', $message);
        $this->assertStringContainsString('&lt;b&gt;', $message);
    }

    #[Test]
    public function 通知の文言はベル一覧にそのまま出る(): void
    {
        $run = $this->makeRun();

        app(LedgerImportNotifier::class)->notifyCompleted($run);

        Livewire::test(NotificationList::class)
            ->assertSee(__('ledger.import_toast.completed', ['name' => $this->ledgerDefine->title]));
    }

    #[Test]
    public function 添付待ちの片付けを実行者へ件数つきで知らせる(): void
    {
        $run = $this->makeRun();

        app(LedgerImportNotifier::class)->notifyAttachFilesCompleted($run, 3, 1);

        $row = DB::table('notifications')->where('notifiable_id', $this->user->id)->first();
        $this->assertNotNull($row, '実行者への通知が作られていない');
        $this->assertSame((string) $this->tenant->id, (string) $row->tenant_id);

        $payload = json_decode($row->data, true)['payload'];
        $this->assertSame('import_attach_completed', $payload['notification_type_name']);
        $this->assertSame($run->id, $payload['subject_id']);
        $this->assertSame(__('ledger.import_attach.notification', [
            'name' => $this->ledgerDefine->title,
            'id' => $run->id,
            'attached' => 3,
            'remaining' => 1,
        ]), $payload['message']);
        $this->assertStringContainsString('openImportRun='.$run->id, $payload['link']);
    }
}
