<?php

namespace Tests\Feature\Livewire\Portal\V2;

use App\Enums\FolderPermissionType;
use App\Enums\WorkflowStatus;
use App\Livewire\Ledger\V2\ViewSettingsMenu;
use App\Livewire\MyPortal;
use App\Livewire\Notifications\Settings as NotificationSettings;
use App\Livewire\Portal\V2\AccessDialog;
use App\Livewire\Portal\V2\ContinueFrom;
use App\Livewire\Portal\V2\FavoriteFolders;
use App\Livewire\Portal\V2\FolderSearch;
use App\Livewire\Portal\V2\Intro;
use App\Livewire\Portal\V2\RolesLines;
use App\Livewire\Portal\V2\TeamWork;
use App\Livewire\Portal\V2\WaitingTasks;
use App\Livewire\Workflow\OtherRelatedTasksList;
use App\Models\FavoriteFolder;
use App\Models\Folder;
use App\Models\FolderViewHistory;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\LedgerImportRun;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\FavoriteFolderService;
use App\Services\Ledger\LedgerListPreferences;
use App\Services\PortalIntroProgress;
use App\Services\UserService;
use App\Services\WorkflowService;
use App\Support\LedgerListUrl;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * G3-b マイポータル v2 の部品試験（#639 / R6）。
 *
 * 各部分は #633 のデータ供給をそのまま読み、旧画面の権限の絞りを保つ。
 * ここで確かめるのは 4 点。待ちの 3 種類、取り込みの除外、権限の絞り、件数の数え方。
 */
class PortalV2Test extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected bool $tenancy = false;

    protected Tenant $tenant;

    private User $user;

    private Folder $rootFolder;

    private LedgerDefine $define;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->tenant = $this->getTenant();
        tenancy()->initialize($this->tenant);

        $this->user = User::factory()->create([
            'pending_inspection_count' => 0,
            'pending_approval_count' => 0,
        ]);

        $this->tenant->run(function () {
            $this->rootFolder = Folder::factory()->create([
                'title' => '営業',
                'parent_id' => null,
                'creator_id' => $this->user->id,
                'modifier_id' => $this->user->id,
            ]);

            $this->define = LedgerDefine::factory()->create([
                'folder_id' => $this->rootFolder->id,
                'title' => '見積',
                // 差し戻しはワークフローのある台帳でだけ起きる（ReturnReason が見る）。
                'workflow_enabled' => true,
                'creator_id' => $this->user->id,
                'modifier_id' => $this->user->id,
            ]);

            Folder::fixTree();
        });

        $this->grantFolderPermission(FolderPermissionType::READ);
        $this->actingAs($this->user);

        // 各部品は #[Lazy] で後から描く。試験では初回の描画で中身を確かめる。
        Livewire::withoutLazyLoading();
    }

    private function grantFolderPermission(FolderPermissionType $permission): void
    {
        $role = Role::create(['name' => 'portal-role-'.Str::random(6)]);
        $this->user->assignRole($role);

        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $this->rootFolder->id,
            'permission' => $permission,
            'modifier_id' => $this->user->id,
        ]);
    }

    private function makeLedger(WorkflowStatus $status, array $diff = [], array $overrides = []): Ledger
    {
        $ledger = Ledger::factory()->create(array_merge([
            'ledger_define_id' => $this->define->id,
            'tenant_id' => $this->tenant->id,
            'status' => $status,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ], $overrides));

        $diff = LedgerDiff::factory()->create(array_merge([
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $this->define->id,
            'creator_id' => $this->user->id,
            'inspector_id' => null,
            'approver_id' => null,
            'status' => $status,
        ], $diff));

        // latestDiff は latest_diff_id をたどる。実際の書き込み経路と同じ形にする。
        // 更新日時を保つため、モデルを通さず列だけを書き換える（滞留の試験で使う）。
        DB::table('ledgers')->where('id', $ledger->id)->update(['latest_diff_id' => $diff->id]);

        return $ledger->fresh();
    }

    #[Test]
    public function the_flag_switches_the_shell_to_the_v2_portal(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);

        Livewire::test(MyPortal::class)
            ->assertStatus(200)
            ->assertSeeHtml('data-m="ポータル: 画面"')
            ->assertSee(__('ledger.portal_v2.columns.today'))
            ->assertDontSeeHtml('data-my-portal-notifications-card');
    }

    #[Test]
    public function the_old_portal_stays_when_the_flag_is_off(): void
    {
        config(['ledgerleap.features.ledger_v2' => false]);

        Livewire::test(MyPortal::class)
            ->assertStatus(200)
            ->assertSeeHtml('data-my-portal-notifications-card');
    }

    #[Test]
    public function waiting_tasks_shows_one_row_per_kind(): void
    {
        $this->makeLedger(WorkflowStatus::PENDING_INSPECTION, ['inspector_id' => $this->user->id]);
        $this->makeLedger(WorkflowStatus::PENDING_APPROVAL, ['approver_id' => $this->user->id]);
        $returned = $this->makeLedger(WorkflowStatus::DRAFT, [
            'returned_at' => now()->subDay(),
            'comments' => '金額の根拠を足してください',
        ]);

        $component = Livewire::test(WaitingTasks::class);

        $rows = collect($component->get('rows'));

        $this->assertCount(3, $rows);
        $this->assertSame(
            [__('ledger.status_chip.returned')],
            $rows->where('ledger_id', $returned->id)->pluck('status_label')->values()->all()
        );
        $this->assertSame(
            '金額の根拠を足してください',
            $rows->where('ledger_id', $returned->id)->first()['reason']
        );
        $this->assertNotNull($rows->where('ledger_id', $returned->id)->first()['edit_url']);
    }

    #[Test]
    public function waiting_tasks_names_the_newest_task_of_each_kind_the_top_bar_counts(): void
    {
        // 待っている作業と上部バーの件数は、同じ問い合わせ（WorkflowTaskRepository）で数える（#646 の同値テスト）。
        // 件数が 1 以上の種類にだけ行があり、行はその種類の更新の新しい 1 件である。
        // 差し戻しはタスクではないので上部バーの件数に入らないが、待っている作業には行が出る。
        $older = $this->makeLedger(WorkflowStatus::PENDING_INSPECTION, ['inspector_id' => $this->user->id]);
        $newer = $this->makeLedger(WorkflowStatus::PENDING_INSPECTION, ['inspector_id' => $this->user->id]);
        DB::table('ledgers')->where('id', $older->id)->update(['updated_at' => now()->subDays(3)->format('Y-m-d H:i:s')]);
        $approval = $this->makeLedger(WorkflowStatus::PENDING_APPROVAL, ['approver_id' => $this->user->id]);
        $returned = $this->makeLedger(WorkflowStatus::DRAFT, ['returned_at' => now()->subDay(), 'comments' => '直してください']);

        $counts = app(WorkflowService::class)->getPendingTaskCountsForUser($this->user, $this->tenant->id);
        $rows = collect(Livewire::test(WaitingTasks::class)->get('rows'));

        $this->assertSame(['inspection' => 2, 'approval' => 1], $counts);
        $this->assertSame([$newer->id, $approval->id, $returned->id], $rows->pluck('ledger_id')->all());
    }

    #[Test]
    public function waiting_tasks_has_no_row_for_a_kind_the_top_bar_counts_as_zero(): void
    {
        $this->makeLedger(WorkflowStatus::PENDING_INSPECTION, ['inspector_id' => $this->user->id]);

        $counts = app(WorkflowService::class)->getPendingTaskCountsForUser($this->user, $this->tenant->id);
        $rows = collect(Livewire::test(WaitingTasks::class)->get('rows'));

        $this->assertSame(0, $counts['approval']);
        $this->assertCount(1, $rows);
        $this->assertSame([WorkflowStatus::PENDING_INSPECTION->label()], $rows->pluck('status_label')->all());
    }

    #[Test]
    public function waiting_and_work_rows_open_the_v2_detail_and_an_import_row_opens_its_ledger_list(): void
    {
        // 行の押した先は詳細（ON なら v2 の画面）。取り込みの行はタスクのタブでなく、取り込んだ台帳の一覧（#646）。
        config(['ledgerleap.features.ledger_v2' => true]);
        $this->grantFolderPermission(FolderPermissionType::READ);
        $this->user->givePermissionTo(Permission::findOrCreate('view_ledgers', 'web'));
        $this->makeLedger(WorkflowStatus::PENDING_INSPECTION, ['inspector_id' => $this->user->id]);
        $this->makeLedger(WorkflowStatus::DRAFT, ['comments' => null]);
        $import = LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->define->id,
            'user_id' => $this->user->id,
            'mode' => 'create',
            'original_filename' => 'meisai.csv',
            'stored_path' => 'imports/meisai.csv',
            'status' => 'completed',
            'finished_at' => now(),
        ]);
        $this->makeLedger(WorkflowStatus::DRAFT, ['ledger_import_id' => $import->id, 'comments' => null]);

        $waiting = Livewire::test(WaitingTasks::class)->get('rows')[0];
        $continue = Livewire::withoutLazyLoading()->test(ContinueFrom::class);
        $work = $continue->get('workRows')[0];
        $imports = $continue->get('importRows');

        $this->actingAs($this->user)->get($waiting['url'])->assertOk()->assertViewIs('ledger.v2.show');
        $this->actingAs($this->user)->get($work['url'])->assertOk()->assertViewIs('ledger.v2.show');
        $this->assertSame(LedgerListUrl::byDefine($this->define->id, $this->tenant->id), $imports[0]['url']);
        $this->actingAs($this->user)->get($imports[0]['url'])->assertOk();
    }

    #[Test]
    public function an_import_row_without_its_run_opens_the_ledger_entry(): void
    {
        // 取り込みの記録（ledger_import_runs）が消えていても、行は台帳の入口へ送る（タスクのタブへは戻さない）。
        config(['ledgerleap.features.ledger_v2' => true]);
        $this->makeLedger(WorkflowStatus::DRAFT, ['ledger_import_id' => 999999, 'comments' => null]);

        $imports = Livewire::withoutLazyLoading()->test(ContinueFrom::class)->get('importRows');

        $this->assertSame(LedgerListUrl::defineEntry($this->tenant->id), $imports[0]['url']);
    }

    #[Test]
    public function waiting_tasks_is_empty_for_a_user_with_no_task(): void
    {
        Livewire::test(WaitingTasks::class)->assertSet('rows', []);
    }

    #[Test]
    public function waiting_tasks_shows_only_the_kinds_the_user_has_permission_for(): void
    {
        // 閲覧だけの人には、欄ごと出さない。
        $reader = Livewire::test(WaitingTasks::class)->assertSet('counts', []);
        $this->assertMatchesRegularExpression('/^\s*<div\b[^>]*\shidden[\s>=]/', $reader->html());

        // 点検までの人には、承認待ちの枠を出さない。
        $this->grantFolderPermission(FolderPermissionType::INSPECT);
        Livewire::withoutLazyLoading()->test(WaitingTasks::class)
            ->assertSet('counts', ['inspection' => 0, 'returned' => 0])
            ->assertSee(__('ledger.portal_v2.waiting.none'))
            ->assertDontSee(__('ledger.portal_v2.waiting.approval_tip'));

        // 権限が無くても、担当の申請が残っていれば出す。
        $this->makeLedger(WorkflowStatus::PENDING_APPROVAL, ['approver_id' => $this->user->id]);
        Livewire::withoutLazyLoading()->test(WaitingTasks::class)->assertSet('counts.approval', 1);
    }

    #[Test]
    public function waiting_tasks_ignores_tasks_assigned_to_someone_else(): void
    {
        $other = User::factory()->create();

        $this->makeLedger(WorkflowStatus::PENDING_INSPECTION, ['inspector_id' => $other->id]);

        Livewire::test(WaitingTasks::class)->assertSet('rows', []);
    }

    #[Test]
    public function continue_from_lists_drafts_and_moves_import_records_to_one_row(): void
    {
        $draft = $this->makeLedger(WorkflowStatus::DRAFT, ['comments' => null]);

        $import = LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->define->id,
            'user_id' => $this->user->id,
            'mode' => 'create',
            'original_filename' => 'meisai.csv',
            'stored_path' => 'imports/meisai.csv',
            'status' => 'completed',
            'finished_at' => now(),
        ]);

        $this->makeLedger(WorkflowStatus::DRAFT, ['ledger_import_id' => $import->id]);
        $this->makeLedger(WorkflowStatus::DRAFT, ['ledger_import_id' => $import->id]);

        $component = Livewire::test(ContinueFrom::class);

        $this->assertSame([$draft->id], array_column($component->get('workRows'), 'ledger_id'));

        $imports = $component->get('importRows');

        $this->assertCount(1, $imports);
        $this->assertSame(2, $imports[0]['count']);
    }

    #[Test]
    public function continue_from_keeps_manual_drafts_and_counts_every_import_record(): void
    {
        // 手作業の記録が古く、取り込みの記録が 21 件それより新しい。以前は新しい順の 20 件で打ち切ってから分けたため、
        // 手作業の行が 0 になり、取り込みの件数も 20 で止まった（G3-a R6 の D13）。
        $manual = $this->makeLedger(WorkflowStatus::DRAFT, ['comments' => null]);
        DB::table('ledgers')->where('id', $manual->id)->update(['updated_at' => now()->subDays(3)->format('Y-m-d H:i:s')]);

        $import = LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->define->id,
            'user_id' => $this->user->id,
            'mode' => 'create',
            'original_filename' => 'meisai.csv',
            'stored_path' => 'imports/meisai.csv',
            'status' => 'completed',
            'finished_at' => now(),
        ]);

        foreach (range(1, 21) as $i) {
            $this->makeLedger(WorkflowStatus::DRAFT, ['ledger_import_id' => $import->id]);
        }

        $component = Livewire::test(ContinueFrom::class);

        $this->assertSame([$manual->id], array_column($component->get('workRows'), 'ledger_id'));
        $this->assertSame(21, $component->get('importRows')[0]['count']);
        $this->assertSame('見積', $component->get('importRows')[0]['define']);
    }

    #[Test]
    public function a_draft_without_a_return_date_is_not_shown_as_returned(): void
    {
        // Mroonga は空の日時を 0000-00-00 で返す。null の判定では作成中が全部「差戻し」に見えた（G3-a R6 の D12）。
        $this->makeLedger(WorkflowStatus::DRAFT, ['returned_at' => null, 'comments' => null]);

        $row = Livewire::test(ContinueFrom::class)->get('workRows')[0];

        $this->assertFalse($row['returned']);
        $this->assertNotSame(__('ledger.status_chip.returned'), $row['status_label']);
        $this->assertNull($row['reason']);
    }

    #[Test]
    public function continue_from_does_not_show_records_in_unreadable_folders(): void
    {
        $this->makeLedger(WorkflowStatus::DRAFT, ['comments' => null]);

        $stranger = User::factory()->create();
        $this->actingAs($stranger);

        Livewire::test(ContinueFrom::class)->assertSet('workRows', []);
    }

    #[Test]
    public function continue_from_caps_the_work_rows(): void
    {
        foreach (range(1, 6) as $i) {
            $this->makeLedger(WorkflowStatus::DRAFT, ['comments' => null]);
        }

        $component = Livewire::test(ContinueFrom::class);

        $this->assertCount(4, $component->get('workRows'));
    }

    #[Test]
    public function team_work_counts_the_same_tasks_as_the_notifications_page(): void
    {
        // 「一覧を見る」の先（通知の画面）に並ぶ申請の数と、カードの件数を合わせる。
        $this->grantFolderPermission(FolderPermissionType::APPROVE);
        $other = User::factory()->create();
        $by = ['creator_id' => $other->id, 'modifier_id' => $other->id];
        $this->makeLedger(WorkflowStatus::PENDING_INSPECTION, ['inspector_id' => $other->id], $by + ['created_at' => now()->subDays(30), 'updated_at' => now()->subDays(20)]);
        $this->makeLedger(WorkflowStatus::PENDING_APPROVAL, ['approver_id' => $other->id], $by);
        // 自分が承認者のものは「未処理の申請」に出るので、数えない。
        $this->makeLedger(WorkflowStatus::PENDING_APPROVAL, ['approver_id' => $this->user->id], $by);

        Livewire::test(TeamWork::class)
            ->assertSet('total', 2)
            ->assertSet('stale', 1)
            ->assertSee(__('ledger.portal_v2.team.stale'));
    }

    #[Test]
    public function favorite_folders_count_updates_since_the_last_visit(): void
    {
        FavoriteFolder::create([
            'user_id' => $this->user->id,
            'tenant_id' => $this->tenant->id,
            'folder_id' => $this->rootFolder->id,
        ]);

        FolderViewHistory::create([
            'user_id' => $this->user->id,
            'tenant_id' => $this->tenant->id,
            'folder_id' => $this->rootFolder->id,
            'viewed_at' => now()->subHour(),
        ]);

        $this->makeLedger(WorkflowStatus::DRAFT);

        $rows = Livewire::test(FavoriteFolders::class)->get('rows');

        $this->assertCount(1, $rows);
        $this->assertSame(1, $rows[0]['updates']);
        $this->assertSame($this->rootFolder->title, $rows[0]['name']);
    }

    #[Test]
    public function folder_links_open_the_v2_list_when_the_flag_is_on(): void
    {
        // ON のとき、ポータルのフォルダーのリンクが旧の一覧（ledgersByFolderId）へ落ちない（#647）。
        config(['ledgerleap.features.ledger_v2' => true]);
        $v2 = route('ledgerV2.byFolder', ['tenant' => $this->tenant->id, 'folderId' => $this->rootFolder->id]);

        FavoriteFolder::create([
            'user_id' => $this->user->id,
            'tenant_id' => $this->tenant->id,
            'folder_id' => $this->rootFolder->id,
        ]);
        FolderViewHistory::create([
            'user_id' => $this->user->id,
            'tenant_id' => $this->tenant->id,
            'folder_id' => $this->rootFolder->id,
            'viewed_at' => now()->subHour(),
        ]);

        $this->assertSame($v2, Livewire::test(FavoriteFolders::class)->get('rows')[0]['url']);
        // withoutLazyLoading() は次の 1 回にだけ効くので、部品ごとに掛け直す。
        $this->assertSame($v2, Livewire::withoutLazyLoading()->test(ContinueFrom::class)->get('recentFolders')[0]['url']);

        // ポータルの木は根を描かず子から描く（G3-a R6 の D11）。子のリンクで確かめる。
        $child = Folder::factory()->create([
            'title' => '見積書',
            'parent_id' => $this->rootFolder->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);
        Folder::fixTree();
        $childV2 = route('ledgerV2.byFolder', ['tenant' => $this->tenant->id, 'folderId' => $child->id]);
        $childOld = route('ledgersByFolderId', ['tenant' => $this->tenant->id, 'folderId' => $child->id]);

        $html = Livewire::withoutLazyLoading()->test(FolderSearch::class)->html();
        $this->assertStringContainsString('href="'.$childV2.'"', $html);
        $this->assertStringNotContainsString('href="'.$childOld.'"', $html);
    }

    #[Test]
    public function no_portal_link_falls_back_to_an_old_screen_when_the_flag_is_on(): void
    {
        // R9（#639）: ON のとき、ポータルのすべての欄のリンクを集め、旧の画面へ落ちる道が 0 であることを確かめる。
        // 旧の画面: 旧の一覧（ledger.index、ledgersByFolderId、ledgersByDefineId）と、旧のタスクの入口（workflow.pending）。
        // 通知（notifications.*）とレコード（ledger.show、ledger.edit）は、同じ URL のまま ON で v2 の画面を返すので旧に当たらない。
        config(['ledgerleap.features.ledger_v2' => true]);
        $this->grantFolderPermission(FolderPermissionType::WRITE);
        $this->user->givePermissionTo(Permission::findOrCreate('view_ledgers', 'web'));
        $other = User::factory()->create();

        $this->makeLedger(WorkflowStatus::PENDING_INSPECTION, ['inspector_id' => $this->user->id]);
        $this->makeLedger(WorkflowStatus::DRAFT, ['returned_at' => now()->subDay(), 'comments' => '直してください']);
        $this->makeLedger(WorkflowStatus::DRAFT, ['comments' => null]);
        $this->makeLedger(WorkflowStatus::PENDING_APPROVAL, ['approver_id' => $other->id]);
        $import = LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->define->id,
            'user_id' => $this->user->id,
            'mode' => 'create',
            'original_filename' => 'meisai.csv',
            'stored_path' => 'imports/meisai.csv',
            'status' => 'completed',
            'finished_at' => now(),
        ]);
        $this->makeLedger(WorkflowStatus::DRAFT, ['ledger_import_id' => $import->id, 'comments' => null]);
        $child = Folder::factory()->create([
            'title' => '見積書',
            'parent_id' => $this->rootFolder->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);
        Folder::fixTree();
        foreach ([$this->rootFolder, $child] as $folder) {
            FavoriteFolder::create(['user_id' => $this->user->id, 'tenant_id' => $this->tenant->id, 'folder_id' => $folder->id]);
            FolderViewHistory::create(['user_id' => $this->user->id, 'tenant_id' => $this->tenant->id, 'folder_id' => $folder->id, 'viewed_at' => now()->subHour()]);
        }

        $continue = Livewire::withoutLazyLoading()->test(ContinueFrom::class);
        $html = implode("\n", [
            Livewire::test(MyPortal::class)->html(),
            Livewire::withoutLazyLoading()->test(Intro::class)->html(),
            Livewire::withoutLazyLoading()->test(WaitingTasks::class)->html(),
            $continue->html(),
            $continue->call('selectTab', 'recent')->html(),
            Livewire::withoutLazyLoading()->test(TeamWork::class)->html(),
            Livewire::withoutLazyLoading()->test(FavoriteFolders::class)->html(),
            Livewire::withoutLazyLoading()->test(FolderSearch::class)->html(),
            Livewire::withoutLazyLoading()->test(RolesLines::class)->html(),
        ]);
        preg_match_all('/href="([^"#][^"]*)"/', $html, $matches);
        $paths = collect($matches[1])->map(fn (string $href) => parse_url(html_entity_decode($href), PHP_URL_PATH))->filter()->unique()->values();

        $tenant = preg_quote($this->tenant->id, '#');
        $old = [
            'ledger.index' => '#^/'.$tenant.'/ledger$#',
            'ledgersByFolderId' => '#^/'.$tenant.'/ledger/folder/\d+$#',
            'ledgersByDefineId' => '#^/'.$tenant.'/ledger/define/\d+$#',
            'workflow.pending' => '#^/workflow/pending$#',
        ];
        $fallbacks = $paths->filter(fn (string $path) => collect($old)->contains(fn (string $pattern) => preg_match($pattern, $path) === 1));

        // 空振りで通らないよう、v2 の一覧、詳細、通知のリンクが実際に描かれていることも確かめる。
        $this->assertTrue($paths->contains(fn ($p) => str_contains($p, '/ledger-v2/folder/')), '一覧（フォルダー）のリンクが無い: '.$paths->implode(' '));
        $this->assertTrue($paths->contains(fn ($p) => str_contains($p, '/ledger-v2/define/')), '一覧（台帳）のリンクが無い: '.$paths->implode(' '));
        $this->assertTrue($paths->contains(fn ($p) => preg_match('#/ledger/\d+$#', $p) === 1), '詳細のリンクが無い: '.$paths->implode(' '));
        $this->assertTrue($paths->contains(fn ($p) => str_contains($p, '/notifications')), '通知のリンクが無い: '.$paths->implode(' '));
        $this->assertSame([], $fallbacks->values()->all(), '旧の画面へ落ちるリンクがある');
    }

    #[Test]
    public function folder_links_keep_the_old_list_when_the_flag_is_off(): void
    {
        config(['ledgerleap.features.ledger_v2' => false]);
        FavoriteFolder::create([
            'user_id' => $this->user->id,
            'tenant_id' => $this->tenant->id,
            'folder_id' => $this->rootFolder->id,
        ]);

        $this->assertSame(
            route('ledgersByFolderId', ['tenant' => $this->tenant->id, 'folderId' => $this->rootFolder->id]),
            Livewire::test(FavoriteFolders::class)->get('rows')[0]['url'],
        );
    }

    #[Test]
    public function favorite_folders_is_empty_without_a_star(): void
    {
        Livewire::test(FavoriteFolders::class)->assertSet('rows', []);
    }

    #[Test]
    public function favorite_folders_put_the_updated_ones_first(): void
    {
        $quiet = Folder::factory()->create(['title' => '静かなフォルダー', 'parent_id' => null, 'creator_id' => $this->user->id, 'modifier_id' => $this->user->id]);
        Folder::fixTree();
        $role = $this->user->roles->first();
        RoleFolderPermission::create(['role_id' => $role->id, 'folder_id' => $quiet->id, 'permission' => FolderPermissionType::READ, 'modifier_id' => $this->user->id]);
        foreach ([$this->rootFolder, $quiet] as $folder) {
            FavoriteFolder::create(['user_id' => $this->user->id, 'tenant_id' => $this->tenant->id, 'folder_id' => $folder->id]);
        }
        FolderViewHistory::create(['user_id' => $this->user->id, 'tenant_id' => $this->tenant->id, 'folder_id' => $this->rootFolder->id, 'viewed_at' => now()->subHour()]);
        $this->makeLedger(WorkflowStatus::DRAFT);

        $rows = Livewire::test(FavoriteFolders::class)->get('rows');

        $this->assertSame([[$this->rootFolder->id, 1], [$quiet->id, 0]], array_map(fn ($row) => [$row['folder_id'], $row['updates']], $rows));
    }

    #[Test]
    public function folder_search_shows_the_permission_and_the_records_of_each_folder(): void
    {
        $hidden = Folder::factory()->create(['title' => '経理', 'parent_id' => null, 'creator_id' => $this->user->id, 'modifier_id' => $this->user->id]);
        Folder::fixTree();
        $this->grantFolderPermission(FolderPermissionType::APPROVE);
        $this->makeLedger(WorkflowStatus::DRAFT);
        $this->makeLedger(WorkflowStatus::DRAFT);

        $component = Livewire::test(FolderSearch::class);
        $rows = collect($component->get('rows'))->keyBy('id');

        $this->assertSame(['approve', 2], [$rows[$this->rootFolder->id]['permission'], $rows[$this->rootFolder->id]['records']]);
        $this->assertNotSame('', $rows[$this->rootFolder->id]['last']);
        // 読めないフォルダーは、名前だけを出し、押せなくする。
        $this->assertSame([null, ''], [$rows[$hidden->id]['permission'], $rows[$hidden->id]['last']]);
        $component->assertSee('経理')->assertDontSeeHtml('href="'.$rows[$hidden->id]['url'].'"');
    }

    #[Test]
    public function the_access_dialog_opens_only_for_a_folder_the_user_manages(): void
    {
        $dialog = Livewire::test(AccessDialog::class)
            ->dispatch('portal-open-access', id: $this->rootFolder->id)
            ->assertSet('show', false);

        $this->grantFolderPermission(FolderPermissionType::ADMIN);
        app(UserService::class)->flushAllUserPermissionsCache();
        $dialog->dispatch('portal-open-access', id: $this->rootFolder->id)->assertSet('show', true)->assertSee('営業');
    }

    #[Test]
    public function roles_lines_ties_the_permissions_to_each_role_and_shows_where_it_came_from(): void
    {
        // 同じロールが個人と組織の両方から付いても、1 つのロールに元を並べる。上位の組織から引き継いだロールも出す。
        $role = $this->user->roles->first();
        $head = Organization::create(['name' => '本社', 'org_id' => (string) Str::uuid()]);
        $sales = Organization::create(['name' => '営業部', 'org_id' => (string) Str::uuid(), 'parent_id' => $head->id]);
        Organization::fixTree();
        $sales->assignRole($role);
        $everyone = Role::create(['name' => 'zz-everyone']);
        $head->assignRole($everyone);
        $this->user->organizations()->attach($sales->id, ['is_primary' => true]);

        $roles = Livewire::actingAs($this->user->fresh())->test(RolesLines::class)->get('roles');

        $this->assertSame([$role->name, 'zz-everyone'], array_column($roles, 'name'));
        $this->assertSame([['type' => 'user', 'name' => ''], ['type' => 'organization', 'name' => '営業部']], $roles[0]['sources']);
        $this->assertSame([['type' => 'ancestor', 'name' => '本社']], $roles[1]['sources']);
        $this->assertSame(['read'], array_column($roles[0]['grants'], 'permission'));
        $this->assertSame(['営業'], array_column($roles[0]['grants'][0]['folders'], 'name'));
        $this->assertSame([], $roles[1]['grants']);
    }

    #[Test]
    public function roles_lines_shows_the_roles_and_only_the_administered_ones(): void
    {
        $component = Livewire::test(RolesLines::class);

        $this->assertNotSame([], $component->get('roles'));
        $this->assertSame([], $component->get('administered'));
    }

    #[Test]
    public function roles_lines_shows_the_same_affiliations_as_the_old_portal(): void
    {
        // 旧のポータルと v2 の「あなたの役割」が、同じ主所属とその他の所属を出す（#645 の同値テスト）。
        $sales = Organization::create(['name' => '営業部', 'org_id' => (string) Str::uuid()]);
        $head = Organization::create(['name' => '本社', 'org_id' => (string) Str::uuid()]);
        $this->user->organizations()->syncWithoutDetaching([
            $sales->id => ['is_primary' => true],
            $head->id => ['is_primary' => false],
        ]);

        config(['ledgerleap.features.ledger_v2' => false]);
        $old = Livewire::test(MyPortal::class);
        $new = Livewire::withoutLazyLoading()->test(RolesLines::class);

        $this->assertSame('営業部', $new->get('primaryOrganization'));
        $this->assertSame($old->get('primaryOrganization')->name, $new->get('primaryOrganization'));
        $this->assertSame(['本社'], $new->get('otherOrganizations'));
        $this->assertSame($old->get('otherOrganizations')->pluck('name')->all(), $new->get('otherOrganizations'));
        $new->assertDontSee(__('ledger.portal_v2.roles.none'));
    }

    #[Test]
    public function the_intro_stays_closed_once_dismissed(): void
    {
        // はじめには閉じたら次に開いても出さない。閉じたことは利用者の設定（ui_preferences）に残す（MP-N09、#648）。
        Livewire::withoutLazyLoading()->test(Intro::class)
            ->assertSet('dismissed', false)
            ->assertSee(__('ledger.portal_v2.intro.title'))
            ->call('dismiss')
            ->assertSet('dismissed', true);

        Livewire::withoutLazyLoading()->test(Intro::class)
            ->assertSet('dismissed', true)
            ->assertDontSee(__('ledger.portal_v2.intro.title'));
    }

    #[Test]
    public function the_intro_stays_closed_after_changing_the_text_size(): void
    {
        Livewire::test(Intro::class)->call('dismiss')->assertSet('dismissed', true);

        $this->actingAs($this->user->fresh());
        Livewire::test(ViewSettingsMenu::class)->set('textSize', 'large');

        $user = $this->user->fresh();
        $this->assertSame('large', $user->ui_preferences['text_size']);
        $this->actingAs($user);
        Livewire::test(Intro::class)
            ->assertSet('dismissed', true)
            ->assertDontSee(__('ledger.portal_v2.intro.title'));
    }

    #[Test]
    public function the_intro_marks_what_the_user_has_done_and_keeps_other_settings(): void
    {
        $this->user->forceFill(['ui_preferences' => ['density' => 'glove']])->save();
        $before = Livewire::withoutLazyLoading()->test(Intro::class)->get('done');

        // 問い合わせ先は、手順のリンクを押したとき。
        Livewire::withoutLazyLoading()->test(Intro::class)->assertSeeHtml('wire:click="seeContact"')
            ->call('seeContact')->assertSet('contactSeen', true)->assertSet('done', $before + 1)
            ->assertDontSeeHtml('wire:click="seeContact"');
        // 通知は、設定を保存したとき。
        Permission::findOrCreate('receive_workflow_summary_email', 'web');
        $settings = Livewire::test(NotificationSettings::class);
        $this->assertFalse(app(PortalIntroProgress::class)->isDone($this->user->fresh(), PortalIntroProgress::NOTIFICATION));
        $settings->call('save');

        // 別の端末（読み直した利用者）でも残り、ほかの設定は消えない。
        $this->actingAs($this->user->fresh());
        Livewire::withoutLazyLoading()->test(Intro::class)
            ->assertSet('contactSeen', true)->assertSet('notificationSet', true)->assertSet('recordOpened', false)
            ->assertSet('done', $before + 2);
        $this->assertSame('glove', $this->user->fresh()->ui_preferences['density']);
    }

    #[Test]
    public function looking_at_the_notification_settings_is_enough_when_nothing_can_be_chosen(): void
    {
        $role = Role::create(['name' => 'mail-by-role']);
        foreach (['receive_workflow_summary_email', 'receive_workflow_action_email'] as $name) {
            $role->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->user->assignRole($role);

        Livewire::test(NotificationSettings::class)->assertSet('notificationSettings.receive_workflow_summary_email.disabled', true);

        $this->assertTrue(app(PortalIntroProgress::class)->isDone($this->user->fresh(), PortalIntroProgress::NOTIFICATION));
    }

    #[Test]
    public function completing_a_step_writes_once_and_never_after_closing(): void
    {
        $progress = app(PortalIntroProgress::class);
        $writes = function (callable $run): int {
            $count = 0;
            DB::listen(function ($query) use (&$count) {
                $count += str_starts_with($query->sql, 'update `users`') ? 1 : 0;
            });
            $run();

            return $count;
        };

        $this->assertSame(1, $writes(fn () => $progress->complete($this->user, PortalIntroProgress::RECORD)));
        $this->assertSame(0, $writes(fn () => $progress->complete($this->user, PortalIntroProgress::RECORD)));
        $progress->dismiss($this->user);
        $this->assertSame(0, $writes(fn () => $progress->complete($this->user, PortalIntroProgress::CONTACT)));

        $progress->reopen($this->user);
        $this->assertTrue($progress->isDone($this->user->fresh(), PortalIntroProgress::RECORD));
    }

    #[Test]
    public function saving_with_an_old_copy_of_the_user_does_not_drop_settings_saved_meanwhile(): void
    {
        $stale = $this->user->fresh();
        app(PortalIntroProgress::class)->complete($this->user, PortalIntroProgress::RECORD);
        app(LedgerListPreferences::class)->save($stale, ['density' => 'glove']);
        app(PortalIntroProgress::class)->complete($this->user, PortalIntroProgress::CONTACT);

        $stored = $this->user->fresh()->ui_preferences;
        $this->assertTrue($stored['portal_intro_done_record']);
        $this->assertTrue($stored['portal_intro_done_contact']);
        $this->assertSame('glove', $stored['density']);
    }

    #[Test]
    public function the_intro_shows_all_steps_done(): void
    {
        $this->user->forceFill(['ui_preferences' => array_fill_keys(['portal_intro_done_record', 'portal_intro_done_notification', 'portal_intro_done_contact'], true)])->save();
        app(FavoriteFolderService::class)->toggle($this->user, $this->tenant, $this->rootFolder);

        $component = Livewire::withoutLazyLoading()->test(Intro::class)->assertSet('done', 5)->assertSee('5/5')
            ->assertDontSeeHtml('aria-current="step"');
        $this->assertSame(5, substr_count($component->html(), __('ledger.portal_v2.intro.done')));
    }

    #[Test]
    public function a_person_without_any_role_is_told_whom_to_contact_first(): void
    {
        $admin = User::factory()->create(['name' => '管理 花子', 'email' => 'hanako@example.com']);
        $admin->assignRole(Role::findOrCreate(Role::SUPER_ADMIN, 'web'));
        $this->actingAs(User::factory()->create());

        Livewire::withoutLazyLoading()->test(Intro::class)
            ->assertSet('hasIdentity', false)
            ->assertSee(__('ledger.portal_v2.intro.step_ask'))->assertDontSee(__('ledger.portal_v2.intro.step_role'))
            ->assertSee('管理')->assertSee('mailto:hanako@example.com', false);
    }

    #[Test]
    public function roles_lines_describes_the_admin_permissions_a_user_has(): void
    {
        // 権限の名前（manage_users）と文言のキー（manage_user）がずれ、旧のポータルは 2 項目を捨てていた（MP-B08、#648）。
        $this->user->givePermissionTo(Permission::findOrCreate('manage_users', 'web'));

        $component = Livewire::withoutLazyLoading()->test(RolesLines::class);

        $this->assertContains(__('ledger.permission_description.manage_user'), $component->get('can'));
        $this->assertNotContains(__('ledger.permission_description.manage_organization'), $component->get('can'));
    }

    #[Test]
    public function team_work_is_hidden_for_a_reader_who_cannot_take_over(): void
    {
        // 書き込めるフォルダーが無い人（閲覧者）は引き取れないので、件数だけの欄を出さない（2026-11-25）。
        $other = User::factory()->create();
        $this->makeLedger(WorkflowStatus::PENDING_APPROVAL, [], ['creator_id' => $other->id, 'modifier_id' => $other->id]);

        $component = Livewire::test(TeamWork::class)
            ->assertSet('total', 0)
            ->assertSet('rows', []);

        // 欄の根の要素そのものが hidden であること（中のアイコンの属性などに引っかからないよう、根のタグだけを見る）。
        $this->assertMatchesRegularExpression('/^\s*<div\b[^>]*\shidden[\s>=]/', $component->html());
    }

    #[Test]
    public function team_work_shows_who_holds_the_record_now(): void
    {
        // 自分が申請した記録の「前の担当」は自分になり、何も伝わらなかった。いま持っている人を出す（SC36）。
        $inspector = User::factory()->create(['name' => '点検花子']);
        $this->makeLedger(WorkflowStatus::PENDING_INSPECTION, ['inspector_id' => $inspector->id]);

        $rows = Livewire::test(TeamWork::class)->get('rows');

        $this->assertSame('点検花子', $rows[0]['current']);
    }

    #[Test]
    public function team_work_lists_the_same_records_as_the_g2_other_related_tasks(): void
    {
        // 段階 2 の条件は G2 のその他の関連タスク（自分の申請の分）と同じ（#646 の同値テスト）。
        $other = User::factory()->create();
        $mineInspection = $this->makeLedger(WorkflowStatus::PENDING_INSPECTION, ['inspector_id' => $other->id]);
        $mineApproval = $this->makeLedger(WorkflowStatus::PENDING_APPROVAL, ['approver_id' => $other->id]);
        // 自分が担当の記録は、どちらにも出ない（待っている作業に出る）。
        $this->makeLedger(WorkflowStatus::PENDING_APPROVAL, ['approver_id' => $this->user->id]);

        $team = collect(Livewire::test(TeamWork::class)->get('rows'))->pluck('ledger_id')->sort()->values()->all();
        $g2 = Livewire::test(OtherRelatedTasksList::class, ['filterTaskType' => 'mine'])
            ->get('tasksData')->pluck('ledger_id')->sort()->values()->all();

        $this->assertSame(collect([$mineInspection->id, $mineApproval->id])->sort()->values()->all(), $team);
        $this->assertSame($g2, $team);
    }

    #[Test]
    public function team_work_shows_the_approver_for_a_record_waiting_for_approval(): void
    {
        $approver = User::factory()->create(['name' => '承認花子']);
        $this->makeLedger(WorkflowStatus::PENDING_APPROVAL, ['approver_id' => $approver->id]);

        $rows = Livewire::test(TeamWork::class)->get('rows');

        $this->assertSame('承認花子', $rows[0]['current']);
    }

    #[Test]
    public function an_administered_role_without_access_to_its_participants_is_not_a_link(): void
    {
        // manage_users だけの人は全ロールが一覧に出るが、参加者の画面（viewParticipants）は開けない（#332 と同じずれ）。
        $permission = Permission::firstOrCreate(['name' => 'manage_users', 'guard_name' => 'web']);
        $role = Role::create(['name' => 'user-admin-'.Str::random(6)]);
        $role->givePermissionTo($permission);
        $this->user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(UserService::class)->flushAllUserPermissionsCache();

        $administered = Livewire::test(RolesLines::class)->get('administered');

        $this->assertNotSame([], $administered);
        $this->assertSame([null], array_values(array_unique(array_column($administered, 'url'))));
    }
}
