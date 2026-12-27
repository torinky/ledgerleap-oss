<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * config('ledgerleap.features.<name>') が OFF のとき 404 を返す。
 *
 * 使い方: `EnsureFeatureEnabled::class.':ledger_v2'`
 * フラグの定義は config/ledgerleap.php の 'features'。未定義のフラグは OFF として扱う。
 */
class EnsureFeatureEnabled
{
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        abort_unless((bool) config("ledgerleap.features.{$feature}", false), 404);

        return $next($request);
    }
}
