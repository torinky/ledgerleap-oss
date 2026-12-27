<?php

namespace Tests\Feature\Import;

use App\Imports\LedgerImport;
use App\Imports\LedgerImportTargets;
use App\Models\ColumnDefine;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Services\Ledger\LedgerImportWriter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * #498 §2.5: 取り込みは normalizeValues() だけを呼び、applyAutoFill()（自動入力）は呼ばない。
 * 数値・電話番号は整形するが、テキスト・選択・添付ファイルは変えない。
 * 数字だけの日付の値は UNIX 秒として誤読されるため整形せず残す。
 */
#[CoversClass(LedgerImportWriter::class)]
class LedgerImportNormalizeTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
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

    private function importRow(LedgerDefine $define, array $values): Ledger
    {
        $row = ['[[[id]]]' => '', '[[[updated_at]]]' => '', '[[[created_at]]]' => ''] + $values;
        $this->writer()->writeRows(
            $define, $this->importId(), LedgerImport::MODE_UPDATE, [], [1 => $row],
            LedgerImportTargets::load($define), $this->user->id
        );

        return Ledger::where('ledger_define_id', $define->id)->firstOrFail();
    }

    #[Test]
    public function 全角数字は半角へ整形される(): void
    {
        $define = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'column_define' => [new ColumnDefine(0, '数値', 'number', 1, [], false, false, 1, '', [], 1, null)],
        ]);

        $ledger = $this->importRow($define, ['数値' => '１２３']);

        $this->assertSame('123', (string) $ledger->content[0]);
    }

    #[Test]
    public function テキスト型は値を変えない(): void
    {
        $define = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'column_define' => [new ColumnDefine(0, '氏名', 'text', 1, [], false, false, 1, '', [], 1, null)],
        ]);

        $ledger = $this->importRow($define, ['氏名' => '　全角スペース付き　']);

        $this->assertSame('　全角スペース付き　', $ledger->content[0]);
    }

    #[Test]
    public function 選択型は値を変えない(): void
    {
        $define = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'column_define' => [new ColumnDefine(0, '区分', 'select', 1, ['A', 'B'], false, false, 1, '', [], 1, null)],
        ]);

        $ledger = $this->importRow($define, ['区分' => 'A']);

        $this->assertSame('A', $ledger->content[0]);
    }

    #[Test]
    public function 添付ファイル型はjson配列のまま変えない(): void
    {
        // AsColumnArrayJson は全カラムが空だと content 全体を [] に畳むため、
        // 添付列だけが空でも判定できるよう、値のある列をもう 1 つ添える。
        $define = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'column_define' => [
                new ColumnDefine(0, '添付', 'files', 1, [], false, false, 1, '', [], 1, null),
                new ColumnDefine(1, '氏名', 'text', 2, [], false, false, 2, '', [], 1, null),
            ],
        ]);

        // 既存の添付を指さない JSON は #498 §2.9 により保存されない（空のまま）。
        $ledger = $this->importRow($define, ['添付' => '', '氏名' => 'X']);

        $this->assertSame([], $ledger->content[0]);
    }

    #[Test]
    public function 数字だけの日付は整形せず残す(): void
    {
        $define = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'column_define' => [new ColumnDefine(0, '日付', 'YMD', 1, [], false, false, 1, '', [], 1, null)],
        ]);

        // 45000 は Excel の日付シリアル値。UNIX 秒として読むと 1970 年になってしまうため、
        // 取り込みでは convertColumnValue2Text() を呼ばず、restoreColumnValueFromText() の結果のまま残す。
        // AsColumnArrayJson は Mroonga のベクターカラム対策で整数を文字列へ変換して保存する。
        $ledger = $this->importRow($define, ['日付' => '45000']);

        $this->assertSame('45000', $ledger->content[0]);
    }

    #[Test]
    public function 日付文字列は整形される(): void
    {
        $define = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'column_define' => [new ColumnDefine(0, '日付', 'YMD', 1, [], false, false, 1, '', [], 1, null)],
        ]);

        $ledger = $this->importRow($define, ['日付' => '2024/01/02']);

        $this->assertSame('2024-01-02', $ledger->content[0]);
    }

    #[Test]
    public function 自動入力は取り込みで走らない(): void
    {
        // default_offset を持つ日付列（自動入力対象）。CSV で空欄でも値を作らない。
        // AsColumnArrayJson は全カラムが空だと content 全体を [] に畳むため、
        // 値のある列をもう 1 つ添えて判定する。
        $define = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'column_define' => [
                new ColumnDefine(0, '自動日付', 'YMD', 1, ['default_offset' => '0', 'overwrite_existing' => false], false, false, 1, '', [], 1, null),
                new ColumnDefine(1, '氏名', 'text', 2, [], false, false, 2, '', [], 1, null),
            ],
        ]);

        $ledger = $this->importRow($define, ['自動日付' => '', '氏名' => 'X']);

        $this->assertEmpty($ledger->content[0]);
    }
}
