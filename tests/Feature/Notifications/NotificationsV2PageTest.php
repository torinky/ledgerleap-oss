<?php

namespace Tests\Feature\Notifications;

use App\Enums\FolderPermissionType;
use App\Enums\WorkflowStatus;
use App\Helpers\ActivityLogFormatter;
use App\Livewire\AttachedFile\FileInspector;
use App\Livewire\Notifications\NotificationList;
use App\Livewire\Notifications\V2\MyTasks;
use App\Livewire\Notifications\V2\OtherTasks;
use App\Livewire\Workflow\OtherRelatedTasksList;
use App\Models\AttachedFile;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Notifications\GenericNotification;
use App\Repositories\WorkflowTaskRepository;
use App\Services\TenantAccessService;
use App\Services\UserService;
use App\Services\Workflow\TaskList;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 通知とタスクの v2 の画面（G2-b2、#635）。ledger_v2 が ON のときだけ v2、OFF のときは旧のまま。
 * 自分の未処理タスクは、旧の一覧と同じ記録を返す。
 */
class NotificationsV2PageTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private User $inspector;

    private LedgerDefine $define;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();

        Permission::findOrCreate('view_ledgers', 'web');
        $role = Role::findOrCreate('wf-equiv', 'web');
        $role->givePermissionTo('view_ledgers');
        $this->inspector = User::factory()->create()->assignRole($role);

        $this->tenant->run(function () use ($role) {
            $folder = Folder::factory()->create();
            $this->define = LedgerDefine::factory()->create([
                'folder_id' => $folder->id,
                'column_define' => [['id' => 0, 'name' => 'DocID', 'type' => 'auto_number', 'order' => 1, 'options' => []]],
            ]);
            $this->define->forceFill(['workflow_enabled' => true])->save();
            foreach ([FolderPermissionType::READ, FolderPermissionType::INSPECT] as $permission) {
                RoleFolderPermission::create([
                    'role_id' => $role->id,
                    'folder_id' => $folder->id,
                    'permission' => $permission,
                    'modifier_id' => $this->inspector->id,
                ]);
            }
        });

        app(UserService::class)->flushAllUserPermissionsCache();
        app(TenantAccessService::class)->clearAllCache();
    }

    private function makePendingInspection(): Ledger
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => ['ABC-1'],
            'status' => WorkflowStatus::PENDING_INSPECTION,
        ]);
        $diff = LedgerDiff::factory()->create([
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $this->define->id,
            'inspector_id' => $this->inspector->id,
            'status' => WorkflowStatus::PENDING_INSPECTION,
            'content' => ['ABC-1'],
            'column_define' => $this->define->column_define,
        ]);
        $ledger->forceFill(['latest_diff_id' => $diff->id])->save();

        return $ledger;
    }

    private function pageHtml(array $query = []): string
    {
        return $this->actingAs($this->inspector)->get(route('notifications.index', ['tab' => 'tasks'] + $query))->assertOk()->getContent();
    }

    /** 自分の未処理タスクの記録 ID（表とカードで 2 回出るので、重複を除く）。 */
    private function listedIds(string $html): array
    {
        preg_match_all('/data-ll-record-id="(\d+)"/', $html, $matches);

        return collect($matches[1])->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
    }

    #[Test]
    public function the_v2_page_appears_only_when_the_flag_is_on(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $this->assertStringContainsString('data-m="通知: 見出し"', $this->pageHtml());
        $this->assertStringContainsString('id="ll-readpane"', $this->pageHtml());

        config(['ledgerleap.features.ledger_v2' => false]);
        $this->assertStringNotContainsString('data-m="通知: 見出し"', $this->pageHtml());
    }

    #[Test]
    public function the_v2_task_list_returns_the_same_records_as_the_old_pending_list(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);

        $ids = $this->tenant->run(fn () => collect([$this->makePendingInspection(), $this->makePendingInspection(), $this->makePendingInspection()])->pluck('id')->sort()->values()->all());
        $oldIds = $this->tenant->run(fn () => app(WorkflowTaskRepository::class)
            ->getPendingTasksForUser($this->inspector, 100, $this->tenant->id)
            ->getCollection()->pluck('id')->sort()->values()->all());

        $this->assertSame($ids, $oldIds);
        $this->assertSame($oldIds, $this->listedIds($this->pageHtml(['tenant' => $this->tenant->id])));
    }

    #[Test]
    public function the_type_filter_keeps_only_that_kind_of_task(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $inspection = $this->tenant->run(fn () => $this->makePendingInspection());

        $this->assertContains($inspection->id, $this->listedIds($this->pageHtml(['type' => 'inspection'])));
        $this->assertNotContains($inspection->id, $this->listedIds($this->pageHtml(['type' => 'approval'])));
    }

    #[Test]
    public function the_old_pending_url_keeps_the_tenant_and_type_when_it_redirects(): void
    {
        $response = $this->actingAs($this->inspector)->get(route('workflow.pending', ['tenant' => $this->tenant->id, 'type' => 'approval']));

        $response->assertStatus(301);
        $response->assertRedirect(route('notifications.index', ['tab' => 'tasks', 'tenant' => $this->tenant->id, 'type' => 'approval']));
    }

    #[Test]
    public function activity_and_notification_links_to_a_define_or_folder_go_to_the_new_list_only_when_the_flag_is_on(): void
    {
        $this->tenant->run(function () {
            $defineLink = fn () => ActivityLogFormatter::getSubjectDetailLink(['subject_type' => LedgerDefine::class, 'subject_id' => $this->define->id]);
            $folderLink = fn () => ActivityLogFormatter::getSubjectDetailLink(['subject_type' => Folder::class, 'subject_id' => $this->define->folder_id]);

            config(['ledgerleap.features.ledger_v2' => true]);
            $this->assertSame(route('ledgerV2.byDefine', ['tenant' => $this->tenant->id, 'defineId' => $this->define->id]), $defineLink());
            $this->assertSame(route('ledgerV2.byFolder', ['tenant' => $this->tenant->id, 'folderId' => $this->define->folder_id]), $folderLink());

            config(['ledgerleap.features.ledger_v2' => false]);
            $this->assertSame(route('ledgersByDefineId', ['tenant' => $this->tenant->id, 'defineId' => $this->define->id]), $defineLink());
            $this->assertSame(route('ledgersByFolderId', ['tenant' => $this->tenant->id, 'folderId' => $this->define->folder_id]), $folderLink());
        });
    }

    #[Test]
    public function the_settings_page_is_v2_only_when_the_flag_is_on(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $this->actingAs($this->inspector)->get(route('notifications.settings'))->assertOk()->assertSee('data-m="設定: 画面"', false);

        config(['ledgerleap.features.ledger_v2' => false]);
        $this->actingAs($this->inspector)->get(route('notifications.settings'))->assertOk()->assertDontSee('data-m="設定: 画面"', false);
    }

    #[Test]
    public function the_notifications_tab_opens_even_when_there_are_pending_tasks(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $this->tenant->run(fn () => $this->makePendingInspection());
        $this->inspector->forceFill(['pending_inspection_count' => 1])->save();

        // タブの指定が無いときは tasks、指定があれば従う（以前は notifications も tasks に替わった）。
        $this->actingAs($this->inspector)->get(route('notifications.index'))->assertOk()->assertSee('wire:id', false);
        $html = $this->actingAs($this->inspector)->get(route('notifications.index', ['tab' => 'notifications']))->assertOk()->getContent();
        $this->assertStringContainsString('aria-selected="true"', $html);
        $this->assertStringNotContainsString('data-m="通知: 未処理タスク"', $html);
    }

    #[Test]
    public function a_notification_whose_type_has_an_undefined_route_name_still_renders(): void
    {
        // 通知の種類のルート名（folder.index、ledgerDefine.show）は、ルートに定義が無い（#607）。表示で解決しようとして落ちない。
        foreach (['folder.index', 'ledgerDefine.show'] as $route) {
            $this->inspector->notifications()->create([
                'id' => (string) Str::uuid(),
                'type' => GenericNotification::class,
                'data' => ['payload' => ['route' => $route, 'message' => 'ルート名 '.$route.' の通知', 'link' => null]],
            ]);
        }

        Livewire::actingAs($this->inspector)
            ->test(NotificationList::class, ['v2' => true])
            ->assertOk()
            ->assertSee('ルート名 folder.index の通知')
            ->assertSee('ルート名 ledgerDefine.show の通知');
    }

    #[Test]
    public function the_v2_other_tasks_list_returns_the_same_tasks_as_the_old_one(): void
    {
        // 自分が申請して他の人の担当で止まっている記録。旧の一覧と v2 の一覧が、同じ記録を同じ順で持つ。
        $this->tenant->run(function () {
            $other = User::factory()->create();
            foreach ([1, 2] as $unused) {
                $ledger = $this->makePendingInspection();
                $ledger->forceFill(['creator_id' => $this->inspector->id])->save();
                $ledger->latestDiff->forceFill(['inspector_id' => $other->id])->save();
            }

            $old = Livewire::actingAs($this->inspector)->test(OtherRelatedTasksList::class);
            $new = Livewire::actingAs($this->inspector)->test(OtherTasks::class);

            $oldIds = $old->get('tasksData')->pluck('ledger_id')->all();
            $newIds = $new->get('tasksData')->pluck('ledger_id')->all();

            $this->assertNotEmpty($oldIds);
            $this->assertSame($oldIds, $newIds);
        });
    }

    /** 自分の番 1 件、引き受けられる 2 件、自分の申請 1 件を作る。 */
    private function makeOneOfEachKind(): array
    {
        return $this->tenant->run(function () {
            $other = User::factory()->create();
            $assign = function (?int $creator = null) use ($other) {
                $ledger = $this->makePendingInspection();
                $ledger->forceFill(['creator_id' => $creator ?? $other->id])->save();
                $ledger->latestDiff->forceFill(['inspector_id' => $other->id])->save();

                return $ledger->id;
            };

            return ['turn' => [$this->makePendingInspection()->id], 'claimable' => [$assign(), $assign()], 'mine' => [$assign($this->inspector->id)]];
        });
    }

    #[Test]
    public function the_tab_and_filter_counts_equal_the_listed_records(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $ids = $this->makeOneOfEachKind();

        $html = $this->pageHtml();
        $this->assertEqualsCanonicalizing(array_merge(...array_values($ids)), $this->listedIds($html));
        $this->assertMatchesRegularExpression('/data-ll-task-total>4</', $html);

        foreach (['all' => null, 'inspection' => 'inspection', 'approval' => 'approval', 'mine' => 'mine'] as $key => $type) {
            preg_match('/data-ll-task-filter="'.$key.'">.*?>(\d+)<\/span>/s', $html, $m);
            $this->assertSame(count($this->listedIds($this->pageHtml(array_filter(['type' => $type])))), (int) $m[1], $key);
        }
    }

    #[Test]
    public function each_kind_has_its_own_section_and_main_action(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $empty = $this->pageHtml();
        $this->assertStringContainsString(__('ledger.workflow.tasks_turn_none'), $empty);
        $this->assertStringNotContainsString(__('ledger.workflow.tasks_claimable_title'), $empty);

        $this->makeOneOfEachKind();
        $html = $this->pageHtml();
        $this->assertSame(1, substr_count($html, "action: 'request_approval'"));
        $this->assertSame(1, substr_count($html, "action: 'return'"));
        $this->assertSame(2, substr_count($html, "action: 'claim'"));
        // 行を開く先は、その台帳のスペースの本文の口
        $this->assertStringContainsString(route('ledgerV2.recordBodies', ['tenant' => $this->tenant->id]), $html);
    }

    #[Test]
    public function the_age_sort_applies_to_every_section(): void
    {
        foreach ([MyTasks::class => 'direction', OtherTasks::class => 'sortDirection'] as $component => $property) {
            Livewire::actingAs($this->inspector)->test($component)->assertSet($property, 'desc')
                ->dispatch('tasks-sort', direction: 'asc')->assertSet($property, 'asc');
        }
    }

    /** 必須の点検ロールを 2 つ付け、1 つを済みにする。 */
    private function requireTwoInspectorRoles(Ledger $ledger): void
    {
        [$done, $pending] = [Role::findOrCreate('品質保証', 'web'), Role::findOrCreate('製造', 'web')];
        $this->define->folder->requiredInspectorRoles()->syncWithPivotValues([$done->id, $pending->id], ['type' => 'inspector']);
        $ledger->latestDiff->forceFill(['completed_inspector_role_ids' => [$done->id]])->save();
    }

    #[Test]
    public function task_rows_show_how_many_required_roles_are_done(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $label = '必須ロールの点検: 2件中1件が完了（まだのロール: 製造）';
        $other = $this->tenant->run(function () {
            $this->requireTwoInspectorRoles($this->makePendingInspection());
            $other = User::factory()->create();
            $claimable = $this->makePendingInspection();
            $claimable->latestDiff->forceFill(['inspector_id' => $other->id])->save();
            $this->requireTwoInspectorRoles($claimable);

            return $other;
        });
        $this->assertNotSame($this->inspector->id, $other->id);

        // 自分の未処理タスクと、引き受けられるタスクの両方に出る。
        foreach ([MyTasks::class, OtherTasks::class] as $component) {
            Livewire::actingAs($this->inspector)->test($component)->assertSee('1/2')->assertSee($label);
        }
    }

    #[Test]
    public function task_rows_show_no_progress_when_no_role_is_required(): void
    {
        $this->tenant->run(fn () => $this->makePendingInspection());

        Livewire::actingAs($this->inspector)->test(MyTasks::class)
            ->assertSeeHtml('data-ll-record-id')->assertDontSeeHtml('通知: 必須ロールの進み具合');
    }

    #[Test]
    public function the_progress_does_not_add_queries_per_row(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::actingAs($this->inspector)->test(MyTasks::class)->assertSee('1/2');
            DB::disableQueryLog();

            return collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'folder_required_roles') || str_contains($q['query'], '`folders`'))->count();
        };

        $this->tenant->run(fn () => $this->requireTwoInspectorRoles($this->makePendingInspection()));
        $count(); // 1 回目は権限のキャッシュを作る分が多い
        $one = $count();
        $this->tenant->run(fn () => collect(range(1, 3))->each(fn () => $this->requireTwoInspectorRoles($this->makePendingInspection())));

        $this->assertSame($one, $count());
    }

    #[Test]
    public function every_tab_is_on_the_page_and_the_unopened_ones_show_a_skeleton_until_loaded(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $html = $this->actingAs($this->inspector)->get(route('notifications.index', ['tab' => 'notifications']))->assertOk()->getContent();

        foreach (['tasks', 'notifications', 'activity'] as $tab) {
            $this->assertStringContainsString('data-ll-notify-panel="'.$tab.'"', $html);
        }
        $this->assertStringContainsString('data-ll-tab-skeleton', $html);
        $this->assertStringContainsString('data-m="通知: 通知の一覧"', $html);
    }

    #[Test]
    public function a_task_row_shows_its_contents_only_to_people_who_can_read_the_ledger(): void
    {
        $ledger = $this->makePendingInspection();
        $ledger->load('define');
        $list = fn () => app(TaskList::class);
        $row = new \ReflectionMethod(TaskList::class, 'row');

        $this->tenant->run(function () use ($ledger, $list, $row) {
            $ledger->define->column_define = [
                ['id' => 0, 'name' => 'DocID', 'type' => 'auto_number', 'order' => 1, 'options' => []],
                ['id' => 1, 'name' => '金額', 'type' => 'number', 'order' => 2, 'options' => ['unit' => '円']],
            ];
            $ledger->content = [0 => 'EXP-1', 1 => '1033'];

            $this->assertContains(['column' => '金額', 'value' => '1033円'], $row->invoke($list(), $ledger, 'inspection', true)['summary']);
            $this->assertSame([], $row->invoke($list(), $ledger, 'inspection', false)['summary']);
        });
    }

    #[Test]
    public function the_page_opens_the_attachment_preview_outside_a_space(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $ledger = $this->makePendingInspection();
        $file = AttachedFile::factory()->create(['ledger_id' => $ledger->id, 'tenant_id' => $this->tenant->id, 'filename' => 'preview-me.txt', 'mime' => 'text/plain']);
        tenancy()->end();

        $this->actingAs($this->inspector)->get(route('notifications.index', ['tab' => 'tasks']))
            ->assertOk()
            ->assertSeeLivewire(FileInspector::class);

        Livewire::actingAs($this->inspector)->test(FileInspector::class)
            ->dispatch('open-file-inspector', ['id' => $file->id])
            ->assertSet('drawerOpen', true)
            ->assertSet('fileId', $file->id)
            ->assertSee('/'.$this->tenant->id.'/', false);

        // 読めない人には開かない。スペースの外の画面でも、権限は記録で決まる。
        Livewire::actingAs(User::factory()->create())->test(FileInspector::class)
            ->dispatch('open-file-inspector', ['id' => $file->id])
            ->assertSet('drawerOpen', false)
            ->assertSet('file', null);
    }
}
