<?php

namespace Tests\Feature\Import;

use App\Enums\WorkflowStatus;
use App\Imports\LedgerImport;
use App\Imports\LedgerImportTargets;
use App\Models\ColumnDefine;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\User;
use App\Services\Ledger\LedgerImportWriter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * #498 §2.4: ワークフローが有効な定義での取り込みの動作を確かめる。
 *
 * - 新規・再作成は DRAFT で作る（ワークフロー無効なら NONE）。
 * - 作成中・点検待ち・承認待ちの行は、内容が変われば作成中へ戻し、担当者の待ち件数を減らす。
 * - 承認済みの扱いは LedgerImportVersioningTest で確かめる。
 */
#[CoversClass(LedgerImportWriter::class)]
class LedgerImportWorkflowTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected User $user;

    protected User $inspector;

    protected LedgerDefine $ledgerDefine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();

        $this->user = User::factory()->create();
        $this->inspector = User::factory()->create(['pending_inspection_count' => 3]);
        $this->actingAs($this->user);

        $this->ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'workflow_enabled' => true,
            'column_define' => [
                new ColumnDefine(0, '氏名', 'text', 1, [], false, false, 1, '', [], 1, null),
            ],
        ]);
    }

    private function writer(): LedgerImportWriter
    {
        return app(LedgerImportWriter::class);
    }

    /**
     * ledger_diffs は Mroonga のストレージモードでロールバックが効かず、テストの transaction では
     * 消えずに残る。固定値だと別のテストメソッドが書いた (ledger_import_id, import_row) と衝突し、
     * やり直しの判定（skipped_retry）に誤って引っかかるため、メソッドごとに違う値を使う。
     */
    private function importId(): int
    {
        return random_int(1, 2_000_000_000);
    }

    private function row(string $id, string $name): array
    {
        return [
            '[[[id]]]' => $id, '[[[updated_at]]]' => '', '[[[created_at]]]' => '',
            '[[[modifier_id]]]' => '', '[[[creator_id]]]' => '', '氏名' => $name,
        ];
    }

    #[Test]
    public function ワークフロー有効な定義の新規行はdraftで作る(): void
    {
        $this->writer()->writeRows(
            $this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, [], [1 => $this->row('', 'NEW')],
            LedgerImportTargets::load($this->ledgerDefine), $this->user->id
        );

        $ledger = Ledger::where('ledger_define_id', $this->ledgerDefine->id)->firstOrFail();
        $this->assertSame(WorkflowStatus::DRAFT, $ledger->status);
    }

    #[Test]
    public function ワークフロー無効な定義の新規行はnoneで作る(): void
    {
        $define = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'workflow_enabled' => false,
            'column_define' => [new ColumnDefine(0, '氏名', 'text', 1, [], false, false, 1, '', [], 1, null)],
        ]);

        $this->writer()->writeRows(
            $define, $this->importId(), LedgerImport::MODE_UPDATE, [], [1 => $this->row('', 'NEW')],
            LedgerImportTargets::load($define), $this->user->id
        );

        $ledger = Ledger::where('ledger_define_id', $define->id)->firstOrFail();
        $this->assertSame(WorkflowStatus::NONE, $ledger->status);
    }

    /**
     * 点検待ちの行に latest_diff_id を持たせ、点検者を紐づける。
     */
    private function createPendingInspection(): Ledger
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'BEFORE'],
            'status' => WorkflowStatus::PENDING_INSPECTION,
            'version' => 1,
        ]);
        $diff = LedgerDiff::create([
            'ledger_id' => $ledger->id,
            'content' => $ledger->content,
            'column_define' => $this->ledgerDefine->column_define,
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $ledger->creator_id,
            'modifier_id' => $ledger->modifier_id,
            'status' => WorkflowStatus::PENDING_INSPECTION,
            'version' => 1,
            'inspector_id' => $this->inspector->id,
            'completed_inspector_role_ids' => [],
            'completed_approver_role_ids' => [],
        ]);
        $ledger->update(['latest_diff_id' => $diff->id]);

        return $ledger->refresh();
    }

    #[Test]
    public function 点検待ちの行は変われば作成中へ戻り点検者の待ち件数が減る(): void
    {
        $ledger = $this->createPendingInspection();

        $counts = $this->writer()->writeRows(
            $this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, [], [1 => $this->row((string) $ledger->id, 'AFTER')],
            LedgerImportTargets::load($this->ledgerDefine), $this->user->id
        );

        $this->assertSame(1, $counts['updated']);
        $ledger->refresh();
        $this->assertSame(WorkflowStatus::DRAFT, $ledger->status);
        $this->assertSame(2, $this->inspector->fresh()->pending_inspection_count);
    }

    #[Test]
    public function 点検待ちの行が変わらなければ待ち件数は減らない(): void
    {
        $ledger = $this->createPendingInspection();

        $counts = $this->writer()->writeRows(
            $this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, [], [1 => $this->row((string) $ledger->id, 'BEFORE')],
            LedgerImportTargets::load($this->ledgerDefine), $this->user->id
        );

        $this->assertSame(1, $counts['unchanged']);
        $ledger->refresh();
        $this->assertSame(WorkflowStatus::PENDING_INSPECTION, $ledger->status);
        $this->assertSame(3, $this->inspector->fresh()->pending_inspection_count);
    }
}
