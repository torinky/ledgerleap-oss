<?php

namespace App\Models;

use App\Enums\ActivityGroupReviewDecision;
use App\Services\AiActivityReviewService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * ADD-11: AI 操作系列（`activity_log.properties.group`）に対する人間の判定を記録する。
 *
 * 「未判定」はこのテーブルに行が存在しないことで表現する。同一系列に対する
 * 再判定（誤クリックの訂正）は `group_uuid` の一意制約により上書きされる
 * （判定履歴は保持しない）。判定できるのは系列内の対象 Ledger が属する
 * 全フォルダへの書込権限を持つユーザーのみ
 * （{@see AiActivityReviewService}）。
 *
 * @property int $id
 * @property string $tenant_id
 * @property string $group_uuid
 * @property ActivityGroupReviewDecision $decision
 * @property int $decided_by
 * @property Carbon $decided_at
 * @property string|null $comment
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $decidedBy
 * @property-read Tenant|null $tenant
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ActivityGroupReview newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ActivityGroupReview newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ActivityGroupReview query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ActivityGroupReview whereComment($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ActivityGroupReview whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ActivityGroupReview whereDecidedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ActivityGroupReview whereDecidedBy($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ActivityGroupReview whereDecision($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ActivityGroupReview whereGroupUuid($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ActivityGroupReview whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ActivityGroupReview whereTenantId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ActivityGroupReview whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class ActivityGroupReview extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'group_uuid',
        'decision',
        'decided_by',
        'decided_at',
        'comment',
    ];

    protected function casts(): array
    {
        return [
            'decision' => ActivityGroupReviewDecision::class,
            'decided_at' => 'datetime',
        ];
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
