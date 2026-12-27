<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\WorkflowStatus;
use App\Http\Controllers\NotificationController;
use App\Models\AdminAnnouncement;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

#[CoversClass(NotificationController::class)]
class NotificationControllerTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected bool $tenancy = true;

    protected Tenant $tenant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->tenant = $this->getTenant();
        tenancy()->initialize($this->tenant);

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-04-28 12:00:00'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function test_index_returns_ok_for_global_route_and_renders_translation_headings(): void
    {
        $response = $this->get(route('notifications.index'));

        $response->assertOk();
        $response->assertSee(__('ledger.notifications'));
        $response->assertSee(__('ledger.workflow.tasks_tab'));
        $response->assertSee(__('ledger.activity.title'));
        $response->assertSee(__('ledger.no_notification'));
        $response->assertViewHas('activeTab', 'notifications');
    }

    #[Test]
    public function test_index_renders_admin_announcement_feed_for_published_items(): void
    {
        AdminAnnouncement::create([
            'title' => '運用通知A',
            'body' => '第一の告知です。',
            'level' => 'info',
            'status' => 'published',
            'priority' => 20,
            'scope' => 'current_tenant',
            'starts_at' => '2026-04-28 09:00:00',
            'ends_at' => '2026-04-28 18:00:00',
            'links' => [
                ['label' => '詳細', 'url' => '/announcements/a'],
            ],
        ]);

        AdminAnnouncement::create([
            'title' => '運用通知B',
            'body' => '第二の告知です。',
            'level' => 'warning',
            'status' => 'published',
            'priority' => 10,
            'scope' => 'all_tenants',
            'starts_at' => '2026-04-28 10:00:00',
            'ends_at' => '2026-04-28 20:00:00',
            'links' => [
                ['label' => '詳細', 'url' => '/announcements/b'],
            ],
        ]);

        AdminAnnouncement::create([
            'title' => '時間外通知',
            'body' => '公開期間外なので表示されないはずです。',
            'level' => 'info',
            'status' => 'published',
            'priority' => 50,
            'scope' => 'current_tenant',
            'starts_at' => '2026-04-28 23:00:00',
            'ends_at' => '2026-04-29 01:00:00',
        ]);

        AdminAnnouncement::create([
            'title' => '下書き通知',
            'body' => '表示されない下書きです。',
            'level' => 'critical',
            'status' => 'draft',
            'priority' => 30,
            'scope' => 'current_tenant',
        ]);

        $response = $this->get(route('notifications.index'));
        $html = $response->getContent();

        $response->assertOk();
        $response->assertViewHas('initialNotificationCount', 2);
        $response->assertViewHas('adminAnnouncements', fn (array $announcements) => count($announcements) === 2);
        $response->assertSee('data-admin-announcement-feed', false);
        $response->assertSee('data-admin-announcement-banner', false);
        $response->assertSee('運用通知A', false);
        $response->assertSee('運用通知B', false);
        $response->assertDontSee(__('ledger.no_notification'));
        $response->assertDontSee('時間外通知', false);
        $response->assertDontSee('下書き通知', false);
        $response->assertSee(__('ledger.notifications'));
        $response->assertSee(__('ledger.workflow.tasks_tab'));
    }

    #[Test]
    public function test_index_sets_active_tab_to_activity_when_tab_query_is_activity(): void
    {
        $response = $this->get(route('notifications.index', ['tab' => 'activity']));

        $response->assertOk();
        $response->assertViewHas('activeTab', 'activity');
    }

    // ================================================================
    // ADD-11a: AiActivityReviewList と4つ目のタブの撤去
    // ================================================================

    #[Test]
    public function test_index_renders_exactly_three_tabs_after_ai_activity_review_removal(): void
    {
        $response = $this->get(route('notifications.index'));

        $response->assertOk();
        $html = $response->getContent();

        // タスク／通知／履歴の3タブのみ（「AI操作の確認」タブは撤去済み）
        $this->assertSame(3, substr_count($html, 'role="tab"'));
        $response->assertDontSee(route('notifications.index', ['tab' => 'ai_activity']), false);
    }

    #[Test]
    public function test_index_does_not_render_ai_activity_review_component(): void
    {
        $response = $this->get(route('notifications.index', ['tab' => 'activity']));

        $response->assertOk();
        // 撤去済みコンポーネントの Livewire wire:id / view 名が描画に残っていないこと
        $response->assertDontSee('activity.ai-activity-review-list', false);
    }

    #[Test]
    public function test_index_defaults_active_tab_to_tasks_when_user_has_pending_counts(): void
    {
        $this->user->forceFill([
            'pending_inspection_count' => 2,
            'pending_approval_count' => 1,
        ])->save();

        $response = $this->get(route('notifications.index'));

        $response->assertOk();
        $response->assertViewHas('activeTab', 'tasks');
    }

    #[Test]
    public function test_index_renders_workflow_links_with_tenant_ids_on_global_route(): void
    {
        config(['ledgerleap.features.ledger_v2' => false]); // 旧の画面
        $folder = Folder::factory()->create([
            'tenant_id' => $this->tenant->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);

        $ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'folder_id' => $folder->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'workflow_enabled' => true,
        ]);

        $pendingLedger = Ledger::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $ledgerDefine->id,
            'status' => WorkflowStatus::PENDING_INSPECTION,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);
        $pendingDiff = LedgerDiff::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_id' => $pendingLedger->id,
            'ledger_define_id' => $ledgerDefine->id,
            'inspector_id' => $this->user->id,
            'status' => WorkflowStatus::PENDING_INSPECTION,
            'content' => [],
            'column_define' => [],
        ]);
        $pendingLedger->update(['latest_diff_id' => $pendingDiff->id]);

        $relatedLedger = Ledger::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $ledgerDefine->id,
            'status' => WorkflowStatus::PENDING_INSPECTION,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);
        $relatedDiff = LedgerDiff::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_id' => $relatedLedger->id,
            'ledger_define_id' => $ledgerDefine->id,
            'creator_id' => $this->user->id,
            'inspector_id' => null,
            'status' => WorkflowStatus::PENDING_INSPECTION,
            'content' => [],
            'column_define' => [],
        ]);
        $relatedLedger->update(['latest_diff_id' => $relatedDiff->id]);

        // pending_inspection_count は WorkflowService::incrementPendingTaskCount() 経由でのみ
        // 更新される（LedgerDiff::factory()->create() の直接生成では発火しない）ため、
        // activeTab を 'tasks' にするには明示的にカウンタを設定する必要がある。
        $this->user->forceFill(['pending_inspection_count' => 1])->save();

        $response = $this->get(route('notifications.index'));

        $response->assertOk();
        $response->assertSee(route('ledger.show', [
            'tenant' => $this->tenant->id,
            'ledgerId' => $pendingLedger->id,
        ]));
    }

    #[Test]
    public function workflow_pending_redirects_to_global_notifications_tasks_tab(): void
    {
        $response = $this->get(route('workflow.pending'));

        $response->assertRedirect(route('notifications.index', ['tab' => 'tasks']));
    }

    // ================================================================
    // NAV-15: ワークフロードロップダウンの type/tenant クエリ付与
    // ================================================================

    #[Test]
    public function workflow_nav_dropdown_links_include_type_and_tenant_query_params(): void
    {
        // daisyuiNavigation のワークフロー3項目は @if (tenant()) 配下のため、
        // tenancy が初期化されている（setUp で initialize 済み）状態でのみ描画される。
        $response = $this->get(route('notifications.index'));

        $response->assertOk();
        $response->assertSee(
            e(route('notifications.index', ['tab' => 'tasks', 'type' => 'approval', 'tenant' => $this->tenant->id])),
            false
        );
        $response->assertSee(
            e(route('notifications.index', ['tab' => 'tasks', 'type' => 'inspection', 'tenant' => $this->tenant->id])),
            false
        );
        $response->assertSee(
            e(route('notifications.index', ['tab' => 'tasks', 'type' => 'mine', 'tenant' => $this->tenant->id])),
            false
        );
    }

    // ================================================================
    // NAV-15: タスクタブの組織既定フィルタ
    // ================================================================

    /**
     * 指定テナントに割り当て済みの点検待ちタスク一式（Folder/LedgerDefine/Ledger/LedgerDiff）を作成する。
     * tenancy()->initialize($tenant) を呼び出した状態で使用すること。
     */
    private function createPendingInspectionTask(Tenant $tenant, string $ledgerTitle): Ledger
    {
        $folder = Folder::factory()->create([
            'tenant_id' => $tenant->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);
        $ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $tenant->id,
            'folder_id' => $folder->id,
            'title' => $ledgerTitle,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'workflow_enabled' => true,
        ]);
        $ledger = Ledger::factory()->create([
            'tenant_id' => $tenant->id,
            'ledger_define_id' => $ledgerDefine->id,
            'status' => WorkflowStatus::PENDING_INSPECTION,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);
        $diff = LedgerDiff::factory()->create([
            'tenant_id' => $tenant->id,
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $ledgerDefine->id,
            'inspector_id' => $this->user->id,
            'status' => WorkflowStatus::PENDING_INSPECTION,
            'content' => [],
            'column_define' => [],
        ]);
        $ledger->update(['latest_diff_id' => $diff->id]);

        return $ledger->fresh();
    }

    #[Test]
    public function tasks_tab_with_tenant_query_shows_only_current_tenant_tasks(): void
    {
        // テナントA: setUp で initialize 済みの共有テナントを利用
        $tenantA = $this->tenant;
        $ledgerA = $this->createPendingInspectionTask($tenantA, 'テナントAの台帳');

        // テナントB: 別テナントのタスクを用意（本来はテナントAの絞り込みで見えないはず）
        tenancy()->end();
        $tenantB = Tenant::factory()->create();
        tenancy()->initialize($tenantB);
        $ledgerB = $this->createPendingInspectionTask($tenantB, 'テナントBの台帳');
        tenancy()->end();

        // 実運用の /notifications は tenancy 未初期化のグローバルルートのため、その状態を再現する
        $response = $this->get(route('notifications.index', ['tab' => 'tasks', 'tenant' => $tenantA->id]));

        $response->assertOk();
        $response->assertSee('テナントAの台帳', false);
        $response->assertDontSee('テナントBの台帳', false);
        $response->assertSee(__('ledger.workflow.tenant_filter_active', ['tenant' => $tenantA->name ?? $tenantA->id]));
        $response->assertSee(__('ledger.workflow.tenant_filter_show_all'));
    }

    #[Test]
    public function tasks_tab_without_tenant_query_shows_all_tenants_tasks(): void
    {
        $tenantA = $this->tenant;
        $ledgerA = $this->createPendingInspectionTask($tenantA, 'テナントA全件表示台帳');

        tenancy()->end();
        $tenantB = Tenant::factory()->create();
        tenancy()->initialize($tenantB);
        $ledgerB = $this->createPendingInspectionTask($tenantB, 'テナントB全件表示台帳');
        tenancy()->end();

        $response = $this->get(route('notifications.index', ['tab' => 'tasks']));

        $response->assertOk();
        $response->assertSee('テナントA全件表示台帳', false);
        $response->assertSee('テナントB全件表示台帳', false);
        // 絞り込みバナーは表示されない
        $response->assertDontSee(__('ledger.workflow.tenant_filter_show_all'));
    }

    #[Test]
    public function tasks_tab_ignores_unknown_tenant_id_and_shows_all_tasks(): void
    {
        $tenantA = $this->tenant;
        $ledgerA = $this->createPendingInspectionTask($tenantA, 'テナント不明IDテスト台帳');
        tenancy()->end();

        $response = $this->get(route('notifications.index', ['tab' => 'tasks', 'tenant' => 'non-existent-tenant-id']));

        $response->assertOk();
        $response->assertSee('テナント不明IDテスト台帳', false);
        $response->assertDontSee(__('ledger.workflow.tenant_filter_show_all'));
    }

    #[Test]
    public function tasks_tab_accepts_type_query_param_without_error(): void
    {
        tenancy()->end();

        foreach (['approval', 'inspection', 'mine', 'bogus-type'] as $type) {
            $response = $this->get(route('notifications.index', ['tab' => 'tasks', 'type' => $type]));
            $response->assertOk();
        }
    }

    #[Test]
    public function notifications_tab_shows_global_scope_label(): void
    {
        config(['ledgerleap.features.ledger_v2' => false]); // 旧の画面
        $response = $this->get(route('notifications.index', ['tab' => 'notifications']));

        $response->assertOk();
        $response->assertSee(__('ledger.notification.global_scope_label'));
    }

    // ================================================================
    // NAV-16: 通知タブの組織既定フィルタ
    // ================================================================

    private function insertNotification(?string $tenantId, string $message): string
    {
        $id = (string) Str::uuid();
        \DB::table('notifications')->insert([
            'id' => $id,
            'type' => 'App\\Notifications\\GenericNotification',
            'notifiable_type' => User::class,
            'notifiable_id' => $this->user->id,
            'data' => json_encode(['payload' => ['event' => 'created', 'causer_name' => $message]]),
            'tenant_id' => $tenantId,
            'read_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    #[Test]
    public function notifications_tab_with_tenant_query_shows_tenant_filter_banner_and_filtered_count(): void
    {
        $tenantA = $this->tenant;
        $tenantB = Tenant::factory()->create();

        $this->insertNotification($tenantA->id, 'テナントA通知');
        $this->insertNotification($tenantB->id, 'テナントB通知');
        $this->insertNotification(null, 'グローバル通知');

        $response = $this->get(route('notifications.index', ['tab' => 'notifications', 'tenant' => $tenantA->id]));

        $response->assertOk();
        // テナントA分 + グローバル分の 2 件のみ（テナントBは除外）
        $response->assertViewHas('initialNotificationCount', 2);
        $response->assertSee(__('ledger.workflow.tenant_filter_active', ['tenant' => $tenantA->name ?? $tenantA->id]));
        $response->assertSee(__('ledger.workflow.tenant_filter_show_all'));
        $response->assertDontSee(__('ledger.notification.global_scope_label'));
    }

    #[Test]
    public function notifications_tab_without_tenant_query_counts_all_tenants(): void
    {
        $tenantA = $this->tenant;
        $tenantB = Tenant::factory()->create();

        $this->insertNotification($tenantA->id, 'テナントA通知');
        $this->insertNotification($tenantB->id, 'テナントB通知');

        $response = $this->get(route('notifications.index', ['tab' => 'notifications']));

        $response->assertOk();
        $response->assertViewHas('initialNotificationCount', 2);
        $response->assertDontSee(__('ledger.workflow.tenant_filter_show_all'));
    }
}
