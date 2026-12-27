<?php

namespace App\Mcp\Tools;

use App\Mcp\Helpers\TranslationHelper;
use App\Mcp\Traits\AuthenticatedMcpTool;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Services\ChangeContactService;
use App\Services\Ledger\RelatedLedgerService;
use App\Services\Search\OutsideSpaceHitService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetRelatedLedgersTool extends Tool
{
    use AuthenticatedMcpTool;

    protected string $description = <<<'MARKDOWN'
        Get related ledgers for a specific source ledger.
        Requires the view_ledgers permission and read access to the folder of the source ledger, the same as the web screens.

        The source ledger gives clues (`clues`): numbers (auto numbers and number-like text), names (short text values
        such as customer or part names), and words (title, glossary terms, tags). Readable ledgers are matched by
        numbers and names (including reverse lookup of marked values written in the source), by words, and by
        semantic similarity, then ranked by Reciprocal Rank Fusion (`order=relevance`) or by update time (`order=recent`).
        Each related ledger lists the clues it matched in `hits` (`kind`: num, name, word, sem).
        Ledgers matched by only one word are returned separately in `weak_related_ledgers`.

        Ledgers the user cannot read are never returned with IDs, links, or content.
        `disclosed_identities` lists only the identifier and title (marked columns) of unreadable ledgers whose marked
        value equals a number or name clue, with owners; it is paged with `identity_offset` and `identity_limit`.
        `unreadable_counts` gives, per unreadable ledger type, the number of ledgers matched by numbers and names or by
        two or more words, with the people to ask (ledger type and folder owners only).
        The unreadable side shares one rate limit per call; `identity_limited` true means it was not searched.
        When paging (`identity_offset` above 0), counts are read only from the remembered result; `unreadable_counts_expired` true means it expired (call again with offset 0 to count again).
        Use `include_identifier` (numbers and names), `include_words`, `include_semantic` to choose the clues.
    MARKDOWN;

    public function __construct(
        private RelatedLedgerService $relatedLedgerService,
    ) {}

    public function handle(Request $request): Response
    {
        $user = $this->authenticateOrError();
        if ($user instanceof Response) {
            return $user;
        }

        $ledgerId = (int) $request->get('ledger_id');
        if (! $ledgerId) {
            return Response::error(trans('ledger.error.ledger_id_required'));
        }

        $includeIdentifier = $this->flag($request, 'include_identifier');
        $includeWords = $this->flag($request, 'include_words');
        $includeSemantic = $this->flag($request, 'include_semantic');
        $format = $request->get('format', 'summary');
        $order = $request->get('order') === RelatedLedgerService::ORDER_RECENT ? RelatedLedgerService::ORDER_RECENT : RelatedLedgerService::ORDER_RELEVANCE;
        $limit = max(1, min((int) $request->get('limit', 20), 50));

        $identityOffset = max(0, (int) $request->get('identity_offset', 0));
        $identityLimit = $request->get('identity_limit') !== null ? max(1, min(50, (int) $request->get('identity_limit'))) : null;

        if (! $includeIdentifier && ! $includeWords && ! $includeSemantic) {
            return Response::error(trans('ledger.mcp.related_axis_required'));
        }

        $ledger = Ledger::query()
            ->with(['define', 'define.folder', 'define.folder.ancestors'])
            ->find($ledgerId);

        if (! $ledger) {
            return Response::error(trans('ledger.error.ledger_not_found'));
        }

        // 画面の関連案件と同じく、開いた記録を見られる人だけに返す。
        $folder = $ledger->define?->folder;
        if (! $folder || Gate::forUser($user)->denies('view', $ledger)) {
            return $this->permissionError(trans('ledger.access_and_permissions.no_permission'));
        }

        $discovery = $this->relatedLedgerService->discover($ledger, $user, $includeIdentifier, $includeWords, $includeSemantic, $order);
        $unreadable = $this->unreadableSide($ledger, $user, $includeIdentifier, $includeWords, $identityOffset, $identityLimit);
        $items = array_slice($discovery['items'], 0, $limit);
        $weak = array_slice($discovery['weak'], 0, $limit);

        $response = [
            'source_ledger' => [
                'id' => $ledger->id,
                'title' => $this->extractLedgerTitle($ledger),
                'ledger_type' => $ledger->define?->title,
                'status' => $ledger->status?->value,
                'status_label' => $ledger->status?->label(),
                'folder' => [
                    'id' => $folder->id,
                    'name' => $folder->name,
                    'path' => $this->folderPath($folder),
                ],
            ],
            // 開いた記録から取った手がかり。読める記録の値なので、そのまま返す
            'clues' => array_map(fn (array $clue) => [
                'kind' => $clue['kind'],
                'kind_label' => $this->kindLabel($clue['kind']),
                'value' => $clue['value'],
                'column' => $clue['column'],
                'source' => $clue['source'],
            ], $discovery['clues']),
            'related_ledgers' => array_map(fn (array $item) => $this->formatRelatedLedgerItem($item), $items),
            'weak_related_ledgers' => array_map(fn (array $item) => $this->formatRelatedLedgerItem($item), $weak),
            'total_count' => $discovery['counts']['items'],
            'returned_count' => count($items),
            'weak_count' => $discovery['counts']['weak'],
            'order' => $discovery['order'],
            'filters' => [
                'include_identifier' => $includeIdentifier,
                'include_words' => $includeWords,
                'include_semantic' => $includeSemantic,
            ],
            // 読めない台帳。識別番号と題と情報オーナーだけで、リンクと記録の ID は返さない。件数と合流には混ぜない
            'disclosed_identities' => RelatedLedgerService::presentDisclosed($unreadable['identities']['rows']),
            'identity_limited' => $unreadable['identities']['limited'] || $unreadable['counts']['limited'],
            'identity_total' => $unreadable['identities']['total'],
            'identity_capped' => $unreadable['identities']['capped'],
            'identity_offset' => $identityOffset,
            // 読めない台帳ごとの件数。記録ごとの単位 1 は 1 件ずつの存在が分かるので返さない（単位 2 と 3 だけ）
            'unreadable_counts' => $unreadable['counts']['rows'],
            'unreadable_words_used' => $unreadable['counts']['words_used'],
            // ページ送りで件数の覚えが切れたとき。0 件と区別する。identity_offset を 0 にして呼び直すと数え直す
            'unreadable_counts_expired' => $unreadable['counts']['expired'],
            'warnings' => $this->buildWarnings($discovery, $includeSemantic),
        ];

        if ($format === 'raw') {
            return Response::json($response);
        }

        return Response::json(TranslationHelper::buildMcpResponse(
            trans('ledger.mcp.related_summary', [
                'title' => $this->extractLedgerTitle($ledger),
                'count' => $discovery['counts']['items'],
            ]),
            [
                'title' => trans('ledger.field.title'),
                'ledger_type' => trans('ledger.ledger_define'),
                'folder' => trans('ledger.field.folder'),
                'status' => trans('ledger.field.status'),
                'updated_at' => trans('ledger.field.updated_at'),
                'matched_kinds' => trans('ledger.v2_related.reason_column'),
            ],
            $response
        ));
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'ledger_id' => $schema->integer()->description('The source ledger ID to trace related ledgers from.')
                ->required(),
            'include_identifier' => $schema->boolean()->description('Whether to match by numbers and names (auto numbers, number-like text, short text values, and reverse lookup of marked values).')
                ->default(true),
            'include_words' => $schema->boolean()->description('Whether to match by words (title, glossary terms, tags).')
                ->default(true),
            'include_semantic' => $schema->boolean()->description('Whether to include semantic-similarity related ledgers.')
                ->default(true),
            'order' => $schema->string()->description('Order of related ledgers: "relevance" (default, more matched clues first) or "recent" (newest update first).')
                ->enum([RelatedLedgerService::ORDER_RELEVANCE, RelatedLedgerService::ORDER_RECENT])
                ->default(RelatedLedgerService::ORDER_RELEVANCE),
            'limit' => $schema->integer()->description('Maximum number of related ledgers (and of weak related ledgers) to return. Default: 20, max: 50.')
                ->default(20),
            'identity_offset' => $schema->integer()->description('The number of identity rows (from ledgers the user cannot read) to skip. Use with identity_limit for paging. Above 0 reuses the remembered result and does not use the rate limit.'),
            'identity_limit' => $schema->integer()->description('Maximum number of identity rows to return. Default: 20, max: 50.'),
            'format' => $schema->string()->description('Response format: "summary" (default) or "raw".')
                ->enum(['summary', 'raw'])
                ->default('summary'),
        ];
    }

    private function flag(Request $request, string $name): bool
    {
        return filter_var($request->get($name, true), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
    }

    /**
     * 読めない側（識別の行と台帳ごとの件数）。所属を確かめ、1 回の呼び出しで回数の枠を 1 回だけ使う（計画 10.1）。
     * ページ送り（`identity_offset` が 1 以上）は覚えた結果を切り出し、件数も覚えた結果だけを読む。
     *
     * @return array{identities: array{rows: Collection<int, array<string, mixed>>, limited: bool, total: int, capped: bool}, counts: array{rows: list<array<string, mixed>>, words_used: list<string>, limited: bool, expired: bool}}
     */
    private function unreadableSide(Ledger $ledger, User $user, bool $includeIdentifier, bool $includeWords, int $identityOffset, ?int $identityLimit): array
    {
        $result = [
            'identities' => ['rows' => collect(), 'limited' => false, 'total' => 0, 'capped' => false],
            'counts' => ['rows' => [], 'words_used' => [], 'limited' => false, 'expired' => false],
        ];
        if (! $this->relatedLedgerService->belongsToSourceTenant($ledger, $user)) {
            return $result;
        }

        $quota = new \ArrayObject(['paid' => false, 'denied' => false]);
        $paging = $identityOffset > 0;
        if ($includeIdentifier) {
            $identities = $this->relatedLedgerService->discloseRelatedIdentities($ledger, $user, 'mcp', $identityOffset, $identityLimit, reuse: $paging, quota: $quota);
            $result['identities'] = ['rows' => $identities['rows'], 'limited' => $identities['limited'], 'total' => $identities['total'], 'capped' => $identities['capped']];
        }
        if ($includeIdentifier || $includeWords) {
            $counts = $this->relatedLedgerService->countUnreadableByDefine($ledger, $user, 'mcp', $quota, cacheOnly: $paging);
            $result['counts'] = [
                'rows' => $this->presentUnreadableCounts($counts['defines'], $includeIdentifier, $includeWords),
                'words_used' => $includeWords ? $counts['words_used'] : [],
                'limited' => $counts['limited'],
                'expired' => $counts['expired'],
            ];
        }

        return $result;
    }

    /**
     * 件数の行を返す形にする。台帳名とフォルダーのパスと件数と、聞く先（台帳の枠組みとフォルダーの単位）だけ。
     *
     * @param  list<array{define: LedgerDefine, numbers_and_names: int, words: int}>  $defines
     * @return list<array<string, mixed>>
     */
    private function presentUnreadableCounts(array $defines, bool $includeIdentifier, bool $includeWords): array
    {
        $contacts = app(ChangeContactService::class);
        $rows = [];
        foreach ($defines as $row) {
            $numbersAndNames = $includeIdentifier ? $row['numbers_and_names'] : 0;
            $words = $includeWords ? $row['words'] : 0;
            if ($numbersAndNames === 0 && $words === 0) {
                continue;
            }
            $define = $row['define']->loadMissing('folder.ancestors');
            $rows[] = [
                'ledger_type' => $define->title,
                'folder_path' => $define->folder ? $this->folderPath($define->folder) : null,
                'numbers_and_names_count' => $numbersAndNames,
                'words_count' => $words,
                'owners' => OutsideSpaceHitService::presentOwners($contacts->units($define)),
            ];
        }

        return $rows;
    }

    private function kindLabel(string $kind): string
    {
        $label = trans('ledger.v2_related.clue_kind.'.$kind);

        return is_string($label) ? $label : $kind;
    }

    /**
     * @param  array{ledger: Ledger, rrf: float, hits: list<array{kind: string, value: string|null, column: string|null, score: float|null}>}  $item
     * @return array<string, mixed>
     */
    private function formatRelatedLedgerItem(array $item): array
    {
        /** @var Ledger $ledger */
        $ledger = $item['ledger'];
        $folder = $ledger->define?->folder;
        $semantic = collect($item['hits'])->firstWhere('kind', 'sem');

        return [
            'id' => $ledger->id,
            'title' => $this->extractLedgerTitle($ledger),
            'ledger_type' => $ledger->define?->title,
            'folder' => [
                'id' => $folder?->id,
                'name' => $folder?->name,
                'path' => $folder ? $this->folderPath($folder) : null,
            ],
            'status' => $ledger->status?->value,
            'status_label' => $ledger->status?->label(),
            'updated_at' => $ledger->updated_at,
            'matched_kinds' => array_values(array_unique(array_column($item['hits'], 'kind'))),
            'hits' => array_map(fn (array $hit) => [
                'kind' => $hit['kind'],
                'kind_label' => $this->kindLabel($hit['kind']),
                'value' => $hit['value'],
                'column' => $hit['column'],
                'score' => $hit['score'],
            ], $item['hits']),
            'score' => $semantic['score'] ?? null,
            'score_label' => isset($semantic['score']) ? number_format($semantic['score'] * 100, 1).'%' : null,
            'link' => $this->ledgerLink($ledger),
        ];
    }

    /**
     * @param  array{clues: list<array<string, mixed>>, rag_available: bool, last_error: string}  $discovery
     * @return array<int, string>
     */
    private function buildWarnings(array $discovery, bool $includeSemantic): array
    {
        $warnings = [];
        $kinds = array_column($discovery['clues'], 'kind');

        if ($kinds === []) {
            $warnings[] = trans('ledger.v2_related.note_none');
        } elseif (! in_array('num', $kinds, true)) {
            $warnings[] = in_array('name', $kinds, true) ? trans('ledger.v2_related.note_no_number') : trans('ledger.v2_related.note_few');
        }

        if ($includeSemantic && ! $discovery['rag_available']) {
            $warnings[] = trans('ledger.related.rag_unavailable_tooltip');
        }

        if ($discovery['last_error'] !== '') {
            $warnings[] = $discovery['last_error'];
        }

        return array_values(array_unique($warnings));
    }

    private function extractLedgerTitle(Ledger $ledger): string
    {
        $fallbackTitle = $ledger->define?->title ?? trans('ledger.field.title');
        $firstColumn = $ledger->define?->column_define[0] ?? null;
        $firstColumnId = is_object($firstColumn) ? ($firstColumn->id ?? null) : ($firstColumn['id'] ?? null);
        $titleValue = $firstColumnId !== null ? ($ledger->content[$firstColumnId] ?? null) : null;

        if (is_string($titleValue) && trim($titleValue) !== '') {
            return trim($titleValue);
        }

        return $fallbackTitle;
    }

    private function folderPath(object $folder): ?string
    {
        if (! method_exists($folder, 'relationLoaded') || ! $folder->relationLoaded('ancestors')) {
            return $folder->name ?? null;
        }

        return '/'.$folder->ancestors->pluck('name')->push($folder->name)->implode('/');
    }

    private function ledgerLink(Ledger $ledger): ?string
    {
        if (! isset($ledger->tenant_id, $ledger->id)) {
            return null;
        }

        $baseUrl = rtrim(config('ledgerleap.auto_links.base_url'), '/');

        return "{$baseUrl}/{$ledger->tenant_id}/ledger/{$ledger->id}";
    }
}
