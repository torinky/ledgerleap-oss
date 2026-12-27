<?php

namespace App\Http\Controllers;

use App\Models\Ledger;
use App\Services\Config\SynonymServiceConfig;
use App\Services\Ledger\LedgerShareUrlService;
use App\Services\Ledger\SearchContext;
use App\Services\Search\OutsideSpaceHitService;
use App\Services\Search\SpaceLookupService;
use App\Services\SynonymService;
use Illuminate\Http\Request;

class LedgerLookupController extends Controller
{
    public function handle(Request $request, string $query)
    {
        if (empty($query)) {
            $url = app(LedgerShareUrlService::class)->buildAbsoluteRouteUrl(
                'ledger.index',
                ['tenant' => tenant()->id]
            );

            return redirect($url);
        }

        // Create a search context to find the ledger
        $synonymServiceConfig = new SynonymServiceConfig(['useSynonym' => true, 'useTechnicalTerm' => true]);
        $synonymService = new SynonymService($synonymServiceConfig);
        $searchContext = new SearchContext($synonymService);
        $searchContext->setSearch($query);

        $results = Ledger::query()->searchContext($searchContext)->get();

        // Force list mode
        if ($request->input('mode') === 'list') {
            $url = app(LedgerShareUrlService::class)->buildAbsoluteRouteUrl(
                'ledger.index',
                ['tenant' => tenant()->id],
                ['q' => $query]
            );

            return redirect($url);
        }

        // Unique match, redirect to show page
        if ($results->count() === 1) {
            $url = app(LedgerShareUrlService::class)->buildAbsoluteRouteUrl(
                'ledger.show',
                ['tenant' => tenant()->id, 'ledgerId' => $results->first()->id],
                ['highlight' => $query]
            );

            return redirect($url);
        }

        // 0 or multiple matches, redirect to index page
        $url = app(LedgerShareUrlService::class)->buildAbsoluteRouteUrl(
            'ledger.index',
            ['tenant' => tenant()->id],
            ['q' => $query]
        );

        return redirect($url);
    }

    /**
     * スペースの外の検索（`/l/{query}`、`/ledgers/lookup/{query?}`）。
     *
     * 所属するスペースの、読めるフォルダーの記録だけを完全一致で探す（#653）。
     * 1 件なら詳細へ進む。それ以外は、`ledger_v2` が ON のとき v2 の結果の画面、OFF のとき旧の画面を返す。
     * 読めない範囲（所属するスペースの読めない台帳と、所属していないスペース）の件数と問い合わせ先（#472、#689）は v2 の画面にだけ出す。
     */
    public function searchAllTenants(Request $request, ?string $query = null)
    {
        $v2 = (bool) config('ledgerleap.features.ledger_v2');
        // 結果の画面の検索の欄は ?q= で送る。旧は今までどおり、パスの語だけを読む
        $query ??= $v2 ? $request->query('q') : null;
        $query = is_string($query) ? trim($query) : '';

        if ($query === '' && ! $v2) {
            return redirect()->route('global.my-portal');
        }

        $user = $request->user();
        $results = $query === '' ? [] : app(SpaceLookupService::class)->exactMatches($user, $query);

        if (count($results) === 1) {
            return redirect($results[0]['url']);
        }

        if (! $v2) {
            return $results !== []
                ? view('ledger.lookup.results', ['results' => collect($results), 'query' => $query])
                : view('ledger.lookup.no-results', ['query' => $query]);
        }

        $outside = $query === ''
            ? ['enabled' => false, 'limited' => false, 'spaces' => [], 'unreadable' => []]
            : app(OutsideSpaceHitService::class)->forUser(
                $user,
                $query,
                OutsideSpaceHitService::CHANNEL_WEB,
                identityPages: collect((array) $request->query('ipage', []))->filter(fn ($p) => is_numeric($p))->map(fn ($p) => min(1_000_000, max(1, (int) $p)))->all(),
            );

        return view('ledger.lookup.v2', [
            'query' => $query,
            'results' => collect($results)->groupBy('tenant_id'),
            'outside' => $outside,
        ]);
    }
}
