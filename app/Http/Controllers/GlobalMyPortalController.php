<?php

namespace App\Http\Controllers;

use App\Services\MembershipContactService;
use App\Services\TenantAccessService;
use App\Services\WorkflowService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class GlobalMyPortalController extends Controller
{
    /**
     * 全体のマイポータル（スペースの外の /my-portal）。
     *
     * 所属するスペースが 1 つなら、そのスペースのポータルへ転送する。0 か 2 以上なら、スペースを選ぶ画面を出す。
     * ledger_v2 が ON なら、スペースのポータル v2 と同じ部品の画面（#648、モック 内部の設計メモ）を出し、
     * 各スペースの行に待っている作業の件数を添える。件数は上部バーと同じ数え方（WorkflowService::getPendingTaskCountsForUser）。
     */
    public function index(Request $request, TenantAccessService $tenantAccessService, WorkflowService $workflowService): RedirectResponse|View
    {
        $user = $request->user();
        $tenants = $tenantAccessService->getAccessibleTenants($user);

        // 所属テナントが1つの場合は、そのテナントのマイポータルへ自動リダイレクト
        if ($tenants->count() === 1) {
            $tenant = $tenants->first();

            return redirect()->route('my-portal', ['tenant' => $tenant->id]);
        }

        if (! config('ledgerleap.features.ledger_v2')) {
            // 所属テナントが0個または2個以上の場合は、テナント選択ビューを表示
            return view('my-portal', ['tenants' => $tenants]);
        }

        $spaces = $tenants->map(function ($tenant) use ($user, $workflowService) {
            $counts = $workflowService->getPendingTaskCountsForUser($user, (string) $tenant->id);

            return [
                'id' => (string) $tenant->id,
                'name' => (string) ($tenant->name ?? $tenant->id),
                'waiting' => (int) ($counts['inspection'] ?? 0) + (int) ($counts['approval'] ?? 0),
                'url' => route('my-portal', ['tenant' => $tenant->id]),
            ];
        })->values()->all();

        return view('portal.v2.global', [
            'spaces' => $spaces,
            // 所属が無い人にだけ、連絡する管理者を出す（#643）。
            'contact' => $spaces === [] ? app(MembershipContactService::class)->for($user) : null,
        ]);
    }
}
