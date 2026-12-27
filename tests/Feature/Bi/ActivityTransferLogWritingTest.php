<?php

namespace Tests\Feature\Bi;

use App\Models\CustomActivity;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * IMP-06b 完了条件: 活動記録がフラットな 1 行として出力され、ETL が取り込めること。
 *
 * config/logging.php の activity_transfer チャンネル（daily driver +
 * Monolog\Formatter\LogstashFormatter）を実際に書かせ、生成されたログファイルを読んで
 * JSON として 1 行にパースできることを検証する。独自の Monolog フォーマッタクラスは
 * 使っていないため、ここで実際にファイルへ出力できることが両方の完了条件の証拠になる。
 */
class ActivityTransferLogWritingTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private string $logFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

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
        parent::tearDown();
    }

    #[Test]
    public function creating_a_ledger_writes_one_flat_logstash_line_to_the_activity_transfer_channel(): void
    {
        $folder = Folder::factory()->create();
        $define = LedgerDefine::factory()->create(['folder_id' => $folder->id]);
        $user = User::factory()->create();

        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $define->id,
            'creator_id' => $user->id,
        ]);

        $this->assertFileExists($this->logFile, 'activity_transfer channel should have written a log file');

        $lines = array_values(array_filter(explode("\n", file_get_contents($this->logFile))));
        $this->assertNotEmpty($lines, 'Log file should contain at least one line');

        $matched = null;
        foreach ($lines as $line) {
            $decoded = json_decode($line, true);
            $this->assertIsArray($decoded, 'Each line must be valid JSON (flat, single line)');

            if (($decoded['context']['subject_type'] ?? null) === Ledger::class
                && ($decoded['context']['subject_id'] ?? null) === $ledger->id) {
                $matched = $decoded;
            }
        }

        $this->assertNotNull($matched, 'A Logstash event for the created Ledger should be present');

        // Logstash event format v1: 固定項目は直下、渡した値は context の下（設計書 §9.2）
        $this->assertArrayHasKey('@timestamp', $matched);
        $this->assertArrayHasKey('@version', $matched);

        $context = $matched['context'];
        $this->assertSame('created', $context['event']);
        $this->assertSame($folder->id, $context['folder_id']);
        $this->assertSame($define->id, $context['ledger_define_id']);

        // 検証: activity_log にも同じイベントが記録されている（二重書きの割り切り、§4.13）
        $activity = CustomActivity::where('subject_type', Ledger::class)
            ->where('subject_id', $ledger->id)
            ->latest()
            ->first();
        $this->assertNotNull($activity);
        $this->assertSame($activity->id, $context['activity_id']);
    }
}
