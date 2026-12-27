<?php

namespace App\Imports;

use App\Enums\LedgerImportStatus;
use App\Models\LedgerDefine;
use App\Models\LedgerImportRun;
use App\Observers\LedgerObserver;
use App\Services\Ledger\LedgerImportNotifier;
use App\Services\Ledger\LedgerImportWriter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithCustomCsvSettings;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithGroupedHeadingRow;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Events\BeforeImport;
use Maatwebsite\Excel\Imports\HeadingRowFormatter;

/**
 * 台帳レコードを CSV から取り込む（#498 スプリント 2）。
 *
 * 分類・整形・版・状態・待ち件数の実体は App\Services\Ledger\LedgerImportWriter が持つ。
 * このクラスはチャンク（chunkSize() 行）ごとに CSV の行を Writer へ渡す薄い配線と、
 * 行番号の採番、取り込み全体の集計（Redis）、締めのジョブ（FinalizeLedgerImportJob）への
 * 連結だけを持つ。
 *
 * §2.8: チャンクのジョブは自動で再試行しない（tries = 1）。失敗したら
 * ledger_imports.status を failed にする（App\Livewire\Ledger\Import が失敗を検知して書く）。
 * §2.6: 入れ替えモードでも、ここでは行を書くだけで、残す行の判定・アーカイブは
 * FinalizeLedgerImportJob が締めで行う（チャンクの途中でアーカイブしない）。
 */
class LedgerImport implements ShouldQueue, ToCollection, WithChunkReading, WithCustomCsvSettings, WithEvents, WithGroupedHeadingRow, WithHeadingRow
{
    public $tries = 1;

    protected LedgerDefine $ledgerDefine;

    protected int $importMode = self::MODE_UPDATE;

    private ?LedgerImportTargets $targets = null;

    const MODE_UPDATE = 1;

    const MODE_DESTOROY = 2;

    const MODE_INSERT = 3;

    /**
     * CSV の ID 欄を読んで既存行を突き合わせるモード。上書きと入れ替え（§2.6）が対象。
     * 新規登録のみのモードは常に新しい行として作る。
     */
    private const MODES_READING_ID = [self::MODE_UPDATE, self::MODE_DESTOROY];

    public function __construct(
        LedgerDefine $ledgerDefine,
        int $mode,
        private readonly int $ledgerImportId,
        private readonly int $operatorId,
    ) {
        $this->ledgerDefine = $ledgerDefine;
        $this->importMode = $mode;
        // デフォルトだと日本語の列名が無視される
        HeadingRowFormatter::default('none');
    }

    public function collection(Collection $rows): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        self::runInTenant((string) $this->ledgerDefine->tenant_id, fn () => $this->writeChunk($rows));
    }

    private function writeChunk(Collection $rows): void
    {
        // 複数チャンクのジョブが順に走っても行番号が重ならないよう、Redis の INCRBY で範囲を予約する。
        // ワーカーを複数並べて同時に処理すると番号が CSV の物理行と一致しない場合がある
        // （既知の制限。報告に残す）。
        $sequenceKey = "ledger_import:{$this->ledgerImportId}:row_seq";
        $count = $rows->count();
        $end = Redis::incrby($sequenceKey, $count);
        Redis::expire($sequenceKey, 86400);
        $start = $end - $count + 1;

        $numberedRows = [];
        $i = 0;
        foreach ($rows as $row) {
            $numberedRows[$start + $i] = $row->all();
            $i++;
        }

        $duplicateAcrossChunks = $this->readsId() ? $this->excludeCrossChunkDuplicates($numberedRows) : 0;

        $writer = app(LedgerImportWriter::class);
        $createdIdsKey = "ledger_import:{$this->ledgerImportId}:created_ids";
        // 取り込み中は行ごとの RAG 投入を止める。締めが versioned_ids をまとめて積む（#498 §11.2）。
        $result = LedgerObserver::withoutRagDispatch(fn () => $writer->writeRows(
            $this->ledgerDefine,
            $this->ledgerImportId,
            $this->importMode,
            $this->loadAcknowledgements(),
            $numberedRows,
            $this->targets(),
            $this->operatorId,
            // チャンクの途中で止まっても孤児行を数えられるよう、作成のたびに記録する（#498 §2.8）。
            // 成功したチャンクの分は persistChunkResult() でも入る（集合なので重複しない）。
            function (int $ledgerId) use ($createdIdsKey): void {
                Redis::sadd($createdIdsKey, (string) $ledgerId);
                Redis::expire($createdIdsKey, 86400);
            },
        ));

        if ($duplicateAcrossChunks > 0) {
            $result['duplicate_id'] = ($result['duplicate_id'] ?? 0) + $duplicateAcrossChunks;
        }

        $this->persistChunkResult($result);
        $this->advanceProgress($count);
    }

    /**
     * 進行のトーストと画面のプログレスバーが読む processed_rows を進める（#498 §3 スプリント 3b）。
     *
     * 最初のチャンクで status を running にし、started_at を記録する。queued のまま止まっている
     * ように見えないようにするためで、以後のチャンクは status に触れない（締めのジョブが completed にする）。
     */
    private function advanceProgress(int $chunkRowCount): void
    {
        $run = LedgerImportRun::find($this->ledgerImportId);
        if ($run === null) {
            return;
        }

        if ($run->status === LedgerImportStatus::QUEUED) {
            $run->update(['status' => LedgerImportStatus::RUNNING, 'started_at' => $run->started_at ?? now()]);
        }

        // 表示用の推定（LedgerImportRun::estimatedProcessedRows()）が「最後に進んだ時刻」を
        // updated_at から読むため、increment（タイムスタンプを触らない）ではなく updated_at を
        // 明示して更新する。
        LedgerImportRun::where('id', $this->ledgerImportId)->update([
            'processed_rows' => DB::raw('processed_rows + '.(int) $chunkRowCount),
            'updated_at' => now(),
        ]);
    }

    /**
     * 書き込み先に使ってよい ID の集合。取り込みの最初のチャンクで 1 度だけ読み、行ごとの問い合わせを避ける。
     */
    private function targets(): LedgerImportTargets
    {
        return $this->targets ??= LedgerImportTargets::load($this->ledgerDefine);
    }

    private function loadAcknowledgements(): array
    {
        $run = LedgerImportRun::find($this->ledgerImportId);

        return is_array($run?->acknowledgements) ? $run->acknowledgements : [];
    }

    /**
     * CSV 内で同じ ID が複数回現れる行を、チャンクをまたいで除く（#498 §3）。
     *
     * 点検（LedgerImportPreflight）は重複があれば取り込み自体を止めるが、点検の後にファイルが
     * 差し替えられる経路は無いとはいえ、書き込み側でも「2 行目以降を対象外にする」防御を持つ
     * （LedgerImportWriter::writeRows() の同一チャンク内の防御と合わせて、Redis の集合でチャンクをまたぐ）。
     * Writer 内の防御は同一チャンクの重複しか見えないため、ここで先に取り除く。
     *
     * @param  array<int, array<string, mixed>>  $numberedRows  参照渡し。重複行を取り除く。
     */
    private function excludeCrossChunkDuplicates(array &$numberedRows): int
    {
        $dedupeKey = "ledger_import:{$this->ledgerImportId}:dedupe_ids";
        $duplicateCount = 0;

        foreach ($numberedRows as $rowNumber => $row) {
            $raw = trim((string) ($row['[[[id]]]'] ?? ''));
            if ($raw === '') {
                continue;
            }
            $id = LedgerImportTargets::parseId($raw);
            if ($id === null) {
                continue;
            }

            $added = Redis::sadd($dedupeKey, $id);
            if ((int) $added === 0) {
                unset($numberedRows[$rowNumber]);
                $duplicateCount++;
            }
        }
        Redis::expire($dedupeKey, 86400);

        return $duplicateCount;
    }

    /**
     * チャンクの結果を Redis へ集計する。締めのジョブ（FinalizeLedgerImportJob）が読んで
     * ledger_imports.result にまとめて書く。
     */
    private function persistChunkResult(array $result): void
    {
        $countsKey = "ledger_import:{$this->ledgerImportId}:counts";
        $seenIdsKey = "ledger_import:{$this->ledgerImportId}:seen_ids";
        $createdIdsKey = "ledger_import:{$this->ledgerImportId}:created_ids";
        $versionedIdsKey = "ledger_import:{$this->ledgerImportId}:versioned_ids";

        foreach ($result as $key => $value) {
            if (in_array($key, ['owner_changes', 'seen_ids', 'created_ids', 'versioned_ids'], true)) {
                continue;
            }
            if ($value !== 0) {
                Redis::hincrby($countsKey, $key, $value);
            }
        }
        Redis::expire($countsKey, 86400);

        if (! empty($result['seen_ids'])) {
            Redis::sadd($seenIdsKey, ...array_map('strval', $result['seen_ids']));
            Redis::expire($seenIdsKey, 86400);
        }

        if (! empty($result['created_ids'])) {
            Redis::sadd($createdIdsKey, ...array_map('strval', $result['created_ids']));
            Redis::expire($createdIdsKey, 86400);
        }

        // 締めが RAG の索引をまとめて積むための対象（#498 §11.2）。
        if (! empty($result['versioned_ids'])) {
            Redis::sadd($versionedIdsKey, ...array_map('strval', $result['versioned_ids']));
            Redis::expire($versionedIdsKey, 86400);
        }
    }

    public function readsId(): bool
    {
        return in_array($this->importMode, self::MODES_READING_ID, true);
    }

    public function getLedgerImportId(): int
    {
        return $this->ledgerImportId;
    }

    /**
     * 取り込み方ごとに要る、定義への権限。知らない取り込み方には null を返す。
     *
     * @return list<string>|null
     */
    public static function abilitiesFor(int $mode): ?array
    {
        return match ($mode) {
            self::MODE_UPDATE => ['ledgerCreate', 'ledgerUpdate'],
            self::MODE_INSERT => ['ledgerCreate'],
            self::MODE_DESTOROY => ['ledgerCreate', 'ledgerDelete'],
            default => null,
        };
    }

    /**
     * キューのジョブの中で、取り込み先のテナントを初期化する。
     *
     * Laravel Excel のチャンクのジョブと締めのジョブは、QueueTenancyBootstrapper を通っても
     * tenancy が初期化されないまま動いた（開発環境、2026-09-27）。そのままだと BelongsToTenant が
     * ledger_diffs と activity_log の tenant_id を空で書く。
     *
     * 初期化済みで同じテナントなら何もしない。ここで初期化したときは、ワーカーの次のジョブへ
     * 持ち越さないよう、終わりに tenancy を終える。
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function runInTenant(string $tenantId, callable $callback): mixed
    {
        if (tenancy()->initialized && tenant()?->getTenantKey() === $tenantId) {
            return $callback();
        }

        $previous = tenancy()->initialized ? tenant() : null;
        tenancy()->initialize($tenantId);

        try {
            return $callback();
        } finally {
            $previous !== null ? tenancy()->initialize($previous) : tenancy()->end();
        }
    }

    /**
     * チャンクのジョブが失敗した（tries = 1 のため再試行なし）ときに Maatwebsite\Excel が呼ぶ。
     * ledger_imports.status を failed にする。締めのジョブ（チェーン）はこの後走らない。
     */
    public function failed(\Throwable $e): void
    {
        LedgerImportRun::where('id', $this->ledgerImportId)->update([
            'status' => LedgerImportStatus::FAILED,
            'error' => $e->getMessage(),
            'finished_at' => now(),
        ]);

        // 締めのジョブ（FinalizeLedgerImportJob）はチェーンに載っていても、
        // 前段が失敗したこの経路では走らない。失敗の通知はここで出す（#498 §3 スプリント 3b）。
        $run = LedgerImportRun::find($this->ledgerImportId);
        if ($run !== null) {
            self::runInTenant((string) $run->tenant_id, fn () => app(LedgerImportNotifier::class)->notifyFailed($run));
        }
    }

    public const CSV_SETTINGS = [
        'delimiter' => null,
        'enclosure' => '"',
        'escape_character' => '\\',
        'contiguous' => false,
        'input_encoding' => 'UTF-8',
    ];

    public function getCsvSettings(): array
    {
        return self::CSV_SETTINGS;
    }

    public function chunkSize(): int
    {
        // 進み具合の見込み（LedgerImportRun::estimatedProcessedRows()）が同じ値を上限に使う。
        return LedgerImportRun::CHUNK_ROWS;
    }

    public function registerEvents(): array
    {
        return [
            BeforeImport::class => function (BeforeImport $event) {
                // 取り込み全体で 1 度だけ発火する。行番号の採番と集計を最初から数え直す。
                Redis::del("ledger_import:{$this->ledgerImportId}:row_seq");
                Redis::del("ledger_import:{$this->ledgerImportId}:counts");
                Redis::del("ledger_import:{$this->ledgerImportId}:seen_ids");
                Redis::del("ledger_import:{$this->ledgerImportId}:dedupe_ids");
                // created_ids は消さない。前の試行が版を書く前に止まって残した行を、やり直しの
                // 締めで孤児行として数えるためである（#498 §2.8）。取り込み ID は使い回さない。
            },
        ];
    }
}
