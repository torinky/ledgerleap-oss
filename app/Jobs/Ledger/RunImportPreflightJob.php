<?php

namespace App\Jobs\Ledger;

use App\Imports\LedgerImport;
use App\Imports\LedgerImportPreflight;
use App\Models\LedgerDefine;
use App\Services\Ledger\LedgerImportCheckCsv;
use App\Services\Ledger\LedgerImportPreflightStore;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Maatwebsite\Excel\Excel as ExcelType;
use Maatwebsite\Excel\Facades\Excel;
use Throwable;

/**
 * 取り込み前の確認（LedgerImportPreflight）を、Livewire の要求の外で動かす（#637）。
 *
 * 同期だと、行数の多い CSV で要求の時間切れ（開発環境は 30 秒）になった。10 万行は列の多い台帳で
 * 30 秒に近づく。結果は LedgerImportPreflightStore に置き、画面は確認中を出して待つ。
 *
 * 専用キュー `import-preflight`（`redis-long-running` 接続）で動かす。FinalizeLedgerImportJob と同じ理由で、
 * 既定のキュー（retry_after=90、timeout=60）に載せると、長い確認が再配送される（#498 §11.1）。
 * 取り込みの締め（`ledger-import`、重い）とは別のキューにする。同じキューだと、締めが走っている間、
 * 確認が順番を待たされ、画面が待ち続ける。この名前は docker/app/supervisord.conf の queue-import-preflight が
 * 消費する。本番の構成（docker-compose.prod.yml）も、同じ supervisord の設定でワーカーを動かす。
 *
 * ファイルは Livewire の一時ファイルを直に読む。読む前に中身のハッシュを照らし、依頼した時のファイルと
 * 違えば、結果を置かずに失敗にする。
 *
 * 対象の全件は「確認結果の CSV」（LedgerImportCheckCsv）に書く（#633）。結果を置かないときは、ファイルも残さない。
 */
class RunImportPreflightJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public $tries = 1;

    /** ワーカーの --timeout（1800）より短く、retry_after（3900）より十分短い。 */
    public $timeout = 1500;

    /**
     * @param  array<string, mixed>  $binding  {@see LedgerImportPreflightStore::binding()}
     */
    public function __construct(
        public readonly string $checkId,
        public readonly array $binding,
        public readonly string $absolutePath,
    ) {
        $this->onConnection(config('ledgerleap.import.preflight_connection', 'redis-long-running'));
        $this->onQueue('import-preflight');
    }

    public function handle(LedgerImportPreflightStore $store): void
    {
        LedgerImport::runInTenant($this->binding['tenant_id'], function () use ($store): void {
            // 順番を待つ間に、画面がファイルを選び直すなどして確認を捨てていれば、何もしない。
            if ($store->read($this->checkId, $this->binding) === null) {
                return;
            }

            $checkCsv = app(LedgerImportCheckCsv::class);
            try {
                // 画面が待つ期限は、ここから数える。順番待ちの間は進めない。
                $store->running($this->checkId, $this->binding);

                $result = $this->check($checkCsv);

                // 画面側の行の数え方と、取り込みの読み方がずれても、上限を超えたファイルは通さない。
                if ($result['row_count'] > LedgerImportPreflightStore::maxRows()) {
                    $checkCsv->delete($this->checkId);
                    $store->failed($this->checkId, $this->binding, 'too_many_rows');

                    return;
                }

                // 動いている間に捨てられた確認は、結果もファイルも残さない。
                if ($store->read($this->checkId, $this->binding) === null) {
                    $checkCsv->delete($this->checkId);

                    return;
                }

                $store->done($this->checkId, $this->binding, $result);
            } catch (Throwable $e) {
                report($e);
                $checkCsv->delete($this->checkId);
                $store->failed($this->checkId, $this->binding);
            }
        });
    }

    /**
     * 再配送や強制終了など、handle() の外で失敗したとき。画面が待ち続けないよう失敗を置く。
     */
    public function failed(Throwable $e): void
    {
        LedgerImport::runInTenant($this->binding['tenant_id'], function (): void {
            app(LedgerImportCheckCsv::class)->delete($this->checkId);
            app(LedgerImportPreflightStore::class)->failed($this->checkId, $this->binding);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function check(LedgerImportCheckCsv $checkCsv): array
    {
        if (! is_file($this->absolutePath) || hash_file('sha256', $this->absolutePath) !== $this->binding['file_hash']) {
            throw new \RuntimeException('確認するファイルが、依頼したときと違うか、読めません。');
        }

        // テナントの中で引くので、別のテナントの定義は見つからない（TenantScope）。
        $ledgerDefine = LedgerDefine::query()->findOrFail($this->binding['ledger_define_id']);

        $writer = $checkCsv->open($this->checkId);
        try {
            $preflight = new LedgerImportPreflight($ledgerDefine, $this->binding['mode'], $this->binding['user_id'], $writer);
            Excel::import($preflight, $this->absolutePath, null, ExcelType::CSV);
            $written = $writer->finish();
        } finally {
            $writer->close();
        }
        // 載せる行が無ければ、見出しだけのファイルは残さない。
        if ($written['records'] === 0) {
            $checkCsv->delete($this->checkId);
        }

        return [
            'counts' => $preflight->counts(),
            'owner_change_samples' => $preflight->ownerChangeSamples(),
            'duplicate_samples' => $preflight->duplicateSamples(),
            'target_samples' => $preflight->targetSamples(),
            'check_csv' => $written['records'] > 0 ? $written : null,
            'row_count' => $preflight->rowCount(),
        ];
    }
}
