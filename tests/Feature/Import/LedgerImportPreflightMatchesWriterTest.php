<?php

namespace Tests\Feature\Import;

use App\Enums\LedgerImportMode;
use App\Enums\LedgerImportStatus;
use App\Enums\WorkflowStatus;
use App\Imports\LedgerImport;
use App\Imports\LedgerImportPreflight;
use App\Jobs\Ledger\FinalizeLedgerImportJob;
use App\Models\ColumnDefine;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerImportRun;
use App\Models\User;
use App\Services\Ledger\LedgerArchiveService;
use App\Services\Ledger\LedgerImportWriter;
use Maatwebsite\Excel\Facades\Excel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\DatabaseMigrationsOnce;

/**
 * 点検（LedgerImportPreflight）と書き込み（LedgerImportWriter）が、同じ CSV に対して
 * 分類ごとに同じ件数を出すことを確かめる（#498 §3 スプリント 3）。
 *
 * #499 のレビューでは、点検側と書き込み側が別々に分類の規則を持ったため件数がずれ、blocking の
 * 指摘になった（下調べメモ §8）。この経緯を踏まえ、両者は App\Services\Ledger\LedgerImportRowClassifier
 * を共有する。テストは分類ロジックを点検側だけへ戻すと落ちることで、共有が保たれているかを検知する。
 */
#[CoversClass(LedgerImportPreflight::class)]
#[Group('database-migrations')]
class LedgerImportPreflightMatchesWriterTest extends TestCase
{
    use DatabaseMigrationsOnce;

    protected bool $tenancy = true;

    protected bool $fakeQueue = false;

    protected User $user;

    protected LedgerDefine $ledgerDefine;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $this->ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'workflow_enabled' => false,
            'column_define' => [
                new ColumnDefine(0, '氏名', 'text', 1, [], false, false, 1, '', [], 1, null),
                new ColumnDefine(1, '日付', 'YMD', 1, [], false, false, 1, '', [], 1, null),
                new ColumnDefine(2, '添付', 'files', 1, [], false, false, 1, '', [], 1, null),
            ],
        ]);
    }

    /**
     * @return array{path: string, created: Ledger, updated: Ledger, filled: Ledger, changed: Ledger, unchanged: Ledger, revivedId: int}
     */
    private function buildScenario(): array
    {
        $created = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'UPDATED-BEFORE', 1 => '', 2 => []],
            'status' => WorkflowStatus::NONE,
        ]);
        $filled = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => '', 1 => '', 2 => []],
            'status' => WorkflowStatus::APPROVED,
        ]);
        $changed = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'CHANGED-BEFORE', 1 => '', 2 => []],
            'status' => WorkflowStatus::APPROVED,
        ]);
        $unchanged = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'SAME', 1 => '', 2 => []],
            'status' => WorkflowStatus::NONE,
        ]);
        $deleted = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);
        app(LedgerArchiveService::class)->archiveAndDelete($deleted, 'manual');

        // 新規と入れ直しの行にも、点検と書き込みで数え方が分かれやすい値を入れる（#498 S3 のレビュー）。
        // 数字だけの日付、読めない日時と未来の日時、添付待ちのファイル名、どちらの候補にも当たらない
        // ハッシュ名。内容の変わらない行の読めない日時は、書かないため数えない。
        $lines = ['"[[[id]]]","[[[updated_at]]]","氏名","日付","添付"'];
        // 添付ファイル列の複数のファイルは `|` で区切って書ける。前後の空白は除き、空の要素は捨てる
        // （#498 §3 スプリント 3b 設計 9）。点検と書き込みが同じ数え方をすることをここでも見る。
        $lines[] = '"","not-a-date","NEW-ROW","45000","report.pdf| photo2.jpg |"';
        $lines[] = "\"{$created->id}\",\"2099-01-01 00:00:00\",\"UPDATED-AFTER\",\"\",\"\"";
        $lines[] = "\"{$filled->id}\",\"\",\"FILLED\",\"\",\"\"";
        $lines[] = "\"{$changed->id}\",\"\",\"CHANGED-AFTER\",\"\",\"\"";
        $lines[] = "\"{$unchanged->id}\",\"not-a-date\",\"SAME\",\"\",\"\"";
        // #498 スプリント 4a（ADR 8）: このハッシュ名はこの行の添付を指さず、付け直しの候補にも
        // 無いため（このテナントに該当する AttachedFile が無い）、元のファイル名で添付待ちにする。
        $lines[] = "\"{$deleted->id}\",\"\",\"REVIVED\",\"\",\"{\"\"deadbeef.pdf\"\":\"\"x.pdf\"\"}\"";
        $lines[] = '"999999999","","REJECTED","",""';

        $path = tempnam(sys_get_temp_dir(), 'match').'.csv';
        file_put_contents($path, implode("\n", $lines)."\n");

        return [
            'path' => $path,
            'created' => $created,
            'updated' => $created,
            'filled' => $filled,
            'changed' => $changed,
            'unchanged' => $unchanged,
            'revivedId' => $deleted->id,
        ];
    }

    #[Test]
    public function 点検の件数と結果の件数が分類ごとに一致する(): void
    {
        $scenario = $this->buildScenario();

        $preflight = new LedgerImportPreflight($this->ledgerDefine, LedgerImport::MODE_UPDATE);
        Excel::import($preflight, $scenario['path'], null, \Maatwebsite\Excel\Excel::CSV);
        $preflightCounts = $preflight->counts();

        $run = LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'user_id' => $this->user->id,
            'mode' => LedgerImportMode::fromLegacyMode(LedgerImport::MODE_UPDATE),
            'original_filename' => 'match.csv',
            'stored_path' => $scenario['path'],
            'status' => LedgerImportStatus::RUNNING,
            // 点検は「承認済みの値の書き換えが何件あるか」を確認済みとして数える(§2.4)ため、
            // 一致を見るにはここでも承認する必要がある。
            'acknowledgements' => ['approved_value_change' => true],
        ]);

        // 点検（非 queue の chunked 取り込み）から続けて queue の取り込みを行うと、Reader の
        // garbageCollect() が unset した spreadsheet を再シリアライズしようとして落ちる
        // （Laravel-Excel #4157。App\Livewire\Ledger\Import::importExcelCSV() と同じ対処）。
        Excel::clearResolvedInstance();

        $import = new LedgerImport($this->ledgerDefine, LedgerImport::MODE_UPDATE, $run->id, $this->user->id);
        Excel::import($import, $scenario['path'], null, \Maatwebsite\Excel\Excel::CSV);
        unlink($scenario['path']);
        app()->call([new FinalizeLedgerImportJob($run->id), 'handle']);

        $result = $run->fresh()->result;

        // 分類だけでなく、点検が画面に出すすべての件数を比べる。
        $keys = array_diff(array_keys(LedgerImportWriter::EMPTY_COUNTS), ['skipped_retry', 'approved_change_blocked']);
        foreach ($keys as $key) {
            $this->assertSame($preflightCounts[$key] ?? 0, $result[$key] ?? 0, "件数がずれています: {$key}");
        }

        // 点検の件数そのものが期待どおりであることも確かめる（規則を壊すと両方が同時に狂いうるため）。
        $this->assertSame(1, $preflightCounts['created']);
        $this->assertSame(1, $preflightCounts['revived']);
        $this->assertSame(1, $preflightCounts['updated']);
        $this->assertSame(1, $preflightCounts['unchanged']);
        $this->assertSame(1, $preflightCounts['filled_approved']);
        $this->assertSame(1, $preflightCounts['changed_approved']);
        $this->assertSame(1, $preflightCounts['rejected']);
        $this->assertSame(1, $preflightCounts['numeric_date_kept']);
        $this->assertSame(2, $preflightCounts['timestamp_fallback']);
        // 1 行の値 `report.pdf| photo2.jpg |` を 2 ファイルとして数える（前後の空白を除き、末尾の空を捨てる）。
        // 再入荷の行の `deadbeef.pdf` は、どちらの添付も指さないため元の名前 `x.pdf` で添付待ちになる
        // （ADR 8。捨てるのは JSON として読めない値だけになった）。
        $this->assertSame(3, $preflightCounts['attachment_pending']);
        $this->assertSame(3, $result['attachment_pending']);
        $this->assertSame(0, $preflightCounts['attachment_dropped']);
        $this->assertSame(0, $preflightCounts['attachment_reused']);
    }
}
