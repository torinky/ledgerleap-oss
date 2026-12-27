<?php

namespace Tests\Feature\Import;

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
 * #498 §2.8: 同じ取り込み（ledger_import_id）をやり直しても、既に版がある行（同じ import_row）は
 * 二重に版が付かない。
 */
#[CoversClass(LedgerImportWriter::class)]
class LedgerImportRetryTest extends TestCase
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
            'column_define' => [new ColumnDefine(0, '氏名', 'text', 1, [], false, false, 1, '', [], 1, null)],
        ]);
    }

    private function writer(): LedgerImportWriter
    {
        return app(LedgerImportWriter::class);
    }

    /**
     * ledger_diffs は Mroonga のストレージモードでロールバックが効かず、テストの transaction では
     * 消えずに残る。固定値だと別のテストメソッドが書いた (ledger_import_id, import_row) と衝突するため、
     * 呼ぶたびに違う値を使う。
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
    public function 同じ取り込みidと行番号をやり直しても既存行は二重に版が付かない(): void
    {
        $existing = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'BEFORE'],
        ]);
        $rows = [7 => $this->row((string) $existing->id, 'AFTER')];
        $ledgerImportId = $this->importId();

        $first = $this->writer()->writeRows(
            $this->ledgerDefine, $ledgerImportId, LedgerImport::MODE_UPDATE, [], $rows,
            LedgerImportTargets::load($this->ledgerDefine), $this->user->id
        );
        $this->assertSame(1, $first['updated']);
        $versionAfterFirst = $existing->fresh()->version;

        // 同じ ledger_import_id・import_row でやり直す。
        $second = $this->writer()->writeRows(
            $this->ledgerDefine, $ledgerImportId, LedgerImport::MODE_UPDATE, [], $rows,
            LedgerImportTargets::load($this->ledgerDefine), $this->user->id
        );

        $this->assertSame(1, $second['skipped_retry']);
        $this->assertSame(0, $second['updated']);
        $this->assertSame($versionAfterFirst, $existing->fresh()->version);
        $this->assertSame(1, LedgerDiff::where('ledger_id', $existing->id)
            ->where('ledger_import_id', $ledgerImportId)
            ->where('import_row', 7)
            ->count());
    }

    #[Test]
    public function 別の取り込みidなら同じ行番号でも書き込む(): void
    {
        $existing = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'BEFORE'],
        ]);
        $rows = [1 => $this->row((string) $existing->id, 'AFTER')];
        $firstImportId = $this->importId();
        $secondImportId = $this->importId();

        $this->writer()->writeRows($this->ledgerDefine, $firstImportId, LedgerImport::MODE_UPDATE, [], $rows, LedgerImportTargets::load($this->ledgerDefine), $this->user->id);
        $counts = $this->writer()->writeRows(
            $this->ledgerDefine, $secondImportId, LedgerImport::MODE_UPDATE, [], [1 => $this->row((string) $existing->id, 'AFTER2')],
            LedgerImportTargets::load($this->ledgerDefine), $this->user->id
        );

        $this->assertSame(1, $counts['updated']);
        $this->assertSame('AFTER2', $existing->fresh()->content[0]);
    }
}
