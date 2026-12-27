<?php

namespace App\Mcp\Tools;

use App\Enums\FolderPermissionType;
use App\Http\Resources\Api\V1\LedgerDefineResource;
use App\Mcp\Traits\AuthenticatedMcpTool;
use App\Mcp\Traits\TruncatableResponse;
use App\Models\Folder;
use App\Services\Search\SearchScopeCandidateService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetLedgerDefinesTool extends Tool
{
    use AuthenticatedMcpTool;
    use TruncatableResponse;

    /**
     * The tool's description.
     */
    protected string $description = <<<'MARKDOWN'
        Get accessible ledger definitions for lookup-first search flows.

        Use this tool when you need to:
        - find a ledger definition ID from a partial title fragment
        - limit lookup to a specific folder subtree before calling SearchLedgersTool
        - confirm which ledger definitions are available to the current user
        - find the ledger definitions CreateLedgerTool accepts (permission=write; empty when the user lacks create_ledgers)

        The API key's ability is not considered: a read-only key gets the same list but cannot create ledgers.
    MARKDOWN;

    /**
     * Handle the tool request.
     */
    public function handle(Request $request, SearchScopeCandidateService $candidateService): Response
    {
        $user = $this->authenticateOrError();
        if ($user instanceof Response) {
            return $user;
        }

        $permission = match ($request->get('permission')) {
            null, 'read' => FolderPermissionType::READ,
            'write' => FolderPermissionType::WRITE,
            default => null,
        };
        if ($permission === null) {
            return Response::error(trans('ledger.mcp.define_permission_invalid'));
        }

        $folderIds = $candidateService->folderIdsForDefines($user, $permission);
        $q = trim((string) $request->get('q', ''));
        $folderId = $request->get('folder_id');
        $limit = min((int) $request->get('limit', 20), 100);
        $offset = max((int) $request->get('offset', 0), 0);
        $includeOptions = (bool) $request->get('include_options', false);

        // 権限の絞り込みは SearchScopeCandidateService に集約する（ADD-20b / Issue #360、設計 §7）。
        $query = $candidateService->ledgerDefineQuery($folderIds);

        if (! empty($folderId)) {
            $lookupFolderIds = Folder::descendantsAndSelf((int) $folderId)
                ->pluck('id')
                ->intersect($folderIds)
                ->values();

            $query->whereIn('folder_id', $lookupFolderIds);
        }

        if ($q !== '') {
            $query->where('title', 'like', '%'.$q.'%');
        }

        $totalCount = $query->count();

        $ledgerDefines = $query
            ->orderBy('title')
            ->offset($offset)
            ->limit($limit)
            ->get();

        $data = LedgerDefineResource::collection($ledgerDefines)->toArray(new HttpRequest);

        if (! $includeOptions) {
            foreach ($data as $defKey => $def) {
                $columns = $def['columns'] ?? null;
                if ($columns instanceof Collection) {
                    $data[$defKey]['columns'] = $columns->map(function ($col) {
                        if (is_array($col)) {
                            unset($col['options'], $col['placeholder'], $col['choices']);
                        }

                        return $col;
                    })->all();
                } elseif (is_array($columns)) {
                    foreach (array_keys($columns) as $colKey) {
                        unset($data[$defKey]['columns'][$colKey]['options'], $data[$defKey]['columns'][$colKey]['placeholder'], $data[$defKey]['columns'][$colKey]['choices']);
                    }
                }
            }
        }

        $responseData = $this->truncateIfNeeded([
            'ledger_defines' => $data,
            'total' => $totalCount,
            'limit' => $limit,
            'offset' => $offset,
        ]);

        return Response::json($responseData);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'q' => $schema->string()
                ->description('Partial ledger definition title to look up before searching ledgers')
                ->nullable(),
            'folder_id' => $schema->integer()
                ->description('Optional folder id to filter ledger defines')
                ->nullable(),
            'permission' => $schema->string()
                ->enum(['read', 'write'])
                ->description('Folder permission the user must have. read (default): definitions the user can read. write: only definitions the user can create ledgers with.')
                ->default('read'),
            'limit' => $schema->integer()->description('Maximum number of ledger definitions to return. Default: 20, Max: 100.')
                ->default(20),
            'offset' => $schema->integer()->description('Number of ledger definitions to skip for pagination. Default: 0.')
                ->default(0),
            'include_options' => $schema->boolean()->description('Whether to include column settings in the response: select choices (each with a description and a retired flag; write the label, retired labels are rejected), the input placeholder, and for files columns the accepted kind (image or pdf), the size limit per file in MB, and the file count limit. Default: false (compact output). Set to true when you need to see all select choices.')
                ->default(false),
        ];
    }
}
