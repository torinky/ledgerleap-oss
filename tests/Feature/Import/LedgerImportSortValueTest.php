<?php

namespace Tests\Feature\Import;

use App\Imports\LedgerImport;
use App\Imports\LedgerImportTargets;
use App\Models\ColumnDefine;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Services\Ledger\LedgerImportWriter;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * #498 スプリント 2: 取り込みは upsert ではなく Eloquent の create/update で書く。
 * そのため LedgerObserver::saving() が動き、取り込んだ行にも default_sort_value が入る。
 * 旧 LedgerImport::model() の検証を、書き込みの実体である LedgerImportWriter 経由へ移した。
 */
class LedgerImportSortValueTest extends TestCase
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

        // 台帳定義作成（sort_indexあり）
        $this->ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'column_define' => [
                new ColumnDefine(0, '氏名', 'text', 1, [], false, false, 1, '', [], 1, null),
                new ColumnDefine(1, '年齢', 'number', 2, [], false, false, 2, '', [], 1, null),
            ],
        ]);
    }

    /**
     * ledger_diffs は Mroonga のストレージモードでロールバックが効かず残るため、
     * (ledger_import_id, import_row) の衝突を避けてメソッドごとに違う取り込み ID を使う。
     */
    #[Test]
    public function 取り込んだ行に並べ替えの値が入る(): void
    {
        $row = [
            '[[[id]]]' => '',
            '[[[updated_at]]]' => '',
            '[[[created_at]]]' => '',
            '[[[modifier_id]]]' => '',
            '[[[creator_id]]]' => '',
            '氏名' => '山田 太郎',
            '年齢' => '30',
        ];

        app(LedgerImportWriter::class)->writeRows(
            $this->ledgerDefine,
            random_int(1, 2_000_000_000),
            LedgerImport::MODE_UPDATE,
            [],
            [1 => $row],
            LedgerImportTargets::load($this->ledgerDefine),
            $this->user->id,
        );

        $expectedSortValue = '山田 太郎|+00000000000000000030.0000000000';
        $ledger = Ledger::where('ledger_define_id', $this->ledgerDefine->id)->first();

        $this->assertNotNull($ledger);
        $this->assertSame($expectedSortValue, $ledger->default_sort_value);
        $this->assertDatabaseHas('ledgers', [
            'id' => $ledger->id,
            'default_sort_value' => $expectedSortValue,
        ]);
    }
}
