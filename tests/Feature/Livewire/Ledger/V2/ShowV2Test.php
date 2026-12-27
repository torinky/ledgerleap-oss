<?php

namespace Tests\Feature\Livewire\Ledger\V2;

use App\Enums\FolderPermissionType;
use App\Enums\WorkflowStatus;
use App\Livewire\Ledger\LedgerHistoryManager;
use App\Livewire\Ledger\Show;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\Ledger\RelatedLedgerService;
use App\Services\Ledger\ReturnReason;
use App\Services\Ledger\WorkflowEvidence;
use App\Services\PortalIntroProgress;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 記録の詳細（全画面）と履歴の v2（G2-b3、#636）。
 * 旧と新が同じ記録を返すこと、読めない利用者に本文を出さないこと（全画面と差分の転送）、履歴の選び方を守る。
 */
class ShowV2Test extends TestCase
{
    use RefreshDatabaseWithTenant;

    private Ledger $ledger;

    private LedgerDiff $diffOld;

    private LedgerDiff $diffNew;

    private User $reader;

    private User $outsider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();

        Permission::findOrCreate('view_ledgers', 'web');
        $readerRole = Role::findOrCreate('show-v2-reader', 'web');
        $readerRole->givePermissionTo('view_ledgers');
        $outsiderRole = Role::findOrCreate('show-v2-outsider', 'web');
        $outsiderRole->givePermissionTo('view_ledgers');

        $this->reader = User::factory()->create()->assignRole($readerRole);
        $this->outsider = User::factory()->create()->assignRole($outsiderRole);

        $this->tenant->run(function () use ($readerRole, $outsiderRole) {
            $folder = Folder::factory()->create();
            $otherFolder = Folder::factory()->create();
            RoleFolderPermission::create([
                'role_id' => $outsiderRole->id, 'folder_id' => $otherFolder->id,
                'permission' => FolderPermissionType::READ, 'modifier_id' => $this->outsider->id,
            ]);
            $define = LedgerDefine::factory()->create([
                'folder_id' => $folder->id,
                'column_define' => [
                    ['id' => 0, 'name' => 'DocID', 'type' => 'auto_number', 'order' => 1, 'options' => []],
                    ['id' => 1, 'name' => 'Title', 'type' => 'text', 'order' => 2, 'options' => []],
                ],
            ]);
            $this->ledger = Ledger::factory()->create([
                'ledger_define_id' => $define->id, 'content' => ['ABC-1', 'SecretTitleV2'], 'version' => 2,
            ]);
            $this->diffOld = LedgerDiff::factory()->create([
                'ledger_id' => $this->ledger->id, 'creator_id' => $this->reader->id, 'modifier_id' => $this->reader->id,
                'content' => ['ABC-1', 'Old'], 'column_define' => $define->column_define, 'version' => 1,
            ]);
            $this->diffNew = LedgerDiff::factory()->create([
                'ledger_id' => $this->ledger->id, 'creator_id' => $this->reader->id, 'modifier_id' => $this->reader->id,
                'content' => ['ABC-1', 'SecretTitleV2'], 'column_define' => $define->column_define, 'version' => 2,
            ]);
            RoleFolderPermission::create([
                'role_id' => $readerRole->id, 'folder_id' => $folder->id,
                'permission' => FolderPermissionType::READ, 'modifier_id' => $this->reader->id,
            ]);
        });

        app(UserService::class)->flushAllUserPermissionsCache();
        app(TenantAccessService::class)->clearAllCache();
    }

    private function showUrl(array $query = []): string
    {
        return route('ledger.show', ['tenant' => $this->tenant, 'ledgerId' => $this->ledger->id] + $query);
    }

    private function diffUrl(): string
    {
        return route('ledgerDiff.show', ['tenant' => $this->tenant, 'ledgerId' => $this->ledger->id, 'diffId' => $this->diffOld->id]);
    }

    #[Test]
    public function flag_on_renders_v2_detail_and_flag_off_keeps_legacy(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $this->actingAs($this->reader)->get($this->showUrl())->assertOk()->assertSee('data-ll-detail-v2', false);

        config(['ledgerleap.features.ledger_v2' => false]);
        $this->actingAs($this->reader)->get($this->showUrl())->assertOk()->assertDontSee('data-ll-detail-v2', false);
    }

    #[Test]
    public function old_and_new_detail_return_the_same_record(): void
    {
        foreach ([false, true] as $flag) {
            config(['ledgerleap.features.ledger_v2' => $flag]);
            $this->tenant->run(function () use ($flag) {
                // 旧は本文を入れ子の部品（差分ビューア）が描くので、同じ状態（読める、同じ記録、同じ版）を見る。新は本文を直接描く。
                $component = Livewire::actingAs($this->reader)->test(Show::class, ['ledgerId' => $this->ledger->id])
                    ->assertSet('canView', true)
                    ->assertSet('ledgerRecord.id', $this->ledger->id)
                    ->assertSet('ledgerRecord.version', 2);
                if ($flag) {
                    $component->assertSee('SecretTitleV2')->assertSee('ABC-1')->assertSeeHtml('data-ll-detail-v2');
                } else {
                    $component->assertDontSeeHtml('data-ll-detail-v2');
                }
            });
        }
    }

    #[Test]
    public function detail_heading_gives_the_updater_a_contact_card_and_activity_keeps_the_legacy_scope(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        // 更新者の名前は連絡先の札（旧の詳細と同じ部品）で出す。
        $response = $this->actingAs($this->reader)->get($this->showUrl())->assertOk();
        $response->assertSee($this->reader->name);
        $response->assertSee('relative inline-block', false);
        // 権限の無い人には、画面ごと出さない（連絡先も出ない）。
        $this->actingAs($this->outsider)->get($this->showUrl())->assertForbidden()->assertDontSee($this->reader->email);
    }

    #[Test]
    public function empty_fields_use_the_shared_empty_message_and_the_page_does_not_clamp_long_text(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $this->tenant->run(fn () => $this->ledger->update(['content' => ['ABC-1', '']]));
        $html = $this->actingAs($this->reader)->get($this->showUrl())->assertOk()->getContent();
        $this->assertStringContainsString('data-ll-empty', $html);
        $this->assertStringNotContainsString('class="ll-rb-empty"', $html);
        $css = file_get_contents(resource_path('css/ledger-list-v2.css'));
        $this->assertStringContainsString('.ll-rb--page .ll-rb-long', $css);
    }

    #[Test]
    public function user_without_folder_read_sees_no_body_on_detail_and_diff_redirect(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $this->actingAs($this->outsider)->get($this->showUrl())->assertForbidden();
        $this->actingAs($this->outsider)->get($this->diffUrl())->assertForbidden()->assertDontSee('SecretTitleV2');
    }

    #[Test]
    public function tab_title_starts_with_the_record_name_then_define_title_then_product_name(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $defineTitle = $this->tenant->run(fn () => $this->ledger->define->title);
        $appName = config('ledgerleap.branding.app_name', config('app.name', 'LedgerLeap'));

        $html = $this->actingAs($this->reader)->get($this->showUrl())->assertOk()->getContent();

        $this->assertStringContainsString('<title>ABC-1 - '.e($defineTitle).' - '.e($appName).'</title>', $html);
    }

    #[Test]
    public function unnamed_record_has_define_title_and_record_id_in_tab_title_and_heading_without_repeating_the_define_title(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $this->tenant->run(function () {
            Ledger::query()->whereKey($this->ledger->id)->update(['content' => json_encode([0 => '', 1 => ''])]);
        });
        $defineTitle = $this->tenant->run(fn () => $this->ledger->define->title);

        $html = $this->actingAs($this->reader)->get($this->showUrl())->assertOk()->getContent();

        $this->assertStringContainsString('<title>'.e($defineTitle).' #'.$this->ledger->id.' - ', $html);
        // 見出しは台帳名とレコード ID。h1 の中に台帳名は 1 回だけ。
        preg_match('/<h1[^>]*data-ll-detail-name>(.*?)<\/h1>/s', $html, $m);
        $this->assertNotEmpty($m);
        $this->assertSame(1, substr_count($m[1], e($defineTitle)));
        $this->assertStringContainsString(__('ledger.v2_grid.record_id'), $m[1]);
        $this->assertStringContainsString((string) $this->ledger->id, $m[1]);
    }

    #[Test]
    public function the_tool_band_carries_the_record_name_for_after_the_heading_scrolls_away_and_the_bar_has_a_handle(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);

        $html = $this->actingAs($this->reader)->get($this->showUrl())->assertOk()->getContent();

        $this->assertStringContainsString('data-ll-detail-ident-name', $html);
        $this->assertStringContainsString('ABC-1', $html);
        $this->assertStringContainsString('ll-db-handle', $html);
        $this->assertStringContainsString('data-m="詳細: 引き上げの取っ手"', $html);
    }

    #[Test]
    public function user_without_read_permission_does_not_get_the_record_name_in_the_page(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $response = $this->actingAs($this->outsider)->get($this->showUrl())->assertForbidden();

        $this->assertStringNotContainsString('ABC-1', $response->getContent());
        $this->assertStringNotContainsString('SecretTitleV2', $response->getContent());
    }

    #[Test]
    public function diff_url_redirects_to_history_tab_keeping_diff_id_when_v2(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $response = $this->actingAs($this->reader)->get($this->diffUrl());
        $response->assertRedirect();
        $location = $response->headers->get('Location');
        $this->assertStringContainsString("/ledger/{$this->ledger->id}", $location);
        $this->assertStringContainsString('tab=history', $location);
        $this->assertStringContainsString('td='.$this->diffOld->id, $location);

        config(['ledgerleap.features.ledger_v2' => false]);
        $this->actingAs($this->reader)->get($this->diffUrl())->assertOk();
    }

    #[Test]
    public function reader_without_edit_or_workflow_rights_gets_no_action_buttons(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $this->actingAs($this->reader)->get($this->showUrl())->assertOk()
            ->assertSee('data-ll-detail-bar', false)
            ->assertDontSee('data-ll-detail-action', false)
            ->assertDontSee('data-ll-edit-locked', false);
    }

    #[Test]
    public function return_reason_is_extracted_for_a_returned_draft(): void
    {
        $this->tenant->run(function () {
            LedgerDefine::query()->whereKey($this->ledger->ledger_define_id)->update(['workflow_enabled' => true]);
            $this->ledger->forceFill(['status' => WorkflowStatus::DRAFT])->saveQuietly();
            $this->diffNew->forceFill([
                'returned_at' => now(), 'comments' => "金額を直してください\n--- system-info ---\nx", 'status' => WorkflowStatus::DRAFT,
            ])->saveQuietly();
            $ledger = Ledger::with(['define', 'latestDiff.modifier'])->find($this->ledger->id);
            $ledger->setRelation('latestDiff', $this->diffNew->fresh(['modifier']));

            $reason = app(ReturnReason::class)->forLedger($ledger);
            $this->assertSame('金額を直してください', $reason['reason'] ?? null);
        });
    }

    #[Test]
    public function history_v2_selects_two_versions_and_compares_previous(): void
    {
        $this->tenant->run(function () {
            Livewire::actingAs($this->reader)
                ->test(LedgerHistoryManager::class, ['ledgerId' => $this->ledger->id, 'v2' => true])
                ->assertSeeHtml('data-ll-history-v2')
                ->call('comparePrevious')
                ->assertSet('baseDiffId', $this->diffNew->id)
                ->assertSet('targetDiffId', $this->diffOld->id)
                ->assertSeeHtml('data-ll-history-title');

            // 旧の見た目は v2 の印を持たない
            Livewire::actingAs($this->reader)
                ->test(LedgerHistoryManager::class, ['ledgerId' => $this->ledger->id])
                ->assertDontSeeHtml('data-ll-history-v2');
        });
    }

    #[Test]
    public function the_workflow_moves_into_the_heading_as_step_icons_and_the_full_width_card_is_gone(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $this->tenant->run(function () {
            LedgerDefine::query()->whereKey($this->ledger->ledger_define_id)->update(['workflow_enabled' => true]);
            $this->ledger->forceFill(['status' => WorkflowStatus::DRAFT])->saveQuietly();
            $this->ledger->forceFill(['latest_diff_id' => $this->diffNew->id])->saveQuietly();
        });
        $html = $this->actingAs($this->reader)->get($this->showUrl())->assertOk()->getContent();
        $this->assertStringContainsString('data-ll-wf-icon', $html);
        $this->assertStringContainsString('data-ll-wf-step="create"', $html);
        $this->assertStringContainsString('data-state="current"', $html);
        $this->assertStringNotContainsString('data-ll-workflow-card', $html);
        // タブは daisyUI の tabs-lift。選んだタブが中身の枠とつながる。
        $this->assertStringContainsString('tabs tabs-lift', $html);
        $this->assertStringContainsString('ll-tabs-panel bg-base-100 border-base-300 rounded-box', $html);
    }

    #[Test]
    public function a_ledger_without_workflow_shows_no_steps_and_a_user_without_read_gets_no_evidence(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $html = $this->actingAs($this->reader)->get($this->showUrl())->assertOk()->getContent();
        $this->assertStringNotContainsString('data-ll-wf-steps', $html);
        $this->tenant->run(fn () => LedgerDefine::query()->whereKey($this->ledger->ledger_define_id)->update(['workflow_enabled' => true]));
        $this->actingAs($this->outsider)->get($this->showUrl())->assertForbidden()->assertDontSee('data-ll-wf-steps', false);
    }

    #[Test]
    public function workflow_evidence_reads_stage_states_from_the_status_and_diffs(): void
    {
        $this->tenant->run(function () {
            $role = fn (int $id, string $name) => (new Role(['name' => $name]))->forceFill(['id' => $id]);
            $inspectRoles = collect([$role(1001, '品質管理'), $role(1002, '保全')]);
            $progress = fn (array $done) => [
                'inspection' => ['total_roles' => $inspectRoles, 'total_count' => 2, 'completed_count' => count($done), 'is_all_completed' => count($done) === 2,
                    'pending_roles' => $inspectRoles->reject(fn ($r) => in_array($r->id, $done)), 'completed_roles' => $inspectRoles->filter(fn ($r) => in_array($r->id, $done))],
                'approval' => ['total_roles' => collect(), 'total_count' => 0, 'completed_count' => 0, 'is_all_completed' => true, 'pending_roles' => collect(), 'completed_roles' => collect()],
            ];
            $service = app(WorkflowEvidence::class);
            $states = fn (array $ev) => collect($ev['stages'])->pluck('state', 'key')->all();

            // 下書き
            $this->ledger->forceFill(['status' => WorkflowStatus::DRAFT, 'latest_diff_id' => $this->diffNew->id])->saveQuietly();
            $ev = $service->forLedger(Ledger::with('latestDiff')->find($this->ledger->id), $progress([]));
            $this->assertSame(['create' => 'current', 'inspect' => 'todo'], $states($ev) + []);
            $this->assertNull($ev['turn']);

            // 点検待ち（まだ誰も点検していない）。点検できる役割が出る
            $this->ledger->forceFill(['status' => WorkflowStatus::PENDING_INSPECTION])->saveQuietly();
            $ev = $service->forLedger(Ledger::with('latestDiff')->find($this->ledger->id), $progress([]));
            $this->assertSame('current', $states($ev)['inspect']);
            $this->assertSame('inspect', $ev['turn']['stage']);
            $this->assertSame('品質管理、保全', $ev['turn']['roles']);

            // 承認済みなのに保全の点検が無い: 点検は警告の形
            $this->ledger->forceFill(['status' => WorkflowStatus::APPROVED])->saveQuietly();
            $ev = $service->forLedger(Ledger::with('latestDiff')->find($this->ledger->id), $progress([1001]));
            $this->assertSame('warn', $states($ev)['inspect']);
            $this->assertSame('done', $states($ev)['approve']);
        });
    }

    #[Test]
    public function the_related_tab_badge_starts_with_the_same_count_as_the_list(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $this->mock(RelatedLedgerService::class)
            ->shouldReceive('discover')->atLeast()->once()->andReturn(['counts' => ['items' => 51]]);

        $this->assertStringContainsString('relatedCount: 51', $this->actingAs($this->reader)->get($this->showUrl())->getContent());
    }

    #[Test]
    public function opening_a_record_marks_the_portal_intro_step_only_for_readers(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $done = fn (User $user): bool => app(PortalIntroProgress::class)->isDone($user->fresh(), PortalIntroProgress::RECORD);

        $this->actingAs($this->outsider)->get($this->showUrl());
        $this->assertFalse($done($this->outsider));

        $this->actingAs($this->reader)->get($this->showUrl())->assertOk();
        $this->assertTrue($done($this->reader));
    }

    #[Test]
    public function the_reading_drawer_counts_as_opening_a_record_but_the_row_preview_does_not(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $open = fn (string $variant) => $this->actingAs($this->reader)
            ->getJson(route('ledgerV2.recordBodies', ['tenant' => $this->tenant, 'ids' => [$this->ledger->id], 'variant' => $variant]))->assertOk();
        $done = fn (): bool => app(PortalIntroProgress::class)->isDone($this->reader->fresh(), PortalIntroProgress::RECORD);

        $open('row');
        $this->assertFalse($done());
        $open('reader');
        $this->assertTrue($done());
    }
}
