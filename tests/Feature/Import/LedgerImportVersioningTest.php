<?php

namespace Tests\Feature\Import;

use App\Enums\LedgerDiffChangeSource;
use App\Enums\WorkflowStatus;
use App\Imports\LedgerImport;
use App\Imports\LedgerImportTargets;
use App\Models\ColumnDefine;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\User;
use App\Services\Ledger\LedgerArchiveService;
use App\Services\Ledger\LedgerImportWriter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * #498 §2.3: 取り込みで作る 5 つの change_source（import_attach を除く）ごとに、
 * 版が 1 つできて latest_diff_id が指すことを確かめる。
 * 内容が変わらない行は ledgers にも ledger_diffs にも書かず、changed_at が進まないことも確かめる
 * （§4 の LedgerImportVersioningTest）。
 */
#[CoversClass(LedgerImportWriter::class)]
class LedgerImportVersioningTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected User $user;

    protected LedgerDefine $ledgerDefine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $this->ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'workflow_enabled' => false,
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
    public function 新規行はimport_createで版が1つできる(): void
    {
        $ledgerImportId = $this->importId();
        $counts = $this->writer()->writeRows(
            $this->ledgerDefine, $ledgerImportId, LedgerImport::MODE_UPDATE, [], [1 => $this->row('', 'NEW')],
            LedgerImportTargets::load($this->ledgerDefine), $this->user->id
        );

        $this->assertSame(1, $counts['created']);
        $ledger = Ledger::where('ledger_define_id', $this->ledgerDefine->id)->firstOrFail();
        $this->assertSame(1, $ledger->version);
        $this->assertNotNull($ledger->latest_diff_id);
        $diff = LedgerDiff::findOrFail($ledger->latest_diff_id);
        $this->assertSame(LedgerDiffChangeSource::IMPORT_CREATE, $diff->change_source);
        $this->assertSame($ledgerImportId, $diff->ledger_import_id);
        $this->assertSame(1, $diff->import_row);
    }

    #[Test]
    public function 削除済みidの入れ直しはimport_reviveで版が1つできる(): void
    {
        $deleted = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);
        app(LedgerArchiveService::class)->archiveAndDelete($deleted, 'manual');

        $counts = $this->writer()->writeRows(
            $this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, [], [1 => $this->row((string) $deleted->id, 'REVIVED')],
            LedgerImportTargets::load($this->ledgerDefine), $this->user->id
        );

        $this->assertSame(1, $counts['revived']);
        $ledger = Ledger::findOrFail($deleted->id);
        $this->assertSame(1, $ledger->version);
        $diff = LedgerDiff::findOrFail($ledger->latest_diff_id);
        $this->assertSame(LedgerDiffChangeSource::IMPORT_REVIVE, $diff->change_source);
    }

    #[Test]
    public function 既存行の変更はimport_updateで版が1つ進む(): void
    {
        $existing = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'BEFORE'],
            'status' => WorkflowStatus::NONE,
        ]);

        $counts = $this->writer()->writeRows(
            $this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, [], [1 => $this->row((string) $existing->id, 'AFTER')],
            LedgerImportTargets::load($this->ledgerDefine), $this->user->id
        );

        $this->assertSame(1, $counts['updated']);
        $existing->refresh();
        $this->assertSame(2, $existing->version);
        $diff = LedgerDiff::findOrFail($existing->latest_diff_id);
        $this->assertSame(LedgerDiffChangeSource::IMPORT_UPDATE, $diff->change_source);
    }

    #[Test]
    public function 承認済みの空欄補填はimport_fill_approvedで承認を外さない(): void
    {
        $existing = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => ''],
            'status' => WorkflowStatus::APPROVED,
        ]);

        $counts = $this->writer()->writeRows(
            $this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, [], [1 => $this->row((string) $existing->id, 'FILLED')],
            LedgerImportTargets::load($this->ledgerDefine), $this->user->id
        );

        $this->assertSame(1, $counts['filled_approved']);
        $existing->refresh();
        $this->assertSame(WorkflowStatus::APPROVED, $existing->status);
        $diff = LedgerDiff::findOrFail($existing->latest_diff_id);
        $this->assertSame(LedgerDiffChangeSource::IMPORT_FILL_APPROVED, $diff->change_source);
    }

    #[Test]
    public function 承認済みの値書き換えは確認があればimport_change_approvedになる(): void
    {
        $existing = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'OLD'],
            'status' => WorkflowStatus::APPROVED,
        ]);

        $counts = $this->writer()->writeRows(
            $this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, ['approved_value_change' => true],
            [1 => $this->row((string) $existing->id, 'NEW')],
            LedgerImportTargets::load($this->ledgerDefine), $this->user->id
        );

        $this->assertSame(1, $counts['changed_approved']);
        $existing->refresh();
        $this->assertSame(WorkflowStatus::APPROVED, $existing->status);
        $diff = LedgerDiff::findOrFail($existing->latest_diff_id);
        $this->assertSame(LedgerDiffChangeSource::IMPORT_CHANGE_APPROVED, $diff->change_source);
    }

    #[Test]
    public function 承認済みの値書き換えは確認が無ければ書かない(): void
    {
        $existing = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'OLD'],
            'status' => WorkflowStatus::APPROVED,
        ]);
        $originalVersion = $existing->fresh()->version;
        $originalDiffId = $existing->fresh()->latest_diff_id;

        $counts = $this->writer()->writeRows(
            $this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, [], [1 => $this->row((string) $existing->id, 'NEW')],
            LedgerImportTargets::load($this->ledgerDefine), $this->user->id
        );

        $this->assertSame(1, $counts['approved_change_blocked']);
        $existing->refresh();
        $this->assertSame('OLD', $existing->content[0]);
        $this->assertSame($originalVersion, $existing->version);
        $this->assertSame($originalDiffId, $existing->latest_diff_id);
    }

    #[Test]
    public function 内容が変わらない行は書かずchanged_atも進まない(): void
    {
        $existing = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'SAME'],
        ]);
        $existing = $existing->fresh();
        $originalChangedAt = $existing->changed_at;
        $originalVersion = $existing->version;

        sleep(1);

        $counts = $this->writer()->writeRows(
            $this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, [], [1 => $this->row((string) $existing->id, 'SAME')],
            LedgerImportTargets::load($this->ledgerDefine), $this->user->id
        );

        $this->assertSame(1, $counts['unchanged']);
        $existing->refresh();
        $this->assertSame($originalVersion, $existing->version);
        $this->assertSame($originalChangedAt, $existing->changed_at);
        $this->assertSame(0, LedgerDiff::where('ledger_id', $existing->id)->count());
    }
}
