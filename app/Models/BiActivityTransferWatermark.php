<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * IMP-13: bi:check-activity-log-transfer-gap の累積カウンタ（単一行）。
 *
 * 全テナント合算の値のためテナントスコープを持たない
 * （現行の CustomActivity::withoutTenancy() 全量突き合わせを踏襲）。
 *
 * @property int $id
 * @property int|null $last_counted_activity_log_id 数え終えた activity_log.id の上限
 * @property int $cumulative_activity_log_count 数え終えた activity_log の累積件数
 * @property Carbon|null $last_counted_file_date 数え終えたログファイルの日付の上限
 * @property int $cumulative_log_line_count 数え終えたログファイルの累積行数
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BiActivityTransferWatermark newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BiActivityTransferWatermark newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BiActivityTransferWatermark query()
 *
 * @mixin \Eloquent
 */
class BiActivityTransferWatermark extends Model
{
    protected $fillable = [
        'last_counted_activity_log_id',
        'cumulative_activity_log_count',
        'last_counted_file_date',
        'cumulative_log_line_count',
    ];

    protected $casts = [
        'last_counted_activity_log_id' => 'integer',
        'cumulative_activity_log_count' => 'integer',
        'last_counted_file_date' => 'date',
        'cumulative_log_line_count' => 'integer',
    ];

    /**
     * 単一行を取得または作成する。マイグレーションが「まだ何も数えていない」
     * 状態（両方の上限が null、累積値が 0）の 1 行をあらかじめ投入しているため、
     * 通常はここで作成は発生しない。作成に倒すのは、投入行が手動で消された
     * 場合などの保険。
     *
     * 行ロックはかけない単純な取得用。呼び出し側が read-modify-write を行う
     * 場合（`bi:check-activity-log-transfer-gap` など）は {@see currentForUpdate()}
     * を使うこと。
     */
    public static function current(): self
    {
        return static::query()->firstOrCreate([]);
    }

    /**
     * `DB::transaction()` の中で呼び出し、単一行を行ロック付きで取得する。
     * これにより read-modify-write の競合（手動実行の二重起動、スケジュール
     * 実行との衝突）で片方の更新が失われることを防ぐ。マイグレーションが
     * 1 行を必ず投入済みのため、通常この行は既に存在する。
     */
    public static function currentForUpdate(): self
    {
        return static::query()->lockForUpdate()->first()
            ?? static::query()->firstOrCreate([]);
    }
}
