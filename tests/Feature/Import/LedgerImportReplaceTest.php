<?php

namespace Tests\Feature\Import;

use App\Enums\LedgerImportMode;
use App\Enums\LedgerImportStatus;
use App\Imports\LedgerImport;
use App\Jobs\Ledger\FinalizeLedgerImportJob;
use App\Models\ColumnDefine;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerImportRun;
use App\Models\User;
use Maatwebsite\Excel\Facades\Excel;
use Maatwebsite\Excel\Imports\HeadingRowFormatter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\DatabaseMigrationsOnce;

/**
 * #498 §2.6: 入れ替えモードは「CSV にある ID の行は上書きし、無い ID の行だけを締めでアーカイブへ移す」。
 * アーカイブは締めのジョブでしか行わず、失敗した取り込みでは消さない。
 */
#[CoversClass(FinalizeLedgerImportJob::class)]
class LedgerImportReplaceTest extends TestCase
{
    use DatabaseMigrationsOnce;

    protected bool $tenancy = true;

    /**
     * #498: LedgerImport は ShouldQueue + WithChunkReading のため、Excel::import() のチャンクの
     * ジョブはキュー経由で collection() を呼ぶ。既定の Queue::fake() だとそのジョブが実行されず
     * 1 行も書かれないため、このクラスでは実キュー（QUEUE_CONNECTION=sync）で走らせる。
     */
    protected bool $fakeQueue = false;

    protected User $user;

    protected LedgerDefine $ledgerDefine;

    protected function setUp(): void
    {
        parent::setUp();

        // Queue::fake() は #498 で LedgerImport が ShouldQueue + WithChunkReading になったため使えない。
        // fake queue は Excel のチャンク読み込みジョブ自体も飲み込み、Excel::import() が何も書かなくなる。
        // RAG は .env.testing で無効なため、外部サービスへは実際には飛ばない。
        $this->setUpDatabaseMigrationsOnce();
        $this->tenant = static::$sharedTenantForMigrationsOnce;

        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $this->ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'column_define' => [new ColumnDefine(0, '氏名', 'text', 1, [], false, false, 1, '', [], 1, null)],
        ]);
    }

    protected function getTablesToTruncateForMigrationsOnce(): array
    {
        return ['ledgers', 'ledger_diffs', 'ledger_deletions', 'ledger_chunks', 'activity_log', 'ledger_imports'];
    }

    protected function tearDown(): void
    {
        $this->tearDownDatabaseMigrationsOnce();
        parent::tearDown();
    }

    private function runReplace(array $rows): LedgerImportRun
    {
        $lines = ['"[[[id]]]","氏名"'];
        foreach ($rows as [$id, $name]) {
            $lines[] = "\"{$id}\",\"{$name}\"";
        }
        $path = tempnam(sys_get_temp_dir(), 'replace').'.csv';
        file_put_contents($path, implode("\n", $lines)."\n");

        $run = LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'user_id' => $this->user->id,
            'mode' => LedgerImportMode::REPLACE,
            'original_filename' => 'replace.csv',
            'stored_path' => $path,
            'status' => LedgerImportStatus::RUNNING,
        ]);
        Excel::import(new LedgerImport($this->ledgerDefine, LedgerImport::MODE_DESTOROY, $run->id, $this->user->id), $path, null, \Maatwebsite\Excel\Excel::CSV);
        unlink($path);

        return $run->fresh();
    }

    #[Test]
    public function csvにあるidは残りcsvに無いidだけがアーカイブされる(): void
    {
        $kept = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id, 'content' => [0 => 'KEPT']]);
        $dropped = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id, 'content' => [0 => 'DROPPED']]);

        $run = $this->runReplace([[$kept->id, 'KEPT-2']]);

        // 締めのジョブが走る前は、まだ何もアーカイブされていない。
        $this->assertDatabaseHas('ledgers', ['id' => $dropped->id]);

        app()->call([new FinalizeLedgerImportJob($run->id), 'handle']);

        $this->assertDatabaseHas('ledgers', ['id' => $kept->id]);
        $this->assertSame('KEPT-2', Ledger::find($kept->id)->content[0]);
        $this->assertDatabaseMissing('ledgers', ['id' => $dropped->id]);
        $this->assertDatabaseHas('ledger_deletions', ['ledger_id' => $dropped->id, 'deleted_reason' => 'import_replace']);
        $this->assertSame(LedgerImportStatus::COMPLETED, $run->fresh()->status);
    }

    #[Test]
    public function 失敗した取り込みでは消さない(): void
    {
        $survivor = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id, 'content' => [0 => 'SURVIVOR']]);

        $run = LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'user_id' => $this->user->id,
            'mode' => LedgerImportMode::REPLACE,
            'original_filename' => 'replace.csv',
            'stored_path' => '/dev/null',
            'status' => LedgerImportStatus::RUNNING,
        ]);

        $import = new LedgerImport($this->ledgerDefine, LedgerImport::MODE_DESTOROY, $run->id, $this->user->id);
        $import->failed(new \RuntimeException('boom'));

        // failed() は status を failed にするだけで、締めのジョブ（アーカイブ）は走らない。
        $this->assertSame(LedgerImportStatus::FAILED, $run->fresh()->status);
        $this->assertDatabaseHas('ledgers', ['id' => $survivor->id]);
    }

    /**
     * キューのワーカーでは取り込みのコンストラクタが走らず、HeadingRowFormatter::default('none') が効かない。
     * config/excel.php の書式が slug だと日本語の列名が空文字に、[[[id]]] が id になり、
     * 値がすべて失われ、上書きが新規として入った（#498 S3 の実機確認で発覚）。
     * コンストラクタの後で書式を config の値へ戻し、ワーカーと同じ状態で取り込む。
     */
    #[Test]
    public function ワーカーと同じ見出しの書式でもidと日本語の列名を読む(): void
    {
        $existing = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id, 'content' => [0 => 'OLD']]);
        $path = tempnam(sys_get_temp_dir(), 'worker').'.csv';
        file_put_contents($path, "\"[[[id]]]\",\"氏名\"\n\"{$existing->id}\",\"NEW\"\n");

        $run = LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'user_id' => $this->user->id,
            'mode' => LedgerImportMode::OVERWRITE,
            'original_filename' => 'worker.csv',
            'stored_path' => $path,
            'status' => LedgerImportStatus::RUNNING,
        ]);
        $import = new LedgerImport($this->ledgerDefine, LedgerImport::MODE_UPDATE, $run->id, $this->user->id);
        HeadingRowFormatter::reset();

        try {
            Excel::import($import, $path, null, \Maatwebsite\Excel\Excel::CSV);
        } finally {
            unlink($path);
        }

        $this->assertSame('NEW', $existing->fresh()->content[0]);
        $this->assertSame(1, Ledger::where('ledger_define_id', $this->ledgerDefine->id)->count(), '上書きが新規として入った');
    }
}
