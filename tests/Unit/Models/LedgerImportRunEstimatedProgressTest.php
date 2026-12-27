<?php

namespace Tests\Unit\Models;

use App\Enums\LedgerImportStatus;
use App\Models\LedgerImportRun;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 表示をなめらかにするための推定進捗を検証する（#498 S3b の利用者レビュー）。
 *
 * processed_rows はチャンク単位でしか進まないため、確認済みの進捗と最後に進んだ時刻からの
 * 経過で外挿する。確認済みを下回らず、全体を超えない。表示だけの値で、書き込みには使わない。
 */
#[CoversClass(LedgerImportRun::class)]
class LedgerImportRunEstimatedProgressTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function 進行中は最後に進んだ時刻から速度を外挿する(): void
    {
        $run = new LedgerImportRun([
            'status' => LedgerImportStatus::RUNNING,
            'total_rows' => 10000,
            'processed_rows' => 1000,
        ]);
        $run->started_at = Carbon::parse('2026-09-27 10:00:00');
        // 1000 行を 5 秒で処理した実測。
        $run->updated_at = Carbon::parse('2026-09-27 10:00:05');

        // さらに 5 秒たった時点では 2000 行相当。
        Carbon::setTestNow('2026-09-27 10:00:10');

        $this->assertSame(2000, $run->estimatedProcessedRows());
        $this->assertSame(20, $run->estimatedProgressPercent());

        // 実測より小さい値は返さない。時間が進んでいなければ確認済みのまま。
        Carbon::setTestNow('2026-09-27 10:00:05');
        $this->assertSame(1000, $run->estimatedProcessedRows());
    }

    #[Test]
    public function 全体を超えない(): void
    {
        $run = new LedgerImportRun([
            'status' => LedgerImportStatus::RUNNING,
            'total_rows' => 1200,
            'processed_rows' => 1000,
        ]);
        $run->started_at = Carbon::parse('2026-09-27 10:00:00');
        $run->updated_at = Carbon::parse('2026-09-27 10:00:01');

        // 1 秒で 1000 行の実測。10 秒後には外挿は 10000 行になるが、全体 1200 で頭打ち。
        Carbon::setTestNow('2026-09-27 10:00:10');

        $this->assertSame(1200, $run->estimatedProcessedRows());
        // 進行中は 100 にしない（`進行中は外挿が全体に届いても100にしない` を参照）。
        $this->assertSame(99, $run->estimatedProgressPercent());
    }

    #[Test]
    public function 見込みは次の区切りを越えないので確定のたびにバーが戻らない(): void
    {
        // 最初の 1,000 行が 1 秒で済んだあと、次の区切りが遅れている。
        $run = new LedgerImportRun([
            'status' => LedgerImportStatus::RUNNING,
            'total_rows' => 6000,
            'processed_rows' => 1000,
        ]);
        $run->started_at = Carbon::parse('2026-11-23 10:00:00');
        $run->updated_at = Carbon::parse('2026-11-23 10:00:01');

        Carbon::setTestNow('2026-11-23 10:00:10');

        // 外挿だと 10,000 行（全体の 6,000 で頭打ち）だが、次の確定は多くても 2,000 行である。
        $this->assertSame(2000, $run->estimatedProcessedRows());
        $this->assertSame(33, $run->estimatedProgressPercent());
    }

    #[Test]
    public function 残り時間は区切りの間に増えず数え下げる(): void
    {
        $run = new LedgerImportRun([
            'status' => LedgerImportStatus::RUNNING,
            'total_rows' => 6000,
            'processed_rows' => 1000,
        ]);
        $run->started_at = Carbon::parse('2026-11-23 10:00:00');
        $run->updated_at = Carbon::parse('2026-11-23 10:00:10');

        // 確定の時点で 1,000 行 / 10 秒。残り 5,000 行は 50 秒の見込み。
        Carbon::setTestNow('2026-11-23 10:00:10');
        $this->assertSame(50, $run->estimatedRemainingSeconds());

        // 次の確定までの間は、経った分だけ減る（開始からの経過で割る出し方では 60 秒に増えていた）。
        Carbon::setTestNow('2026-11-23 10:00:20');
        $this->assertSame(40, $run->estimatedRemainingSeconds());

        // 見込みより遅れても 0 にはしない。
        Carbon::setTestNow('2026-11-23 10:02:00');
        $this->assertSame(1, $run->estimatedRemainingSeconds());
    }

    #[Test]
    public function 終わったら実際の行数を返す(): void
    {
        $run = new LedgerImportRun([
            'status' => LedgerImportStatus::COMPLETED,
            'total_rows' => 1200,
            'processed_rows' => 1200,
        ]);
        $run->started_at = Carbon::parse('2026-09-27 10:00:00');
        $run->updated_at = Carbon::parse('2026-09-27 10:00:01');

        Carbon::setTestNow('2026-09-27 11:00:00');

        $this->assertSame(1200, $run->estimatedProcessedRows());
        $this->assertSame(100, $run->estimatedProgressPercent());
    }

    #[Test]
    public function 進行中は外挿が全体に届いても100にしない(): void
    {
        $run = new LedgerImportRun([
            'status' => LedgerImportStatus::RUNNING,
            'total_rows' => 1000,
            'processed_rows' => 100,
        ]);
        $run->started_at = Carbon::parse('2026-09-27 10:00:00');
        $run->updated_at = Carbon::parse('2026-09-27 10:00:01');

        // 1 秒で 100 行の実測。10 分後には外挿が全体を超える。
        Carbon::setTestNow('2026-09-27 10:10:00');

        // 進行中は 100 にしない。まだ締めが終わっていないのに 100% だと残り時間の表示と食い違う。
        $this->assertSame(1000, $run->estimatedProcessedRows());
        $this->assertSame(99, $run->estimatedProgressPercent());
    }

    #[Test]
    public function 始まっていなければ進めない(): void
    {
        $run = new LedgerImportRun([
            'status' => LedgerImportStatus::QUEUED,
            'total_rows' => 1200,
            'processed_rows' => 0,
        ]);

        Carbon::setTestNow('2026-09-27 10:00:10');

        $this->assertSame(0, $run->estimatedProcessedRows());
        $this->assertSame(0, $run->estimatedProgressPercent());
    }
}
