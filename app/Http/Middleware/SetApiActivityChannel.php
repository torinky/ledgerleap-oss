<?php

namespace App\Http\Middleware;

use App\Enums\ActivityChannel;
use App\Services\ActivityChannelContext;
use Closure;
use Illuminate\Http\Request;

/**
 * REST API 経路のリクエストであることを ActivityChannelContext に記録するミドルウェア。
 *
 * routes/api.php の auth:sanctum グループに適用される。
 */
class SetApiActivityChannel
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        app(ActivityChannelContext::class)->set(ActivityChannel::Api);

        return $next($request);
    }
}
