<?php

namespace App\Mcp\Tools;

use App\Mcp\Traits\AuthenticatedMcpTool;
use App\Models\Tag;
use App\Services\Search\SearchScopeCandidateService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetTagsTool extends Tool
{
    use AuthenticatedMcpTool;

    /**
     * The tool's description.
     */
    protected string $description = <<<'MARKDOWN'
        Get accessible tags for lookup-first search flows.

        Use this tool when you need to:
        - find a tag name from a partial fragment before calling SearchLedgersTool
        - avoid browsing large tag lists by narrowing candidates first
        - confirm which tags the current user can access
    MARKDOWN;

    public function handle(Request $request, SearchScopeCandidateService $candidateService): Response
    {
        $user = $this->authenticateOrError();
        if ($user instanceof Response) {
            return $user;
        }

        $q = trim((string) $request->get('q', ''));

        // 権限の絞り込みは SearchScopeCandidateService に集約する（ADD-20b / Issue #360、設計 §7）。
        // WebUI の件数カードと MCP の lookup が別々のクエリを持つと、片方に絞り込みを入れて
        // 他方に入れ忘れる形になる（Issue #348 の ActivityHistoryDisplay と同じ失敗）。
        $tags = $candidateService
            ->tagQuery($candidateService->readableFolderIds($user))
            ->with(['folder:id,title,parent_id', 'ledgerDefine:id,title,folder_id'])
            ->when($q !== '', fn ($query) => $query->where('name', 'like', '%'.$q.'%'))
            ->orderBy('name')
            ->get()
            ->map(function (Tag $tag): array {
                return [
                    'id' => $tag->id,
                    'name' => $tag->name,
                    'folder_id' => $tag->folder_id,
                    'ledger_define_id' => $tag->ledger_define_id,
                ];
            })
            ->values()
            ->all();

        return Response::json([
            'q' => $q,
            'count' => count($tags),
            'tags' => $tags,
        ]);
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'q' => $schema->string()->description('Partial tag name to search before resolving exact tag names')->nullable(),
        ];
    }
}
