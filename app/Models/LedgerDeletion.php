<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * 台帳レコードの削除アーカイブ。
 *
 * 1 行が 1 件の削除を表す。
 * ledger_snapshot と diffs_snapshot は生の列値の JSON であり、
 * Eloquent のキャストを通さずに読み書きする（設計書 §4.12）。
 *
 * @property-read Tenant|null $tenant
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDeletion completed()
 * @method static \Database\Factories\LedgerDeletionFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDeletion newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDeletion newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDeletion query()
 *
 * @mixin \Eloquent
 */
class LedgerDeletion extends Model
{
    use BelongsToTenant;
    use HasFactory;

    /**
     * deleted_at はマイクロ秒まで保存する（#498 §2.1）。
     *
     * Eloquent の既定の日時書式（Y-m-d H:i:s）は Illuminate\Database\Grammar::getDateFormat() に
     * 由来し、マイクロ秒を切り捨てる。deleted_at は ledgers.changed_at と同じ精度で
     * 比べる必要があるため（LedgerTransferService::deletions()、transfer_version）、
     * モデル全体の書式をここで上書きする。created_at・updated_at・completed_at は
     * 列が TIMESTAMP（秒精度）のままなので、MySQL 側で小数部が秒へ丸められるだけで害はない。
     */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'tenant_id',
        'ledger_id',
        'ledger_define_id',
        'deleted_reason',
        'deleted_at',
        'completed_at',
        'ledger_snapshot',
        'diffs_snapshot',
    ];

    protected $casts = [
        'deleted_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    /**
     * 物理削除まで終えた行だけに絞る。
     *
     * ETL と復元コマンドはこのスコープを必ず通す。
     * completed_at が NULL の行は「消えていない行の墓標」であり、
     * そのまま流すと受け側の取りこぼしと復元時の id 衝突を招く。
     */
    public function scopeCompleted($query)
    {
        return $query->whereNotNull('completed_at');
    }
}
