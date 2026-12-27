<?php

namespace App\Services\Search;

use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ChangeContactService;
use App\Services\Ledger\RelatedLedgerService;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * 読めない範囲の、キーワード検索の件数と問い合わせ先（#472、#689、ADR 4、ADR 10）。
 *
 * 読めない範囲は 2 つある。所属していないスペース（`spaces`）と、所属するスペースの中の読めない台帳（`unreadable`）である。
 * 記録の中身を読めない人にも、あることと聞く先は知らせる。結果から黙って落とすと「無い」と受け取られるためである。
 * 所属するスペースで読めるのは、`view_ledgers` とフォルダーの READ の両方がある台帳だけとする（{@see UserService::readableFolderIdsForLedgers()}）。
 *
 * 返すのは、スペースの名前、当たった件数、情報オーナー（3 単位の人）だけである。
 * 台帳名、記録の ID、記録へのリンク、中身は返さない（ADR 3 決定 1）。中身を返す口（検索、一覧、詳細）からは呼ばない。
 * Web（`/l/`）、REST（`/api/v1/search`）、MCP（`SearchLedgersTool`）は、同じこのサービスを通る。
 *
 * 例外は識別の行（#661、ADR 10 §4）。検索語が、列の印（`disclose_identity`）を付けた列の値と完全に同じときだけ、
 * その識別番号と題（印の列の値）を `identities` に添える。判定は {@see RelatedLedgerService::scanDisclosedIdentities()} の 1 か所にあり、
 * 回数の上限は件数とは別の入れ物（`ledgerleap.identity_rows`）で数える。リンクと記録の ID は返さない。
 *
 * 数えるのはキーワード一致だけで、意味検索は数えない（ADR 4 批判 6）。
 * 件数は Groonga の drilldown で数える（`MroongaQuery::groongaSelect()`、#479 の共通の部品）。
 * SQL の GROUP BY は 50 万件で、全件に当たる語が 35 s かかったためである（`2026-12-07_s3a-lookup/scale-100x.md`）。
 * 1 つのスペースの一致が `max_count` を超えたら、件数は返さず `many` を立てる（Web、REST、MCP とも同じ形）。
 *
 * `spaces` から外すもの: 別々の組織の設定（`ledgerleap.outside_space_hits.spaces_are_departments` が false）、
 * 開示から外したスペース（`Tenant::isExcludedFromDisclosure()`）、自分が所属するスペース。
 * `unreadable` は、別々の組織の設定では外さない。同じスペースの中の話で、他の組織へは何も出ないためである。開示から外したスペースは同じく外す。
 */
class OutsideSpaceHitService
{
    public const CHANNEL_WEB = 'web';

    public const CHANNEL_REST = 'rest';

    public const CHANNEL_MCP = 'mcp';

    public function __construct(
        private readonly TenantAccessService $tenantAccess,
        private readonly ChangeContactService $contacts,
        private readonly RelatedLedgerService $related,
        private readonly UserService $users,
    ) {}

    /**
     * @param  string  $channel  web、rest、mcp。AI エージェント（rest、mcp）は人より厳しい回数の上限を受ける
     * @param  int  $identityOffset  識別の行の読み始め（REST、MCP。全スペース共通）。1 以上のときは、覚えた結果から切り出す
     * @param  int|null  $identityLimit  識別の行の 1 ページの件数（null なら {@see RelatedLedgerService::identityPerPage()}）
     * @param  array<string, int>  $identityPages  Web のスペースごとのページ（スペース ID => 1 始まりのページ）。2 以上は覚えた結果から切り出す
     * @return array{enabled: bool, limited: bool, identity_limited: bool, spaces: list<array<string, mixed>>, unreadable: list<array<string, mixed>>} 行の形は {@see self::spaceRow()}。`enabled` は `spaces` を数える設定か
     */
    public function forUser(User $user, string $term, string $channel = self::CHANNEL_WEB, int $identityOffset = 0, ?int $identityLimit = null, array $identityPages = []): array
    {
        $departments = (bool) config('ledgerleap.outside_space_hits.spaces_are_departments');
        $empty = ['enabled' => $departments, 'limited' => false, 'identity_limited' => false, 'spaces' => [], 'unreadable' => []];

        $terms = MroongaQuery::splitTerms($term);
        if ($terms === []) {
            return $empty;
        }

        if (! $this->attempt($user, $channel)) {
            return ['limited' => true] + $empty;
        }

        $started = microtime(true);
        $own = $this->tenantAccess->getAccessibleTenants($user)->pluck('id')->map(fn ($id) => (string) $id)->all();

        // 件数は Groonga の drilldown で数える。SQL の GROUP BY は 50 万件で 10 s かかる（#472 の記録）
        $counted = $this->countByTenant($terms);
        $hits = $departments ? array_diff_key($counted, array_flip($own)) : [];
        $ownHits = array_intersect_key($counted, array_flip($own));

        $tenants = $counted === [] ? collect() : tenancy()->central(fn () => Tenant::query()->whereIn('id', array_keys($hits + $ownHits))->get()->keyBy('id'));
        $perPage = $identityLimit !== null ? max(1, $identityLimit) : RelatedLedgerService::identityPerPage();
        $offsetOf = fn (string $tenantId): int => isset($identityPages[$tenantId])
            ? (min(1_000_000, max(1, (int) $identityPages[$tenantId])) - 1) * $perPage
            : max(0, $identityOffset);
        // 識別の行は、検索ごとに回数を 1 つだけ使う（スペースの数だけ使わない）。印を付けた定義が無ければ使わない
        $quota = new \ArrayObject(['paid' => false, 'denied' => false]);
        $identityLimited = false;
        $maxSpaces = (int) config('ledgerleap.outside_space_hits.max_spaces');

        $spaces = [];
        foreach ($hits as $tenantId => $count) {
            if (count($spaces) >= $maxSpaces) {
                break;
            }
            $tenant = $tenants->get((string) $tenantId);
            // 開示から外したスペースは、件数にも責任の層にも出さない（外す方が先に効く）
            if (! $tenant || $tenant->isExcludedFromDisclosure()) {
                continue;
            }
            // 所属しないスペースでは、読めるフォルダーは無い
            $spaces[] = $this->spaceRow($user, $tenant, $term, $terms, $count, [], null, $channel, $offsetOf((string) $tenantId), $perPage, $quota, $identityLimited);
        }

        $unreadable = [];
        foreach (array_keys($ownHits) as $tenantId) {
            if (count($unreadable) >= $maxSpaces) {
                break;
            }
            $tenant = $tenants->get((string) $tenantId);
            if (! $tenant || $tenant->isExcludedFromDisclosure()) {
                continue;
            }
            [$readable, $defineIds] = $tenant->run(function () use ($user): array {
                $readable = array_map('intval', $this->users->readableFolderIdsForLedgers($user));

                return [$readable, LedgerDefine::query()
                    ->where(fn ($q) => $q->whereNull('folder_id')->orWhereNotIn('folder_id', $readable))
                    ->pluck('id')->map(fn ($id) => (int) $id)->all()];
            });
            $count = $defineIds === [] ? 0 : $this->countInDefines($tenant, $terms, $defineIds);
            if ($count > 0) {
                $unreadable[] = $this->spaceRow($user, $tenant, $term, $terms, $count, $readable, $defineIds, $channel, $offsetOf((string) $tenantId), $perPage, $quota, $identityLimited);
            }
        }

        $manySpaces = count(array_filter([...$spaces, ...$unreadable], fn (array $space) => $space['many']));
        Log::channel('performance')->info('[outside-space-hits]', [
            'channel' => $channel,
            'spaces_counted' => count($hits),
            'spaces_returned' => count($spaces),
            'unreadable_returned' => count($unreadable),
            'hits_total' => array_sum($hits),
            'hits_max' => $hits === [] ? 0 : max($hits),
            'ms' => (int) round((microtime(true) - $started) * 1000),
            'cut' => $manySpaces > 0,
            'cut_spaces' => $manySpaces,
        ]);

        return ['spaces' => $spaces, 'unreadable' => $unreadable, 'identity_limited' => $identityLimited] + $empty;
    }

    /**
     * 1 つのスペースの行を作り、検索されたスペースに記録を残す。
     *
     * @param  list<string>  $terms
     * @param  list<int>  $readable  そのスペースで読めるフォルダー
     * @param  list<int>|null  $defineIds  数えた台帳（所属するスペースの読めない台帳）。null は所属しないスペースの全部
     * @param  \ArrayObject<string, bool>  $quota
     * @return array{tenant_id: string, name: string, count: int|null, many: bool, units: list<array<string, mixed>>, identities: list<array{identifier: string, title: string}>, identity_total: int, identity_capped: bool, identity_offset: int, identity_limit: int}
     */
    private function spaceRow(User $user, Tenant $tenant, string $term, array $terms, int $count, array $readable, ?array $defineIds, string $channel, int $offset, int $perPage, \ArrayObject $quota, bool &$identityLimited): array
    {
        $many = $count > (int) config('ledgerleap.outside_space_hits.max_count');
        // 印の列の完全一致だけを、読めない定義から調べる
        $disclosed = $tenant->run(function () use ($user, $term, $readable, $channel, $quota, &$identityLimited, $offset, $perPage): array {
            $none = ['rows' => collect(), 'total' => 0, 'capped' => false];
            if (! $this->related->hasDisclosableDefines($user, $readable)) {
                return $none;
            }
            // 回数が拒否された検索では、ページ送りの位置に関わらず、どのスペースも空にする
            if ($quota['denied']) {
                $identityLimited = true;

                return $none;
            }
            // 覚えた結果が無いときの検索し直しは、必ず回数を確かめる。回数は検索ごとに 1 つだけ使う（$quota を共有する）
            $result = $this->related->discloseIdentities([trim($term) => []], $user, 0, $channel, $readable, $offset, $perPage, reuse: $offset > 0, quota: $quota);
            if ($result['limited']) {
                $identityLimited = true;

                return $none;
            }

            return ['rows' => $result['rows']->map(fn (array $row) => ['identifier' => $row['identifier'], 'title' => $row['title']])->values(), 'total' => $result['total'], 'capped' => $result['capped']];
        });
        $identities = $disclosed['rows']->all();
        $this->record($user, $tenant, $term, $many ? null : $count, $channel, count($identities), $defineIds !== null);

        return [
            'tenant_id' => (string) $tenant->id,
            'name' => (string) ($tenant->name ?? $tenant->id),
            // 上限を超えたら件数は返さない。Web、REST、MCP とも同じ形（count が null、many が true）
            'count' => $many ? null : $count,
            'many' => $many,
            'units' => $this->unitsFor($tenant, $terms, $defineIds),
            // 識別番号の完全一致のときだけ、列の印を付けた識別番号と題（#661）。リンクと記録の ID は持たない
            'identities' => $identities,
            'identity_total' => $disclosed['total'],
            'identity_capped' => $disclosed['capped'],
            'identity_offset' => $offset,
            'identity_limit' => $perPage,
        ];
    }

    /**
     * REST と MCP へ返す形。人の名前、メール、日付、役目だけで、台帳名と記録の ID とリンクは入れない。
     *
     * 識別の行（`identities`）は、識別番号と題だけ。記録の ID とリンクは入れない。
     *
     * @param  array{enabled: bool, limited: bool, identity_limited?: bool, spaces: list<array<string, mixed>>, unreadable?: list<array<string, mixed>>}  $result
     * @return array{limited: bool, identity_limited: bool, spaces: list<array<string, mixed>>, unreadable: list<array<string, mixed>>}
     */
    public static function present(array $result): array
    {
        $rows = static fn (array $spaces): array => array_map(static fn (array $space) => [
            'space_id' => $space['tenant_id'],
            'space_name' => $space['name'],
            'hit_count' => $space['count'],
            'many' => $space['many'],
            'identities' => array_map(static fn (array $row) => ['identifier' => $row['identifier'], 'title' => $row['title']], $space['identities'] ?? []),
            'identity_total' => (int) ($space['identity_total'] ?? 0),
            'identity_capped' => (bool) ($space['identity_capped'] ?? false),
            'identity_offset' => (int) ($space['identity_offset'] ?? 0),
            'identity_limit' => (int) ($space['identity_limit'] ?? RelatedLedgerService::identityPerPage()),
            'owners' => self::presentOwners($space['units']),
        ], $spaces);

        return ['limited' => $result['limited'], 'identity_limited' => (bool) ($result['identity_limited'] ?? false), 'spaces' => $rows($result['spaces']), 'unreadable' => $rows($result['unreadable'] ?? [])];
    }

    /**
     * 情報オーナーの 3 単位を、REST と MCP へ返す形（名前とメールだけ）にする。
     *
     * @param  list<array<string, mixed>>  $units  `ChangeContactService::units()` の戻り
     * @return list<array{unit: string, people: list<array{name: string, email: string}>}>
     */
    public static function presentOwners(array $units): array
    {
        return array_map(static fn (array $unit) => [
            'unit' => $unit['unit'],
            'people' => collect([$unit['creator'], $unit['modifier']])
                ->merge(collect($unit['holders'])->pluck('user'))
                ->filter()->unique('id')
                ->map(static fn (User $person) => [
                    'name' => ChangeContactService::displayName($person),
                    'email' => $person->email,
                ])->values()->all(),
        ], $units);
    }

    /**
     * スペースごとの一致件数（所属するスペースも含む）。Groonga の drilldown で数え、`[スペース ID => 件数]` を件数の多い順に返す。
     *
     * @param  list<string>  $terms
     * @return array<string, int>
     */
    private function countByTenant(array $terms): array
    {
        $rows = $this->groonga(MroongaQuery::groongaSelect('ledgers', $terms, Ledger::GROONGA_MATCH_COLUMNS, [
            'limit' => 0,
            'output_columns' => '_key',
            'drilldown' => 'tenant_id',
            'drilldown_sortby' => '-_nsubrecs',
            'drilldown_limit' => 1000,
        ]));

        // 応答: [[本体の見出し], [ドリルダウンの見出し, 列の型, [キー, 件数]...]]
        $counts = [];
        foreach (array_slice($rows[1] ?? [], 2) as [$key, $n]) {
            $counts[(string) $key] = (int) $n;
        }

        return $counts;
    }

    /**
     * 1 つのスペースの、決まった台帳の中の一致件数。応答の本体の先頭は `[件数]`。
     *
     * @param  list<string>  $terms
     * @param  list<int>  $defineIds
     */
    private function countInDefines(Tenant $tenant, array $terms, array $defineIds): int
    {
        $rows = $this->groonga(MroongaQuery::groongaSelect('ledgers', $terms, Ledger::GROONGA_MATCH_COLUMNS, [
            'filter' => $this->scope($tenant, $defineIds),
            'limit' => 0,
            'output_columns' => '_key',
        ]));

        return (int) ($rows[0][0][0] ?? 0);
    }

    /**
     * Groonga の `--filter`。TenantScope は効かないので、テナントを必ず書く。
     *
     * @param  list<int>|null  $defineIds
     */
    private function scope(Tenant $tenant, ?array $defineIds): string
    {
        return 'tenant_id == '.MroongaQuery::groongaLiteral((string) $tenant->id)
            .($defineIds === null ? '' : ' && in_values(ledger_define_id, '.implode(', ', array_map('intval', $defineIds)).')');
    }

    /**
     * 当たった記録のうち、直近に変わった 1 件の情報オーナー（単位 1 から 3）。単位は小さい順。
     * 複数当たるときの単位 1 は、直近の記録の人とする（モックの仮定、R4）。
     * 直近の 1 件は Groonga の並べ替えで引く。SQL の ORDER BY は、全件に当たる語で 25 s かかった（#472 の記録）。
     *
     * @param  list<string>  $terms
     * @param  list<int>|null  $defineIds
     * @return list<array<string, mixed>>
     */
    private function unitsFor(Tenant $tenant, array $terms, ?array $defineIds): array
    {
        $rows = $this->groonga(MroongaQuery::groongaSelect('ledgers', $terms, Ledger::GROONGA_MATCH_COLUMNS, [
            'filter' => $this->scope($tenant, $defineIds),
            'sortby' => '-updated_at',
            'limit' => 1,
            // 記録の ID は _key。_id は Groonga の内部の番号で、削除のあとに ID とずれる（開発の DB で 6,112 件中 6,074 件、#676）
            'output_columns' => '_key',
        ]));
        $id = $rows[0][2][0] ?? null;

        return $id === null ? [] : $tenant->run(function () use ($id) {
            $latest = Ledger::query()->find((int) $id);

            return $latest ? $this->contacts->units($latest) : [];
        });
    }

    /**
     * `mroonga_command()` で Groonga のコマンドを流し、応答の JSON を配列で返す。
     *
     * @return array<int, mixed>
     */
    private function groonga(string $command): array
    {
        $row = DB::selectOne('select mroonga_command(?) as r', [$command]);
        $decoded = json_decode((string) ($row->r ?? ''), true);

        return is_array($decoded) ? $decoded : [];
    }

    /** 回数の上限。人と AI エージェントで分ける。上限を超えたら数えない。 */
    private function attempt(User $user, string $channel): bool
    {
        $agent = $channel !== self::CHANNEL_WEB;
        $max = (int) config($agent
            ? 'ledgerleap.outside_space_hits.limit_per_minute_agent'
            : 'ledgerleap.outside_space_hits.limit_per_minute_human');

        return RateLimiter::attempt('outside-space-hits:'.($agent ? 'agent:' : 'human:').$user->id, $max, static fn () => true, 60);
    }

    /** 読めない範囲を数えた検索の記録。検索されたスペースの管理者と監査が見られる（ADR 4 批判 1）。`$ownSpace` は所属するスペースの読めない台帳。 */
    private function record(User $user, Tenant $tenant, string $term, ?int $count, string $channel, int $identityRows, bool $ownSpace): void
    {
        $tenant->run(function () use ($user, $term, $count, $channel, $identityRows, $ownSpace) {
            $name = $ownSpace ? 'unreadable_search' : 'cross_space_search';
            activity($name)
                ->causedBy($user)
                ->event($name)
                ->withProperties([
                    'severity' => 'info',
                    // `channel` は活動記録の共通の印（画面、コンソール、API）が使う名前なので、検索の口は via と呼ぶ
                    'via' => $channel,
                    'term' => mb_substr(trim($term), 0, 100),
                    'hit_count' => $count,
                    'many' => $count === null,
                    // 識別の行を返した検索も、同じ記録に含める（#661）。数だけを残し、識別番号と題は残さない（BI 転送へ値を流さない）
                    'identity_rows' => $identityRows,
                ])
                ->log(__($ownSpace ? 'ledger.outside_hits.activity_log_own' : 'ledger.outside_hits.activity_log'));
        });
    }
}
