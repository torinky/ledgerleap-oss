<?php

namespace App\Services\Search;

use App\Enums\FolderPermissionType;
use App\Enums\SearchScopeKind;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\Tag;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\UserService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * 検索範囲（フォルダ名・台帳定義名・タグ名）の候補を作る唯一の経路（ADD-20b / Issue #360）。
 *
 * 設計 `内部の設計メモ` §7 が
 * 「候補生成は 1 経路にまとめる」と定めている。件数カードの候補、ツリーの索引（ADD-20c）、
 * MCP の lookup ツールは、いずれも本サービスを通す。経路が割れると、片方に権限の絞り込みを
 * 入れて他方に入れ忘れる形になる（Issue #348 の `ActivityHistoryDisplay` と同じ失敗）。
 *
 * 強制点は本サービスであり、境界は「権限外の候補を出さないこと」
 * （`docs/function/PersonaUseCaseScenario.md` §2.5 管理者シナリオ）。
 * 候補を作るメソッドはすべて `WritableFolderRepository::getReadableFolderIds()` を通る。
 * 例外は、作成に使える台帳定義を返す {@see creatableFolderIds()} だけである（#477）。
 */
class SearchScopeCandidateService
{
    /**
     * 1 グループあたりに出す候補の既定数（設計 §3）。
     *
     * Baymard が各ファセット上位 4〜6 件を推奨し、PatternFly の `numChips` 既定が 3。
     * 日本語のフォルダ名と台帳定義名は英語のファセット値より長いため、範囲の上限側の 5 を採る。
     */
    public const DEFAULT_PER_GROUP = 5;

    public function __construct(
        private readonly WritableFolderRepository $folderRepository,
        private readonly UserService $userService,
    ) {}

    /**
     * 入力語に一致する検索範囲の候補を、種類ごとにまとめて返す。
     *
     * `#` の有無で挙動を変えない（設計 §1、W-1）。
     * 素の語でも候補を出すのは、記号を知らない利用者をこの機能へ到達させるためである。
     * `#` を付けた語でも候補を出すのは、`#月次` が 22 件に一致するような場面で、
     * そこからさらに 1 件へ絞る手段を残すためである。`#` は候補提示の条件ではない。
     *
     * @param  string|array<int, string>  $terms  探索語。複数渡すと和集合になる
     * @param  array<int, string>  $exclude  既に条件へ入っている語。候補から落とす
     * @return array<int, array{kind: SearchScopeKind, items: array<int, SearchScopeCandidate>, overflow: int, total: int}>
     */
    public function candidateGroups(
        User $user,
        string|array $terms,
        int $perGroup = self::DEFAULT_PER_GROUP,
        array $exclude = [],
    ): array {
        $terms = array_values(array_filter(
            array_map(fn (string $term) => $this->normalize($term), (array) $terms),
            fn (string $term) => $term !== ''
        ));

        if ($terms === []) {
            return [];
        }

        $excluded = array_map(fn (string $label) => mb_strtolower($this->normalize($label)), $exclude);
        $groups = [];

        foreach (SearchScopeKind::ordered() as $kind) {
            /** @var Collection<string, SearchScopeCandidate> $matches */
            $matches = collect();

            foreach ($terms as $term) {
                foreach ($this->matchesFor($user, $kind, $term) as $candidate) {
                    // 候補は名前で 1 件にまとめる。トークンは文字列であってオブジェクトを
                    // 指さないため（設計 §1）、同名のチップを 2 つ出しても押した結果は同じで、
                    // 見た目が重複するだけになる。実データにフォルダ「日報」が 2 件ある。
                    $key = mb_strtolower($this->normalize($candidate->label));
                    $existing = $matches->get($key);

                    if (! $existing || $candidate->matchType < $existing->matchType) {
                        $matches->put($key, $candidate);
                    }
                }
            }

            // 既に条件へ入っている語は候補から落とす。押しても何も変わらないため。
            $matches = $matches->reject(
                fn (SearchScopeCandidate $c) => in_array(mb_strtolower($this->normalize($c->label)), $excluded, true)
            );

            if ($matches->isEmpty()) {
                continue;
            }

            $sorted = $matches
                ->sort(fn (SearchScopeCandidate $a, SearchScopeCandidate $b) => $a->sortKey() <=> $b->sortKey())
                ->values();

            $groups[] = [
                'kind' => $kind,
                'items' => $sorted->take($perGroup)->all(),
                'overflow' => max(0, $sorted->count() - $perGroup),
                'total' => $sorted->count(),
            ];
        }

        return $groups;
    }

    /**
     * ヒットしたレコードが属するタグ・フォルダ・台帳定義を数える（結果集合のファセット）。
     *
     * ファセット検索の定石として、件数は**現在の結果集合に対して**数える。
     * `内部の設計メモ` §2 が引く
     * Search Patterns（A List Apart）が、ファセットの件数は「どのファセットへ drill into するかを
     * 判断する材料」だとしている。
     *
     * これにより タグ ▸ フォルダ ▸ 台帳定義 ▸ レコード が同じ母集団を数える漏斗になる。
     * 名前の一致数を混ぜると、本文にしか無い語で `0 ▸ 0 ▸ 0 ▸ 24` のような読めない並びになる
     * （2026-08-04 の実機レビューで検出。設計 W-4 の再発）。
     *
     * @param  array<int, int>  $matchedDefineIds  ヒットしたレコードを持つ台帳定義の ID
     * @return array<string, array{total: int, items: array<int, array{id: int, label: string}>, overflow: int}>
     */
    public function facetsForDefineIds(array $matchedDefineIds, int $perGroup = self::DEFAULT_PER_GROUP): array
    {
        $matchedDefineIds = array_values(array_unique(array_map('intval', $matchedDefineIds)));

        if ($matchedDefineIds === []) {
            return $this->emptyFacets();
        }

        $defines = LedgerDefine::query()
            ->whereIn('id', $matchedDefineIds)
            ->with(['folder:id,title,parent_id', 'tags:id,name,ledger_define_id'])
            ->get(['id', 'title', 'folder_id']);

        $rows = [
            SearchScopeKind::Tag->value => $defines
                ->flatMap(fn (LedgerDefine $d) => $d->tags->map(fn (Tag $t) => [(int) $t->id, (string) $t->name])),
            SearchScopeKind::Folder->value => $defines
                ->map(fn (LedgerDefine $d) => $d->folder
                    ? [(int) $d->folder->id, $this->displayLabelFor($d->folder)]
                    : null)
                ->filter(),
            SearchScopeKind::LedgerDefine->value => $defines
                ->map(fn (LedgerDefine $d) => [(int) $d->id, (string) $d->title]),
        ];

        $facets = [];

        foreach (SearchScopeKind::ordered() as $kind) {
            // 同名は 1 件にまとめる。トークンは文字列であってオブジェクトを指さない（設計 §1）。
            $unique = collect($rows[$kind->value] ?? [])
                ->filter(fn ($row) => is_array($row) && trim((string) $row[1]) !== '')
                ->keyBy(fn (array $row) => mb_strtolower($this->normalize($row[1])))
                ->sortBy(fn (array $row) => [mb_strlen($row[1]), $row[1]])
                ->values();

            $facets[$kind->value] = [
                'total' => $unique->count(),
                'overflow' => max(0, $unique->count() - $perGroup),
                'items' => $unique->take($perGroup)
                    ->map(fn (array $row) => ['id' => $row[0], 'label' => $row[1]])
                    ->all(),
            ];
        }

        return $facets;
    }

    /**
     * @return array<string, array{total: int, items: array<int, array{id: int, label: string}>, overflow: int}>
     */
    public function emptyFacets(): array
    {
        $facets = [];

        foreach (SearchScopeKind::ordered() as $kind) {
            $facets[$kind->value] = ['total' => 0, 'overflow' => 0, 'items' => []];
        }

        return $facets;
    }

    /**
     * 全種類を通した一致の総数。件数カードを折りたたむかの判定に使う（設計 §3「総数が多いとき」）。
     *
     * @param  string|array<int, string>  $terms
     * @param  array<int, string>  $exclude
     */
    public function totalMatchCount(User $user, string|array $terms, array $exclude = []): int
    {
        return array_sum(array_column(
            $this->candidateGroups($user, $terms, PHP_INT_MAX, $exclude),
            'total'
        ));
    }

    /**
     * 1 つの検索範囲トークンを、対象となる台帳定義 ID の集合へ解決する。
     *
     * 3 種を区別せずに当て、いずれかに一致した台帳定義をすべて含める（設計 §1）。
     * トークンは文字列であってオブジェクトを指さないため、同じ語がフォルダ名にもタグ名にも
     * 一致すれば両方が入る。
     *
     * `$partialMatch` が false（既定）のとき、名前がぴったり一致するものだけを採る
     * （Issue #419）。`#urgent` が `Urgentcase` フォルダに当たっていたのを止めるためである。
     * SQL の `LIKE` は粗い絞りとして残す。完全一致の集合は部分一致の集合の部分集合であり、
     * 索引の使われ方も変わらない。
     *
     * @return array<int, int> 台帳定義 ID
     */
    public function resolveDefineIds(
        User $user,
        string $token,
        bool $respectFolderPermissions = true,
        bool $partialMatch = false,
    ): array {
        $token = $this->normalize($token);

        if ($token === '') {
            return [];
        }

        $readableFolderIds = $respectFolderPermissions
            ? $this->readableFolderIds($user)
            : Folder::query()->pluck('id')->map(fn ($id) => (int) $id)->all();

        $defineIds = [];

        // フォルダ名の一致 → その部分木にある台帳定義
        $folderIds = $this->matchingFolderIds($user, $token, $respectFolderPermissions, $partialMatch);

        if ($folderIds !== []) {
            $subtreeIds = $this->withDescendants($user, $folderIds, $respectFolderPermissions);

            $defineIds[] = LedgerDefine::query()
                ->whereIn('folder_id', $subtreeIds)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        // 台帳定義名の一致
        $defineIds[] = $this->ledgerDefineQuery($readableFolderIds)
            ->where('title', 'like', '%'.$this->escapeLike($token).'%')
            ->get(['id', 'title'])
            ->filter(fn (LedgerDefine $define) => $partialMatch
                || $this->matchesExactly((string) $define->title, $token))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        // タグ名の一致 → そのタグを持つ台帳定義
        $defineIds[] = $this->ledgerDefineQuery($readableFolderIds)
            ->whereHas('tags', fn (Builder $query) => $query->where('name', 'like', '%'.$this->escapeLike($token).'%'))
            ->when(! $partialMatch, fn (Builder $query) => $query->with('tags:id,name,ledger_define_id'))
            ->get(['id'])
            ->filter(fn (LedgerDefine $define) => $partialMatch || $define->tags->contains(
                fn (Tag $tag) => $this->matchesExactly((string) $tag->name, $token)
            ))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_values(array_unique(array_merge(...$defineIds)));
    }

    /**
     * 解釈済みの検索文字列を、対象となる台帳定義 ID の集合へ解決する（設計 §4）。
     *
     * グループ内は OR（和集合）、グループ間は AND（積集合）、`-` は差集合。
     * 検索範囲の指定が 1 つも無ければ `null` を返す。これは「制約なし」であり、
     * 「0 件」（空配列）とは意味が違う。存在しない名前を指定したときは空配列になり、
     * 結果も 0 件になるのが正しい。
     *
     * **`$respectFolderPermissions` を false で呼ぶのは、記録の絞り込みに使うときである。**
     * 候補の提示（どの名前をチップに出すか）はフォルダ権限で絞らねばならない
     * （PUCS §2.5 管理者「権限外の候補を出さないこと」）。
     * 一方、レコード検索の絞り込みに使う場合、本メソッドの結果は既存のクエリを **狭める**
     * だけであり、権限を広げることはない。ここでフォルダ権限を課すと、置き換え前の
     * `LedgerDefine::searchTags()` が持っていなかった束縛を新たに足すことになり、
     * フォルダ権限を経由せずに参照している利用者の検索結果が 0 件になる。
     * 実際に `IndexManagerIntegrationTest::it_filters_by_tag_only_from_query_string` が
     * これを検出した（2026-08-04）。レコード自体の参照制御は RecordsTable 側にある。
     *
     * `$partialMatch` は名前の当て方を決める（Issue #419）。既定は完全一致であり、
     * 検索オプションの切り替えでのみ部分一致に戻る。
     *
     * @return array<int, int>|null
     */
    public function resolveDefineIdsForQuery(
        User $user,
        SearchScopeQuery $scope,
        bool $respectFolderPermissions = true,
        bool $partialMatch = false,
    ): ?array {
        if (! $scope->hasScope()) {
            return null;
        }

        $allowed = null;

        foreach ($scope->scopeGroups as $group) {
            $union = [];

            foreach ($group as $token) {
                $union = array_merge(
                    $union,
                    $this->resolveDefineIds($user, $token, $respectFolderPermissions, $partialMatch)
                );
            }

            $union = array_values(array_unique($union));

            $allowed = $allowed === null
                ? $union
                : array_values(array_intersect($allowed, $union));
        }

        if ($allowed === null) {
            // 除外だけが指定された場合。対象の全台帳定義から引く。
            $allowed = $this->ledgerDefineQuery(
                $respectFolderPermissions
                    ? $this->readableFolderIds($user)
                    : Folder::query()->pluck('id')->map(fn ($id) => (int) $id)->all()
            )
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        foreach ($scope->excluded as $token) {
            $allowed = array_values(array_diff(
                $allowed,
                $this->resolveDefineIds($user, $token, $respectFolderPermissions, $partialMatch)
            ));
        }

        return array_values($allowed);
    }

    /**
     * 現在有効なトークンのうち、指定した種類に一致しているものを返す。
     *
     * グループの ×（種類ごとの解除）で外す対象を決めるために使う。
     * トークンが 2 種に一致している場合は両方の一覧に現れ、どちらから外しても
     * トークンごと消える（設計 §6 (a)）。
     *
     * 一致の当て方は絞り込みと揃える（Issue #419）。絞り込みが完全一致なのにここが
     * 部分一致だと、実際には絞っていないトークンが × で外れる。
     *
     * @param  array<int, string>  $tokens
     * @return array<int, string>
     */
    public function tokensMatchingKind(
        User $user,
        array $tokens,
        SearchScopeKind $kind,
        bool $partialMatch = false,
    ): array {
        $matched = [];

        foreach ($tokens as $token) {
            $normalized = $this->normalize($token);

            if ($normalized === '') {
                continue;
            }

            $candidates = $this->matchesFor($user, $kind, $normalized);

            if (! $partialMatch) {
                $candidates = $candidates->filter(
                    fn (SearchScopeCandidate $candidate) => $this->matchesExactly($candidate->label, $normalized)
                );
            }

            if ($candidates->isNotEmpty()) {
                $matched[] = $token;
            }
        }

        return array_values(array_unique($matched));
    }

    /**
     * フォルダごとに、そのフォルダで候補として出してよい台帳定義を返す（ADD-20c / Issue #362）。
     *
     * フォルダツリーの絞り込み索引（`FolderBranchIndexBuilder`）が使う。索引は「この語に一致する
     * 名前は何か」ではなく「このフォルダが持つ名前は何か」という逆向きの形を要するため、
     * `candidateGroups()` では賄えない。それでも本サービスを通すのは、権限の強制点を
     * `readableFolderIds()` の 1 箇所に保つためである（設計 §7）。
     *
     * 返り値が満たす性質は 2 つある。
     *
     * 第 1 に、読み取り権限の無いフォルダはキーに現れない。`ledgerDefineQuery()` と
     * `tagQuery()` がいずれも `readableFolderIds()` を通るためである。
     * 第 2 に、返すのは**そのフォルダ自身の台帳定義だけ**である。祖先や子孫の名前は混ぜない。
     * 混ぜると、権限の無いフォルダの名前が権限のある祖先の索引へ回り込む経路ができる。
     * 連結の範囲は呼び出し側（`FolderBranchIndexBuilder`）の責務に閉じる。
     *
     * フォルダ名そのものは含めない。ツリーは全フォルダの名前を既に画面へ出しており
     * （ADD-19 / Issue #357、構造についてのメタデータは権限で絞らない）、索引側も
     * `FolderBranchIndexBuilder` がタイトルから直接組む。
     *
     * ## タグを台帳定義へぶら下げる理由（ADD-20c Phase 4）
     *
     * Phase 1〜3 ではフォルダごとに名前を平らに並べ、台帳定義名とタグ名を区別していなかった。
     * 一致判定だけならそれで足りるが、絞り込み中の件数を出すには足りない。
     * `resolveDefineIds()` が定める在圏の規則が「タグ名が一致したら**そのタグを持つ台帳定義**が
     * 対象になる」であり、タグを定義から切り離すとこの対応が索引の側で失われるためである。
     * 件数を数える側（`folder-tree-filter.js`）は同じ 3 つの規則を辿る必要がある。
     *
     * `tags.ledger_define_id` は NOT NULL であり（`database/schema/mysql-schema.sql`）、
     * どのタグも必ず 1 つの台帳定義に属する。フォルダ直属のタグという状態は存在しない。
     *
     * @param  array<int, int>|null  $recordsByDefine  台帳定義 ID => レコード件数。渡すと件数を数え直さない
     * @return array<int, array<int, array{name: string, records: int, tags: array<int, string>}>>
     *                                                                                             フォルダ ID => そのフォルダの台帳定義（名前・レコード件数・タグ名）
     */
    public function displayableScopeIndexByFolder(User $user, ?array $recordsByDefine = null): array
    {
        $readableFolderIds = $this->readableFolderIds($user);

        if ($readableFolderIds === []) {
            return [];
        }

        // 名前と件数しか使わないため Eloquent モデルを作らない。`toBase()` はグローバルスコープを
        // 適用した後のクエリを返すため、`TenantScope` と SoftDeletes は効いたままである。
        // 実測 20,000 行で 838ms/13MB → 9.7ms/0.5MB（2026-08-08）。
        // 呼び出し側が件数を数え済みなら、もう一度数えない（Mroonga の ledgers の件数は重い。#647）。
        $defineRows = $this->ledgerDefineQuery($readableFolderIds)
            ->select(['ledger_defines.id', 'ledger_defines.title', 'ledger_defines.folder_id'])
            ->when($recordsByDefine === null, fn ($query) => $query->withLedgersCount())
            ->toBase()
            ->get();

        $tagsByDefine = [];

        foreach ($this->tagQuery($readableFolderIds)->toBase()->get(['name', 'ledger_define_id']) as $tag) {
            $name = trim((string) $tag->name);

            if ($name === '') {
                continue;
            }

            // 同じ台帳定義に同名のタグ行が複数あることがある。名前で 1 件にまとめる。
            $tagsByDefine[(int) $tag->ledger_define_id][mb_strtolower($name)] = $name;
        }

        $index = [];

        // **ここで `normalize()` を当ててはならない。**
        // 索引の一致規則は `FolderBranchIndexBuilder::normalizeTerm()` の 1 つに揃っている必要があり、
        // 入力側（`folder-tree-filter.js` の `normalize()`）も同じ規則を当てる。ここで別の正規化を
        // 挟むと追加語だけが二重に正規化され、画面表示どおり打った利用者に対して行が黙って消える。
        foreach ($defineRows as $define) {
            $title = trim((string) $define->title);

            if ($title === '') {
                continue;
            }

            $index[(int) $define->folder_id][] = [
                'name' => $title,
                'records' => $recordsByDefine !== null
                    ? (int) ($recordsByDefine[(int) $define->id] ?? 0)
                    : (int) ($define->ledgers_count ?? 0),
                'tags' => array_values($tagsByDefine[(int) $define->id] ?? []),
            ];
        }

        return $index;
    }

    /**
     * 権限で絞った台帳定義のクエリ。MCP の `GetLedgerDefinesTool` も本メソッドを通す。
     *
     * @param  array<int, int>  $folderIds  {@see folderIdsForDefines()} が返すフォルダ ID
     */
    public function ledgerDefineQuery(array $folderIds): Builder
    {
        return LedgerDefine::query()
            ->whereHas('folder', fn (Builder $query) => $query->whereIn('id', $folderIds));
    }

    /**
     * 権限で絞ったタグのクエリ。MCP の `GetTagsTool` も本メソッドを通す。
     *
     * @param  array<int, int>  $readableFolderIds
     */
    public function tagQuery(array $readableFolderIds): Builder
    {
        return Tag::query()->whereIn('folder_id', $readableFolderIds);
    }

    /**
     * 権限で絞ったフォルダのクエリ。MCP の `GetFoldersTool` も本メソッドを通す。
     *
     * @param  array<int, int>  $readableFolderIds
     */
    public function folderQuery(array $readableFolderIds): Builder
    {
        return Folder::query()->whereIn('id', $readableFolderIds);
    }

    /**
     * 閲覧できるフォルダ ID。検索範囲の候補の、唯一の強制点。
     *
     * @return array<int, int>
     */
    public function readableFolderIds(User $user): array
    {
        return $this->folderRepository->getReadableFolderIds($user);
    }

    /**
     * 台帳を作成できるフォルダ ID（#477、ADR 3 決定 4）。
     *
     * 作成の判定 `LedgerDefinePolicy::ledgerCreate()` と同じ条件（`create_ledgers` とフォルダの WRITE）を、
     * 定義 1 件ずつでなくフォルダの集合で返す。`create_ledgers` が無ければ空になる。
     * 方針の条件を変えるときは、ここも合わせる。
     *
     * @return array<int, int>
     */
    public function creatableFolderIds(User $user): array
    {
        if (! $this->userService->hasPermission($user, 'create_ledgers')) {
            return [];
        }

        return $this->folderRepository->getWritableFolderIds($user);
    }

    /**
     * 台帳定義の一覧の `permission`（read か write）に応じたフォルダ ID。REST と MCP が共に使う。
     *
     * @return array<int, int>
     */
    public function folderIdsForDefines(User $user, FolderPermissionType $permission): array
    {
        return match ($permission) {
            FolderPermissionType::READ => $this->readableFolderIds($user),
            FolderPermissionType::WRITE => $this->creatableFolderIds($user),
            default => throw new \InvalidArgumentException("Unsupported permission: {$permission->value}"),
        };
    }

    /**
     * フォルダの表示名。ルートフォルダは実タイトルを出さない（Issue #339）。
     *
     * `components/folder/tree.blade.php` と `FolderBranchIndexBuilder` が同じ規則を持つ。
     * 候補は画面に出る値であり、索引と同様に表示名で一致させないと、
     * 表示されないはずのタイトルが候補として読めてしまう。
     */
    public function displayLabelFor(Folder $folder): string
    {
        return $folder->isRoot() ? __('ledger.folder.root') : (string) $folder->title;
    }

    /**
     * @return Collection<int, SearchScopeCandidate>
     */
    private function matchesFor(User $user, SearchScopeKind $kind, string $term): Collection
    {
        $readableFolderIds = $this->readableFolderIds($user);

        return match ($kind) {
            SearchScopeKind::Folder => $this->readableFolders($user)
                ->map(fn (Folder $folder) => [$folder->id, $this->displayLabelFor($folder)])
                ->filter(fn (array $row) => $this->matches($row[1], $term))
                ->map(fn (array $row) => new SearchScopeCandidate(
                    $kind, (int) $row[0], $row[1], $this->matchType($row[1], $term)
                ))
                ->values(),

            SearchScopeKind::LedgerDefine => $this->ledgerDefineQuery($readableFolderIds)
                ->where('title', 'like', '%'.$this->escapeLike($term).'%')
                ->get(['id', 'title'])
                ->map(fn (LedgerDefine $define) => new SearchScopeCandidate(
                    $kind, (int) $define->id, (string) $define->title, $this->matchType((string) $define->title, $term)
                )),

            SearchScopeKind::Tag => $this->tagQuery($readableFolderIds)
                ->where('name', 'like', '%'.$this->escapeLike($term).'%')
                ->get(['id', 'name'])
                // 同名タグは複数フォルダに存在しうる。候補は名前で 1 件にまとめる。
                ->unique(fn (Tag $tag) => mb_strtolower((string) $tag->name))
                ->map(fn (Tag $tag) => new SearchScopeCandidate(
                    $kind,
                    (int) $tag->id,
                    (string) $tag->name,
                    $this->matchType((string) $tag->name, $term)
                ))
                ->values(),
        };
    }

    /**
     * @return Collection<int, Folder>
     */
    private function readableFolders(User $user): Collection
    {
        return $this->foldersInScope($user, true);
    }

    /**
     * 対象となるフォルダ群。$respectFolderPermissions が false のときは全フォルダを返す。
     *
     * @return Collection<int, Folder>
     */
    private function foldersInScope(User $user, bool $respectFolderPermissions): Collection
    {
        $query = $respectFolderPermissions
            ? $this->folderQuery($this->readableFolderIds($user))
            : Folder::query();

        return $query->get(['id', 'title', 'parent_id', '_lft', '_rgt']);
    }

    /**
     * 表示名が一致するフォルダの ID。
     *
     * SQL の LIKE ではなく表示名で判定する。ルートフォルダの実タイトルを
     * 候補の一致対象にしないため（Issue #339）。
     * `$partialMatch` が false（既定）のときはぴったり一致だけを採る（Issue #419）。
     *
     * @return array<int, int>
     */
    private function matchingFolderIds(
        User $user,
        string $term,
        bool $respectFolderPermissions = true,
        bool $partialMatch = false,
    ): array {
        return $this->foldersInScope($user, $respectFolderPermissions)
            ->filter(fn (Folder $folder) => $partialMatch
                ? $this->matches($this->displayLabelFor($folder), $term)
                : $this->matchesExactly($this->displayLabelFor($folder), $term))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * 指定フォルダとその子孫（閲覧できる範囲に限る）。
     *
     * `IndexManager` のフォルダ選択が `Folder::descendantsAndSelf()` を使うのに合わせ、
     * フォルダ名での絞り込みも部分木を対象にする。
     *
     * @param  array<int, int>  $folderIds
     * @return array<int, int>
     */
    private function withDescendants(User $user, array $folderIds, bool $respectFolderPermissions = true): array
    {
        $readable = $this->foldersInScope($user, $respectFolderPermissions);
        $selected = $readable->whereIn('id', $folderIds);

        $result = [];

        foreach ($readable as $folder) {
            foreach ($selected as $ancestor) {
                if ($folder->_lft >= $ancestor->_lft && $folder->_rgt <= $ancestor->_rgt) {
                    $result[] = (int) $folder->id;
                    break;
                }
            }
        }

        return array_values(array_unique(array_merge($result, $folderIds)));
    }

    private function matches(string $label, string $term): bool
    {
        return SearchScopeQuery::matchesName($label, $term, partialMatch: true);
    }

    /**
     * 名前がぴったり一致するか（Issue #419）。
     *
     * 判定の本体は `SearchScopeQuery::matchesName()` にある。ビューの強調表示も
     * 同じメソッドを通す。規則が二つあると、絞り込んでいない名前が光る。
     */
    private function matchesExactly(string $label, string $term): bool
    {
        return SearchScopeQuery::matchesName($label, $term);
    }

    private function matchType(string $label, string $term): int
    {
        return mb_stripos($this->normalize($label), $term) === 0
            ? SearchScopeCandidate::MATCH_PREFIX
            : SearchScopeCandidate::MATCH_PARTIAL;
    }

    /**
     * `SearchContext::normalizeSearch()` と同じ正規化。全角と半角の揺れを吸収する。
     */
    private function normalize(string $value): string
    {
        return SearchScopeQuery::normalizeName($value);
    }

    /**
     * LIKE のワイルドカードをエスケープする。利用者の入力に `%` や `_` が含まれうる。
     */
    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
    }
}
