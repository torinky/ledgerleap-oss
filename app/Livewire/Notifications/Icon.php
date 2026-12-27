<?php

namespace App\Livewire\Notifications;

use App\Livewire\BaseLivewireComponent;
use App\Services\AdminAnnouncementService;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Auth;

class Icon extends BaseLivewireComponent
{
    /**
     * 通知バッジに表示する合計件数（未読通知 + アナウンス）。
     * 内訳（未読通知件数・アナウンス件数）は Blade から参照されないため、
     * refreshCounts() 内のローカル変数として算出する。
     *
     * ワークフロー未処理件数は NAV-03 の新ナビが User 属性から直接算出して表示するため、
     * このコンポーネントでは扱わない（NAV-11 で整理）。
     */
    public $notificationCount = 0;

    // NotificationService は boot でインジェクトする方がより安全
    protected NotificationService $notificationService;

    protected AdminAnnouncementService $adminAnnouncementService;

    public function boot(
        NotificationService $notificationService,
        AdminAnnouncementService $adminAnnouncementService
    ): void {
        $this->notificationService = $notificationService;
        $this->adminAnnouncementService = $adminAnnouncementService;
    }

    public function mount()
    {
        // mount 時にも両方の件数を取得
        $this->refreshCounts();
    }

    /**
     * 未読通知件数を更新する
     */
    public function refreshCounts()
    {
        if ($user = Auth::user()) { // ログインしているか確認
            $unreadCount = $this->notificationService->getUnreadNotificationCountForUser($user);
            $adminAnnouncementCount = count($this->adminAnnouncementService->notificationCenterAnnouncements());
            $this->notificationCount = $unreadCount + $adminAnnouncementCount;
        } else {
            $this->notificationCount = 0;
        }
    }

    public function render()
    {
        return view('livewire.notifications.icon');
    }
}
