<?php

namespace App\Console\Commands\Bi;

use App\Models\BiActivityTransferWatermark;
use App\Models\CustomActivity;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * IMP-06b 設計書 §8.7 段階 6 → IMP-13 で累積カウンタ方式へ変更。
 *
 * activity_transfer チャンネルのログファイル（daily ローテーション）の累積行数と、
 * activity_log（全テナント）の累積件数を突き合わせ、差を健全性のログとして出す
 * （設計書 §5.5「ログファイルの行数と activity_log の件数の差」）。
 *
 * IMP-13: 「今この瞬間に存在する件数」同士の突き合わせは、ログ側の無期限保存
 * （`bi:archive-activity-transfer-logs`）と DB 側の `activitylog:clean`（365 日）
 * という非対称な保持ポリシーの影響を受け、削除が起きた瞬間から恒常的な誤検知に
 * 転じる。また日次のたびに全件を再スキャンするため運用年数に比例してコストが
 * 増える。`bi_activity_transfer_watermarks`（単一行）に「数え終えた地点」を持ち、
 * そこから先の差分だけを毎回加算する累積カウンタへ変更した。
 *
 * DB 側は `id > 前回の上限` のみを数える（削除の影響を受けない、id にインデックスが効く）。
 * ファイル側は「前回数え終えた日付より後、かつ当日ではない」ファイルだけを新規に読む。
 * 当日ファイルは書き込み中のため対象に含めない（日次 00:00 実行のため実害は出ない）。
 * `.log` と `.log.gz` が同じ日付で共存する場合は圧縮側を正とする（二重カウント防止）。
 *
 * 初回実行（watermark が空）は「前回の上限」が無いため、このアルゴリズムが自然に
 * 全履歴を一括計算する。目的欄が定義する「これまでに生成された累積件数」に、
 * 特別なゼロ起点分岐を足さずに一致する。
 * ただし DB 側は日付でなく id で数えるため、初回実行の当日に既に活動があると
 * その分は当日ファイル（対象外）へ回らず、翌日まで一時的な diff が残る
 * （日次 00:00 実行が前提のため通常は無害。手動実行や当日中の初回導入では
 * 一時的な `Gap detected.` が出うる）。
 *
 */
class CheckActivityLogTransferGap extends Command
{
    protected $signature = 'bi:check-activity-log-transfer-gap';

    protected $description = 'IMP-13: activity_transfer ログファイルの累積行数と activity_log の累積件数を突き合わせる（累積カウンタ方式）。';

    public function handle(): int
    {
        // 読み取り→加算→保存の一連を行ロックで排他する。スケジュール実行は
        // withoutOverlapping()->onOneServer() で保護されているが、手動実行との
        // 競合（二重加算・lost update）を避けるため、実行系列全体をここで守る。
        [$context, $diff] = DB::transaction(function () {
            $watermark = BiActivityTransferWatermark::currentForUpdate();

            [$newActivityCount, $newMaxActivityId] = $this->countNewActivityLogRows($watermark);
            [$newLineCount, $newMaxFileDate] = $this->countNewFileLines($watermark);

            if ($newMaxActivityId !== null) {
                $watermark->cumulative_activity_log_count += $newActivityCount;
                $watermark->last_counted_activity_log_id = $newMaxActivityId;
            }

            if ($newMaxFileDate !== null) {
                $watermark->cumulative_log_line_count += $newLineCount;
                $watermark->last_counted_file_date = $newMaxFileDate;
            }

            $watermark->save();

            $cumulativeActivityCount = $watermark->cumulative_activity_log_count;
            $cumulativeLineCount = $watermark->cumulative_log_line_count;

            $context = [
                'new_activity_log_count' => $newActivityCount,
                'new_line_count' => $newLineCount,
                'cumulative_activity_log_count' => $cumulativeActivityCount,
                'cumulative_log_line_count' => $cumulativeLineCount,
                'diff' => $cumulativeActivityCount - $cumulativeLineCount,
            ];

            return [$context, $context['diff']];
        });

        $cumulativeActivityCount = $context['cumulative_activity_log_count'];
        $cumulativeLineCount = $context['cumulative_log_line_count'];

        if ($diff === 0) {
            $this->info("OK. cumulative_line_count={$cumulativeLineCount} cumulative_activity_log_count={$cumulativeActivityCount}");
            Log::info('IMP-13: activity_transfer cumulative gap check OK', $context);

            return Command::SUCCESS;
        }

        // ログのローテーション（days=0、無期限保存）と activitylog:clean（365 日）の
        // どちらの削除・圧縮からも累積値は影響を受けないため、diff !== 0 は導入初期の
        // データ不整合か、当日境界の僅かなずれ（スケジュールが 00:00 からずれた場合）を
        // 示す。判断は読む側（受け側の健全性ダッシュボード、または運用者）に委ねる。
        $this->warn("Gap detected. cumulative_line_count={$cumulativeLineCount} cumulative_activity_log_count={$cumulativeActivityCount} diff={$diff}");
        Log::warning('IMP-13: activity_transfer cumulative gap detected', $context);

        return Command::SUCCESS;
    }

    /**
     * @return array{0: int, 1: int|null} [新規に数えた件数, 新しい上限 id（新規行が無ければ null）]
     */
    private function countNewActivityLogRows(BiActivityTransferWatermark $watermark): array
    {
        $query = CustomActivity::withoutTenancy();
        if ($watermark->last_counted_activity_log_id !== null) {
            $query->where('id', '>', $watermark->last_counted_activity_log_id);
        }

        $count = (clone $query)->count();
        if ($count === 0) {
            return [0, null];
        }

        $maxId = (clone $query)->max('id');

        return [$count, (int) $maxId];
    }

    /**
     * @return array{0: int, 1: Carbon|null} [新規に数えた行数, 新しい上限日（新規ファイルが無ければ null）]
     */
    private function countNewFileLines(BiActivityTransferWatermark $watermark): array
    {
        $logDir = storage_path('logs');
        $today = now()->startOfDay();
        $lastCountedDate = $watermark->last_counted_file_date;

        $filesByDate = $this->collectFilesByDate($logDir);
        ksort($filesByDate);

        $totalLines = 0;
        $maxDateProcessed = null;

        foreach ($filesByDate as $dateStr => $paths) {
            try {
                $date = Carbon::createFromFormat('Y-m-d', $dateStr)->startOfDay();
            } catch (\Throwable) {
                continue;
            }

            if ($date->gte($today)) {
                // 当日ファイルは書き込み中のため対象外
                continue;
            }

            if ($lastCountedDate !== null && $date->lte($lastCountedDate)) {
                // 既に数え終えた日付
                continue;
            }

            // .log と .log.gz が同じ日付で共存する場合は圧縮側を正とする
            // （bi:archive-activity-transfer-logs の gzip 書き込み成功 → 元ファイル削除の
            // 2段階処理の間に落ちた場合の一時的な共存を想定）。
            if (isset($paths['gz'])) {
                $totalLines += $this->countGzipLines($paths['gz']);
            } elseif (isset($paths['log'])) {
                $totalLines += $this->countLines($paths['log']);
            } else {
                continue;
            }

            if ($maxDateProcessed === null || $date->gt($maxDateProcessed)) {
                $maxDateProcessed = $date;
            }
        }

        return [$totalLines, $maxDateProcessed];
    }

    /**
     * ファイル名の日付ごとに `.log` / `.log.gz` のパスをまとめる。
     *
     * @return array<string, array{log?: string, gz?: string}>
     */
    private function collectFilesByDate(string $logDir): array
    {
        $result = [];

        foreach (glob($logDir.'/activity-transfer-*.log') ?: [] as $file) {
            if (preg_match('/activity-transfer-(\d{4}-\d{2}-\d{2})\.log$/', $file, $matches)) {
                $result[$matches[1]]['log'] = $file;
            }
        }

        foreach (glob($logDir.'/activity-transfer-*.log.gz') ?: [] as $file) {
            if (preg_match('/activity-transfer-(\d{4}-\d{2}-\d{2})\.log\.gz$/', $file, $matches)) {
                $result[$matches[1]]['gz'] = $file;
            }
        }

        return $result;
    }

    private function countLines(string $file): int
    {
        $handle = fopen($file, 'r');
        if ($handle === false) {
            return 0;
        }

        $count = $this->countLinesFromHandle(fn () => feof($handle), fn () => fgets($handle));
        fclose($handle);

        return $count;
    }

    private function countGzipLines(string $file): int
    {
        $handle = gzopen($file, 'rb');
        if ($handle === false) {
            return 0;
        }

        $count = $this->countLinesFromHandle(fn () => gzeof($handle), fn () => gzgets($handle));
        gzclose($handle);

        return $count;
    }

    /**
     * @param  \Closure(): bool  $isEof
     * @param  \Closure(): (string|false)  $readLine
     */
    private function countLinesFromHandle(\Closure $isEof, \Closure $readLine): int
    {
        $count = 0;
        while (! $isEof()) {
            $line = $readLine();
            if ($line !== false && trim($line) !== '') {
                $count++;
            }
        }

        return $count;
    }
}
