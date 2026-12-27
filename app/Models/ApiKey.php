<?php

namespace App\Models;

use App\Enums\TokenAbility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * API キー（Sanctum のトークン）。発行した人と停止を足したもの（#672）。
 *
 * AppServiceProvider が Sanctum の既定のモデルをこれに替えるので、`$user->tokens()` もこのモデルを返す。
 *
 * @property int $id
 * @property string $tokenable_type
 * @property int $tokenable_id
 * @property string $name
 * @property array<int, string>|null $abilities
 * @property Carbon|null $last_used_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $created_at
 * @property int|null $issued_by
 * @property Carbon|null $stopped_at
 * @property int|null $stopped_by
 * @property string|null $stop_reason
 * @property-read User|null $owner
 * @property-read User|null $issuer
 */
class ApiKey extends PersonalAccessToken
{
    /** 期限が近いと知らせ始める日数。 */
    public const NEAR_DAYS = 14;

    /** 「長く使われていない」とみなす日数。 */
    public const UNUSED_DAYS = 90;

    protected $table = 'personal_access_tokens';

    protected $casts = [
        'abilities' => 'json',
        'last_used_at' => 'datetime',
        'expires_at' => 'datetime',
        'stopped_at' => 'datetime',
    ];

    /** 持ち主。アカウントを消した人のキーも一覧に名前を出すため、論理削除も引く。 */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'tokenable_id')->withTrashed();
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by')->withTrashed();
    }

    /** 止めておらず、期限も切れていないキー。上限の本数はこれで数える。 */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('stopped_at')
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>=', now()));
    }

    /** 期限が近いキー。 */
    public function scopeExpiringSoon(Builder $query): void
    {
        $this->scopeActive($query);
        $query->where('expires_at', '<', now()->startOfDay()->addDays(self::NEAR_DAYS + 1));
    }

    /** 使えるのに、長く使われていないキー。一度も使っていないキーは、発行した日から数える。 */
    public function scopeUnusedForLong(Builder $query): void
    {
        $this->scopeActive($query);
        $since = now()->subDays(self::UNUSED_DAYS);
        $query->where(fn (Builder $q) => $q->where('last_used_at', '<', $since)
            ->orWhere(fn (Builder $never) => $never->whereNull('last_used_at')->where('created_at', '<', $since)));
    }

    /**
     * このキーで呼び出してよいか。REST、MCP の HTTP、stdio の 3 つの口が、Sanctum のガードを通してここを見る。
     *
     * 持ち主のアカウントが消えたキーも通さない（tokenable は論理削除した利用者を返さない）。
     */
    public function isUsable(): bool
    {
        return $this->stopped_at === null && $this->tokenable !== null;
    }

    /** 一覧の状態。active、near、expired、stopped のどれか。 */
    public function state(): string
    {
        return match (true) {
            $this->stopped_at !== null => 'stopped',
            $this->expires_at === null => 'active',
            $this->expires_at->isPast() => 'expired',
            $this->daysLeft() <= self::NEAR_DAYS => 'near',
            default => 'active',
        };
    }

    public function isInactive(): bool
    {
        return in_array($this->state(), ['stopped', 'expired'], true);
    }

    /** 期限の日まであと何日か。今日切れるキーは 0。 */
    public function daysLeft(): ?int
    {
        return $this->expires_at === null ? null : (int) now()->startOfDay()->diffInDays($this->expires_at->copy()->startOfDay());
    }

    /** 画面に出す状態の語。使えて期限も遠いキーは null。 */
    public function stateLabel(): ?string
    {
        return match ($this->state()) {
            'stopped' => __('api_key.state.stopped'),
            'expired' => __('api_key.state.expired'),
            'near' => $this->daysLeft() === 0
                ? __('api_key.state.today')
                : __('api_key.state.near', ['days' => $this->daysLeft()]),
            default => null,
        };
    }

    /** 能力の表示名。3 段に入らないもの（ETL など）は「専用」と出す。 */
    public function abilityLabel(): string
    {
        $abilities = $this->abilities ?? [];

        return (count($abilities) === 1 ? TokenAbility::tryFrom((string) reset($abilities)) : null)?->label()
            ?? __('api_key.ability.special');
    }
}
