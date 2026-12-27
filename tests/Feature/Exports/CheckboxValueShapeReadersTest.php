<?php

namespace Tests\Feature\Exports;

use App\Exports\LedgerExport;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Services\Bi\LedgerTransferRecordBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * チェックボックスの値は並びと対応表の 2 つの形で保存されうる。
 * 出力（CSV）と BI の転送は、どちらの形でも表示と同じ表示名を出す（#564）。
 */
class CheckboxValueShapeReadersTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected bool $tenancy = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        Queue::fake();
    }

    private function define(): LedgerDefine
    {
        return LedgerDefine::factory()->create([
            'column_define' => [
                ['id' => 0, 'name' => '点検項目', 'type' => 'chk', 'order' => 1, 'options' => ['外観', '動作', '清掃']],
            ],
        ]);
    }

    /** 保存時の正規化を通さず、旧フォームが書いた形のまま保存する（入れ子の配列は AsColumnArrayJson の直列化の形）。 */
    private function ledgerStoredAs(LedgerDefine $define, array $stored): Ledger
    {
        $ledger = Ledger::factory()->create(['ledger_define_id' => $define->id, 'content' => [[]]]);
        DB::table('ledgers')->where('id', $ledger->id)->update(['content' => json_encode(['___serialized___'.serialize($stored)], JSON_UNESCAPED_UNICODE)]);

        return Ledger::query()->findOrFail($ledger->id);
    }

    /** @return array<string, array{0: array<int|string, mixed>}> */
    public static function shapes(): array
    {
        return [
            'list' => [['外観', '清掃']],
            'map' => [['外観' => true, '動作' => false, '清掃' => true]],
            'map from prefill link' => [['外観' => '1', '動作' => '0', '清掃' => '1']],
        ];
    }

    #[Test]
    #[DataProvider('shapes')]
    public function csv_export_emits_the_selected_labels_for_either_shape(array $stored): void
    {
        $define = $this->define();
        $ledger = $this->ledgerStoredAs($define, $stored);

        $export = new LedgerExport($define->id, [], [], $define->column_define);

        $this->assertSame('["外観","清掃"]', $export->map($ledger)[0]);
    }

    #[Test]
    public function csv_export_leaves_an_unchecked_cell_empty(): void
    {
        $define = $this->define();
        $ledger = $this->ledgerStoredAs($define, ['外観' => false]);

        $export = new LedgerExport($define->id, [], [], $define->column_define);

        $this->assertSame('', $export->map($ledger)[0]);
    }

    #[Test]
    #[DataProvider('shapes')]
    public function bi_transfer_emits_the_selected_labels_for_either_shape(array $stored): void
    {
        $define = $this->define();
        $ledger = $this->ledgerStoredAs($define, $stored);

        $record = app(LedgerTransferRecordBuilder::class)
            ->buildMany(Ledger::query()->whereKey($ledger->id)->with('define')->get())[0];

        $this->assertSame(['点検項目' => ['外観', '清掃']], $record['content']);
    }
}
