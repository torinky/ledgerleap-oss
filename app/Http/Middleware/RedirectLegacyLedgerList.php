<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 旧の台帳一覧の URL を、ledger_v2 が ON のとき新しい一覧へ送る（#644 の準備、#651 の R9）。
 *
 * 検索の条件は新旧で同じ名前のクエリを使うので、付いてきたものをそのまま渡す。
 * OFF のときは何もしない。旧の一覧を消すときに、このクラスも消す。
 */
class RedirectLegacyLedgerList
{
    private const ROUTES = [
        'ledger.index' => 'ledgerV2.index',
        'ledgersByDefineId' => 'ledgerV2.byDefine',
        'ledgersByFolderId' => 'ledgerV2.byFolder',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $target = self::ROUTES[$route?->getName()] ?? null;

        if ($target === null || ! config('ledgerleap.features.ledger_v2')) {
            return $next($request);
        }

        // 「削除しました」などの一度だけの知らせを、転送で失わない。
        $request->session()->reflash();

        return redirect()->route($target, $route->originalParameters() + ['tenant' => tenant()?->getTenantKey()] + $request->query());
    }
}
