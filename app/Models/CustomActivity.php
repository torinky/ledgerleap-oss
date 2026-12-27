<?php

namespace App\Models;

use App\Services\ActivityChannelContext;
use App\Services\ActivityGroupContext;
use App\Services\Bi\ActivityTransferLogBuilder;
use App\Services\NotificationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Spatie\Activitylog\Models\Activity;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;
use Throwable;

/**
 * @property int $id
 * @property string|null $log_name
 * @property string|null $tenant_id
 * @property string $description
 * @property string|null $subject_type
 * @property string|null $event
 * @property int|null $subject_id
 * @property string|null $causer_type
 * @property int|null $causer_id
 * @property Collection<array-key, mixed>|null $attribute_changes
 * @property Collection<array-key, mixed>|null $properties
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model|null $causer
 * @property-read Model|null $subject
 * @property-read Tenant|null $tenant
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomActivity causedBy(\Illuminate\Database\Eloquent\Model $causer)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomActivity forEvent(\Spatie\Activitylog\Enums\ActivityEvent|string $event)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomActivity forSubject(\Illuminate\Database\Eloquent\Model $subject)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomActivity inLog(\BackedEnum|array|string ...$logNames)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomActivity newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomActivity newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static> withoutTenancy()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomActivity query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomActivity whereAttributeChanges($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomActivity whereCauserId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomActivity whereCauserType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomActivity whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomActivity whereDescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomActivity whereEvent($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomActivity whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomActivity whereLogName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomActivity whereProperties($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomActivity whereSubjectId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomActivity whereSubjectType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomActivity whereTenantId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|CustomActivity whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class CustomActivity extends Activity
{
    use BelongsToTenant;

    protected static function booted()
    {
        // ADD-10: activity 作成時に経路（channel）を properties へ記録する
        static::creating(function (CustomActivity $activity) {
            $channel = app(ActivityChannelContext::class)->get()->value;
            $properties = $activity->getAttribute('properties');
            if (is_null($properties)) {
                $properties = [];
            }
            $properties['channel'] = $channel;

            // ADD-11: MCP ツール呼び出し単位で発行された系列 UUID を properties へ記録する。
            // 未開始（Web/API/Console 経路）の場合は書き込まない。
            $groupUuid = app(ActivityGroupContext::class)->get();
            if (! is_null($groupUuid)) {
                $properties['group'] = $groupUuid;
            }

            $activity->setAttribute('properties', $properties);
        });

        static::created(function (CustomActivity $activity) {
            // IMP-06b: BI 連携の監査ログ転送。全量転送のため 'searched' も含めて全イベントを書き出す。
            // ログの書き込み失敗が業務の処理を壊さないよう、例外は握りつぶしてアプリの既定ログへ残す
            // （設計書 §4.13「書き込みの失敗」）。
            try {
                $payload = app(ActivityTransferLogBuilder::class)->build($activity);
                Log::channel('activity_transfer')->info('activity_transfer', $payload);
            } catch (Throwable $e) {
                Log::error('IMP-06b: activity_transfer channel write failed', [
                    'activity_id' => $activity->id,
                    'exception' => $e->getMessage(),
                ]);
            }

            // Activity ログが保存された後に呼び出される
            // 検索履歴は通知対象外とする
            if ($activity->event === 'searched') {
                return;
            }

            //            if ($activity->subject_type === 'App\Models\Ledger') { // Ledger モデルの場合のみ通知
            app(NotificationService::class)->processActivityLog($activity);
            //            }
        });
    }
}
