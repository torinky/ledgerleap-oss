<?php

namespace App\Mcp\Tools;

use App\Mcp\Traits\AuthenticatedMcpTool;
use App\Services\Search\OutsideSpaceHitService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Throwable;

/**
 * 読めない範囲（所属していないスペースと、所属するスペースの読めない台帳）の、キーワード検索の件数と問い合わせ先（#472、#689）。REST の `GET /api/v1/outside-spaces` と同じサービスを通る。
 * 中身を返す口（SearchLedgersTool）からは呼ばない。台帳名、記録の ID、リンクは返さない。
 */
#[IsReadOnly]
class GetOutsideSpaceHitsTool extends Tool
{
    use AuthenticatedMcpTool;

    protected string $description = <<<'MARKDOWN'
        Count keyword matches the current user can NOT view, and return who to ask. `spaces` covers spaces (tenants) the user does not belong to. `unreadable` covers ledgers the user cannot view inside their own spaces.

        Use this tool when:
        - SearchLedgersTool found nothing (or little) and the user may need information held by another department or in a ledger they cannot view
        - you are about to say that a record does not exist: search results leave out unreadable records without saying so
        - you need to tell the user which space holds matches and whom to contact

        Returns, per space in both lists: space name, hit count (confidential items included; when a space has more matches than the limit, hit_count is null and many is true) and information owners (name and email, smallest unit first).
        When the query exactly equals the value of a column the space owner marked as disclosable, the space also carries `identities` (identifier and title only). It never returns ledger names, record IDs, links or other content, and it counts keyword matches only (not semantic search).
        `identities` has its own rate limit (identity_limited is true when it is exceeded).
        `identities` is paged with `identity_offset` and `identity_limit` (default 20, max 50) in every space; each space carries `identity_total` (all exact matches, `identity_capped` true means "N or more"). Paging with identity_offset above 0 does not use the identity rate limit.
        Rate limited more strictly than human use. `spaces` is empty when this deployment treats spaces as separate organizations; `unreadable` is not affected.
    MARKDOWN;

    public function handle(Request $request, OutsideSpaceHitService $service): Response
    {
        $user = $this->authenticateOrError();
        if ($user instanceof Response) {
            return $user;
        }

        $q = trim((string) $request->get('q', ''));
        if ($q === '') {
            return Response::error('q is required.');
        }

        try {
            $result = OutsideSpaceHitService::present($service->forUser($user, mb_substr($q, 0, 200), OutsideSpaceHitService::CHANNEL_MCP, max(0, (int) $request->get('identity_offset', 0)), $request->get('identity_limit') !== null ? max(1, min(50, (int) $request->get('identity_limit'))) : null));
        } catch (Throwable $e) {
            return Response::error(trans('ledger.error.search_failed', [], 'ja'));
        }

        if ($result['limited']) {
            return Response::error('Rate limit reached for outside-space counts. Wait a minute and retry.');
        }

        return Response::json([
            'q' => $q,
            'count' => count($result['spaces']),
            'identity_limited' => $result['identity_limited'],
            'spaces' => $result['spaces'],
            'unreadable' => $result['unreadable'],
        ]);
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'q' => $schema->string()->description('Keyword to count in the ranges the user cannot view. Split on spaces and commas; any term may match.')->required(),
            'identity_offset' => $schema->integer()->description('The number of identity rows to skip in each space (paging). Use with identity_limit (e.g. identity_offset=20, identity_limit=20 for page 2).'),
            'identity_limit' => $schema->integer()->description('Maximum number of identity rows per space. Default: 20, max: 50.'),
        ];
    }
}
