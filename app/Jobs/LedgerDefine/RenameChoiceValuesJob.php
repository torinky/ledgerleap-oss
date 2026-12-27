<?php

namespace App\Jobs\LedgerDefine;

use App\Jobs\Ledger\RegenerateLedgerSortValuesJob;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\User;
use App\Services\Ledger\ExportCacheService;
use App\Services\LedgerDefine\ColumnChoices;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * 選択肢の表示名の変更を、記録と版の値へ写す（#566 段階 3、設計 §4 の A）。
 *
 * 記録には表示名を保存するので（全文検索の索引が記録の JSON に張られているため）、定義で表示名を直したら、
 * その列を持つ記録と版の値を書き換える。書き換えは、更新日時も版も活動履歴も動かさない（値の読み替えであって、利用者の編集ではない）。
 * 全文検索の索引は Mroonga が書き込みに合わせて直す。
 *
 * 1 つの対応を 1 回の写しで当てる。入れ替え（A→B と B→A）で再配信されると二重に当たるので、自動の再試行はしない。
 * テナントの文脈は QueueTenancyBootstrapper が復元する。
 */
class RenameChoiceValuesJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 3600;

    public int $tries = 1;

    /**
     * @param  array<string, string>  $renames  古い表示名 => 新しい表示名
     */
    public function __construct(
        public int $ledgerDefineId,
        public int $columnId,
        public string $columnType,
        public array $renames,
        public ?int $causerId = null,
    ) {
        // 共有 redis 接続の retry_after は timeout=3600 より短い。二重配信を避けるため、長時間の接続で流す（ArchiveLedgersForDefineJob と同じ）
        $this->onConnection('redis-long-running');
    }

    public function handle(ExportCacheService $exportCacheService): void
    {
        $define = LedgerDefine::find($this->ledgerDefineId);
        if (! $define || $this->renames === []) {
            return;
        }

        $ledgers = $this->rewrite(Ledger::query()->where('ledger_define_id', $this->ledgerDefineId));
        $diffs = $this->rewrite(LedgerDiff::query()->where('ledger_define_id', $this->ledgerDefineId));

        $exportCacheService->clearByLedgerDefineId($this->ledgerDefineId);
        if ($ledgers > 0) {
            // 並べ替えの値は表示名から作る。写した記録の分を作り直す
            RegenerateLedgerSortValuesJob::dispatch($this->ledgerDefineId);
        }

        $activity = activity('ledger_define')
            ->performedOn($define)
            ->event('choice_renamed')
            ->withProperties([
                'column_id' => $this->columnId,
                'renames' => $this->renames,
                'ledgers' => $ledgers,
                'versions' => $diffs,
            ]);
        if ($this->causerId !== null && ($causer = User::find($this->causerId))) {
            $activity->causedBy($causer);
        }
        $activity->log('choice_renamed');

        Log::info('choice values renamed', ['ledger_define_id' => $this->ledgerDefineId, 'column_id' => $this->columnId, 'ledgers' => $ledgers, 'versions' => $diffs]);
    }

    /**
     * 対象の行を順に読み、その列の値を写す。モデルのイベントを通さず、更新日時も動かさない。
     * 一度に数百件ずつ読む。途中で止まっても、写し終えた行は次の実行の対象にならない（写した値は新しい表示名で、対応の古い表示名に当たらない）。
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    private function rewrite(Builder $query): int
    {
        $changed = 0;

        $query->chunkById(200, function ($rows) use (&$changed) {
            foreach ($rows as $row) {
                $content = $row->getAttribute('content');
                $content = is_array($content) ? $content : [];
                $new = ColumnChoices::applyRenames($this->columnType, $content[$this->columnId] ?? null, $this->renames);
                if ($new === null) {
                    continue;
                }

                $content[$this->columnId] = $new;
                // 記録も版も content は列 ID を鍵にした配列。モデルの型を問わず属性として書く
                $row->setAttribute('content', $content);
                $row->timestamps = false;
                $row->saveQuietly();
                $changed++;
            }
        });

        return $changed;
    }
}
