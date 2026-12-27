<?php

namespace Tests\Feature\Import;

use App\Imports\LedgerImport;
use App\Imports\LedgerImportTargets;
use App\Models\ColumnDefine;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Services\Ledger\LedgerImportWriter;
use Maatwebsite\Excel\Events\BeforeImport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * #498 スプリント 2: LedgerImport は ShouldQueue + ToCollection に変わり、行の分類・書き込みの実体は
 * App\Services\Ledger\LedgerImportWriter に移った。ここでは Writer を直接呼び、CSV ファイルや
 * キューの配線を経由せずに分類・書き込みのふるまいを確かめる。CSV ファイル経由の境界確認は
 * LedgerImportBoundaryTest、権限・画面配線は ImportAuthorizationTest / Livewire\Ledger\ImportTest。
 */
#[CoversClass(LedgerImport::class)]
#[CoversClass(LedgerImportWriter::class)]
class LedgerImportTest extends TestCase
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

        // text/number カラムを持つ台帳定義
        $this->ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'column_define' => [
                new ColumnDefine(0, '氏名', 'text', 1, [], false, false, 1, '', [], 1, null),
                new ColumnDefine(1, '年齢', 'number', 2, [], false, false, 2, '', [], 1, null),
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

    private function targets(): LedgerImportTargets
    {
        return LedgerImportTargets::load($this->ledgerDefine);
    }

    // ================================================================
    // 新規作成ケース（id なし）
    // ================================================================

    #[Test]
    public function 新規行はidなしで作成される(): void
    {
        $row = [
            '[[[id]]]' => '',
            '[[[updated_at]]]' => '',
            '[[[created_at]]]' => '',
            '[[[modifier_id]]]' => '',
            '[[[creator_id]]]' => '',
            '氏名' => '田中 花子',
            '年齢' => '25',
        ];

        $counts = $this->writer()->writeRows(
            $this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, [], [1 => $row], $this->targets(), $this->user->id
        );

        $this->assertSame(1, $counts['created']);
        $ledger = Ledger::where('ledger_define_id', $this->ledgerDefine->id)->first();
        $this->assertNotNull($ledger);
        $this->assertSame('田中 花子', $ledger->content[0]);
    }

    // ================================================================
    // 更新ケース（id あり）
    // ================================================================

    #[Test]
    public function 既存行はidを指定して更新される(): void
    {
        $existing = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'BEFORE', 1 => '1'],
        ]);

        $row = [
            '[[[id]]]' => (string) $existing->id,
            '[[[updated_at]]]' => now()->toDateTimeString(),
            '[[[created_at]]]' => now()->toDateTimeString(),
            '[[[modifier_id]]]' => (string) $this->user->id,
            '[[[creator_id]]]' => (string) $this->user->id,
            '氏名' => '山田 太郎',
            '年齢' => '30',
        ];

        $counts = $this->writer()->writeRows(
            $this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, [], [1 => $row], $this->targets(), $this->user->id
        );

        $this->assertSame(1, $counts['updated']);
        $this->assertSame('山田 太郎', $existing->fresh()->content[0]);
        $this->assertSame(2, $existing->fresh()->version);
    }

    // ================================================================
    // MODE_INSERT — 新規作成モード（id があっても無視して挿入）
    // ================================================================

    #[Test]
    public function 新規モードはid欄を無視して挿入する(): void
    {
        $row = ['氏名' => '鈴木 一郎', '年齢' => '40'];

        $counts = $this->writer()->writeRows(
            $this->ledgerDefine, $this->importId(), LedgerImport::MODE_INSERT, [], [1 => $row], $this->targets(), $this->user->id
        );

        $this->assertSame(1, $counts['created']);
    }

    // ================================================================
    // 内容の組み立て
    // ================================================================

    #[Test]
    public function contentはカラムidをキーにした配列になる(): void
    {
        $row = [
            '[[[id]]]' => '', '[[[updated_at]]]' => '', '[[[created_at]]]' => '',
            '[[[modifier_id]]]' => '', '[[[creator_id]]]' => '',
            '氏名' => '佐藤 次郎', '年齢' => '35',
        ];

        $this->writer()->writeRows($this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, [], [1 => $row], $this->targets(), $this->user->id);

        $ledger = Ledger::where('ledger_define_id', $this->ledgerDefine->id)->first();
        $this->assertIsArray($ledger->content);
        $this->assertArrayHasKey(0, $ledger->content);
        $this->assertArrayHasKey(1, $ledger->content);
        $this->assertSame('佐藤 次郎', $ledger->content[0]);
    }

    #[Test]
    public function csv設定が期待どおりに返る(): void
    {
        $import = new LedgerImport($this->ledgerDefine, LedgerImport::MODE_UPDATE, 1, $this->user->id);
        $settings = $import->getCsvSettings();

        $this->assertArrayHasKey('delimiter', $settings);
        $this->assertArrayHasKey('enclosure', $settings);
        $this->assertArrayHasKey('input_encoding', $settings);
        $this->assertSame('"', $settings['enclosure']);
        $this->assertSame('UTF-8', $settings['input_encoding']);
    }

    #[Test]
    public function チャンクサイズは1000(): void
    {
        $import = new LedgerImport($this->ledgerDefine, LedgerImport::MODE_UPDATE, 1, $this->user->id);

        $this->assertSame(1000, $import->chunkSize());
    }

    #[Test]
    public function 再試行しない設定になっている(): void
    {
        $import = new LedgerImport($this->ledgerDefine, LedgerImport::MODE_UPDATE, 1, $this->user->id);

        $this->assertSame(1, $import->tries);
    }

    #[Test]
    public function readsidは上書きと入れ替えだけtrue(): void
    {
        $this->assertTrue((new LedgerImport($this->ledgerDefine, LedgerImport::MODE_UPDATE, 1, $this->user->id))->readsId());
        $this->assertTrue((new LedgerImport($this->ledgerDefine, LedgerImport::MODE_DESTOROY, 1, $this->user->id))->readsId());
        $this->assertFalse((new LedgerImport($this->ledgerDefine, LedgerImport::MODE_INSERT, 1, $this->user->id))->readsId());
    }

    #[Test]
    public function register_eventsはbeforeimportを持つ(): void
    {
        $import = new LedgerImport($this->ledgerDefine, LedgerImport::MODE_UPDATE, 1, $this->user->id);
        $events = $import->registerEvents();

        $this->assertArrayHasKey(BeforeImport::class, $events);
    }

    // ================================================================
    // 日本語・特殊文字の往復テスト
    // ================================================================

    #[Test]
    public function 日本語と記号を含む値を保持する(): void
    {
        $row = [
            '[[[id]]]' => '', '[[[updated_at]]]' => '', '[[[created_at]]]' => '',
            '氏名' => '山田　花子（テスト）', '年齢' => '0',
        ];

        $this->writer()->writeRows($this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, [], [1 => $row], $this->targets(), $this->user->id);

        $ledger = Ledger::where('ledger_define_id', $this->ledgerDefine->id)->first();
        $this->assertNotNull($ledger);
        $this->assertSame('山田　花子（テスト）', $ledger->content[0]);
    }

    // ================================================================
    // エラーケース — 存在しないカラム名は空文字になること
    // ================================================================

    #[Test]
    public function 欠けている列は空文字になる(): void
    {
        $row = [
            '[[[id]]]' => '', '[[[updated_at]]]' => '', '[[[created_at]]]' => '',
            '[[[modifier_id]]]' => '', '[[[creator_id]]]' => '',
            '年齢' => '20',
            // '氏名' は意図的に省略
        ];

        $this->writer()->writeRows($this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, [], [1 => $row], $this->targets(), $this->user->id);

        $ledger = Ledger::where('ledger_define_id', $this->ledgerDefine->id)->first();
        $this->assertNotNull($ledger);
        $this->assertEmpty($ledger->content[0]);
    }

    /**
     * #498 §2.8: 新規行を保存した時点で ID を知らせる（版を書く前に止まっても孤児行を数えられる）。
     */
    #[Test]
    public function 新規行を保存した時点でidを知らせる(): void
    {
        $notified = [];
        $row = [
            '[[[id]]]' => '', '[[[updated_at]]]' => '', '[[[created_at]]]' => '',
            '[[[modifier_id]]]' => '', '[[[creator_id]]]' => '',
            '氏名' => '通知 太郎', '年齢' => '1',
        ];

        $this->writer()->writeRows(
            $this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, [], [1 => $row],
            $this->targets(), $this->user->id,
            function (int $id) use (&$notified): void {
                $notified[] = $id;
            }
        );

        $ledger = Ledger::where('ledger_define_id', $this->ledgerDefine->id)->firstOrFail();
        $this->assertSame([$ledger->id], $notified);
    }
}
