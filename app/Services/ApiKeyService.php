<?php

namespace App\Services;

use App\Enums\TokenAbility;
use App\Models\ApiKey;
use App\Models\CustomActivity;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\NewAccessToken;
use Spatie\Activitylog\Contracts\Activity;

/**
 * API キーの発行と停止（#672）。プロフィールと管理画面の両方がここを通る。
 *
 * 発行の可否、選べる能力、本数の上限は、画面で見せるときも受け取ったあとも同じ判定を使う。
 * キーの値は NewAccessToken で 1 回だけ返し、記録にもログにも入れない。
 */
class ApiKeyService
{
    /** 1 人が同時に持てる、使えるキーの本数。 */
    public const LIMIT = 10;

    /** 選べる期限の日数。無期限は無い。 */
    public const DAYS = [30, 90, 365];

    public const DEFAULT_DAYS = 90;

    public const LOG_NAME = 'api_key';

    public function __construct(
        private readonly TenantAccessService $tenants,
        private readonly WritableFolderRepository $folders,
    ) {}

    /** キーを持てるか。ロールが 1 つも無い人は、つないでも何もできないので発行しない。 */
    public function canHold(User $user): bool
    {
        return $user->getAllUniqueRoles()->isNotEmpty();
    }

    /**
     * その人が選べる能力。書き込みできるフォルダーが、入れるスペースのどこにも無い人は、閲覧のみ。
     *
     * @return list<TokenAbility>
     */
    public function abilitiesFor(User $user): array
    {
        return $this->canWriteAnywhere($user) ? TokenAbility::cases() : [TokenAbility::Read];
    }

    public function activeCount(User $user): int
    {
        return $user->tokens()->active()->count();
    }

    public function expiringSoonCount(User $user): int
    {
        return $user->tokens()->expiringSoon()->count();
    }

    /**
     * キーを発行する。値は戻り値の plainTextToken にだけある。
     *
     * @throws ValidationException 名前、能力、期限が受けられないとき、上限に達しているとき、ロールが無いとき
     */
    public function issue(User $owner, string $name, string $ability, int $days, User $issuer): NewAccessToken
    {
        $name = trim($name);
        $chosen = TokenAbility::tryFrom($ability);

        $this->refuseIf($name === '', 'name', __('api_key.error.name_required'));
        $this->refuseIf(mb_strlen($name) > 255, 'name', __('api_key.error.name_long'));
        $this->refuseIf(! in_array($days, self::DAYS, true), 'days', __('api_key.error.days'));
        $this->refuseIf(! $this->canHold($owner), 'form', __('api_key.error.no_role'));
        $this->refuseIf($chosen === null || ! in_array($chosen, $this->abilitiesFor($owner), true), 'ability', __('api_key.error.ability'));

        return DB::transaction(function () use ($owner, $name, $chosen, $days, $issuer): NewAccessToken {
            // 2 つの画面から同時に押しても上限を超えないよう、持ち主の行で順番に並べる。
            User::query()->whereKey($owner->id)->lockForUpdate()->first();
            $this->refuseIf($this->activeCount($owner) >= self::LIMIT, 'form', __('api_key.error.limit', ['limit' => self::LIMIT]));

            $token = $owner->createToken($name, [$chosen->value], now()->addDays($days));
            $key = $token->accessToken;
            assert($key instanceof ApiKey);
            $key->forceFill(['issued_by' => $issuer->id])->save();
            $this->record($key, $issuer, 'api_key_issued', 'info');

            return $token;
        });
    }

    /**
     * キーを止める。行は消さない。すでに止めたキーには何もせず false を返す。
     *
     * 呼び手が、本人のキーか、管理者の権限があるかを先に確かめる。
     */
    public function stop(ApiKey $key, User $actor, ?string $reason = null): bool
    {
        return DB::transaction(function () use ($key, $actor, $reason): bool {
            $key = ApiKey::query()->lockForUpdate()->find($key->id);
            if ($key === null || $key->stopped_at !== null) {
                return false;
            }

            $key->forceFill(['stopped_at' => now(), 'stopped_by' => $actor->id, 'stop_reason' => $reason])->save();
            $own = (int) $key->tokenable_id === $actor->id;
            $this->record($key, $actor, $own ? 'api_key_stopped' : 'api_key_stopped_by_admin', $own ? 'info' : 'warning', $reason);

            return true;
        });
    }

    /** 持ち主の使えるキーをまとめて止め、止めた本数を返す。 */
    public function stopAll(User $owner, User $actor, string $reason): int
    {
        return $owner->tokens()->active()->get()
            ->filter(fn (ApiKey $key) => $this->stop($key, $actor, $reason))
            ->count();
    }

    private function canWriteAnywhere(User $user): bool
    {
        return $this->tenants->getAccessibleTenants($user)
            ->contains(fn ($tenant) => $tenant->run(fn () => $this->folders->getWritableFolderIds($user) !== []));
    }

    /**
     * 活動履歴に残す。対象はキーで、持ち主と実行者を分ける。値は入れない。
     */
    private function record(ApiKey $key, User $actor, string $event, string $severity, ?string $reason = null): void
    {
        activity(self::LOG_NAME)
            ->performedOn($key)
            ->causedBy($actor)
            ->event($event)
            ->withChanges(['attributes' => [
                'api_key_owner' => $key->owner?->name,
                'api_key_ability' => $key->abilityLabel(),
                'api_key_expires_on' => $key->expires_at?->format('Y-m-d'),
            ]])
            ->withProperties(array_filter([
                'severity' => $severity,
                'api_key_name' => $key->name,
                'abilities' => $key->abilities,
                'comments' => $reason,
            ], fn ($value) => $value !== null && $value !== ''))
            // キーはスペースに結びつかない。いま開いているスペースの行にしないため、tenant を空で確定させる。
            ->tap(function (Activity $activity): void {
                if ($activity instanceof CustomActivity) {
                    $activity->setRelation('tenant', null);
                }
            })
            ->log($event);
    }

    private function refuseIf(bool $refused, string $field, string $message): void
    {
        if ($refused) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }
}
