<?php

namespace App\Livewire\Profile\V2;

use App\Models\ApiKey;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ApiKeyService;
use App\Services\TenantAccessService;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;

/**
 * プロフィール v2 の「API キー」の節（#672）。自分のキーだけを見て、発行し、止める。
 *
 * 発行した値は issue() の戻り値としてブラウザへ 1 回だけ返す。
 * 公開プロパティに置くと snapshot に入り、以後のやり取りと再描画のたびに往復するため、置かない。
 */
class ApiKeys extends Component
{
    /** 期限切れと停止を、この本数までは畳まずに並べる。 */
    private const INACTIVE_SHOWN = 3;

    /** @var array{name: string, email: string, role: string}|null */
    #[Locked]
    public ?array $contact = null;

    /** いま選んでいるスペース。/livewire/update ではテナントの文脈が無いので、開いたときの値を持つ。 */
    #[Locked]
    public ?string $spaceId = null;

    #[Locked]
    public string $stoppedName = '';

    public bool $showInactive = false;

    /**
     * 値は戻り値だけで渡す。描き直すと、Livewire が応答を画面の属性（wire:effects）に書くので、描き直さない。
     *
     * @return array{name?: string, value?: string, errors?: array<string, string>}
     */
    #[Renderless]
    public function issue(string $name, string $ability, int $days, ApiKeyService $service): array
    {
        $user = $this->user();
        $this->stoppedName = '';

        try {
            $token = $service->issue($user, $name, $ability, $days, $user);
        } catch (ValidationException $e) {
            return ['errors' => array_map(fn (array $messages): string => (string) $messages[0], $e->errors())];
        }
        $this->announceExpiring($service, $user);

        return ['name' => $token->accessToken->name, 'value' => $token->plainTextToken];
    }

    /** 自分のキーだけを引いて止める。ほかの人の ID が来たら、何も起きない。 */
    public function stop(int $id, ApiKeyService $service): void
    {
        $user = $this->user();
        $key = $user->tokens()->whereKey($id)->first();
        if ($key instanceof ApiKey && $service->stop($key, $user)) {
            $this->stoppedName = $key->name;
            $this->announceExpiring($service, $user);
        }
    }

    public function render(ApiKeyService $service, TenantAccessService $tenants): View
    {
        $user = $this->user();
        $keys = $user->tokens()->orderByDesc('created_at')->orderByDesc('id')->get();
        [$inactive, $active] = $keys->partition(fn (ApiKey $key) => $key->isInactive());
        $foldable = $inactive->count() > self::INACTIVE_SHOWN;
        $canHold = $service->canHold($user);

        return view('livewire.profile.v2.api-keys', [
            'keys' => $foldable && ! $this->showInactive ? $active : $active->concat($inactive),
            'total' => $keys->count(),
            'activeCount' => $active->count(),
            'inactiveCount' => $inactive->count(),
            'foldable' => $foldable,
            'expiring' => $active->filter(fn (ApiKey $key) => $key->state() === 'near')->sortBy('expires_at')->values(),
            'canHold' => $canHold,
            'atLimit' => $active->count() >= ApiKeyService::LIMIT,
            'abilities' => $canHold ? $service->abilitiesFor($user) : [],
            'spaces' => $tenants->getAccessibleTenants($user)
                ->map(fn (Tenant $tenant) => ['id' => (string) $tenant->id, 'name' => (string) ($tenant->getAttribute('name') ?: $tenant->id)])
                ->sortBy('name')->values()->all(),
        ]);
    }

    /** 目次の「期限が近い」の数を、発行と停止のあとにそろえる。 */
    private function announceExpiring(ApiKeyService $service, User $user): void
    {
        $this->dispatch('ll-api-keys-expiring', count: $service->expiringSoonCount($user));
    }

    private function user(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
