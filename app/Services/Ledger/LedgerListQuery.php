<?php

namespace App\Services\Ledger;

use App\Enums\FolderPermissionType;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Services\Search\SearchScopeCandidateService;
use App\Services\Search\SearchScopeQuery;
use App\Services\UserService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * 台帳リストの「どの記録を、どの順で引くか」を 1 か所に集める（#511）。
 *
 * 旧一覧（App\Livewire\Ledger\RecordsTable）と新一覧（App\Livewire\Ledger\V2）が、
 * 同じ範囲を別々の経路で引かないための共有点である。
 * 列フィルタ、検索語、ステータスの絞り込みは Ledger::listFilters() に任せる。
 * これは CSV 出力（LedgerExport）と共通のスコープである（#485）。
 *
 * 権限の絞り込みは、台帳定義 ID を作る段（$scopeDefineIds を作る
 * SearchScopeCandidateService など）で済んでいる前提とする。ここでは広げない。
 */
class LedgerListQuery
{
    /** 一覧で読む Ledger の列。content は重いが、表示に要る。 */
    public const SELECT_COLUMNS = [
        'id',
        'ledger_define_id',
        'content',
        'content_attached',
        'updated_at',
        'status',
        'latest_diff_id',
        // 行の展開の本文の遅延取得（#553 S1）が、入れ物（data-ll-record-version）に版を焼き込み、
        // 一覧の再描画で版が替わったら本文を取り直すために使う。
        'version',
        'composite_score',
        'default_sort_value',
    ];

    /** 対象の台帳定義 ID の求め方。ログと計測の分類に使う。 */
    public const MODE_GLOBAL = 'global';

    public const MODE_SELECTED = 'selected';

    public const MODE_UNSCOPED = 'unscoped';

    /**
     * 検索文字列の `#` トークンを、対象となる台帳定義 ID の集合へ解決する（ADD-20b / Issue #360）。
     *
     * 解決は SearchScopeCandidateService に集約する。フォルダ名、台帳定義名、タグ名の 3 種に当てる。
     * フォルダ権限は課さない。ここで得るのは「検索対象の台帳定義をさらに狭める集合」であり、
     * 権限を広げることはない。課すと、フォルダ権限を経由せずに参照している利用者の結果が 0 件になる。
     * レコード自体の参照制御は一覧側の既存のスコープが担う。候補の提示では逆に権限で絞る。
     *
     * @param  mixed  $user  認証済みの利用者。null なら範囲の指定なしとして扱う
     * @return array<int, int>|null 検索範囲の指定が無ければ null（制約なし）。空配列は該当 0 件
     */
    public function resolveScopeDefineIds(mixed $user, string $search, bool $partialMatch): ?array
    {
        if (! $user) {
            return null;
        }

        return app(SearchScopeCandidateService::class)->resolveDefineIdsForQuery(
            $user,
            SearchScopeQuery::parse($search),
            respectFolderPermissions: false,
            partialMatch: $partialMatch,
        );
    }

    /**
     * 利用者がレコードを読める台帳定義の ID（LedgerDefinePolicy::ledgerView と同じ判定を、まとめて行う）。
     * 台帳を選ばずに開く「自分の」（#656）と、マイポータルの件数（#662）が、同じ範囲を使う。
     *
     * @return array<int, int>
     */
    public function readableDefineIds(User $user): array
    {
        $users = app(UserService::class);
        if (! $users->hasPermission($user, 'view_ledgers')) {
            return [];
        }
        $folders = Folder::query()->get(['id', 'tenant_id', '_lft', '_rgt'])->toBase();

        return LedgerDefine::query()
            ->whereIn('folder_id', $users->folderIdsWithPermission($user, $folders, FolderPermissionType::READ))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * 検索の対象になる台帳定義 ID と、その求め方を返す。
     *
     * @param  array<int, int|string>  $selectedLedgerDefineIds  ツリーで選んだ台帳定義
     * @param  bool  $isGlobalSearch  フォルダも台帳定義も選ばずに、検索語か「自分の」で全体から探す
     * @param  array<int, int>|null  $scopeDefineIds  検索範囲（#タグなど）から解決した ID。
     *                                                null は範囲の指定なし。空配列は該当 0 件で、意味が違う
     * @return array{ids: array<int, int>, mode: string}
     */
    public function resolveTargetDefineIds(array $selectedLedgerDefineIds, bool $isGlobalSearch, ?array $scopeDefineIds): array
    {
        if ($isGlobalSearch) {
            $mode = self::MODE_GLOBAL;
            $query = LedgerDefine::query();
        } else {
            $mode = ! empty($selectedLedgerDefineIds) ? self::MODE_SELECTED : self::MODE_UNSCOPED;
            $query = LedgerDefine::whereIn('id', $selectedLedgerDefineIds);
        }

        if ($scopeDefineIds !== null) {
            $query->whereIn('id', $scopeDefineIds);
        }

        return ['ids' => $query->pluck('id')->toArray(), 'mode' => $mode];
    }

    /**
     * 通常検索の記録クエリ（絞り込みと並び順まで）を返す。
     *
     * @param  array<int, int>  $defineIds  resolveTargetDefineIds() の ids
     * @param  array<int|string, string>  $filter  列 ID をキーにした列フィルタ
     * @param  string  $orderBy  default / composite_score / 列名
     * @param  array<int, int>|null  $defineOrder  台帳定義の並び（新一覧の流れ、#514）。null なら台帳定義 ID の昇順
     * @param  array{0: Carbon, 1: Carbon}|null  $createdRange  作成日の範囲。null なら絞らない
     * @param  int|null  $ownerId  「自分の」の利用者 ID。null なら絞らない
     */
    public function recordsQuery(
        array $defineIds,
        SearchContext $searchContext,
        array $filter,
        string $status,
        string $orderBy,
        bool $orderAsc,
        ?array $defineOrder = null,
        ?array $createdRange = null,
        ?int $ownerId = null,
    ): Builder {
        $defineOrder = array_values(array_map('intval', $defineOrder ?? []));

        return Ledger::whereIn('ledger_define_id', $defineIds)
            // 台帳とテナントを条件にした問い合わせは、テナントの索引を選んで全件をなめる。台帳の索引を指名する（#516）。
            ->when($this->isPlainScope($searchContext, $filter), fn ($query) => $query->fromIndex(
                // 台帳が 1 つなら、並びの列を持つ索引を指名する（索引の端から、必要な件数だけ読める）。
                count($defineIds) === 1 ? $this->indexFor($orderBy) : Ledger::INDEX_DEFINE_SORT
            ))
            ->select(self::SELECT_COLUMNS)
            // CSV 出力（LedgerExport）と同じスコープで絞る（#485）。
            ->listFilters($searchContext, $filter, $status, $createdRange, $ownerId)
            ->when(
                $defineOrder !== [],
                // 並びに無い台帳定義（FIELD が 0 を返す）は後ろへ回す。
                fn ($query) => $query
                    ->orderByRaw('FIELD(ledger_define_id, '.implode(',', array_fill(0, count($defineOrder), '?')).') = 0', $defineOrder)
                    ->orderByRaw('FIELD(ledger_define_id, '.implode(',', array_fill(0, count($defineOrder), '?')).')', $defineOrder),
            )
            ->orderBy('ledger_define_id', 'asc')
            ->when($orderBy === 'default', function ($query) use ($orderAsc) {
                // 非正規化した default_sort_value で高速に並べる
                return $query->orderBy('default_sort_value', $orderAsc ? 'asc' : 'desc');
            })
            ->when($orderBy === 'composite_score', function ($query) use ($orderAsc, $defineIds, $searchContext, $filter) {
                // スコアは 0 以上なので、台帳が 1 つで検索語も無ければ、`composite_score = 0` を付けない。
                // 付けると索引の並びで読めず、台帳の全件を並べ替える（記録 10 万件で数秒）。
                if (count($defineIds) === 1 && $this->isPlainScope($searchContext, $filter)) {
                    return $query->orderBy('composite_score', $orderAsc ? 'asc' : 'desc');
                }

                return $query->orderByRaw('composite_score = 0, composite_score '.($orderAsc ? 'ASC' : 'DESC'));
            }, function ($query) use ($orderBy, $orderAsc) {
                if ($orderBy !== 'default') {
                    return $query->orderBy($orderBy, $orderAsc ? 'asc' : 'desc');
                }
            });
    }

    /**
     * 検索語も列フィルタも無い（全文検索の MATCH を使わない）範囲か。
     * 索引を指名してよいのは、この範囲だけである。MATCH と併せると全文索引が使えず、エラーになる。
     *
     * @param  array<int|string, string>  $filter  列 ID をキーにした列フィルタ
     */
    public function isPlainScope(SearchContext $searchContext, array $filter): bool
    {
        if (! empty($searchContext->keywords)) {
            return false;
        }
        foreach ($filter as $value) {
            if (trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * 台帳が 1 つのときの、並びの列に合う索引（#516）。
     */
    private function indexFor(string $orderBy): string
    {
        return match ($orderBy) {
            'composite_score' => Ledger::INDEX_DEFINE_SCORE,
            'created_at' => Ledger::INDEX_DEFINE_CREATED,
            'updated_at' => Ledger::INDEX_DEFINE_UPDATED,
            default => Ledger::INDEX_DEFINE_SORT,
        };
    }
}
