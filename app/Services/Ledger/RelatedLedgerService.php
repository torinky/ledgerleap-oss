<?php

namespace App\Services\Ledger;

use App\Enums\EmbeddingPurpose;
use App\Models\ColumnDefine;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\AutoNumberPatternService;
use App\Services\ChangeContactService;
use App\Services\Config\SynonymServiceConfig;
use App\Services\EmbeddingService;
use App\Services\RagSearchService;
use App\Services\Search\MroongaQuery;
use App\Services\Search\OutsideSpaceHitService;
use App\Services\SynonymService;
use App\Services\TenantAccessService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

class RelatedLedgerService
{
    /** 逆引きだけで当たった記録の、一覧の中の位置（Groonga の返した順の後ろ）。 */
    private const UNRANKED_POSITION = 1_000_000;

    /** 関係の強い順（順位で混ぜた点の順）。 */
    public const ORDER_RELEVANCE = 'relevance';

    /** 新しい順（更新日の降順）。 */
    public const ORDER_RECENT = 'recent';

    /** @var array<string, Collection<int, list<ColumnDefine>>> */
    private array $unreadableMemo = [];

    public function __construct(
        private AutoNumberPatternService $autoNumberPatternService,
        private WritableFolderRepository $writableFolderRepository,
        private RagSearchService $ragSearchService,
    ) {}

    /**
     * @return array<string, array{source: string, column: string}>
     */
    public function extractAutoNumberValues(Ledger $ledger): array
    {
        $ledger->loadMissing('define');
        $define = $ledger->define;
        if (! $define) {
            return [];
        }

        $result = [];

        foreach ($define->column_define as $column) {
            if ($column->type !== 'auto_number') {
                continue;
            }

            $value = $ledger->content[$column->id] ?? null;
            if (! empty($value)) {
                $result[(string) $value] = [
                    'source' => 'auto_number',
                    'column' => $column->name,
                ];
            }
        }

        $textColumnTypes = ['text', 'textarea', 'memo'];
        $patterns = $this->autoNumberPatternService->getPatterns();

        if ($patterns->isEmpty()) {
            return $result;
        }

        foreach ($define->column_define as $column) {
            if (! in_array($column->type, $textColumnTypes, true)) {
                continue;
            }

            $text = $ledger->content[$column->id] ?? null;
            if (empty($text) || ! is_string($text)) {
                continue;
            }

            foreach ($patterns as $entry) {
                if (! preg_match_all($entry['pattern'], $text, $matches, PREG_OFFSET_CAPTURE)) {
                    continue;
                }

                foreach ($matches[1] as [$matched, $offset]) {
                    // 前に英字、数字、- _ / （全角を含む）が付いた当たりは、別の番号の一部なので捨てる。
                    // 例: 前置きの無い 4 桁の採番が「SUP-0142」の「0142」に当たる（#676）。
                    // 漢字やかなが前に付くもの（点検0146、第0146号）は番号として残す。
                    $before = mb_substr(substr($text, 0, $offset), -1);
                    if ($before !== '' && preg_match('/[A-Za-z0-9\-_\/Ａ-Ｚａ-ｚ０-９－＿／‐−]/u', $before)) {
                        continue;
                    }
                    $matched = trim($matched);
                    if ($matched === '' || isset($result[$matched])) {
                        continue;
                    }

                    $result[$matched] = [
                        'source' => 'text_column',
                        'column' => $column->name,
                    ];
                }
            }
        }

        return $result;
    }

    public function buildSemanticQuery(Ledger $ledger): string
    {
        $ledger->loadMissing('define');
        $define = $ledger->define;
        if (! $define) {
            return '';
        }

        $parts = [];
        foreach ($define->column_define as $column) {
            if ($column->type === 'files' || in_array($column->type, ['YMD', 'YMDHM', 'date', 'datetime'], true)) {
                continue;
            }

            $value = $ledger->content[$column->id] ?? null;
            if (empty($value)) {
                continue;
            }

            if (is_array($value)) {
                $value = implode(' ', array_filter($value));
            }

            // 日付は意味の近さをゆがめる（日付の近い記録が上に来る。#676）ので、本文中の日付も外す。
            // 前後に数字や - が続くものは採番や電話番号（SUP-2026-01-0042、0120-12-3456）なので外さない
            $text = strip_tags((string) $value);
            $text = preg_replace('/(?<![\d\-\/])\d{4}[-\/]\d{1,2}[-\/]\d{1,2}(?:[ T]\d{1,2}:\d{2}(?::\d{2})?)?(?![\d\-\/])/u', ' ', $text) ?? $text;
            $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
            if ($text !== '') {
                $parts[] = mb_substr(trim($text), 0, 200);
            }
        }

        return mb_substr(implode(' ', $parts), 0, 500);
    }

    /**
     * @param  array<string, array{source: string, column: string}>  $identifierKeys
     * @return Collection<int, array{ledger: Ledger, matched_keys: array<int, array<string, string>>}>
     */
    public function searchByIdentifiers(array $identifierKeys, ?User $user, int $sourceLedgerId): Collection
    {
        if (empty($identifierKeys) || ! $user) {
            return collect();
        }

        $readableFolderIds = $this->writableFolderRepository->getReadableFolderIds($user);
        if (empty($readableFolderIds)) {
            return collect();
        }

        $allowedDefineIds = LedgerDefine::whereIn('folder_id', $readableFolderIds)
            ->pluck('id')
            ->toArray();

        if (empty($allowedDefineIds)) {
            return collect();
        }

        $keyToIds = [];
        foreach ($identifierKeys as $key => $sourceInfo) {
            $synonymServiceConfig = new SynonymServiceConfig(['useSynonym' => false, 'useTechnicalTerm' => false]);
            $synonymService = new SynonymService($synonymServiceConfig);
            $searchContext = new SearchContext($synonymService);
            $searchContext->setSearch($key);

            $ids = Ledger::whereIn('ledger_define_id', $allowedDefineIds)
                ->searchContext($searchContext)
                ->where('id', '!=', $sourceLedgerId)
                ->limit(max(1, (int) config('ledgerleap.related_discovery.candidate_limit', 200)))
                ->pluck('id')
                ->toArray();

            foreach ($ids as $id) {
                $keyToIds[$key][] = $id;
            }
        }

        $uniqueIds = collect($keyToIds)->flatten()->unique()->values()->toArray();
        if (empty($uniqueIds)) {
            return collect();
        }

        $ledgers = Ledger::whereIn('id', $uniqueIds)
            ->with(['define', 'define.folder'])
            ->get()
            ->keyBy('id');

        $idToKeys = [];
        foreach ($keyToIds as $key => $ids) {
            $sourceInfo = $identifierKeys[$key];
            foreach ($ids as $id) {
                $idToKeys[$id][] = [
                    'value' => $key,
                    'source' => $sourceInfo['source'],
                    'column' => $sourceInfo['column'],
                ];
            }
        }

        return collect($uniqueIds)->map(function (int $id) use ($ledgers, $idToKeys) {
            $ledger = $ledgers->get($id);
            if (! $ledger) {
                return null;
            }

            return [
                'ledger' => $ledger,
                'matched_keys' => collect($idToKeys[$id] ?? [])->unique('value')->values()->all(),
            ];
        })->filter()->values();
    }

    /**
     * 開いている記録の手がかりで、読める記録だけを探し、順位で混ぜて返す（#676 U1）。
     *
     * 番号と名前、語、意味の 3 つの一覧を作り、それぞれの順位から `1 / (rrf_k + 順位)` を足して並べる。
     * 語の一覧だけで当たり、一致した語が 1 つだけの記録は `weak`（たたむ欄）に回す。
     * よく出る語を外す段は入れていない。記録 1 万件で 1 語の件数を数えると 77 から 225 ms かかり、50 ms を超えたため（#676 U1 の計測）。語の絞りは辞書と長さだけで行う。
     * 読める範囲は {@see self::searchByIdentifiers()} と同じ（読めるフォルダーの台帳定義）。
     * 候補は Groonga で絞り、`$order` が relevance なら点の順、recent なら更新日の順に切る（#676 U3）。
     * 各一覧の中は Groonga の返した順（意味の一覧は近さの順）。recent では最後の `items` と `weak` を更新日の新しい順に並べ直す。
     *
     * @param  string  $order  {@see self::ORDER_RELEVANCE} か {@see self::ORDER_RECENT}。知らない値は relevance
     * @return array{clues: list<array<string, mixed>>, items: list<array<string, mixed>>, weak: list<array<string, mixed>>, counts: array{items: int, weak: int}, rag_available: bool, last_error: string, order: string}
     */
    public function discover(Ledger $ledger, ?User $user, bool $includeNumbersAndNames = true, bool $includeWords = true, bool $includeSemantic = true, string $order = self::ORDER_RELEVANCE): array
    {
        $order = $order === self::ORDER_RECENT ? self::ORDER_RECENT : self::ORDER_RELEVANCE;
        $empty = ['clues' => [], 'items' => [], 'weak' => [], 'counts' => ['items' => 0, 'weak' => 0], 'rag_available' => false, 'last_error' => '', 'order' => $order];
        if (! tenancy()->initialized) {
            return $empty;
        }

        $clues = app(RelatedClueExtractor::class)->extract($ledger);
        $empty['clues'] = $clues;
        if (! $user) {
            return $empty;
        }

        $readableFolderIds = $this->writableFolderRepository->getReadableFolderIds($user);
        $allowedDefineIds = empty($readableFolderIds) ? [] : LedgerDefine::whereIn('folder_id', $readableFolderIds)->pluck('id')->toArray();
        if ($allowedDefineIds === []) {
            return $empty;
        }

        $limit = max(1, (int) config('ledgerleap.related_discovery.candidate_limit', 200));
        $lists = ['nn' => [], 'word' => [], 'sem' => []];
        $ledgers = [];
        $hits = [];
        $wordCount = [];

        if ($includeNumbersAndNames) {
            $targets = array_values(array_filter($clues, fn (array $c) => $c['kind'] !== 'word'));
            $nn = [];
            foreach ($this->matchClues($targets, $allowedDefineIds, $ledger->id, $limit, $order) as $found) {
                $nn[$found['ledger']->id] = $found;
            }
            foreach ($this->reverseLookupHits($ledger, $allowedDefineIds, $limit) as $id => $found) {
                if (! isset($nn[$id])) {
                    $nn[$id] = $found + ['pos' => self::UNRANKED_POSITION];

                    continue;
                }
                // 同じ値が MATCH でも逆引きでも当たったときは 1 つと数える
                $keys = array_map(fn (array $h) => self::normalizeIdentifier((string) $h['value']), $nn[$id]['hits']);
                foreach ($found['hits'] as $hit) {
                    if (! in_array(self::normalizeIdentifier((string) $hit['value']), $keys, true)) {
                        $nn[$id]['hits'][] = $hit;
                    }
                }
            }
            foreach ($nn as $id => $found) {
                $ledgers[$id] = $found['ledger'];
                $lists['nn'][] = ['id' => $id, 'count' => count($found['hits']), 'at' => $found['ledger']->updated_at, 'pos' => $found['pos'] ?? self::UNRANKED_POSITION];
                foreach ($found['hits'] as $hit) {
                    $hits[$id][] = $hit;
                }
            }
        }

        if ($includeWords) {
            $words = array_values(array_filter($clues, fn (array $c) => $c['kind'] === 'word'));
            foreach ($this->matchClues($words, $allowedDefineIds, $ledger->id, $limit, $order) as $found) {
                $id = $found['ledger']->id;
                $ledgers[$id] = $found['ledger'];
                $wordCount[$id] = count($found['hits']);
                $lists['word'][] = ['id' => $id, 'count' => count($found['hits']), 'at' => $found['ledger']->updated_at, 'pos' => $found['pos']];
                foreach ($found['hits'] as $hit) {
                    $hits[$id][] = $hit;
                }
            }
        }

        $ragAvailable = false;
        $lastError = '';
        // 足切りは意味の近さを使うときだけ引く。モデルの設定が解決できなくても、番号と語の手がかりの結果は返す
        $minScore = null;
        if ($includeSemantic) {
            try {
                $minScore = app(EmbeddingService::class)->relatedMinScore();
            } catch (\RuntimeException $e) {
                Log::warning('related_min_score could not be resolved; semantic candidates are skipped.', ['error' => $e->getMessage()]);
                $includeSemantic = false;
            }
        }
        if ($includeSemantic && $minScore === null) {
            // 足切りを測っていないモデルでは、意味の近さの候補を使わない（RRF にも入れない）。
            // 警告は同じ要求（コンテナの寿命）の中で 1 度だけ書く。
            if (! app()->bound('related_min_score.warned')) {
                app()->instance('related_min_score.warned', true);
                Log::warning('related_min_score is not set for the active embedding model; semantic candidates are skipped.', [
                    'model' => (string) config('rag.model.active'),
                ]);
            }
        } elseif ($includeSemantic) {
            $semantic = $this->searchBySemantic($ledger, $user, $ledger->id, $limit);
            $ragAvailable = (bool) $semantic['rag_available'];
            $lastError = (string) $semantic['error'];
            foreach ($semantic['results'] as $row) {
                $found = $row['ledger'];
                // 点数は 0〜1（測定記録の 86 は 0.86）。足切りは discover() だけで、旧の画面には掛けない
                if (round((float) $row['score'], 6) < $minScore) {
                    continue;
                }
                if (! in_array($found->ledger_define_id, $allowedDefineIds, true) || $found->id === $ledger->id) {
                    continue;
                }
                $ledgers[$found->id] = $found;
                $lists['sem'][] = ['id' => $found->id, 'count' => (float) $row['score'], 'at' => $found->updated_at];
                $hits[$found->id][] = ['kind' => 'sem', 'value' => null, 'column' => null, 'score' => (float) $row['score']];
            }
        }

        $k = (int) config('ledgerleap.related_discovery.rrf_k', 60);
        $rrf = [];
        $inLists = [];
        foreach ($lists as $name => $rows) {
            usort($rows, $name === 'sem'
                ? fn (array $a, array $b) => [$b['count'], $b['at']?->getTimestamp() ?? 0] <=> [$a['count'], $a['at']?->getTimestamp() ?? 0]
                : fn (array $a, array $b) => [$a['pos'], -($a['at']?->getTimestamp() ?? 0)] <=> [$b['pos'], -($b['at']?->getTimestamp() ?? 0)]);
            foreach ($rows as $i => $row) {
                $rrf[$row['id']] = ($rrf[$row['id']] ?? 0.0) + 1 / ($k + $i + 1);
                $inLists[$row['id']][$name] = true;
            }
        }

        $items = [];
        $weak = [];
        foreach ($rrf as $id => $score) {
            $row = ['ledger' => $ledgers[$id], 'rrf' => $score, 'hits' => $hits[$id] ?? []];
            if (array_keys($inLists[$id]) === ['word'] && ($wordCount[$id] ?? 0) === 1) {
                $weak[] = $row;
            } else {
                $items[] = $row;
            }
        }
        $compare = $order === self::ORDER_RECENT
            ? fn (array $a, array $b) => [$b['ledger']->updated_at?->getTimestamp() ?? 0, $b['ledger']->id] <=> [$a['ledger']->updated_at?->getTimestamp() ?? 0, $a['ledger']->id]
            : fn (array $a, array $b) => [$b['rrf'], $b['ledger']->updated_at?->getTimestamp() ?? 0] <=> [$a['rrf'], $a['ledger']->updated_at?->getTimestamp() ?? 0];
        usort($items, $compare);
        usort($weak, $compare);

        return [
            'clues' => $clues,
            'items' => $items,
            'weak' => $weak,
            'counts' => ['items' => count($items), 'weak' => count($weak)],
            'rag_available' => $ragAvailable,
            'last_error' => $lastError,
            'order' => $order,
        ];
    }

    /**
     * 開いている記録の文の中に、読める記録の印の付いた列の値（社名や番号）が書かれていないかを、逆引きの控えで探す（#676 U2）。
     *
     * @param  list<int>  $allowedDefineIds
     * @return array<int, array{ledger: Ledger, hits: list<array{kind: string, value: string|null, column: string|null, score: float|null}>}>
     */
    private function reverseLookupHits(Ledger $source, array $allowedDefineIds, int $limit): array
    {
        $rows = app(IdentityValueIndex::class)->lookup($source, $allowedDefineIds, $limit);
        if ($rows === []) {
            return [];
        }

        $found = Ledger::whereIn('id', array_values(array_unique(array_column($rows, 'ledger_id'))))
            ->whereIn('ledger_define_id', $allowedDefineIds)
            ->with(['define', 'define.folder'])
            ->get()
            ->keyBy('id');

        $result = [];
        foreach ($rows as $row) {
            $other = $found->get($row['ledger_id']);
            if (! $other) {
                continue;
            }
            $columnName = null;
            foreach ($other->define?->column_define ?? [] as $column) {
                if ((int) $column->id === $row['column_id']) {
                    $columnName = (string) $column->name;
                    break;
                }
            }
            // 控えの値は揃えた形（小文字など）なので、札には記録に書かれたままの値を出す（#676、場面 B で sup-0142 と出た）
            $written = $other->content[$row['column_id']] ?? null;
            $value = is_string($written) && self::normalizeIdentifier($written) === $row['value'] ? $written : $row['value'];
            $result[$other->id]['ledger'] = $other;
            $result[$other->id]['hits'][] = ['kind' => 'name', 'value' => $value, 'column' => $columnName, 'score' => null];
        }

        return $result;
    }

    /**
     * 手がかりを Groonga の 1 回の検索（OR）で探し、本文でどの手がかりに当たったかを数える（#676 U3）。
     *
     * 候補の絞りと切りは Groonga の `--sortby` と `--limit` で行う（SQL の ORDER BY は 60 万件で 21 s かかった）。
     * TenantScope は効かないので、`tenant_id` の条件を必ず書く。テナントが初期化されていなければ呼ばない。
     * 記録の ID は `_key` から取る（`_id` は内部の番号で、削除のあとに ID とずれうる）。
     *
     * @param  list<array{kind: string, value: string, column: string, source: string}>  $targets
     * @param  list<int>  $allowedDefineIds
     * @return list<array{ledger: Ledger, pos: int, hits: list<array{kind: string, value: string|null, column: string|null, score: float|null}>}>
     */
    private function matchClues(array $targets, array $allowedDefineIds, int $sourceLedgerId, int $limit, string $order = self::ORDER_RELEVANCE): array
    {
        if ($targets === [] || $allowedDefineIds === [] || ! tenancy()->initialized) {
            return [];
        }

        $rows = MroongaQuery::groongaRun(MroongaQuery::groongaSelect('ledgers', array_values(array_unique(array_column($targets, 'value'))), Ledger::GROONGA_MATCH_COLUMNS, [
            'filter' => $this->groongaScope($allowedDefineIds, $sourceLedgerId),
            'sortby' => $order === self::ORDER_RECENT ? '-updated_at' : '-_score,-updated_at',
            'limit' => $limit,
            'output_columns' => '_key',
        ]));
        $ids = array_map(static fn ($row) => (int) $row[0], array_slice($rows[0] ?? [], 2));
        if ($ids === []) {
            return [];
        }

        $byId = Ledger::query()->whereIn('id', $ids)->with(['define', 'define.folder'])->get()->keyBy('id');
        $candidates = [];
        foreach ($ids as $pos => $id) {
            if ($byId->has($id)) {
                $candidates[$pos] = $byId->get($id);
            }
        }

        $normalizedTargets = [];
        foreach ($targets as $clue) {
            $normalizedTargets[] = [$clue, self::normalizeIdentifier($clue['value'])];
        }

        $result = [];
        foreach ($candidates as $pos => $candidate) {
            $columns = [];
            foreach ($candidate->define?->column_define ?? [] as $column) {
                $value = $candidate->content[$column->id] ?? null;
                $text = is_array($value) ? implode(' ', array_filter($value, 'is_scalar')) : (is_scalar($value) ? (string) $value : '');
                if ($text !== '') {
                    $columns[$column->name] = self::normalizeIdentifier($text);
                }
            }

            $found = [];
            foreach ($normalizedTargets as [$clue, $needle]) {
                foreach ($columns as $name => $text) {
                    if ($needle !== '' && str_contains($text, $needle)) {
                        $found[] = ['kind' => $clue['kind'], 'value' => $clue['value'], 'column' => (string) $name, 'score' => null];
                        break;
                    }
                }
            }
            if ($found !== []) {
                $result[] = ['ledger' => $candidate, 'pos' => $pos, 'hits' => $found];
            }
        }

        return $result;
    }

    /**
     * 識別番号の完全一致の比較に使う形（#661）。前後の空白を除き、全角と半角を揃え（NFKC）、大文字小文字を揃える。
     * 既存の識別番号の検索の第 1 段（Mroonga の照合）と同じ揃え方。比較は、この形が完全に同じときだけ一致とする（部分一致にしない）。
     */
    public static function normalizeIdentifier(string $value): string
    {
        $value = trim($value);
        if (class_exists(\Normalizer::class)) {
            $value = \Normalizer::normalize($value, \Normalizer::FORM_KC) ?: $value;
        } else {
            $value = mb_convert_kana($value, 'asKV', 'UTF-8');
        }

        return mb_strtolower(trim($value));
    }

    /**
     * 識別の行の回数の上限（#661）。既存の MCP の回数の上限（outside_space_hits）とは別の入れ物で数える。
     * 人（web）と AI エージェント（rest、mcp）で分ける。上限を超えたら false を返し、呼び手は識別の行を返さない。
     */
    public function attemptIdentityDisclosure(User $user, string $channel): bool
    {
        $agent = $channel !== 'web';
        $max = (int) config($agent
            ? 'ledgerleap.identity_rows.limit_per_minute_agent'
            : 'ledgerleap.identity_rows.limit_per_minute_human');

        return RateLimiter::attempt('identity-rows:'.($agent ? 'agent:' : 'human:').$user->id, $max, static fn () => true, 60);
    }

    /**
     * 読めない台帳の、印を付けた列の完全一致を、すべて数えて返す（#661、ADR 10 §4）。現在のテナントだけを見る（TenantScope）。
     *
     * 判定は、印（`disclose_identity`）を付けた列の値だけに対して行う。印の無い列の本文に当たった記録は返さない（題から本文が推し量れるため）。
     * 返す定義は、読めるフォルダーに無いものだけ。読める台帳の結果は {@see self::searchByIdentifiers()} が今までどおり返し、ここでは二重に出さない。
     * 部分一致とキーワード一致では返らない。
     *
     * Mroonga の候補は分けて読み、打ち切らない。安全のための上限（`max_scan` 候補、`max_matches` 件）に達したら `capped` を立てる。
     * 識別番号は、定義の列の並びで最初の、値のある印の列。題は、残りの印の列の値を並び順でつないだもの（どの列で当たっても同じ）。
     *
     * @param  array<string, mixed>  $identifierKeys  キーが識別番号（{@see self::extractAutoNumberValues()} と同じ形、または検索語）
     * @param  list<int>|null  $readableFolderIds  null なら利用者の読めるフォルダーを引く。所属しないスペースでは、全部読めないものとして `[]` を渡す
     * @return array{matches: list<array{id: int, identifier: string, title: string, matched_keys: list<string>}>, capped: bool}
     */
    public function scanDisclosedIdentities(array $identifierKeys, ?User $user, int $sourceLedgerId = 0, ?array $readableFolderIds = null): array
    {
        $none = ['matches' => [], 'capped' => false];
        // TenantScope が検索の唯一の境界になる。テナントが決まっていなければ、何も返さない。
        if (empty($identifierKeys) || ! $user || ! tenancy()->initialized) {
            return $none;
        }

        $targets = $this->markedUnreadableDefines($user, $readableFolderIds);
        if ($targets->isEmpty()) {
            return $none;
        }

        $wanted = [];
        foreach (array_keys($identifierKeys) as $key) {
            $normalized = self::normalizeIdentifier((string) $key);
            if ($normalized !== '') {
                $wanted[$normalized] = (string) $key;
            }
        }
        if ($wanted === []) {
            return $none;
        }

        $maxMatches = max(1, (int) config('ledgerleap.identity_rows.max_matches', 500));
        $maxScan = max(1, (int) config('ledgerleap.identity_rows.max_scan', 10000));
        $chunk = max(1, min(500, $maxScan));
        $found = [];
        $scanned = 0;
        $capped = false;

        foreach ($wanted as $normalizedKey => $rawKey) {
            // 候補は既存の識別番号の検索（Mroonga）で絞り、完全一致かどうかは印の列の値だけで確かめる
            $searchContext = new SearchContext(new SynonymService(new SynonymServiceConfig(['useSynonym' => false, 'useTechnicalTerm' => false])));
            $searchContext->setSearch($rawKey);

            Ledger::whereIn('ledger_define_id', $targets->keys()->all())
                ->searchContext($searchContext)
                ->where('id', '!=', $sourceLedgerId)
                ->chunkById($chunk, function ($candidates) use (&$found, &$scanned, &$capped, $targets, $normalizedKey, $rawKey, $maxMatches, $maxScan): bool {
                    foreach ($candidates as $ledger) {
                        // 上限ちょうどでは上限に達した扱いにしない。もう 1 件ある（読もうとした）ときだけ「以上」にする
                        if ($scanned >= $maxScan) {
                            $capped = true;

                            return false;
                        }
                        $scanned++;
                        $row = $this->matchRow($ledger, $targets->get($ledger->ledger_define_id, []), (string) $normalizedKey);
                        if ($row === null) {
                            continue;
                        }
                        if (! isset($found[$ledger->id])) {
                            if (count($found) >= $maxMatches) {
                                $capped = true;

                                return false;
                            }
                            $found[$ledger->id] = ['id' => (int) $ledger->id] + $row + ['matched_keys' => []];
                        }
                        $found[$ledger->id]['matched_keys'][] = $rawKey;
                    }

                    return true;
                });

            if ($capped) {
                break;
            }
        }

        return ['matches' => array_values($found), 'capped' => $capped];
    }

    /**
     * 1 件の記録が、印の列のどれかで完全一致するか。当たれば識別番号と題を返す。
     * 識別番号は印の列の並びで最初の値のある列、題は残りの値（一致した列には左右されない）。
     *
     * @param  list<ColumnDefine>  $marked  並び順に整えた印の列
     * @return array{identifier: string, title: string}|null
     */
    private function matchRow(Ledger $ledger, array $marked, string $normalizedKey): ?array
    {
        $content = is_array($ledger->content) ? $ledger->content : [];
        $values = [];
        $hit = false;
        foreach ($marked as $column) {
            $value = $content[$column->id] ?? null;
            if (! is_string($value) && ! is_int($value)) {
                continue;
            }
            $value = trim((string) $value);
            if ($value === '') {
                continue;
            }
            $values[] = $value;
            if (self::normalizeIdentifier($value) === $normalizedKey) {
                $hit = true;
            }
        }
        if (! $hit) {
            return null;
        }

        return ['identifier' => $values[0], 'title' => implode(' ', array_slice($values, 1))];
    }

    /**
     * 完全一致の全件（記録の ID つき）を、利用者とテナントと検索語ごとに短く覚える鍵。
     * 覚えるのはサーバーの中だけで、HTML と Livewire の状態には出さない。
     *
     * @param  array<string, mixed>  $identifierKeys
     * @param  list<int>|null  $readableFolderIds
     */
    private function identityCacheKey(array $identifierKeys, User $user, int $sourceLedgerId, ?array $readableFolderIds): string
    {
        $readable = array_map('intval', $readableFolderIds ?? $this->writableFolderRepository->getReadableFolderIds($user));
        sort($readable);

        return 'identity-rows:'.tenant()->getTenantKey().':'.$user->id.':'.md5(json_encode([array_map('strval', array_keys($identifierKeys)), $sourceLedgerId, $readable]));
    }

    /**
     * 識別の行の 1 ページ分（#661）。{@see self::discloseIdentities()} が全件を数えて覚えた結果から、行だけを切り出す。
     *
     * 覚えた結果は最長で `cache_seconds` 古い。そこで窓に入る記録だけ、今の状態で確かめ直す。
     * 記録が消えた、定義が今は読める（または印が外れた）、一致した列の印が外れた、値が変わった記録は落とす。
     * 識別番号と題は、今の内容と今の印の列から計算し直す（外れた列の値は出さない）。
     * 総数は覚えたままで、窓で落とした分だけ差し引く（別のページにある古い記録までは確かめない。件数は最長 `cache_seconds` 古い）。
     *
     * @param  array{matches: list<array{id: int, identifier: string, title: string, matched_keys: list<string>}>, capped: bool}  $scan
     * @param  Collection<int, list<ColumnDefine>>  $targets  今の、印のある読めない定義
     * @return array{rows: Collection<int, array{ledger: Ledger, identifier: string, title: string, matched_keys: list<string>}>, limited: bool, expired: bool, total: int, capped: bool, offset: int, limit: int}
     */
    private function identityWindow(array $scan, int $offset, int $limit, Collection $targets): array
    {
        $total = count($scan['matches']);
        // 範囲の外（最後のページより先）は、最後のページへ丸める
        if ($total > 0 && $offset >= $total) {
            $offset = intdiv($total - 1, $limit) * $limit;
        }
        $slice = array_slice($scan['matches'], $offset, $limit);
        $ledgers = $slice === [] ? collect() : Ledger::query()->whereIn('id', array_column($slice, 'id'))->get()->keyBy('id');
        $dropped = 0;
        $rows = collect($slice)->map(function (array $match) use ($ledgers, $targets, &$dropped) {
            $ledger = $ledgers->get($match['id']);
            $marked = $ledger ? $targets->get((int) $ledger->ledger_define_id) : null;
            if ($marked !== null) {
                foreach ($match['matched_keys'] as $key) {
                    $row = $this->matchRow($ledger, $marked, self::normalizeIdentifier((string) $key));
                    if ($row !== null) {
                        return ['ledger' => $ledger] + $row + ['matched_keys' => $match['matched_keys']];
                    }
                }
            }
            $dropped++;

            return null;
        })->filter()->values();

        return ['rows' => $rows, 'limited' => false, 'expired' => false, 'total' => max(0, $total - $dropped), 'capped' => $scan['capped'], 'offset' => $offset, 'limit' => $limit];
    }

    /** 1 ページの件数。関連タブの読める関連レコードと同じ値にそろえる。 */
    public static function identityPerPage(): int
    {
        return max(1, (int) config('ledgerleap.identity_rows.per_page', 20));
    }

    /**
     * 識別の行を、回数の上限を通して返す（#661）。Web、REST、MCP が同じこの入口を通る。
     * 検索するとき（開くとき）に 1 回だけ回数を使い、完全一致の全件を数えて短く覚える。
     * 読める台帳の結果とは別に返し、{@see self::searchByIdentifiers()} の戻りは変えない。
     *
     * 開示の前提（印のある、読めない定義が今あるか）は、覚えた結果を読む前に毎回確かめる。
     * 覚えた結果が無いのに検索し直すときは、必ず回数を確かめる。
     *
     * @param  array<string, mixed>  $identifierKeys
     * @param  list<int>|null  $readableFolderIds  {@see self::scanDisclosedIdentities()}
     * @param  string  $channel  web、rest、mcp
     * @param  bool  $reuse  ページ送りの往復。覚えた結果があれば、回数を使わず検索し直さずに切り出す（無ければ通常どおり回数を確かめて検索する）
     * @param  bool  $cacheOnly  描画。覚えた結果だけを読み、無ければ検索せず回数も使わずに `expired` を立てる
     * @param  \ArrayObject<string, bool>|null  $quota  1 回の検索（リクエスト）の回数の状態。`paid`: すでに 1 回使った、`denied`: 拒否された。複数のスペースを調べるとき、同じ入れ物を渡すと回数は 1 回しか使わない
     * @return array{rows: Collection<int, array{ledger: Ledger, identifier: string, title: string, matched_keys: list<string>}>, limited: bool, expired: bool, charged: bool, total: int, capped: bool, offset: int, limit: int}
     */
    public function discloseIdentities(array $identifierKeys, ?User $user, int $sourceLedgerId, string $channel, ?array $readableFolderIds = null, int $offset = 0, ?int $limit = null, bool $reuse = false, bool $cacheOnly = false, ?\ArrayObject $quota = null): array
    {
        $offset = min(1_000_000, max(0, $offset));
        $limit = $limit !== null ? max(1, $limit) : self::identityPerPage();
        $none = ['rows' => collect(), 'limited' => false, 'expired' => false, 'charged' => false, 'total' => 0, 'capped' => false, 'offset' => $offset, 'limit' => $limit];
        if (empty($identifierKeys) || ! $user || ! tenancy()->initialized) {
            return $none;
        }

        // 開示の前提。印を付けた、読めない定義が今は無いなら、回数を使わず、覚えた結果も読まない
        $targets = $this->markedUnreadableDefines($user, $readableFolderIds);
        if ($targets->isEmpty()) {
            return $none;
        }

        return $this->discloseWithScan(
            $this->identityCacheKey($identifierKeys, $user, $sourceLedgerId, $readableFolderIds),
            $targets,
            fn () => $this->scanDisclosedIdentities($identifierKeys, $user, $sourceLedgerId, $readableFolderIds),
            $user, $channel, $offset, $limit, $reuse, $cacheOnly, $quota,
        );
    }

    /**
     * 識別の行の、覚える、回数を使う、ページを切る、までの共通の流れ。走査だけを差し替える。
     *
     * @param  Collection<int, list<ColumnDefine>>  $targets
     * @param  \Closure(): array{matches: list<array{id: int, identifier: string, title: string, matched_keys: list<string>}>, capped: bool}  $scanner
     * @return array{rows: Collection<int, array{ledger: Ledger, identifier: string, title: string, matched_keys: list<string>}>, limited: bool, expired: bool, charged: bool, total: int, capped: bool, offset: int, limit: int}
     */
    private function discloseWithScan(string $cacheKey, Collection $targets, \Closure $scanner, User $user, string $channel, int $offset, int $limit, bool $reuse, bool $cacheOnly, ?\ArrayObject $quota): array
    {
        $none = ['rows' => collect(), 'limited' => false, 'expired' => false, 'charged' => false, 'total' => 0, 'capped' => false, 'offset' => $offset, 'limit' => $limit];
        if (($reuse || $cacheOnly) && is_array($kept = Cache::get($cacheKey))) {
            return $this->identityWindow($kept, $offset, $limit, $targets);
        }
        if ($cacheOnly) {
            return ['expired' => true] + $none;
        }

        // 覚えた結果が無い。検索し直すので、同じ検索で回数をまだ使っていなければ必ず確かめる
        if ($quota !== null && ($quota['denied'] ?? false)) {
            return ['limited' => true] + $none;
        }
        $charged = false;
        if (! ($quota['paid'] ?? false)) {
            if (! $this->attemptIdentityDisclosure($user, $channel)) {
                if ($quota !== null) {
                    $quota['denied'] = true;
                }

                return ['limited' => true] + $none;
            }
            $charged = true;
            if ($quota !== null) {
                $quota['paid'] = true;
            }
        }

        $scan = $scanner();
        Cache::put($cacheKey, $scan, max(1, (int) config('ledgerleap.identity_rows.cache_seconds', 600)));

        return ['charged' => $charged] + $this->identityWindow($scan, $offset, $limit, $targets);
    }

    /**
     * 同じスペースの識別の行を、番号と名前にも広げて返す（#676 U3、ADR 10 の決定 4 の改訂）。
     *
     * 読めない記録の印の列の値の全体が、この記録の手がかりの番号か名前、または名前の逆引き（この記録の本文に書かれた相手の値）と
     * 一致したら行を出す。所属外のスペースは {@see self::discloseIdentities()} のまま識別番号の完全一致だけ。
     * 走査は控え（`ledger_identity_values`）を引くだけで、本文の全文検索は使わない。前提、回数、覚える時間、ページの切り出しは
     * {@see self::discloseIdentities()} と同じ。覚える鍵は別（`related-identity-rows:`）。
     * `$quota` は {@see self::discloseIdentities()} と同じ。件数（{@see self::countUnreadableByDefine()}）と同じ入れ物を渡すと、回数は 1 回しか使わない（#676 U4）。
     *
     * @param  \ArrayObject<string, bool>|null  $quota
     * @return array{rows: Collection<int, array{ledger: Ledger, identifier: string, title: string, matched_keys: list<string>}>, limited: bool, expired: bool, charged: bool, total: int, capped: bool, offset: int, limit: int}
     */
    public function discloseRelatedIdentities(Ledger $source, User $user, string $channel, int $offset = 0, ?int $limit = null, bool $reuse = false, bool $cacheOnly = false, ?\ArrayObject $quota = null): array
    {
        $offset = min(1_000_000, max(0, $offset));
        $limit = $limit !== null ? max(1, $limit) : self::identityPerPage();
        $none = ['rows' => collect(), 'limited' => false, 'expired' => false, 'charged' => false, 'total' => 0, 'capped' => false, 'offset' => $offset, 'limit' => $limit];
        if (! tenancy()->initialized) {
            return $none;
        }

        $targets = $this->markedUnreadableDefines($user, null);
        if ($targets->isEmpty()) {
            return $none;
        }

        $values = [];
        foreach (app(RelatedClueExtractor::class)->extract($source) as $clue) {
            if ($clue['kind'] !== 'word') {
                $values[] = (string) $clue['value'];
            }
        }
        $values = array_values(array_unique($values));
        sort($values);

        $readable = array_map('intval', $this->writableFolderRepository->getReadableFolderIds($user));
        sort($readable);
        $cacheKey = 'related-identity-rows:'.tenant()->getTenantKey().':'.$user->id.':'.md5(json_encode([$source->id, $source->updated_at?->getTimestamp(), $readable, $values]));

        return $this->discloseWithScan(
            $cacheKey,
            $targets,
            fn () => $this->scanRelatedIdentities($source, $targets, $values),
            $user, $channel, $offset, $limit, $reuse, $cacheOnly, $quota,
        );
    }

    /**
     * 控えを、手がかりの番号と名前（揃えた形）と、名前の逆引きで引く（#676 U3）。印の列でない値（印の無い自動採番の列）は捨てる。
     *
     * @param  Collection<int, list<ColumnDefine>>  $targets  印のある、読めない定義
     * @param  list<string>  $clueValues  手がかりの番号と名前
     * @return array{matches: list<array{id: int, identifier: string, title: string, matched_keys: list<string>}>, capped: bool}
     */
    private function scanRelatedIdentities(Ledger $source, Collection $targets, array $clueValues): array
    {
        $maxMatches = max(1, (int) config('ledgerleap.identity_rows.max_matches', 500));
        $maxScan = max(1, (int) config('ledgerleap.identity_rows.max_scan', 10000));
        $defineIds = $targets->keys()->map(fn ($id) => (int) $id)->all();

        $normalized = [];
        foreach ($clueValues as $value) {
            $key = self::normalizeIdentifier($value);
            if ($key !== '') {
                $normalized[$key] = true;
            }
        }

        $rows = [];
        if ($normalized !== []) {
            $found = DB::table('ledger_identity_values')
                ->where('tenant_id', (string) tenant()->getTenantKey())
                ->whereIn('ledger_define_id', $defineIds)
                ->whereIn('value', array_keys($normalized))
                ->where('ledger_id', '!=', $source->id)
                ->limit($maxScan)
                ->get(['ledger_id', 'ledger_define_id', 'column_id', 'value']);
            foreach ($found as $row) {
                $rows[] = ['ledger_id' => (int) $row->ledger_id, 'ledger_define_id' => (int) $row->ledger_define_id, 'column_id' => (int) $row->column_id, 'value' => (string) $row->value];
            }
        }
        array_push($rows, ...app(IdentityValueIndex::class)->lookup($source, $defineIds, $maxScan));

        $grouped = [];
        foreach ($rows as $row) {
            $markedIds = array_map(fn (ColumnDefine $c) => (int) $c->id, $targets->get($row['ledger_define_id'], []));
            if (! in_array($row['column_id'], $markedIds, true)) {
                continue;
            }
            $grouped[$row['ledger_id']][$row['value']] = true;
        }
        if ($grouped === []) {
            return ['matches' => [], 'capped' => false];
        }

        $ledgers = Ledger::query()->whereIn('id', array_keys($grouped))->get();
        $matches = [];
        foreach ($ledgers as $ledger) {
            $marked = $targets->get((int) $ledger->ledger_define_id);
            if ($marked === null) {
                continue;
            }
            $keys = [];
            $display = null;
            foreach (array_keys($grouped[$ledger->id]) as $key) {
                $row = $this->matchRow($ledger, $marked, (string) $key);
                if ($row !== null) {
                    $keys[] = (string) $key;
                    $display ??= $row;
                }
            }
            if ($display !== null) {
                $matches[] = ['at' => $ledger->updated_at?->getTimestamp() ?? 0, 'id' => (int) $ledger->id] + $display + ['matched_keys' => $keys];
            }
        }
        usort($matches, fn (array $a, array $b) => [$b['at'], $b['id']] <=> [$a['at'], $a['id']]);

        $capped = count($matches) > $maxMatches;

        return [
            'matches' => array_map(fn (array $m) => ['id' => $m['id'], 'identifier' => $m['identifier'], 'title' => $m['title'], 'matched_keys' => $m['matched_keys']], array_slice($matches, 0, $maxMatches)),
            'capped' => $capped,
        ];
    }

    /**
     * 読めない台帳ごとの件数（#676 U3、計画 3.2 と 5.3）。行を出さない記録を、台帳ごとの件数だけで示す。
     *
     * 番号と名前は、手がかりの値を OR にして 1 回の Groonga の検索で数える（識別の行と重なってもよい。印の無い列に書かれた記録も数える）。
     * 語は、先頭の `count_words` 個の 2 つ組（AND）を OR にして 1 回で数える。語が 2 つ未満なら数えない。
     * 意味で当たった記録は数えない。回数の枠は識別の行と同じもの（{@see self::attemptIdentityDisclosure()}）を 1 回使う。
     * 画面は遅れて読み込む（語が密な最悪で 6 秒）。
     *
     * 数えた結果は `cache_seconds` だけ覚える（鍵は `related-unreadable-counts:`、識別の行と同じ材料）。覚えた結果があれば、数え直さず回数も使わない。
     * `$cacheOnly` は描画用で、覚えた結果だけを読み、無ければ数えず回数も使わずに `expired` を立てる。
     * `$quota` が `paid` なら回数を使わず、`denied` なら `limited` を返す。使ったら `paid`、拒まれたら `denied` を立てる（{@see self::discloseIdentities()}）。
     *
     * @param  \ArrayObject<string, bool>|null  $quota
     * @return array{defines: list<array{define: LedgerDefine, numbers_and_names: int, words: int}>, words_used: list<string>, limited: bool, expired: bool}
     */
    public function countUnreadableByDefine(Ledger $source, User $user, string $channel, ?\ArrayObject $quota = null, bool $cacheOnly = false): array
    {
        $empty = ['defines' => [], 'words_used' => [], 'limited' => false, 'expired' => false];
        if (! tenancy()->initialized) {
            return $empty;
        }

        $readable = array_map('intval', $this->writableFolderRepository->getReadableFolderIds($user));
        $defines = LedgerDefine::query()
            ->where(function ($q) use ($readable) {
                $q->whereNull('folder_id');
                if ($readable !== []) {
                    $q->orWhereNotIn('folder_id', $readable);
                } else {
                    $q->orWhereNotNull('folder_id');
                }
            })
            ->get()
            ->keyBy('id');
        if ($defines->isEmpty()) {
            return $empty;
        }

        $nnValues = [];
        $words = [];
        foreach (app(RelatedClueExtractor::class)->extract($source) as $clue) {
            if ($clue['kind'] === 'word') {
                $words[] = (string) $clue['value'];
            } else {
                $nnValues[] = (string) $clue['value'];
            }
        }
        $nnValues = array_values(array_unique(array_filter($nnValues, fn (string $v) => trim($v) !== '')));
        $words = array_slice(array_values(array_unique($words)), 0, max(0, (int) config('ledgerleap.related_discovery.count_words', 5)));
        $useWords = count($words) >= 2;
        if ($nnValues === [] && ! $useWords) {
            return $empty;
        }

        $cacheKey = 'related-unreadable-counts:'.tenant()->getTenantKey().':'.$user->id.':'.md5(json_encode([$source->id, $source->updated_at?->getTimestamp(), $readable === [] ? [] : collect($readable)->sort()->values()->all(), $nnValues, $words]));
        if (is_array($kept = Cache::get($cacheKey))) {
            $byId = LedgerDefine::query()->whereIn('id', array_column($kept['defines'], 0))->get()->keyBy('id');
            $rows = [];
            foreach ($kept['defines'] as [$id, $a, $b]) {
                if ($byId->has($id) && $defines->has($id)) {
                    $rows[] = ['define' => $byId->get($id), 'numbers_and_names' => $a, 'words' => $b];
                }
            }

            return ['defines' => $rows, 'words_used' => $kept['words_used'], 'limited' => false, 'expired' => false];
        }
        if ($cacheOnly) {
            return ['expired' => true] + $empty;
        }
        if ($quota !== null && ($quota['denied'] ?? false)) {
            return ['limited' => true] + $empty;
        }
        if (! ($quota['paid'] ?? false)) {
            if (! $this->attemptIdentityDisclosure($user, $channel)) {
                if ($quota !== null) {
                    $quota['denied'] = true;
                }

                return ['limited' => true] + $empty;
            }
            if ($quota !== null) {
                $quota['paid'] = true;
            }
        }

        $options = [
            'filter' => $this->groongaScope($defines->keys()->map(fn ($id) => (int) $id)->all(), (int) $source->id),
            'limit' => 0,
            'output_columns' => '_key',
            'drilldown' => 'ledger_define_id',
            'drilldown_limit' => 1000,
        ];
        $nn = $nnValues === [] ? [] : $this->drilldownCounts(MroongaQuery::groongaSelect('ledgers', $nnValues, Ledger::GROONGA_MATCH_COLUMNS, $options));
        $wc = $useWords ? $this->drilldownCounts(MroongaQuery::groongaSelectPairs('ledgers', $words, Ledger::GROONGA_MATCH_COLUMNS, $options)) : [];

        $result = [];
        foreach ($defines as $id => $define) {
            $a = $nn[$id] ?? 0;
            $b = $wc[$id] ?? 0;
            if ($a > 0 || $b > 0) {
                $result[] = ['define' => $define, 'numbers_and_names' => $a, 'words' => $b];
            }
        }
        usort($result, fn (array $x, array $y) => [$y['numbers_and_names'] + $y['words'], $x['define']->id] <=> [$x['numbers_and_names'] + $x['words'], $y['define']->id]);

        $wordsUsed = $useWords ? $words : [];
        Cache::put($cacheKey, [
            'defines' => array_map(fn (array $r) => [(int) $r['define']->id, $r['numbers_and_names'], $r['words']], $result),
            'words_used' => $wordsUsed,
        ], max(1, (int) config('ledgerleap.identity_rows.cache_seconds', 600)));

        return ['defines' => $result, 'words_used' => $wordsUsed, 'limited' => false, 'expired' => false];
    }

    /**
     * ドリルダウンの応答から `[台帳定義の ID => 件数]` を取る。応答: `[[本体], [見出し, 型, [キー, 件数]...]]`。
     *
     * @return array<int, int>
     */
    private function drilldownCounts(string $command): array
    {
        $rows = MroongaQuery::groongaRun($command);
        $counts = [];
        foreach (array_slice($rows[1] ?? [], 2) as [$key, $n]) {
            $counts[(int) $key] = (int) $n;
        }

        return $counts;
    }

    /**
     * Groonga の `--filter`。TenantScope は効かないので、テナントを必ず書く。
     *
     * @param  list<int>  $defineIds
     */
    private function groongaScope(array $defineIds, int $sourceLedgerId): string
    {
        return 'tenant_id == '.MroongaQuery::groongaLiteral((string) tenant()->getTenantKey())
            .' && in_values(ledger_define_id, '.implode(', ', array_map('intval', $defineIds)).')'
            .' && _key != '.$sourceLedgerId;
    }

    /**
     * 識別の行を、REST と MCP へ返す形にする。識別番号と題と情報オーナー（名前とメール）だけ。記録の ID とリンクは入れない。
     * 画面（Web）は同じ行を {@see ChangeContactService} の単位のまま描く。
     *
     * @param  Collection<int, array{ledger: Ledger, identifier: string, title: string, matched_keys: list<string>}>  $rows
     * @return list<array{identifier: string, title: string, owners: list<array<string, mixed>>}>
     */
    public static function presentDisclosed(Collection $rows): array
    {
        $contacts = app(ChangeContactService::class);

        return $rows->map(fn (array $row) => [
            'identifier' => $row['identifier'],
            'title' => $row['title'],
            'owners' => OutsideSpaceHitService::presentOwners($contacts->units($row['ledger'])),
        ])->values()->all();
    }

    /** 印を付けた、読めない定義が 1 つでもあるか。回数を使う前の下見に使う。 @param  list<int>|null  $readableFolderIds */
    public function hasDisclosableDefines(User $user, ?array $readableFolderIds = null): bool
    {
        return tenancy()->initialized && $this->markedUnreadableDefines($user, $readableFolderIds)->isNotEmpty();
    }

    /** 下見の覚えを捨てる。台帳の定義が保存、削除されたときに呼ぶ（同じリクエストの中で定義が変わっても古い下見を返さない）。 */
    public function flushDefineMemo(): void
    {
        $this->unreadableMemo = [];
    }

    /**
     * 読めない定義のうち、印を付けられる型の列に印が立っているもの。`[定義の ID => 印の列]`。
     * 印の列が無い定義、`disclose_identity` が偽の列、印を付けられない型の列は入れない。
     *
     * @param  list<int>|null  $readableFolderIds
     * @return Collection<int, list<ColumnDefine>>
     */
    private function markedUnreadableDefines(User $user, ?array $readableFolderIds): Collection
    {
        $readable = array_map('intval', $readableFolderIds ?? $this->writableFolderRepository->getReadableFolderIds($user));

        // 1 回のリクエストの間は、同じ利用者と同じ読めるフォルダーの組み合わせの結果を覚える（このサービスは scoped）
        $sorted = $readable;
        sort($sorted);
        $memoKey = (tenancy()->initialized ? (string) tenant()->getTenantKey() : '-').':'.$user->id.':'.md5(json_encode($sorted));
        if (isset($this->unreadableMemo[$memoKey])) {
            return $this->unreadableMemo[$memoKey];
        }

        $defines = LedgerDefine::query()
            ->where(function ($q) use ($readable) {
                $q->whereNull('folder_id');
                if ($readable !== []) {
                    $q->orWhereNotIn('folder_id', $readable);
                } else {
                    $q->orWhereNotNull('folder_id');
                }
            })
            ->get(['id', 'folder_id', 'column_define']);

        $targets = [];
        foreach ($defines as $define) {
            $marked = [];
            foreach ($define->column_define as $index => $column) {
                if ($column->disclose_identity && ColumnDefine::canDiscloseType($column->type)) {
                    $marked[] = [$column->order ?? PHP_INT_MAX, $index, $column];
                }
            }
            if ($marked !== []) {
                // 列の並び（order）で整える。同じ order は定義の並びのまま
                usort($marked, fn (array $a, array $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
                $targets[(int) $define->id] = array_map(fn (array $m) => $m[2], $marked);
            }
        }

        return $this->unreadableMemo[$memoKey] = collect($targets);
    }

    /**
     * @return array{results: Collection<int, array{ledger: Ledger, score: float}>, rag_available: bool, error: string}
     */
    public function searchBySemantic(Ledger $ledger, ?User $user, int $sourceLedgerId, int $limit = 20): array
    {
        if (! config('rag.enabled', false)) {
            return [
                'results' => collect(),
                'rag_available' => false,
                'error' => '',
            ];
        }

        if (! $user) {
            return [
                'results' => collect(),
                'rag_available' => false,
                'error' => '',
            ];
        }

        $query = $this->buildSemanticQuery($ledger);
        if ($query === '') {
            return [
                'results' => collect(),
                'rag_available' => false,
                'error' => '',
            ];
        }

        try {
            $ragResults = $this->ragSearchService->searchLedgers(
                query: $query,
                limit: $limit,
                filters: ['user' => $user],
                // 記録の本文を問い合わせにして索引を引く。接頭辞はモデルの設定が決める（#676）
                purpose: EmbeddingPurpose::RecordMatch,
                excludeLedgerIds: [$sourceLedgerId],
            );

            if (empty($ragResults)) {
                return [
                    'results' => collect(),
                    'rag_available' => true,
                    'error' => '',
                ];
            }

            $scoreMap = [];
            foreach ($ragResults as $result) {
                $id = (int) $result['ledger_id'];
                if ($id === $sourceLedgerId) {
                    continue;
                }
                $scoreMap[$id] = $result['max_score'];
            }

            if (empty($scoreMap)) {
                return [
                    'results' => collect(),
                    'rag_available' => true,
                    'error' => '',
                ];
            }

            $ledgerIds = array_keys($scoreMap);
            $ledgers = Ledger::whereIn('id', $ledgerIds)
                ->with(['define', 'define.folder'])
                ->get()
                ->keyBy('id');

            $results = collect($ledgerIds)->map(function (int $id) use ($ledgers, $scoreMap) {
                $relatedLedger = $ledgers->get($id);
                if (! $relatedLedger) {
                    return null;
                }

                return [
                    'ledger' => $relatedLedger,
                    'score' => $scoreMap[$id],
                ];
            })->filter()->values();

            return [
                'results' => $results,
                'rag_available' => true,
                'error' => '',
            ];
        } catch (\Throwable $e) {
            return [
                'results' => collect(),
                'rag_available' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * @param  Collection<int, array{ledger: Ledger, matched_keys: array<int, array<string, string>>}>  $identifiers
     * @param  Collection<int, array{ledger: Ledger, score: float}>  $semantics
     * @return array<int, array{ledger: Ledger, reason: string, score: float|null, matched_keys: array<int, array<string, string>>}>
     */
    public function mergeResults(Collection $identifiers, Collection $semantics): array
    {
        $merged = [];

        foreach ($identifiers as $item) {
            $ledger = $item['ledger'];
            $merged[$ledger->id] = [
                'ledger' => $ledger,
                'reason' => 'identifier',
                'score' => null,
                'matched_keys' => $item['matched_keys'],
            ];
        }

        foreach ($semantics as $item) {
            $ledger = $item['ledger'];
            $score = $item['score'];

            if (isset($merged[$ledger->id])) {
                $merged[$ledger->id]['reason'] = 'both';
                $merged[$ledger->id]['score'] = $score;

                continue;
            }

            $merged[$ledger->id] = [
                'ledger' => $ledger,
                'reason' => 'semantic',
                'score' => $score,
                'matched_keys' => [],
            ];
        }

        $result = array_values($merged);
        usort($result, function (array $a, array $b) {
            $scoreA = $a['score'] ?? -1.0;
            $scoreB = $b['score'] ?? -1.0;

            return $scoreB <=> $scoreA;
        });

        return $result;
    }

    /**
     * 合流した結果を 2 群に分ける（一覧の右のパネルと詳細のタブが同じ分け方を使う）。
     * 識別番号が関わるもの（identifier、both）が「識別番号の一致」、意味検索だけのものが「意味の近い候補」。
     * 各群の中は、渡された並び（近さの高い順、識別番号だけの一致は末尾）を保つ。mergeResults の並びは変えない。
     *
     * @param  array<int, array{ledger: Ledger, reason: string, score: float|null, matched_keys: array<int, array<string, string>>}>  $merged
     * @return array{identifiers: array<int, array<string, mixed>>, semantics: array<int, array<string, mixed>>}
     */
    public static function splitByGroup(array $merged): array
    {
        $items = collect($merged);

        return [
            'identifiers' => $items->filter(fn ($i) => in_array($i['reason'], ['identifier', 'both'], true))->values()->all(),
            'semantics' => $items->filter(fn ($i) => $i['reason'] === 'semantic')->values()->all(),
        ];
    }

    /**
     * 利用者が、開いた記録のテナントに所属しているか（計画 10.1）。所属していなければ、読めない側（識別の行と件数）を呼ばない。
     * 読めない側の 2 つの関数は、読めるフォルダーが無いと全部の定義を読めないものとして扱うので、所属外のスペースから呼ぶと名前で行が出てしまう。
     * 画面（`DiscoversRelatedRecords`）と MCP（`GetRelatedLedgersTool`）が同じこの判定を通る。
     */
    public function belongsToSourceTenant(Ledger $ledger, User $user): bool
    {
        if (! tenancy()->initialized || ! $ledger->tenant_id) {
            return false;
        }

        return (string) tenant()->getTenantKey() === (string) $ledger->tenant_id
            && app(TenantAccessService::class)->getAccessibleTenants($user)->contains(fn ($t) => (string) $t->id === (string) $ledger->tenant_id);
    }
}
