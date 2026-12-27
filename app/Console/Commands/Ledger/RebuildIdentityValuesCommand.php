<?php

namespace App\Console\Commands\Ledger;

use App\Services\Ledger\IdentityValueIndex;
use Illuminate\Console\Command;

/**
 * 名前の逆引きの控え（ledger_identity_values）を、テナント（省けば全部）で作り直す（#676 U2）。
 * 今ある記録と、監視を通らない一括の取り込みのあとに使う。
 */
class RebuildIdentityValuesCommand extends Command
{
    protected $signature = 'ledger:rebuild-identity-values {--tenant= : テナントの ID（省くと全部）}';

    protected $description = '関連レコードの名前の逆引きの控えを作り直す';

    public function handle(IdentityValueIndex $index): int
    {
        $tenant = $this->option('tenant');
        $index->rebuildAll(is_string($tenant) && $tenant !== '' ? $tenant : null);
        $this->info('名前の逆引きの控えを作り直しました。');

        return self::SUCCESS;
    }
}
