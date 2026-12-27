<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Services\AdminAnnouncementService;
use App\Services\NotificationService;
use App\Services\Workflow\TaskList;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class NotificationController extends Controller
{
    /**
     * NAV-15: ナビのワークフロー3項目から渡されるタスク種別クエリの許可値
     */
    private const ALLOWED_TASK_TYPES = ['approval', 'inspection', 'mine'];

    /**
     * 通知関連ページのインデックス（タブコンテナ）を表示
     */
    public function index(
        Request $request,
        NotificationService $notificationService,
        AdminAnnouncementService $adminAnnouncementService
    ): View {
        $user = Auth::user();
        $adminAnnouncements = $adminAnnouncementService->notificationCenterAnnouncements();
        $initialTaskCount = $user ? ($user->pending_inspection_count + $user->pending_approval_count) : 0;

        // NAV-15: ?tenant={id} で組織既定フィルタ、?type=approval|inspection|mine で項目種別を受け取る。
        // /notifications はテナント外のグローバルルートのため stancl のスコープは効かず、
        // 存在確認できたテナントのみをフィルタとして採用する（不正な id は無視して全組織横断のまま）。
        $filterTaskType = $request->query('type');
        $filterTaskType = in_array($filterTaskType, self::ALLOWED_TASK_TYPES, true) ? $filterTaskType : null;

        $filterTenantId = $request->query('tenant');
        $filterTenant = $filterTenantId !== null ? Tenant::find($filterTenantId) : null;
        $filterTenantId = $filterTenant?->id;
        // Folder モデルと同じフォールバック規約: name 未設定のテナントでも ID を表示に使う
        $filterTenantName = $filterTenant ? ($filterTenant->name ?? $filterTenant->id) : null;

        // NAV-16: 通知タブの初期件数にも組織既定フィルタ（tenant_id 一致 + グローバル通知）を適用する。
        $initialNotificationCount = ($user ? $notificationService->getUnreadNotificationCountForUser($user, $filterTenantId) : 0)
            + count($adminAnnouncements);

        // URL クエリパラメータからアクティブなタブを取得 (デフォルトは 'notifications')
        $activeTab = $request->query('tab');
        // タブの指定が無いときだけ、未処理タスクがあれば 'tasks'、無ければ 'notifications' を開く。
        // 指定があれば従う（以前は、タスクがあると tab=notifications も tasks に替わり、通知のタブが開けなかった。G2-b2 #635）。
        if (! in_array($activeTab, ['tasks', 'notifications', 'activity'], true)) {
            $activeTab = $initialTaskCount > 0 ? 'tasks' : 'notifications';
        }

        // 親ビューにアクティブなタブ情報を渡す。ledger_v2 が ON のときは v2 の画面（URL と問い合わせは同じ）。旧の画面は残す。
        $v2 = (bool) config('ledgerleap.features.ledger_v2');

        return view($v2 ? 'notifications.v2.index' : 'notifications.index', [
            // v2 のタブと絞り込みの件数は、画面に並ぶもの（引き受けられるタスクと自分の申請を含む）を数える
            'taskCounts' => $v2 && $user ? app(TaskList::class)->counts($user, $filterTenantId) : null,
            'initialNotificationCount' => $initialNotificationCount,
            'initialTaskCount' => $initialTaskCount,
            'activeTab' => $activeTab,
            'adminAnnouncements' => $adminAnnouncements,
            'filterTenantId' => $filterTenantId,
            'filterTenantName' => $filterTenantName,
            'filterTaskType' => $filterTaskType,
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }
}
