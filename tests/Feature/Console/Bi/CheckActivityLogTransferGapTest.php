<?php

namespace Tests\Feature\Console\Bi;

use App\Models\BiActivityTransferWatermark;
use App\Models\CustomActivity;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * IMP-13: bi:check-activity-log-transfer-gap を累積カウンタ方式（前回の続きだけを
 * 数える差分方式）で検証する。当日ファイルは書き込み中のため対象外となるため、
 * ファイル側のテストは前日以前の日付でファイルを直接作成する。
 *
 * 1 件のレコード作成が Folder/LedgerDefine/User/Ledger など複数モデルの
 * activity_log 行を連鎖して生む（各モデルが LogsActivity を使う）ため、
 * テストは「作成後の実際の activity_log 総件数」を都度取得し、それに
 * 一致させたファイル行数を書く。件数を決め打ちしない。
 */
class CheckActivityLogTransferGapTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private string $logFile;

    /** @var string[] */
    private array $extraFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->app[Kernel::class]->bootstrap();

        $this->logFile = storage_path('logs/activity-transfer-'.now()->format('Y-m-d').'.log');
        if (file_exists($this->logFile)) {
            unlink($this->logFile);
        }
    }

    protected function tearDown(): void
    {
        if (file_exists($this->logFile)) {
            unlink($this->logFile);
        }
        foreach ($this->extraFiles as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }
        parent::tearDown();
    }

    private function createOneLedgerActivity(): void
    {
        $folder = Folder::factory()->create();
        $define = LedgerDefine::factory()->create(['folder_id' => $folder->id]);
        $user = User::factory()->create();

        Ledger::factory()->create([
            'ledger_define_id' => $define->id,
            'creator_id' => $user->id,
        ]);
    }

    /**
     * N 件のレコードを作成し、作成後の activity_log 総件数（全テナント）を返す。
     * 1 レコード作成につき複数の activity_log 行が連鎖するため、正しい件数は
     * 実測でしか分からない。
     */
    private function createActivityRowsAndCountTotal(int $ledgerCount): int
    {
        for ($i = 0; $i < $ledgerCount; $i++) {
            $this->createOneLedgerActivity();
        }

        return CustomActivity::withoutTenancy()->count();
    }

    private function pastLogFilePath(string $suffix, Carbon $date): string
    {
        $path = storage_path('logs/activity-transfer-'.$date->format('Y-m-d').$suffix);
        $this->extraFiles[] = $path;

        return $path;
    }

    private function writePastLogFile(int $lineCount, Carbon $date): string
    {
        $path = $this->pastLogFilePath('.log', $date);
        $lines = [];
        for ($i = 0; $i < $lineCount; $i++) {
            $lines[] = json_encode(['event' => 'test', 'seq' => $i]);
        }
        file_put_contents($path, implode("\n", $lines).($lineCount > 0 ? "\n" : ''));

        return $path;
    }

    private function writePastGzipLogFile(int $lineCount, Carbon $date): string
    {
        $path = $this->pastLogFilePath('.log.gz', $date);
        $lines = [];
        for ($i = 0; $i < $lineCount; $i++) {
            $lines[] = json_encode(['event' => 'test', 'seq' => $i]);
        }
        $handle = gzopen($path, 'wb9');
        gzwrite($handle, implode("\n", $lines).($lineCount > 0 ? "\n" : ''));
        gzclose($handle);

        return $path;
    }

    #[Test]
    public function reports_ok_when_cumulative_file_line_count_matches_cumulative_activity_log_count(): void
    {
        $total = $this->createActivityRowsAndCountTotal(2);
        // 当日ファイルは対象外のため、前日付のファイルへ直接、実際の総件数ぶんを書く
        $this->writePastLogFile($total, now()->subDay());

        $exitCode = Artisan::call('bi:check-activity-log-transfer-gap');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('OK.', $output);

        $watermark = BiActivityTransferWatermark::current();
        $this->assertSame($total, $watermark->cumulative_activity_log_count);
        $this->assertSame($total, $watermark->cumulative_log_line_count);
    }

    #[Test]
    public function warns_when_cumulative_file_line_count_does_not_match_cumulative_activity_log_count(): void
    {
        $total = $this->createActivityRowsAndCountTotal(2);
        // 1 行だけ足りない状態を再現する
        $this->writePastLogFile($total - 1, now()->subDay());

        Log::spy();

        $exitCode = Artisan::call('bi:check-activity-log-transfer-gap');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode, 'Gap detection itself is not a command failure');
        $this->assertStringContainsString('Gap detected.', $output);

        Log::shouldHaveReceived('warning')
            ->once()
            ->with('IMP-13: activity_transfer cumulative gap detected', \Mockery::on(function (array $context): bool {
                return ($context['diff'] ?? 0) === 1;
            }));
    }

    #[Test]
    public function excludes_todays_file_from_the_diff(): void
    {
        // 当日ファイルにのみ活動が書かれる状態（前日以前のファイルは無い）。
        // 当日ファイルは対象外のため、DB 側の新規件数だけが diff に現れる。
        $total = $this->createActivityRowsAndCountTotal(1);
        $this->assertFileExists($this->logFile);

        $exitCode = Artisan::call('bi:check-activity-log-transfer-gap');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Gap detected.', $output, '当日ファイルは対象外のため、当日分の activity_log だけが diff に残る');

        $watermark = BiActivityTransferWatermark::current();
        $this->assertSame($total, $watermark->cumulative_activity_log_count);
        $this->assertSame(0, $watermark->cumulative_log_line_count);
        $this->assertNull($watermark->last_counted_file_date, '当日ファイルは数えていないため上限日はまだ進まない');
    }

    #[Test]
    public function counts_lines_from_gzip_archived_files_too(): void
    {
        $total = $this->createActivityRowsAndCountTotal(1);
        $this->writePastGzipLogFile($total, now()->subDay());

        $exitCode = Artisan::call('bi:check-activity-log-transfer-gap');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('OK.', $output, 'archived line must be counted, otherwise a permanent false-positive gap appears');
    }

    #[Test]
    public function does_not_double_count_when_the_log_and_its_gzip_copy_coexist(): void
    {
        // bi:archive-activity-transfer-logs は「gzip 書き込み成功 → 元の .log を削除」の
        // 2段階処理であり、その間にプロセスが落ちると同じ日付の .log と .log.gz が
        // 一時的に共存する。この状態でも二重カウントしてはならない。
        $total = $this->createActivityRowsAndCountTotal(1);
        $date = now()->subDay();
        $this->writePastLogFile($total, $date);
        $this->writePastGzipLogFile($total, $date);

        $exitCode = Artisan::call('bi:check-activity-log-transfer-gap');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('OK.', $output, 'the .log and its .log.gz copy must not be counted twice');
    }

    #[Test]
    public function does_not_reread_already_counted_files_on_a_second_run(): void
    {
        $total = $this->createActivityRowsAndCountTotal(3);
        $date = now()->subDay();
        $this->writePastLogFile($total, $date);

        $firstExitCode = Artisan::call('bi:check-activity-log-transfer-gap');
        $this->assertSame(0, $firstExitCode);
        $this->assertStringContainsString('OK.', Artisan::output());

        $watermarkAfterFirstRun = BiActivityTransferWatermark::current();
        $this->assertSame($total, $watermarkAfterFirstRun->cumulative_log_line_count);
        $this->assertNotNull($watermarkAfterFirstRun->last_counted_file_date);
        $this->assertTrue($watermarkAfterFirstRun->last_counted_file_date->isSameDay($date));

        // 既に数え終えたはずの前日ファイルの中身を書き換える。再読されるなら
        // 累積行数が変わってしまうはずである。
        file_put_contents($this->pastLogFilePath('.log', $date), "extra-line-1\nextra-line-2\nextra-line-3\nextra-line-4\n");

        $secondExitCode = Artisan::call('bi:check-activity-log-transfer-gap');
        $secondOutput = Artisan::output();
        $this->assertSame(0, $secondExitCode);
        $this->assertStringContainsString('OK.', $secondOutput, '新規データが無ければ二回目も OK のまま');

        $watermarkAfterSecondRun = BiActivityTransferWatermark::current();
        $this->assertSame(
            $total,
            $watermarkAfterSecondRun->cumulative_log_line_count,
            '既に数え終えた日付のファイルは再読してはならない（内容を書き換えても累積行数は変わらない）'
        );
    }

    #[Test]
    public function a_deletion_of_old_activity_log_rows_does_not_cause_a_false_positive(): void
    {
        // activitylog:clean 相当の削除（古い行の物理削除）を模す。
        $total = $this->createActivityRowsAndCountTotal(2);
        $this->writePastLogFile($total, now()->subDay());

        $firstExitCode = Artisan::call('bi:check-activity-log-transfer-gap');
        $this->assertSame(0, $firstExitCode);
        $this->assertStringContainsString('OK.', Artisan::output());

        $watermarkAfterFirstRun = BiActivityTransferWatermark::current();
        $this->assertSame($total, $watermarkAfterFirstRun->cumulative_activity_log_count);
        $countedUpToId = $watermarkAfterFirstRun->last_counted_activity_log_id;

        // activitylog:clean が古い行を消す（累積カウンタは既に数え終えているため影響を受けない）
        CustomActivity::withoutTenancy()->where('id', '<=', $countedUpToId)->delete();
        $this->assertSame(0, CustomActivity::withoutTenancy()->count(), '削除が実際に行われたことを確認する');

        $secondExitCode = Artisan::call('bi:check-activity-log-transfer-gap');
        $output = Artisan::output();

        $this->assertSame(0, $secondExitCode);
        $this->assertStringContainsString('OK.', $output, 'activitylog:clean 相当の削除後も false positive にならない');

        $watermarkAfterSecondRun = BiActivityTransferWatermark::current();
        $this->assertSame(
            $total,
            $watermarkAfterSecondRun->cumulative_activity_log_count,
            '削除された行は既に累積済みのため、累積カウンタ自体は減らない'
        );
    }

    #[Test]
    public function the_watermark_starts_empty_from_migration_and_the_first_run_backfills_existing_history(): void
    {
        // マイグレーションが単一行をあらかじめ投入する（実行時の二重作成を避けるため）。
        // 「まだ何も数えていない」状態であることを、値で確認する。
        $this->assertSame(1, BiActivityTransferWatermark::query()->count(), 'マイグレーションが単一行を投入している');
        $initial = BiActivityTransferWatermark::current();
        $this->assertNull($initial->last_counted_activity_log_id);
        $this->assertSame(0, $initial->cumulative_activity_log_count);
        $this->assertNull($initial->last_counted_file_date);
        $this->assertSame(0, $initial->cumulative_log_line_count);

        // 「移行前から既に存在していたデータ」を用意する（累積カウンタ導入前の実績を模す）
        $date = now()->subDays(3);
        $total = $this->createActivityRowsAndCountTotal(4);
        $this->writePastLogFile($total, $date);

        $exitCode = Artisan::call('bi:check-activity-log-transfer-gap');
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('OK.', Artisan::output());

        $this->assertSame(1, BiActivityTransferWatermark::query()->count(), '単一行のまま増えない');

        $watermark = BiActivityTransferWatermark::current();
        $this->assertSame($total, $watermark->cumulative_activity_log_count, '初回実行時点までの実績が一括で初期値になる（ゼロ起点ではない）');
        $this->assertSame($total, $watermark->cumulative_log_line_count);
        $this->assertNotNull($watermark->last_counted_activity_log_id);
        $this->assertNotNull($watermark->last_counted_file_date);
        $this->assertTrue($watermark->last_counted_file_date->isSameDay($date));
    }
}
