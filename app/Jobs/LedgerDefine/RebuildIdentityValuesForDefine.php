<?php

namespace App\Jobs\LedgerDefine;

use App\Models\LedgerDefine;
use App\Services\Ledger\IdentityValueIndex;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * 台帳定義の印の付いた列と自動採番の列の組が変わったとき、その定義の逆引きの控えを作り直す（#676 U2）。
 *
 * 記録の多い定義を保存の要求の中で作り直さないために、キューへ積む。
 * 中断しても、次の実行が行を消して入れ直すので安全である。
 * テナントの文脈は QueueTenancyBootstrapper が復元する。
 * 専用のキュー identity-index は docker/app/supervisord.conf のワーカーが見る。
 */
class RebuildIdentityValuesForDefine implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 3600;

    public int $tries = 1;

    public function __construct(public int $ledgerDefineId)
    {
        $this->onConnection('redis-long-running');
        $this->onQueue('identity-index');
    }

    public function handle(IdentityValueIndex $index): void
    {
        $define = LedgerDefine::find($this->ledgerDefineId);
        if (! $define) {
            return;
        }

        $define->refresh();
        $index->rebuildDefine($define);
    }
}
