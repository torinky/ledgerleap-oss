<?php

namespace App\Models;

use App\Enums\LedgerImportMode;
use App\Enums\LedgerImportStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * CSV 取り込み 1 回を表す（#498 §2.10）。
 *
 * 取り込みの処理本体 App\Imports\LedgerImport と同じ名前にしないため、クラス名は Run を付ける。
 * 表の名前は ledger_imports のままである。
 *
 * 点検（LedgerImportPreflight）で利用者の確認を得たあとにこの行を作り、
 * CSV をテナントの領域へ保存してキューへ入れる（スプリント 2 以降）。
 * 締めのジョブ（FinalizeLedgerImportJob）が status を completed / failed にする。
 *
 * @property int $id
 * @property string|null $tenant_id
 * @property int $ledger_define_id
 * @property int $user_id
 * @property LedgerImportMode|null $mode overwrite / create / replace
 * @property string $original_filename
 * @property string $stored_path
 * @property LedgerImportStatus|null $status queued / running / completed / failed
 * @property array|null $acknowledgements 作成者の書き換え、承認済みの書き換えへの確認
 * @property array|null $preflight 点検の件数
 * @property array|null $result 結果の件数
 * @property string|null $rag_batch_id 後ろで走る RAG の索引のバッチ id（#498 §11.2）
 * @property string|null $error
 * @property int $total_rows 点検で数えた CSV のデータ行数（#498 §3 スプリント 3b）
 * @property int $processed_rows チャンクのジョブが処理した行数の累計
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Tenant|null $tenant
 * @property-read User|null $user
 *
 * @method static \Database\Factories\LedgerImportRunFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerImportRun newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerImportRun newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerImportRun query()
 *
 * @mixin \Eloquent
 */
class LedgerImportRun extends Model
{
    use BelongsToTenant;
    use HasFactory;

    /** 取り込みが processed_rows を進める単位（LedgerImport::chunkSize() と同じ値）。 */
    public const CHUNK_ROWS = 1000;

    protected $table = 'ledger_imports';

    protected $fillable = [
        'tenant_id',
        'ledger_define_id',
        'user_id',
        'mode',
        'original_filename',
        'stored_path',
        'status',
        'acknowledgements',
        'preflight',
        'result',
        'rag_batch_id',
        'error',
        'total_rows',
        'processed_rows',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'mode' => LedgerImportMode::class,
        'status' => LedgerImportStatus::class,
        'acknowledgements' => 'array',
        'preflight' => 'array',
        'result' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    /**
     * 取り込みを実行した利用者（#498 §3）。履歴タブの実行者表示に使う。
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * 進行の割合（0〜100）。total_rows が 0（点検前、または集計できない）なら null を返す。
     * 画面と常駐トーストのプログレスバーはこれを共有する（#498 §3 スプリント 3b）。
     */
    public function progressPercent(): ?int
    {
        if ($this->total_rows <= 0) {
            return null;
        }

        return (int) min(100, floor(($this->processed_rows / $this->total_rows) * 100));
    }

    /**
     * 表示用に滑らかにした処理済みの行数（#498 S3b の利用者レビュー）。
     *
     * processed_rows はチャンク（1000 行）ごとにしか進まないため、そのまま出すと
     * バーと件数がチャンクの境界でしか動かず粗く見える。確認済みの進捗と、最後に進んだ
     * 時刻（updated_at。進行の更新で必ず更新する）からの経過、開始からの経過を使って、
     * 前回の実測速度で外挿した値を返す。確認済みを下回らず、全体を超えない。
     * これは表示だけの値で、実際の書き込みはチャンク単位のままである。
     */
    public function estimatedProcessedRows(): int
    {
        if (! ($this->status?->isInProgress() ?? false)) {
            return $this->processed_rows;
        }
        if ($this->started_at === null || $this->processed_rows <= 0 || $this->total_rows <= 0) {
            return $this->processed_rows;
        }

        $confirmedAt = $this->updated_at ?? $this->started_at;
        $confirmedElapsed = max(1, (int) $this->started_at->diffInSeconds($confirmedAt));
        $elapsed = max($confirmedElapsed, (int) $this->started_at->diffInSeconds(now()));
        $rate = $this->processed_rows / $confirmedElapsed;
        $estimated = (int) floor($rate * $elapsed);

        // 次に確定するのは、多くてもチャンク 1 つ分先である。そこを越えて見込むと、
        // 次の確定で見込みより手前に戻り、バーが後ろへ下がって見える（2026-11-23 の利用者の指摘）。
        $nextConfirmed = $this->processed_rows + self::CHUNK_ROWS;

        return (int) min($this->total_rows, $nextConfirmed, max($this->processed_rows, $estimated));
    }

    /**
     * 表示用の残り時間（秒）。進行中で、速さを測れるときだけ返す。
     *
     * 確定した時点（updated_at）までの速さで、確定した時点からの残りの時間を見込み、
     * そこから確定のあとに経った時間を引く。確定と確定の間は数え下げになり、
     * 開始からの経過で割る出し方のように、区切りの間に残り時間が増えることがない。
     * 次の確定まで見込みより遅れているときは、0 で止めず 1 秒を返す（まだ終わっていないため）。
     */
    public function estimatedRemainingSeconds(): ?int
    {
        if (! ($this->status?->isInProgress() ?? false)
            || $this->started_at === null
            || $this->processed_rows <= 0
            || $this->total_rows <= 0
            || $this->processed_rows >= $this->total_rows) {
            return null;
        }

        $confirmedAt = $this->updated_at ?? $this->started_at;
        $confirmedElapsed = max(1, (int) $this->started_at->diffInSeconds($confirmedAt));
        $rate = $this->processed_rows / $confirmedElapsed;
        $remainingAtConfirm = (int) ceil(($this->total_rows - $this->processed_rows) / $rate);
        $sinceConfirm = max(0, (int) $confirmedAt->diffInSeconds(now()));

        return max(1, $remainingAtConfirm - $sinceConfirm);
    }

    /**
     * 表示用に滑らかにした進捗の割合（0〜100）。progressPercent() と同じく total_rows が 0 なら null。
     *
     * 外挿が全体へ届いても、進行中は 100 にしない。まだ締めが終わっていないのに 100% になると、
     * 確認済みの行数から出す残り時間の表示と矛盾するためである（#498 §11.2）。
     */
    public function estimatedProgressPercent(): ?int
    {
        if ($this->total_rows <= 0) {
            return null;
        }

        $percent = (int) floor(($this->estimatedProcessedRows() / $this->total_rows) * 100);
        $ceiling = ($this->status?->isInProgress() ?? false) ? 99 : 100;

        return (int) min($ceiling, $percent);
    }

    /**
     * 取り込みの後ろで走る RAG の索引の状態（#498 §11.2）。
     *
     * 索引は行の書き込みより桁違いに長いため、取り込みの完了と同じ表現にしない。締めが積んだ
     * バッチの進みを読む。null は索引が無い（RAG 無効、または対象行なし）、running は作成中、
     * completed は作成済みを表す。
     */
    public function ragIndexState(): ?string
    {
        if ($this->rag_batch_id === null) {
            return null;
        }

        $batch = Bus::findBatch($this->rag_batch_id);
        if ($batch === null) {
            return null;
        }

        // バッチは 1 つでも失敗すると finished になる。完了と混同しないよう先に失敗を見る。
        if ($batch->failedJobs > 0) {
            return 'failed';
        }

        return $batch->finished() ? 'completed' : 'running';
    }
}
