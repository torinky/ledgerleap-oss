<?php

namespace App\Notifications;

use App\Mail\HangFileAlertMail;
use App\Models\AttachedFile;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;

/**
 * 添付処理ハングの監視アラート通知（Issue #283）。
 *
 * テナント横断の運用通知であり、通知先は config の notify_emails で明示指定する。
 * 受信者は AnonymousNotifiable になるため、User 前提の via() / toMail() にはしない。
 */
class HangFileAlertNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * カテゴリ別の検出件数。
     *
     * @var array<string, int>
     */
    protected array $counts;

    /**
     * 通知対象の代表レコード。
     *
     * @var Collection<int, AttachedFile>
     */
    protected Collection $rows;

    protected int $hiddenCount;

    /**
     * @param  array<string, int>  $counts
     * @param  Collection<int, AttachedFile>  $rows
     */
    public function __construct(array $counts, Collection $rows, int $hiddenCount = 0)
    {
        $this->counts = $counts;
        $this->rows = $rows;
        $this->hiddenCount = $hiddenCount;
    }

    /**
     * Get the notification's delivery channels.
     *
     * 受信者は AnonymousNotifiable のため、常に mail だけを返す。
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     *
     * MailChannel は toMail() が Mailable を返した場合、通知先ルートを注入せず
     * そのまま送信するため、宛先は Mailable 自身に付ける必要がある（#283 第 3 版）。
     */
    public function toMail(object $notifiable): HangFileAlertMail
    {
        return (new HangFileAlertMail($this->counts, $this->rows, $this->hiddenCount))
            ->to($notifiable->routeNotificationFor('mail'));
    }

    /**
     * Get the array representation of the notification.
     */
    public function toArray(object $notifiable): array
    {
        return [
            'counts' => $this->counts,
            'hidden_count' => $this->hiddenCount,
        ];
    }
}
