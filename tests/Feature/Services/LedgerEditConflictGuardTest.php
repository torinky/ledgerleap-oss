<?php

namespace Tests\Feature\Services;

use App\Enums\WorkflowStatus;
use App\Exceptions\LedgerEditConflictException;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\NotificationType;
use App\Models\User;
use App\Services\LedgerService;
use App\Services\WorkflowService;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * #501 スプリント 1: 保存の書き込み 3 関数が、画面を開いた時点の latest_diff_id と
 * 書く直前の値を照合し、違えば何も書かずに例外を投げる。
 */
class LedgerEditConflictGuardTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private LedgerService $ledgerService;

    private WorkflowService $workflowService;

    private LedgerDefine $plainDefine;

    private LedgerDefine $workflowDefine;

    private User $user;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        tenancy()->initialize($this->getTenant());

        Notification::fake();
        NotificationType::firstOrCreate(['name' => 'inspection_requested'], ['description' => '']);
        NotificationType::firstOrCreate(['name' => 'status_returned_to_draft'], ['description' => '']);

        $this->ledgerService = app(LedgerService::class);
        $this->workflowService = app(WorkflowService::class);

        $folder = Folder::factory()->create();
        $columns = [['id' => 1, 'name' => 'テキスト', 'type' => 'text', 'order' => 1, 'required' => false]];
        $this->plainDefine = LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'workflow_enabled' => false,
            'column_define' => $columns,
        ]);
        $this->workflowDefine = LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'workflow_enabled' => true,
            'column_define' => $columns,
        ]);

        $this->user = User::factory()->create();
        $this->other = User::factory()->create();
    }

    private function diffCount(Ledger $ledger): int
    {
        return LedgerDiff::where('ledger_id', $ledger->id)->count();
    }

    #[Test]
    public function save_directly_saves_when_expected_diff_id_matches(): void
    {
        $ledger = $this->ledgerService->saveDirectly(null, $this->plainDefine->id, [1 => 'v1'], [], $this->user->id);
        $base = (int) $ledger->latest_diff_id;

        $saved = $this->ledgerService->saveDirectly($ledger->id, $this->plainDefine->id, [1 => 'v2'], [], $this->user->id, $base);

        $this->assertSame(2, $saved->version);
        $this->assertNotSame($base, (int) $saved->latest_diff_id);
        $this->assertSame(2, $this->diffCount($ledger));
    }

    #[Test]
    public function save_directly_throws_and_writes_nothing_when_diff_id_moved(): void
    {
        $ledger = $this->ledgerService->saveDirectly(null, $this->plainDefine->id, [1 => 'v1'], [], $this->user->id);
        $base = (int) $ledger->latest_diff_id;
        // 別の経路が先に保存した
        $moved = $this->ledgerService->saveDirectly($ledger->id, $this->plainDefine->id, [1 => 'theirs'], [], $this->other->id);

        try {
            $this->ledgerService->saveDirectly($ledger->id, $this->plainDefine->id, [1 => 'mine'], [], $this->user->id, $base);
            $this->fail('LedgerEditConflictException was not thrown.');
        } catch (LedgerEditConflictException $e) {
            $this->assertSame((int) $moved->latest_diff_id, $e->currentDiff?->id);
            $this->assertSame($this->other->id, $e->currentDiff?->modifier_id);
        }

        $this->assertSame(2, $this->diffCount($ledger));
        $this->assertSame('theirs', Ledger::find($ledger->id)->content[1]);
        $this->assertSame((int) $moved->latest_diff_id, (int) Ledger::find($ledger->id)->latest_diff_id);
    }

    #[Test]
    public function save_directly_does_not_check_when_expected_is_null(): void
    {
        $ledger = $this->ledgerService->saveDirectly(null, $this->plainDefine->id, [1 => 'v1'], [], $this->user->id);
        $this->ledgerService->saveDirectly($ledger->id, $this->plainDefine->id, [1 => 'theirs'], [], $this->other->id);

        $saved = $this->ledgerService->saveDirectly($ledger->id, $this->plainDefine->id, [1 => 'mine'], [], $this->user->id);

        $this->assertSame(3, $saved->version);
        $this->assertSame(3, $this->diffCount($ledger));
    }

    #[Test]
    public function save_draft_checks_expected_diff_id(): void
    {
        $created = $this->workflowService->saveDraft(null, $this->workflowDefine->id, [1 => 'v1'], [], $this->user->id)['ledger'];
        $base = (int) $created->latest_diff_id;
        $this->workflowService->saveDraft($created->id, $this->workflowDefine->id, [1 => 'theirs'], [], $this->other->id);

        try {
            $this->workflowService->saveDraft($created->id, $this->workflowDefine->id, [1 => 'mine'], [], $this->user->id, $base);
            $this->fail('LedgerEditConflictException was not thrown.');
        } catch (LedgerEditConflictException $e) {
            $this->assertSame($this->other->id, $e->currentDiff?->modifier_id);
        }
        $this->assertSame(2, $this->diffCount($created));

        $fresh = (int) Ledger::find($created->id)->latest_diff_id;
        $saved = $this->workflowService->saveDraft($created->id, $this->workflowDefine->id, [1 => 'mine'], [], $this->user->id, $fresh)['ledger'];
        $this->assertSame(3, $this->diffCount($created));
        $this->assertSame($this->user->id, $saved->modifier_id);
    }

    #[Test]
    public function save_draft_does_not_check_when_expected_is_null_and_for_new_record(): void
    {
        $created = $this->workflowService->saveDraft(null, $this->workflowDefine->id, [1 => 'v1'], [], $this->user->id, 0)['ledger'];
        $this->workflowService->saveDraft($created->id, $this->workflowDefine->id, [1 => 'theirs'], [], $this->other->id);
        $this->workflowService->saveDraft($created->id, $this->workflowDefine->id, [1 => 'mine'], [], $this->user->id);

        $this->assertSame(3, $this->diffCount($created));
    }

    #[Test]
    public function save_edited_record_checks_expected_diff_id(): void
    {
        $ledger = $this->workflowService->saveDraft(null, $this->workflowDefine->id, [1 => 'v1'], [], $this->user->id)['ledger'];
        $inspecting = $this->workflowService->requestInspection($ledger->id, $this->user->id, $this->other->id, 'please');
        $base = (int) $inspecting->latest_diff_id;
        // 画面を開いたあとに、別の人が差し戻した
        $this->workflowService->saveEditedRecord($inspecting->refresh(), [1 => 'theirs'], [], $this->other->id, 'theirs');
        // 点検待ちへ戻して再び照合する
        $this->workflowService->requestInspection($ledger->id, $this->user->id, $this->other->id, 'again');
        $before = $this->diffCount($ledger);

        try {
            $this->workflowService->saveEditedRecord(Ledger::find($ledger->id), [1 => 'mine'], [], $this->user->id, 'mine', $base);
            $this->fail('LedgerEditConflictException was not thrown.');
        } catch (LedgerEditConflictException $e) {
            $this->assertNotNull($e->currentDiff);
        }

        $this->assertSame($before, $this->diffCount($ledger));
        $this->assertSame(WorkflowStatus::PENDING_INSPECTION, Ledger::find($ledger->id)->status);
    }

    #[Test]
    public function save_edited_record_saves_when_expected_matches(): void
    {
        $ledger = $this->workflowService->saveDraft(null, $this->workflowDefine->id, [1 => 'v1'], [], $this->user->id)['ledger'];
        $inspecting = $this->workflowService->requestInspection($ledger->id, $this->user->id, $this->other->id, 'please');

        $result = $this->workflowService->saveEditedRecord(
            $inspecting,
            [1 => 'mine'],
            [],
            $this->user->id,
            'edit',
            (int) $inspecting->latest_diff_id
        );

        $this->assertSame(WorkflowStatus::DRAFT, $result['ledger']->status);
    }

    #[Test]
    public function workflow_transition_advances_latest_diff_id_so_a_draft_save_after_it_conflicts(): void
    {
        $ledger = $this->workflowService->saveDraft(null, $this->workflowDefine->id, [1 => 'v1'], [], $this->user->id)['ledger'];
        $base = (int) $ledger->latest_diff_id;

        $after = $this->workflowService->requestInspection($ledger->id, $this->user->id, $this->other->id, 'please');
        $this->assertNotSame($base, (int) $after->latest_diff_id);

        // 承認依頼の遷移の後は、古い期待値の保存が衝突になる
        $this->expectException(LedgerEditConflictException::class);
        $this->workflowService->saveDraft($ledger->id, $this->workflowDefine->id, [1 => 'mine'], [], $this->user->id, $base);
    }
}
