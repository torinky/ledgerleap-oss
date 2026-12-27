<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Models\Tenant;
use App\Services\ApiKeyService;
use App\Services\InformationOwnerService;
use App\Services\MembershipContactService;
use App\Services\TenantAccessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Illuminate\View\View;
use Spatie\Activitylog\Support\CauserResolver;

class ProfileController extends Controller
{
    /**
     * プロフィール。ledger_v2 が ON のときは v2 の画面（#671）。URL と保存先は同じで、旧の画面は残す。
     */
    public function edit(Request $request, MembershipContactService $contacts, TenantAccessService $tenantAccess, InformationOwnerService $owner, ApiKeyService $apiKeys): View
    {
        $user = $request->user();
        // ユーザーが所属する組織を名前順で取得
        $organizations = $user->organizations()->orderBy('name')->get();
        // 主所属を取得
        $primaryOrganization = $user->primaryOrganization(); // NULLの可能性あり

        if (config('ledgerleap.features.ledger_v2')) {
            return view('profile.v2.edit', [
                'user' => $user,
                'organizations' => $organizations,
                'primaryOrganizationId' => $primaryOrganization?->id,
                'roles' => $user->getAllUniqueRoles()->pluck('name')->sort()->values(),
                'contact' => $contacts->for($user),
                'expiringKeys' => $apiKeys->expiringSoonCount($user),
                'hasSpace' => $tenantAccess->getAccessibleTenants($user)->isNotEmpty(),
                // 選んでいるスペースのマイポータルにカードがあるときだけ、情報オーナーの行を出す（#662）。
                'ownsInformation' => tenant() !== null && $owner->hasAny($user),
                // 選んでいるスペースのポータル。スペースが無い人と、まだ選んでいない人は、スペースを選ぶ画面へ。
                'portalUrl' => tenant() ? route('my-portal', ['tenant' => tenant()->id]) : route('global.my-portal'),
            ]);
        }

        // Breeze が元々渡しているデータに加えて、組織情報を渡す
        return view('profile.edit', [
            'user' => $user,
            'organizations' => $organizations,
            'primaryOrganizationId' => $primaryOrganization?->id, // 主所属のID (比較用)
            // 'mustVerifyEmail' や 'status' など、Breezeが必要とする他のデータも渡す
        ]);
    }

    /**
     * API キーの設定の手順（#666）。発行の直後のダイアログと、プロフィールの節から 1 回で着く。
     */
    public function apiKeyGuide(Request $request, TenantAccessService $tenantAccess): View
    {
        return view('profile.v2.api-key-guide', [
            'spaces' => $tenantAccess->getAccessibleTenants($request->user())
                ->map(fn (Tenant $tenant) => ['id' => (string) $tenant->id, 'name' => (string) ($tenant->getAttribute('name') ?: $tenant->id)])
                ->sortBy('name')->values(),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('profile.edit')->with('status', 'profile-updated');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validateWithBag('userDeletion', [
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        Auth::logout();

        // ログアウトの後に消すので、実行者を渡さないと「誰が消したか」が記録に残らない（#672）。
        app(CauserResolver::class)->withCauser($user, fn () => $user->delete());

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
