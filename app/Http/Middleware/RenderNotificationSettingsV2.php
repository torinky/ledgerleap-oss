<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 通知の設定（/notifications/settings）を、ledger_v2 が ON のときだけ v2 の画面で返す（G2-b2、#635）。
 *
 * 旧の画面は Livewire のページ部品（Notifications\Settings）が直接返す。v2 は枠（x-v2.page）の中に同じ部品を載せるので、
 * フラグが ON のときだけ、ここで v2 の画面を返して旧の部品に渡さない。OFF のときは何もしない（旧のまま）。
 */
class RenderNotificationSettingsV2
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('ledgerleap.features.ledger_v2')) {
            return response()->view('notifications.v2.settings');
        }

        return $next($request);
    }
}
