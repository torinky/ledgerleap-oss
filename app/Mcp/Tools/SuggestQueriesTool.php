<?php

namespace App\Mcp\Tools;

use App\Mcp\Traits\AuthenticatedMcpTool;
use App\Services\Ledger\SearchKeywordService;
use App\Support\TenantAccess;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * 部分的な検索フレーズからクエリ候補を提案する。
 *
 * 辞書的な部分一致（Mroonga）と意味的な類似性（埋め込みのコサイン類似度）の
 * 2 つを期間加重した新しさで統合し、スコア順に候補を返す。
 * 検索ボックスの補完や、よく使われる検索パターンの発見に使う。
 */
#[IsReadOnly]
class SuggestQueriesTool extends Tool
{
    use AuthenticatedMcpTool;

    protected string $description = <<<'MARKDOWN'
        Suggest full query candidates from a partial search phrase.

        Uses lexical (Mroonga partial match) and semantic (embedding cosine similarity)
        scoring with period-weighted freshness adjustment. Results are merged and sorted
        by integrated score.

        Use this tool when you want to:
        - show autocomplete suggestions while the user types a search query
        - find related query strings based on partial input
        - discover popular search patterns matching the current fragment

        The response returns query candidates sorted by integrated lexical+semantic score,
        each with query_text, search_count, match_rate, and score.
MARKDOWN;

    public function handle(Request $request): Response
    {
        $user = $this->authenticateOrError();
        if ($user instanceof Response) {
            return $user;
        }

        $q = trim((string) $request->get('q', ''));
        if ($q === '') {
            return Response::error('q is required.');
        }

        $limit = min(max((int) $request->get('limit', 10), 1), 50);
        $tenantId = (string) ($request->get('tenant_id', tenant()?->id ?? ''));

        if ($tenantId === '') {
            return Response::error('tenant_id is required. Set tenant_id or ensure tenant context is available.');
        }

        // 検索語は利用者が入力した中身であり、所属するテナントのものだけを返す（#480）。
        // MCP の入口はツールを動かす前にテナントを初期化する（#478）ので、
        // ここに来る時点で現在のテナントは定まっている。引数はそれと一致を要する。
        // 入口を通らず未初期化のまま直接呼ばれた場合は、所属をここで確かめて閉じる。
        $currentTenantId = tenant()?->id;
        $accessible = $currentTenantId !== null
            ? (string) $currentTenantId === $tenantId
            : TenantAccess::canAccessTenantId($tenantId);
        if (! $accessible) {
            return Response::error("Tenant [{$tenantId}] is not accessible for the current user.");
        }

        $service = app(SearchKeywordService::class);
        $suggestions = $service->suggestQueries($q, $tenantId, $limit);

        $response = [
            'q' => $q,
            'limit' => $limit,
            'count' => count($suggestions),
            'suggestions' => $suggestions,
            '__summary__' => $suggestions === []
                ? '該当する検索候補は見つかりませんでした。'
                : sprintf('「%s」から %d 件の候補を取得しました。', $q, count($suggestions)),
        ];

        return Response::json($response);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'q' => $schema->string()->description('Partial search phrase to find query candidates for.')
                ->required(),
            'limit' => $schema->integer()->description('Maximum number of suggestions to return (1-50). Default: 10.')
                ->default(10),
            'tenant_id' => $schema->string()->description('Tenant ID. Optional when tenant context is already initialized, and then it must equal the current tenant. Rejected when the user does not belong to the tenant.'),
        ];
    }
}
