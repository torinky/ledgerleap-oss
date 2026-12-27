<?php

namespace App\Services\Ledger;

use App\Models\LedgerDefine;
use App\Models\LedgerImportRun;
use App\Models\NotificationType;
use App\Models\User;
use App\Notifications\GenericNotification;
use App\Support\LedgerListUrl;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * CSV 取り込みの完了・失敗を、実行者へベルの通知（database チャンネル）で残す
 * （#498 §3 スプリント 3b 設計 5）。
 *
 * 常駐トースト（ImportProgressToast）は開いている画面でしか気づけないため、
 * ベルの通知は見逃した利用者が結果へ戻れる経路として別に持つ。
 * リンクは一覧を開き、モーダルをその取り込みの結果の段で開く
 * （App\Livewire\Ledger\Import::mount() の openImportRun クエリ）。
 */
class LedgerImportNotifier
{
    public function notifyCompleted(LedgerImportRun $run): void
    {
        $this->send($run, 'import_completed', __('ledger.import_toast.completed', [
            // ベルの一覧は message を HTML として描く。台帳定義名は管理者が設定できるため実体参照へ寄せる。
            'name' => e($this->ledgerDefineTitle($run)),
        ]));
    }

    public function notifyFailed(LedgerImportRun $run): void
    {
        $this->send($run, 'import_failed', __('ledger.import_toast.failed', [
            'name' => e($this->ledgerDefineTitle($run)),
        ]));
    }

    /**
     * 添付待ちを管理者のコマンドが片付けたことを、取り込みの実行者へ知らせる（#498 スプリント 4c、メモ §12.5 抜け 2）。
     *
     * @param  int  $attached  添付した（付け直しと、画面で先に添付済みだった分を含む）件数
     * @param  int  $remaining  まだ片付かない（ファイルが無い、名前が重なる）件数
     */
    public function notifyAttachFilesCompleted(LedgerImportRun $run, int $attached, int $remaining): void
    {
        $this->send($run, 'import_attach_completed', __('ledger.import_attach.notification', [
            'name' => e($this->ledgerDefineTitle($run)),
            'id' => $run->id,
            'attached' => $attached,
            'remaining' => $remaining,
        ]));
    }

    private function ledgerDefineTitle(LedgerImportRun $run): string
    {
        return LedgerDefine::find($run->ledger_define_id)->title ?? (string) $run->ledger_define_id;
    }

    private function send(LedgerImportRun $run, string $typeName, string $message): void
    {
        $user = User::find($run->user_id);
        $notificationType = NotificationType::where('name', $typeName)->first();
        if ($user === null || $notificationType === null) {
            // 通知が黙って消えないように残す。notification_types は移行で入れるため、
            // 未適用や欠落があるとここへ来る（import_failed を落とすと実行者に手がかりが残らない）。
            Log::warning('CSV 取り込みの通知を作れませんでした', [
                'ledger_import_id' => $run->id,
                'notification_type' => $typeName,
                'user_found' => $user !== null,
                'notification_type_found' => $notificationType !== null,
            ]);

            return;
        }

        // 取り込みの結果へのリンク。ledger_v2 が ON のときは新一覧の URL（旧の一覧へ向けない。G2-b2 #635）。
        $link = LedgerListUrl::byDefine($run->ledger_define_id, (string) $run->tenant_id, ['openImportRun' => $run->id]);

        Notification::send($user, new GenericNotification(
            notificationTypeId: $notificationType->id,
            subject: $run,
            causer: $user,
            eventName: $typeName,
            payloadOverrides: [
                'message' => $message,
                'link' => $link,
                'ledger_name' => $this->ledgerDefineTitle($run),
            ],
        ));
    }
}
