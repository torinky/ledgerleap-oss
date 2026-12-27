<?php

namespace App\Services;

use App\Enums\TagSource;
use App\Enums\WorkflowStatus;
use App\Exceptions\LedgerEditConflictException;
use App\Exceptions\LedgerImportInProgressException;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\Tag;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\Ledger\LedgerImportActivityService;
use App\Services\Ledger\SearchContext;
use App\Services\LedgerDefine\ChoiceValueValidator;
use App\Services\Search\MroongaQuery;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class LedgerService
{
    /**
     * 検索 API が受け付ける並び替えの列。
     *
     * REST の入力検査と MCP の引数の列挙、クエリの許可リストを同じ値から作る。
     * `semantic_score` は列ではなく、指定されたときだけ意味検索の経路へ分岐する。
     */
    public const SEARCH_SORT_FIELDS = [
        'composite_score',
        'activity_score',
        'created_at',
        'updated_at',
        'id',
        'semantic_score',
    ];

    protected WritableFolderRepository $writableFolderRepository;

    protected WorkflowService $workflowService;

    public function __construct(WritableFolderRepository $writableFolderRepository, WorkflowService $workflowService, private readonly UserService $userService)
    {
        $this->writableFolderRepository = $writableFolderRepository;
        $this->workflowService = $workflowService;
    }

    /**
     * ワークフロー無効時の保存処理 (LedgerDiff 作成を含む)
     *
     * @param  int|null  $ledgerId  既存レコードID (新規なら null)
     * @param  int  $ledgerDefineId  台帳定義ID
     * @param  array  $content  フォームの入力内容
     * @param  array  $contentAttached  添付ファイルの検索用インデックス
     * @param  int  $userId  操作者ID
     * @param  int|null  $expectedLatestDiffId  画面を開いた時点の latest_diff_id（#501）。null は照合しない
     *
     * @throws LedgerEditConflictException 既存レコードの版が期待値と違うとき（何も書かない）
     * @throws \Throwable
     */
    public function saveDirectly(
        ?int $ledgerId,
        int $ledgerDefineId,
        array $content,
        array $contentAttached,
        int $userId,
        ?int $expectedLatestDiffId = null
    ): Ledger {
        $ledgerDefine = LedgerDefine::findOrFail($ledgerDefineId);

        return \DB::transaction(function () use ($ledgerId, $ledgerDefine, $content, $contentAttached, $userId, $expectedLatestDiffId) {
            $ledger = null;
            $isUpdating = ! is_null($ledgerId);

            // 自動入力項目の計算
            $content = $ledgerDefine->densifyContent($ledgerDefine->calculateAutoFillValues($content, $isUpdating));

            if ($isUpdating) {
                $ledger = Ledger::findOrFail($ledgerId);
                if ($ledger->isLocked()) {
                    throw new \Exception(__('ledger.workflow.cannot_edit_approved'));
                }
                LedgerEditConflictException::assertUnchanged($ledger, $expectedLatestDiffId);
                $ledger->update([
                    'content' => $content,
                    'content_attached' => $contentAttached,
                    'modifier_id' => $userId,
                    'status' => WorkflowStatus::NONE,
                    'version' => $ledger->version + 1,
                ]);
                $ledger->refresh();
            } else {
                $ledger = Ledger::create([
                    'ledger_define_id' => $ledgerDefine->id,
                    'content' => $content,
                    'content_attached' => $contentAttached,
                    'creator_id' => $userId,
                    'modifier_id' => $userId,
                    'status' => WorkflowStatus::NONE,
                    'version' => 1,
                ]);
            }

            // LedgerDiff 作成
            $ledgerDiff = LedgerDiff::create([
                'ledger_id' => $ledger->id,
                'content' => $ledger->content,
                'column_define' => $ledger->define->column_define,
                'ledger_define_id' => $ledger->ledger_define_id,
                'creator_id' => $ledger->creator_id,
                'modifier_id' => $userId,
                'status' => WorkflowStatus::NONE,
                'version' => $ledger->version,
                'completed_inspector_role_ids' => [],
                'completed_approver_role_ids' => [],
            ]);

            $ledger->update(['latest_diff_id' => $ledgerDiff->id]);

            return $ledger;
        });
    }

    /**
     * @return Builder[]|Collection
     */
    public function getLedgers(): Collection
    {
        return Ledger::query()->orderByDesc('created_at')->get();
    }

    public function getLedgerForApi(Ledger $ledger): Ledger
    {
        return $ledger->load([
            'define',
            'define.folder',
            'define.folder.ancestors',
            'define.tags',
            'creator:id,name',
            'modifier:id,name',
            'latestDiff',
        ]);
    }

    /**
     * 取り込みの実行中なら断る（#501 §2.8）。MCP と REST の更新の入口で共有する。
     *
     * @throws LedgerImportInProgressException
     */
    private function assertNoImportInProgress(Ledger $ledger): void
    {
        $run = app(LedgerImportActivityService::class)->activeRunFor((int) $ledger->ledger_define_id);
        if ($run !== null) {
            throw new LedgerImportInProgressException($run->id);
        }
    }

    /**
     * API の更新で版を照合する行を、DB から取り直して返す（#502 §2.3）。
     *
     * 呼び出し元が持つモデルは、リクエストの入口で読んだ写しのことがある。
     * getLedgerForApi() はリレーションを読むだけで属性を読み直さないため、
     * そのまま照合すると、呼び出し元の古い値と比べてしまう。
     * 版の照合の直前に DB の今の行を取り直す。
     *
     * クエリは行の取得 1 回と、getLedgerForApi() が読むリレーション 7 回
     * （define、define.folder、define.folder.ancestors、define.tags、creator、modifier、latestDiff）である。
     *
     * ledger_define_id は作成後に変わらない（定義の付け替えは行わない）ため、
     * 取り直した行で書き込み先のフォルダ権限を再評価しない。
     * 権限の判定は呼び出し元（REST のコントローラ、MCP のツール）が入口で済ませている。
     */
    private function reloadForApi(Ledger $ledger): Ledger
    {
        return $this->getLedgerForApi(Ledger::query()->findOrFail($ledger->getKey()));
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  int|null  $expectedLatestDiffId  読んだ時点の latest_diff_id（#502）。null は照合しない
     *
     * 期待値は入口で照合したあと、書き込み側の照合口（saveDirectly、WorkflowService::saveDraft、
     * saveEditedRecord）にもそのまま渡す。入口の照合から書き込みまでの窓を縮めるためである。
     *
     * @throws LedgerImportInProgressException CSV 取り込みの実行中
     * @throws LedgerEditConflictException 読んだ後に版が進んでいるとき（何も書かない）
     */
    public function updateLedgerForApi(User $user, Ledger $ledger, array $data, ?int $expectedLatestDiffId = null): Ledger
    {
        $this->assertNoImportInProgress($ledger);

        $ledger = $this->reloadForApi($ledger);

        LedgerEditConflictException::assertUnchanged($ledger, $expectedLatestDiffId);

        $contentPatch = (array) Arr::get($data, 'content_patch', []);
        $comment = Arr::get($data, 'comment');

        $this->validatePatchColumns($ledger, $contentPatch);

        $newContent = $this->applyContentPatch($ledger, $contentPatch);

        if ($ledger->define?->workflow_enabled) {
            $result = match ($ledger->status) {
                WorkflowStatus::PENDING_INSPECTION,
                WorkflowStatus::PENDING_APPROVAL => $this->workflowService->saveEditedRecord(
                    $ledger,
                    $newContent,
                    is_array($ledger->content_attached) ? $ledger->content_attached : [],
                    $user->id,
                    $comment,
                    $expectedLatestDiffId,
                ),
                default => $this->workflowService->saveDraft(
                    $ledger->id,
                    $ledger->ledger_define_id,
                    $newContent,
                    is_array($ledger->content_attached) ? $ledger->content_attached : [],
                    $user->id,
                    $expectedLatestDiffId,
                ),
            };

            return $this->getLedgerForApi($result['ledger']);
        }

        $updatedLedger = $this->saveDirectly(
            $ledger->id,
            $ledger->ledger_define_id,
            $newContent,
            is_array($ledger->content_attached) ? $ledger->content_attached : [],
            $user->id,
            $expectedLatestDiffId,
        );

        return $this->getLedgerForApi($updatedLedger);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  int|null  $expectedLatestDiffId  読んだ時点の latest_diff_id（#502）。null は照合しない
     * @return array{
     *     ledger: Ledger,
     *     content_patch: array<string|int, mixed>,
     *     comment: mixed,
     *     new_content: array<string|int, mixed>,
     *     changed_columns: array<int, array{column_id:int, column_name:string, before:mixed, after:mixed}>,
     *     previous_status: string|null,
     *     returns_to_draft_on_save: bool
     * }
     *
     * @throws LedgerImportInProgressException CSV 取り込みの実行中
     * @throws LedgerEditConflictException 読んだ後に版が進んでいるとき（何も書かない）
     */
    public function previewLedgerUpdateForApi(Ledger $ledger, array $data, ?int $expectedLatestDiffId = null): array
    {
        $this->assertNoImportInProgress($ledger);

        $ledger = $this->reloadForApi($ledger);

        LedgerEditConflictException::assertUnchanged($ledger, $expectedLatestDiffId);

        $contentPatch = (array) Arr::get($data, 'content_patch', []);
        $comment = Arr::get($data, 'comment');

        $this->validatePatchColumns($ledger, $contentPatch);

        $newContent = $this->applyContentPatch($ledger, $contentPatch);

        return [
            'ledger' => $ledger,
            'content_patch' => $contentPatch,
            'comment' => $comment,
            'new_content' => $newContent,
            'changed_columns' => $this->buildChangedColumns($ledger, $newContent),
            'previous_status' => $ledger->status?->value,
            'returns_to_draft_on_save' => in_array($ledger->status, [
                WorkflowStatus::PENDING_INSPECTION,
                WorkflowStatus::PENDING_APPROVAL,
            ], true),
        ];
    }

    /**
     * @return Builder[]|Collection
     */
    public function searchLedgers(string $keyword): Collection
    {
        //        return Ledger::freeword($keyword)->orderBy('created_at', 'DESC')->get();
        //        var_dump(DB::getQueryLog());
        return Ledger::search($keyword)->get()->sortByDesc('created_at')->values();
    }

    /**
     * @param  bool  $attachRecordRelations  true: 各 Ledger モデルに define/folder/tags/creator/modifier を
     *                                       eager load する（REST API の LedgerResource が前提とする既存互換動作）。
     *                                       false: eager load を行わない（MCP 用。meta は独立クエリで構築されるため
     *                                       レコード側にリレーションを持たせる必要がない）。
     */
    public function searchLedgersForApi(User $user, array $params, bool $attachRecordRelations = true)
    {
        \Log::channel('mcp')->info('[MCP Search Debug] === Start searchLedgersForApi ===');
        \Log::channel('mcp')->info('[MCP Search Debug] User ID: '.$user->id);
        \Log::channel('mcp')->info('[MCP Search Debug] Input params: '.json_encode($params, JSON_UNESCAPED_UNICODE));

        $searchContext = null;
        $searchTrace = $this->buildEmptySearchTrace();
        // 画面と同じく、view_ledgers とフォルダーの READ の両方を求める。
        $readableFolderIds = $this->userService->readableFolderIdsForLedgers($user);

        if (! empty($params['q'])) {
            $searchContext = $this->buildSynonymAwareSearchContext((string) $params['q']);
            $searchTrace = $searchContext->getTrace();
        }

        if (empty($readableFolderIds)) {
            return [
                'ledgers' => new Collection,
                'meta' => $this->buildMetaData(new Collection),
                'total' => 0,
                'search_trace' => $searchTrace,
            ];
        }

        $ledgerDefineIds = $this->normalizeIdList($params['ledger_define_id'] ?? null);
        $requestedFolderIds = $this->normalizeIdList($params['folder_id'] ?? null);
        $resolvedFolderIds = $this->resolveFolderHierarchyIds($requestedFolderIds, $readableFolderIds);

        // ▼▼▼ ここから追加 ▼▼▼
        // セマンティック検索の分岐
        if (($params['order_by'] ?? null) === 'semantic_score') {
            if (empty($params['q'])) {
                throw new \InvalidArgumentException(
                    'semantic_score sorting requires a search query (q parameter).'
                );
            }

            // 意味検索は絞り込みを受けない。黙って無視すると他人のレコードまで返すので、受けないと伝える（#656）。
            if (filter_var($params['mine'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                throw new \InvalidArgumentException('mine cannot be combined with semantic_score sorting.');
            }

            \Log::channel('mcp')->info('[MCP Search Debug] Semantic search triggered. Delegating to RagSearchService.');

            // RagSearchServiceを呼び出し、結果をAPI形式に整形して返す
            $ragResults = app(RagSearchService::class)->searchForApi(
                $user,
                [
                    'query' => $params['q'],
                    'limit' => $params['limit'] ?? 20,
                    'filters' => [
                        'ledger_define_id' => count($ledgerDefineIds) === 1 ? $ledgerDefineIds[0] : null,
                        'ledger_define_ids' => ! empty($ledgerDefineIds) ? $ledgerDefineIds : null,
                        'folder_id' => count($resolvedFolderIds) === 1 ? $resolvedFolderIds[0] : null,
                        'folder_ids' => ! empty($resolvedFolderIds) ? $resolvedFolderIds : null,
                        'readable_folder_ids' => $readableFolderIds,
                    ],
                ]
            );

            // RAG検索の結果からIDのリストを取得
            $ledgerIds = collect($ragResults)->pluck('ledger.id')->all();
            $total = count($ledgerIds);

            if ($total > 0) {
                // 取得したIDを元にEloquentモデルを取得し、元の順序を維持する
                $ledgers = Ledger::whereIn('id', $ledgerIds)
                    ->orderByRaw('FIELD(id, '.implode(',', $ledgerIds).')')
                    ->get();
            } else {
                $ledgers = new Collection;
            }

            // メタデータ構築
            $meta = $this->buildMetaData($ledgers);

            \Log::channel('mcp')->info('[MCP Search Debug] === End searchLedgersForApi (Semantic Search) ===');

            return [
                'ledgers' => $ledgers,
                'meta' => $meta,
                'total' => $total,
                'search_trace' => $searchTrace,
            ];
        }
        // ▲▲▲ ここまで追加 ▲▲▲

        \Log::channel('mcp')->info('[MCP Search Debug] Readable folder IDs: '.json_encode($readableFolderIds));

        // QueryBuilderが期待する形式にパラメータを変換
        $queryParams = [];
        if (isset($params['creator_id'])) {
            $queryParams['filter']['creator_id'] = $params['creator_id'];
        }
        // 「自分の」（#656）。作った人か直近で変えた人が、呼び出した本人のレコードだけに絞る。
        if (filter_var($params['mine'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $queryParams['filter']['mine'] = '1';
        }
        if (isset($params['ledger_define_id']) && $params['ledger_define_id'] !== '') {
            $queryParams['filter']['ledger_define_id'] = $params['ledger_define_id'];
        }
        if (isset($params['tags'])) {
            $queryParams['filter']['with_tags'] = $params['tags'];
        }
        if (isset($params['exclude_tags'])) {
            $queryParams['filter']['without_tags'] = $params['exclude_tags'];
        }
        if (isset($params['folder_id']) && $params['folder_id'] !== '') {
            $queryParams['filter']['folder_hierarchy'] = $params['folder_id'];
        }
        if (isset($params['q'])) {
            $queryParams['filter']['q'] = $params['q'];
        }
        if (isset($params['exclude_q'])) {
            $queryParams['filter']['exclude_q'] = $params['exclude_q'];
        }

        // 手動で created_from/created_to を created_between に変換
        if (! empty($params['created_from']) || ! empty($params['created_to'])) {
            $queryParams['filter']['created_between'] = ($params['created_from'] ?? '').','.($params['created_to'] ?? '');
        }

        // 手動で updated_from/updated_to を updated_between に変換
        if (! empty($params['updated_from']) || ! empty($params['updated_to'])) {
            $queryParams['filter']['updated_between'] = ($params['updated_from'] ?? '').','.($params['updated_to'] ?? '');
        }

        \Log::channel('mcp')->info('[MCP Search Debug] Transformed query params: '.json_encode($queryParams, JSON_UNESCAPED_UNICODE));

        // 一時的にリクエストを作成してQueryBuilderが使用できるように
        $request = new Request($queryParams);
        app()->instance('request', $request);

        // spatie/laravel-query-builder を使用してクエリを構築
        \Log::channel('mcp')->info('[MCP Search Debug] Building QueryBuilder...');
        $buildStartTime = microtime(true);

        $filters = [
            // 完全一致フィルタ
            AllowedFilter::exact('creator_id'),
            AllowedFilter::callback('mine', function ($query) use ($user) {
                $query->ownedBy((int) $user->id);
            }),
            AllowedFilter::callback('ledger_define_id', function ($query, $value) {
                $ids = $this->normalizeIdList($value);

                if (empty($ids)) {
                    $query->whereRaw('1 = 0');

                    return;
                }

                $query->whereIn('ledger_define_id', $ids);
            }),

            // スコープベースフィルタ
            AllowedFilter::scope('created_between'),
            AllowedFilter::scope('updated_between'),
            AllowedFilter::callback('with_tags', function ($query, $value) {
                \Log::channel('mcp')->info('[MCP Search Debug] Applying with_tags filter: '.json_encode($value));
                // カンマ区切り文字列または配列を処理
                $tagNames = is_string($value) ? array_filter(explode(',', $value)) : $value;
                if (! empty($tagNames)) {
                    $query->whereHas(
                        'define.tags',
                        function (Builder $q) use ($tagNames) {
                            $q->whereIn('name', $tagNames);
                        },
                        '=',
                        count($tagNames)
                    );
                }
            }),
            AllowedFilter::scope('without_tags'),
            AllowedFilter::callback('folder_hierarchy', function ($query, $value) use ($readableFolderIds) {
                $requestedFolderIds = $this->normalizeIdList($value);
                $folderIds = $this->resolveFolderHierarchyIds($requestedFolderIds, $readableFolderIds);

                if (empty($requestedFolderIds) && ! empty($value)) {
                    $query->whereRaw('1 = 0');

                    return;
                }

                if (empty($folderIds)) {
                    $query->whereRaw('1 = 0');

                    return;
                }

                $query->whereHas('define.folder', function (
                    Builder $folderQuery
                ) use ($folderIds) {
                    $folderQuery->whereIn('id', $folderIds);
                });
            }),

            // カスタムコールバックフィルタ
            AllowedFilter::callback('q', function ($query, $value) use ($searchContext) {
                $expandedValue = $searchContext !== null
                    ? (string) $searchContext
                    : $this->buildSynonymAwareSearchQuery((string) $value);
                \Log::channel('mcp')->info('[MCP Search Debug] Applying full-text search filter with keyword: '.$value);
                if ($expandedValue !== (string) $value) {
                    \Log::channel('mcp')->info('[MCP Search Debug] Expanded synonym-aware search keyword: '.$expandedValue);
                }
                $searchStartTime = microtime(true);
                $query->search($expandedValue);
                $searchTime = microtime(true) - $searchStartTime;
                \Log::channel('mcp')->info('[MCP Search Debug] Search scope applied in: '.round($searchTime * 1000, 2).'ms');
            }),
            AllowedFilter::callback('exclude_q', function ($query, $value) {
                \Log::channel('mcp')->info('[MCP Search Debug] Applying exclude_q filter: '.$value);
                // 除外キーワードを含まない結果のみを返す。
                // MATCH の組み立ては MroongaQuery に集約する（#479 計画 §2.4）。
                $terms = MroongaQuery::splitTerms((string) $value);
                MroongaQuery::whereNoTerm($query, $terms, Ledger::FULLTEXT_INDEX_COLUMNS);
            }),
        ];
        $sorts = self::SEARCH_SORT_FIELDS;

        $query = QueryBuilder::for(Ledger::class)
            ->allowedFilters(...$filters)
            ->allowedSorts(...$sorts)
            ->whereHas('define.folder', function (Builder $q) use ($readableFolderIds) {
                $q->whereIn('id', $readableFolderIds);
            });

        // ソート処理を適用
        $orderBy = $params['order_by'] ?? 'composite_score';
        $orderDirection = $params['order_direction'] ?? 'desc';

        \Log::channel('mcp')->info('[MCP Search Debug] Applying sort: order_by='.$orderBy.', order_direction='.$orderDirection);

        if ($orderBy === 'composite_score' || $orderBy === 'activity_score') {
            // スコアカラムの場合、NULL（0）を最後にソート
            $query->orderByRaw("{$orderBy} = 0")
                ->orderBy($orderBy, $orderDirection);
        } else {
            $query->orderBy($orderBy, $orderDirection);
        }

        // 同点の場合の第2ソートキー
        if ($orderBy === 'updated_at') {
            // ETL watermark方式: 同一時刻のレコードが境界で取りこぼされないよう、ID を第2ソートキーにする
            $query->orderBy('id', $orderDirection);
        } elseif ($orderBy !== 'created_at') {
            $query->orderBy('created_at', 'desc');
        }

        $buildTime = microtime(true) - $buildStartTime;
        \Log::channel('mcp')->info('[MCP Search Debug] QueryBuilder built in: '.round($buildTime * 1000, 2).'ms');

        // パフォーマンス最適化: countクエリを分離
        \Log::channel('mcp')->info('[MCP Search Debug] Executing count query...');
        $countStartTime = microtime(true);
        $countQuery = clone $query;
        $total = $countQuery->count();
        $countTime = microtime(true) - $countStartTime;
        \Log::channel('mcp')->info('[MCP Search Debug] Count query result: '.$total.' (took '.round($countTime * 1000, 2).'ms)');

        // mode=count: メインクエリ・eager load・meta 構築を全てスキップして件数のみ返す
        // （詳細: 内部の設計メモ §2.3）
        if (($params['mode'] ?? 'search') === 'count') {
            \Log::channel('mcp')->info('[MCP Search Debug] === End searchLedgersForApi (Count mode) ===');

            return [
                'ledgers' => new Collection,
                'meta' => [
                    'ledger_defines' => collect(),
                    'folders' => collect(),
                    'users' => collect(),
                ],
                'total' => $total,
                'search_trace' => $searchTrace,
            ];
        }

        // ページネーション
        $limit = $params['limit'] ?? 10;
        $offset = $params['offset'] ?? 0;
        \Log::channel('mcp')->info('[MCP Search Debug] Applying pagination: limit='.$limit.', offset='.$offset);

        // 結果取得
        \Log::channel('mcp')->info('[MCP Search Debug] Executing main query...');
        $mainQueryStartTime = microtime(true);
        $ledgers = $query->offset($offset)->limit($limit)->get();
        $mainQueryTime = microtime(true) - $mainQueryStartTime;
        $mainQuerySummary = '[MCP Search Debug] Main query result: '
            .$ledgers->count()
            .' items (took '
            .round($mainQueryTime * 1000, 2)
            .'ms)';
        \Log::channel('mcp')->info($mainQuerySummary);

        // Eager Loading を追加（N+1問題回避、REST API の LedgerResource が前提とする既存互換動作）
        // MCP からは attachRecordRelations=false で呼び出し、レコードへのリレーション付与を行わない
        // （meta は独立クエリで構築されるため不要。詳細は
        //   内部の設計メモ §2.1）
        if ($attachRecordRelations) {
            \Log::channel('mcp')->info('[MCP Search Debug] Loading relationships...');
            $eagerLoadStartTime = microtime(true);
            $ledgers->load([
                'define',
                'define.folder',
                'define.folder.ancestors',
                'define.tags',
                'creator:id,name',
                'modifier:id,name',
            ]);
            $eagerLoadTime = microtime(true) - $eagerLoadStartTime;
            \Log::channel('mcp')->info('[MCP Search Debug] Relationships loaded in: '.round($eagerLoadTime * 1000, 2).'ms');
        }

        // メタデータを構築
        \Log::channel('mcp')->info('[MCP Search Debug] Building metadata...');
        $metaStartTime = microtime(true);
        $meta = $this->buildMetaData($ledgers);
        $metaTime = microtime(true) - $metaStartTime;
        \Log::channel('mcp')->info('[MCP Search Debug] Metadata built in: '.round($metaTime * 1000, 2).'ms');

        \Log::channel('mcp')->info('[MCP Search Debug] === End searchLedgersForApi (Success) ===');

        return [
            'ledgers' => $ledgers,
            'meta' => $meta,
            'total' => $total,
            'search_trace' => $searchTrace,
        ];
    }

    private function buildSynonymAwareSearchQuery(string $search): string
    {
        return (string) $this->buildSynonymAwareSearchContext($search);
    }

    private function buildSynonymAwareSearchContext(string $search): SearchContext
    {
        $searchContext = new SearchContext(app(SynonymService::class));
        $searchContext->setSearch(trim($search));

        return $searchContext;
    }

    /**
     * @return array<int, int>
     */
    private function normalizeIdList(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        $items = is_array($value)
            ? $value
            : preg_split('/[\s,]+/u', trim((string) $value), -1, PREG_SPLIT_NO_EMPTY);

        return collect($items ?? [])
            ->flatten()
            ->map(function ($item): ?int {
                if (is_int($item)) {
                    return $item > 0 ? $item : null;
                }

                $item = trim((string) $item);
                if ($item === '' || ! is_numeric($item)) {
                    return null;
                }

                $id = (int) $item;

                return $id > 0 ? $id : null;
            })
            ->filter(fn (?int $id): bool => $id !== null)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  array<int, int>  $requestedFolderIds
     * @param  array<int, int>  $readableFolderIds
     * @return array<int, int>
     */
    private function resolveFolderHierarchyIds(array $requestedFolderIds, array $readableFolderIds): array
    {
        $requestedFolderIds = collect($requestedFolderIds)
            ->map(fn ($folderId): int => (int) $folderId)
            ->filter(fn (int $folderId): bool => $folderId > 0)
            ->unique()
            ->values()
            ->all();

        if (empty($requestedFolderIds)) {
            return [];
        }

        $readableFolderIdLookup = collect($readableFolderIds)
            ->map(fn ($folderId): int => (int) $folderId)
            ->filter(fn (int $folderId): bool => $folderId > 0)
            ->unique()
            ->flip();

        return collect($requestedFolderIds)
            ->flatMap(function (int $folderId) {
                return Folder::descendantsAndSelf($folderId)->pluck('id')->all();
            })
            ->map(fn ($folderId): int => (int) $folderId)
            ->filter(fn (int $folderId): bool => $folderId > 0)
            ->unique()
            ->filter(fn (int $folderId): bool => $readableFolderIdLookup->has($folderId))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function buildEmptySearchTrace(): array
    {
        return [
            'original_q' => '',
            'normalized_q' => '',
            'keywords' => [],
            'tags' => [],
            'selected_terms' => [],
            'excluded_terms' => [],
        ];
    }

    public function createLedger(array $data): Ledger
    {
        $ledgerDefine = LedgerDefine::findOrFail($data['ledger_define_id']);

        $this->assertCanCreateLedger($ledgerDefine);
        $this->assertKnownColumnIds($ledgerDefine, (array) ($data['content'] ?? []), 'content');
        app(ChoiceValueValidator::class)->validate($ledgerDefine, (array) ($data['content'] ?? []));

        // 画面は開いたときに次の番号を初期値へ入れる。API と MCP には開く手順が無いので、空の採番列をここで埋める。
        $data['content'] = $ledgerDefine->densifyContent(
            $this->fillEmptyAutoNumbers($ledgerDefine, (array) ($data['content'] ?? []))
        );

        return DB::transaction(function () use ($data, $ledgerDefine) {
            $ledger = Ledger::create([
                'ledger_define_id' => $ledgerDefine->id,
                'content' => $data['content'],
                'creator_id' => Auth::id(),
                'modifier_id' => Auth::id(),
            ]);

            if (! empty($data['tags'])) {
                foreach ($data['tags'] as $tagName) {
                    Tag::firstOrCreate([
                        'name' => $tagName,
                        'source' => TagSource::User->value,   // 同名の分類（システムのタグ）に当てない（IMP-06c）
                        'ledger_define_id' => $ledgerDefine->id,
                        'folder_id' => $ledgerDefine->folder_id,
                        'creator_id' => Auth::id(), // creator_id を追加
                        'modifier_id' => Auth::id(), // modifier_id も追加
                    ]);
                }
            }

            return $ledger->load('define');
        });
    }

    /**
     * 空の auto_number 列に次の番号を入れる。値が渡されている列は変えない（振り直さない）。
     *
     * @param  array<int|string, mixed>  $content
     * @return array<int|string, mixed>
     */
    private function fillEmptyAutoNumbers(LedgerDefine $ledgerDefine, array $content): array
    {
        foreach ($ledgerDefine->column_define ?? [] as $column) {
            if ($column->type !== 'auto_number') {
                continue;
            }
            $current = $content[$column->id] ?? null;
            if ($current === null || $current === '') {
                $content[$column->id] = app(NumberingService::class)->getNextNumber($column, (int) $ledgerDefine->id);
            }
        }

        return $content;
    }

    /**
     * 操作者がこの台帳定義で台帳を作成できることを検証する。
     *
     * 判定は画面と同じ `LedgerDefinePolicy::ledgerCreate()` に任せる。
     * `create_ledgers` と、定義のフォルダの WRITE の両方を求める。
     *
     * API と MCP の入口は `folder_id` に対して認可するが、台帳とタグが実際に属するのは
     * `ledger_define_id` の定義のフォルダであり、両者は独立している。この検証が無いと、
     * 書き込み権限の無いフォルダの定義を指定して台帳とタグを作成できてしまう（Issue #467）。
     *
     * テナント境界は呼び出し元のトランスポートが作る（HTTP はミドルウェア、
     * stdio MCP は `MCP_TENANT`）。ここで強制するのは作成の権限である。
     *
     * @throws AuthorizationException 操作者がいない、または作成の権限が無い場合
     */
    private function assertCanCreateLedger(LedgerDefine $ledgerDefine): void
    {
        $user = Auth::user();

        if (! $user instanceof User || Gate::forUser($user)->denies('ledgerCreate', $ledgerDefine)) {
            throw new AuthorizationException(__('ledger.error.permission_denied'));
        }
    }

    /**
     * 台帳に無い列 ID を 422 で拒む。作成の `content` と更新の `content_patch` が共有する。
     * 並べ直し（densifyContent）より前に呼び、未知の巨大な ID で大きな配列を作らせない（#595）。
     *
     * @param  array<string|int, mixed>  $values  列 ID をキーにした値
     *
     * @throws ValidationException
     */
    private function assertKnownColumnIds(LedgerDefine $ledgerDefine, array $values, string $field): void
    {
        $allowedColumnIds = collect($ledgerDefine->column_define ?? [])
            ->map(fn ($column) => (string) $column->id)
            ->values();

        $invalidColumnIds = collect(array_keys($values))
            ->map(fn ($columnId) => (string) $columnId)
            ->reject(fn (string $columnId) => $allowedColumnIds->contains($columnId))
            ->values();

        if ($invalidColumnIds->isNotEmpty()) {
            throw ValidationException::withMessages([
                $field => [
                    'Unknown column definition id(s): '.$invalidColumnIds->implode(', '),
                ],
            ]);
        }
    }

    /**
     * @param  array<string|int, mixed>  $contentPatch
     */
    private function validatePatchColumns(Ledger $ledger, array $contentPatch): void
    {
        $this->assertKnownColumnIds($ledger->define, $contentPatch, 'content_patch');

        // 選択とチェックボックスの列は、選択肢にある値だけを受ける。記録が今持っている値は、廃止した選択肢でも保てる（#566）
        app(ChoiceValueValidator::class)->validate($ledger->define, $contentPatch, is_array($ledger->content) ? $ledger->content : []);
    }

    /**
     * @param  array<string|int, mixed>  $contentPatch
     * @return array<string|int, mixed>
     */
    private function applyContentPatch(Ledger $ledger, array $contentPatch): array
    {
        $currentContent = is_array($ledger->content) ? $ledger->content : [];

        foreach ($contentPatch as $columnId => $value) {
            $currentContent[$columnId] = $value;
        }

        return $currentContent;
    }

    /**
     * @return array<int, array{column_id:int, column_name:string, before:mixed, after:mixed}>
     */
    private function buildChangedColumns(Ledger $ledger, array $newContent): array
    {
        $currentContent = $ledger->content;
        $columnDefinitions = collect($ledger->define->column_define ?? [])->keyBy(
            fn ($column) => (string) $column->id
        );

        return collect($newContent)
            ->map(function ($afterValue, $columnId) use ($currentContent, $columnDefinitions) {
                $beforeValue = $currentContent[$columnId] ?? null;

                if ($beforeValue === $afterValue) {
                    return null;
                }

                $column = $columnDefinitions->get((string) $columnId);

                return [
                    'column_id' => (int) $columnId,
                    'column_name' => $column?->name ?? 'unknown_column_'.$columnId,
                    'before' => $beforeValue,
                    'after' => $afterValue,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * $ledgers に define/folder/tags/creator/modifier が eager load されているかどうかに関わらず、
     * 結果セットに含まれる distinct な ID から独立クエリでメタデータ辞書を構築する。
     * これにより $ledgers 個々のレコードにリレーションを積む必要がなくなる
     * （詳細: 内部の設計メモ §2.1）。
     */
    private function buildMetaData(Collection $ledgers): array
    {
        $ledgerDefineIds = $ledgers->pluck('ledger_define_id')->filter()->unique()->values();
        $userIds = $ledgers->pluck('creator_id')
            ->merge($ledgers->pluck('modifier_id'))
            ->filter()
            ->unique()
            ->values();

        $ledgerDefines = LedgerDefine::query()
            ->with(['folder.ancestors', 'tags'])
            ->whereIn('id', $ledgerDefineIds)
            ->get();

        $folders = collect();
        $ledgerDefines->each(function ($define) use (&$folders) {
            if ($define->folder) {
                $folders->push($define->folder);
                $folders = $folders->merge($define->folder->ancestors);
            }
        });
        $uniqueFolders = $folders->unique('id');

        $uniqueFolders->each(function ($folder) {
            $path = $folder->ancestors->reverse()->pluck('name')->push($folder->name)->implode('/');
            $folder->setAttribute('path', '/'.$path);
        });

        $users = User::query()
            ->select('id', 'name')
            ->whereIn('id', $userIds)
            ->get()
            ->keyBy('id');

        return [
            'ledger_defines' => $ledgerDefines->keyBy('id'),
            'folders' => $uniqueFolders->keyBy('id'),
            'users' => $users,
        ];
    }
}
