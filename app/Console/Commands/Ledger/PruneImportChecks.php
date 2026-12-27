<?php

namespace App\Console\Commands\Ledger;

use App\Services\Ledger\LedgerImportCheckCsv;
use Illuminate\Console\Command;

/**
 * 期限を過ぎた「確認結果の CSV」を消す（#633）。
 *
 * 画面から捨てた確認と、取り込みを始めた確認のファイルはその場で消える。ここで消すのは、画面を閉じたまま残った分である。
 */
class PruneImportChecks extends Command
{
    protected $signature = 'ledger:prune-import-checks';

    protected $description = '期限を過ぎた、取り込み前の確認結果の CSV を消す。';

    public function handle(LedgerImportCheckCsv $checkCsv): int
    {
        $this->info('消した件数: '.$checkCsv->prune());

        return self::SUCCESS;
    }
}
