<?php

namespace App\Services;

use App\Jobs\RefreshColumnNameSuggestionsCache;
use App\Models\Folder;
use App\Models\LedgerDefine;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * 台帳定義の列名候補を、全テナント横断の既存列から集計するサービス。
 *
 * 目的は Elasticsearch のキー（フィールド）削減であり、LedgerLeap の閲覧権限とは別の軸で
 * 列名という語彙を全社の共有資産として扱う（ADR
 * 内部の設計メモ）。
 * そのため {@see LedgerDefine::withoutTenancy()} で意図して TenantScope を外す。
 *
 * 返してよいのは列名・入力形式・使用数（同じ列名と形式の組を持つ定義の数）だけであり、
 * テナント、定義、フォルダの ID や名前は一切含めない。
 *
 * 実効秘密区分（{@see ConfidentialityLevelService::getEffectiveLevel()}）が「全体開示
 * (public)」以外の定義は、候補の母集団と使用数の両方から除外する（フォルダからの継承を含む）。
 *
 * 実測（開発 DB、テナント 30 件・定義 7,020 件・平均列数 10 で計測）:
 * - {@see ConfidentialityLevelService::getEffectiveLevel()} を定義ごとに呼ぶ素朴な実装は
 *   Folder リレーションの遅延読み込みが定義単位の N+1 になり、約 14.8 秒かかった。
 * - フォルダを一括取得してメモ化した親探索に置き換えると約 2.3 秒まで縮んだが、
 *   入力のたびに走らせるには依然として遅い。
 *
 * キャッシュ戦略（stale-while-revalidate、コードレビュー指摘 #1 対応）:
 * - 集計結果は Redis（本番）へキャッシュし、TTL 経過では消さない。
 * - 台帳定義またはフォルダの秘密区分・親子関係に関わる変更があっても、キャッシュは
 *   その場では消さない。{@see self::queueCacheRefresh()} が {@see RefreshColumnNameSuggestionsCache}
 *   ジョブをキューへ積み、そのジョブが集計をバックグラウンドで作り直して上書きする。
 *   作り直しが終わるまで、利用者は直前の（数秒古い）集計を見続ける。
 * - キャッシュが本当に空のとき（初回のみ）だけ、同期で計算してキャッシュへ入れる。
 *   その同期計算はロック（{@see self::CACHE_KEY} と対の {@see self::LOCK_KEY}）で
 *   多重実行を防ぐ（tenant-aware-cache-design スキルの stampede protection）。
 * - ロック取得がタイムアウトした場合（コードレビュー指摘 #2 対応）は例外を投げず、
 *   候補 0 件・警告なしへ落として `Log::warning` を残す。列名候補は無くても
 *   台帳の列を保存できる機能のため、画面をエラーにする理由が無い。
 *
 * キャッシュストアはコンストラクタで受け取る（コードレビュー指摘 #4 対応）。省略時は
 * `Cache::store()`（テナントタグを付けない素のストア。tenant-aware-cache-design スキルの
 * 「Global Shared Cache」）を使う。`Illuminate\Contracts\Cache\Repository` はコンテナに
 * 束縛済みのため、このクラスをコンテナ経由（`app()` / 型宣言のみのオートワイヤ）で
 * 解決すると `cache.store` バインディングが注入され、テナント初期化中はテナントタグ付きの
 * ラッパーに化ける（CacheManager の罠）。そのため呼び出し側は常に `new` で生成する。
 */
class ColumnNameSuggestionService
{
    /**
     * 候補として返す最大件数（ADR: 上位 8 件まで）。
     */
    private const MAX_SUGGESTIONS = 8;

    public const CACHE_KEY = 'column_name_suggestions:aggregated';

    public const LOCK_KEY = 'lock:column_name_suggestions:aggregated';

    /**
     * TTL は無効化の主手段ではない（バックグラウンドジョブが上書きする）ため長めに取る。
     * ジョブが何らかの理由で動かなくなった場合の最終的なフォールバックとしてのみ働く。
     */
    private const CACHE_TTL = 86400;

    private readonly Repository $cache;

    private readonly int $lockWaitSeconds;

    public function __construct(?Repository $cache = null, int $lockWaitSeconds = 5)
    {
        $this->cache = $cache ?? Cache::store();
        $this->lockWaitSeconds = $lockWaitSeconds;
    }

    /**
     * 入力形式（$type）が一致し、入力文字列（$query）に部分一致する列名候補を、
     * 使用数の多い順に上位 {@see self::MAX_SUGGESTIONS} 件返す。
     *
     * @return array<int, array{name: string, type: string, count: int}>
     */
    public function suggest(string $type, string $query): array
    {
        $query = trim($query);

        if ($query === '') {
            return [];
        }

        $namesForType = $this->aggregatedCounts()[$type] ?? [];

        $matches = [];
        foreach ($namesForType as $name => $count) {
            if (mb_stripos($name, $query) !== false) {
                $matches[$name] = $count;
            }
        }

        arsort($matches);

        $result = [];
        foreach (array_slice($matches, 0, self::MAX_SUGGESTIONS, true) as $name => $count) {
            $result[] = ['name' => $name, 'type' => $type, 'count' => $count];
        }

        return $result;
    }

    /**
     * 指定した列名が、$excludeType 以外の入力形式で既に使われていれば、その形式の一覧を返す。
     * 同名異型の警告に使う（保存は止めない）。
     *
     * @return array<int, string>
     */
    public function typesUsedFor(string $name, ?string $excludeType = null): array
    {
        $name = trim($name);

        if ($name === '') {
            return [];
        }

        $types = [];
        foreach ($this->aggregatedCounts() as $type => $namesForType) {
            if ($type === $excludeType) {
                continue;
            }

            if (array_key_exists($name, $namesForType)) {
                $types[] = $type;
            }
        }

        return $types;
    }

    /**
     * 台帳定義またはフォルダの保存・削除に伴い、バックグラウンドでの再集計をキューへ積む。
     * 既存のキャッシュはその場では消さない（stale-while-revalidate。クラス docblock 参照）。
     * ジョブは {@see ShouldBeUnique} により多重投入を抑える。
     */
    public static function queueCacheRefresh(): void
    {
        // 呼び出し前のテナント文脈を覚えておく。このジョブは意図してテナント非依存
        // （全社横断の集計）だが、キュー接続が同期実行（ローカル/テスト、config/queue.php
        // の `sync`）のときは dispatch() がジョブをその場で処理し、Stancl Tenancy の
        // QueueTenancyBootstrapper がテナント情報を持たないジョブの実行前後で
        // tenancy()->end() を呼ぶ。呼び出し元がテナント文脈の中にいた場合、この
        // dispatch() 呼び出し 1 行だけでテナント文脈が失われてしまうため、明示的に戻す。
        // 実運用（QUEUE_CONNECTION=redis）ではジョブは別プロセスのワーカーで動くため
        // この現象自体が起きず、下の復元は no-op になる。
        $tenant = tenancy()->initialized ? tenant() : null;

        RefreshColumnNameSuggestionsCache::dispatch();

        if ($tenant && ! tenancy()->initialized) {
            tenancy()->initialize($tenant);
        }
    }

    /**
     * 集計をやり直してキャッシュへ書き戻す。{@see RefreshColumnNameSuggestionsCache} から呼ぶ。
     * ジョブ自体が一意化されているため、ここではロックを取らない。
     */
    public function refreshCache(): void
    {
        $this->cache->put(self::CACHE_KEY, $this->computeAggregatedCounts(), self::CACHE_TTL);
    }

    /**
     * type => [name => count] の集計をキャッシュ越しに返す。
     *
     * キャッシュに値があれば（古くても）そのまま返す。無効化はバックグラウンドジョブが
     * 上書きする形で行われるため、読み出し側は待たない。
     * キャッシュが本当に空のとき（初回、または TTL 満了かつジョブが動いていない場合）だけ、
     * ロックを取って同期計算する。ロック取得に失敗したら空を返す（クラス docblock 参照）。
     *
     * @return array<string, array<string, int>>
     */
    private function aggregatedCounts(): array
    {
        $cached = $this->cache->get(self::CACHE_KEY);

        if ($cached !== null) {
            return $cached;
        }

        try {
            return $this->cache->lock(self::LOCK_KEY, 10)->block($this->lockWaitSeconds, function () {
                // ロック待ちの間に別プロセスが計算を終えているかもしれない
                $cached = $this->cache->get(self::CACHE_KEY);

                if ($cached !== null) {
                    return $cached;
                }

                $result = $this->computeAggregatedCounts();
                $this->cache->put(self::CACHE_KEY, $result, self::CACHE_TTL);

                return $result;
            });
        } catch (LockTimeoutException $exception) {
            Log::warning('ColumnNameSuggestionService: 集計ロックの取得がタイムアウトしたため、列名候補を空で返す', [
                'exception' => $exception->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * 全テナントの LedgerDefine を横断し、実効秘密区分が public の定義に限って
     * type => name => count を集計する。
     *
     * フォルダの秘密区分は先に一括取得してメモ化した親探索で解決する。
     * {@see ConfidentialityLevelService::getEffectiveLevel()} を定義ごとに呼ぶと
     * Folder リレーションの遅延読み込みが N+1 になるため使わない（実測はクラス docblock）。
     *
     * @return array<string, array<string, int>>
     */
    private function computeAggregatedCounts(): array
    {
        $defaultLevel = (string) config('confidentiality.default_level', 'public');

        $folders = Folder::withoutTenancy()
            ->select(['id', 'tenant_id', 'parent_id', 'confidentiality_level'])
            ->get()
            ->keyBy(fn (Folder $folder) => $folder->tenant_id.':'.$folder->id);

        $folderLevelMemo = [];

        $resolveFolderLevel = function (?string $tenantId, ?int $folderId) use (
            &$resolveFolderLevel,
            &$folderLevelMemo,
            $folders,
            $defaultLevel
        ): string {
            if ($folderId === null) {
                return $defaultLevel;
            }

            $mapKey = $tenantId.':'.$folderId;

            if (array_key_exists($mapKey, $folderLevelMemo)) {
                return $folderLevelMemo[$mapKey];
            }

            $folder = $folders->get($mapKey);

            if (! $folder) {
                return $folderLevelMemo[$mapKey] = $defaultLevel;
            }

            if ($folder->confidentiality_level) {
                return $folderLevelMemo[$mapKey] = $folder->confidentiality_level;
            }

            return $folderLevelMemo[$mapKey] = $resolveFolderLevel($tenantId, $folder->parent_id);
        };

        $counts = [];

        LedgerDefine::withoutTenancy()
            ->select(['id', 'tenant_id', 'folder_id', 'column_define', 'confidentiality_level'])
            ->orderBy('id')
            ->chunkById(500, function ($chunk) use (&$counts, $resolveFolderLevel): void {
                foreach ($chunk as $ledgerDefine) {
                    $level = $ledgerDefine->confidentiality_level
                        ?: $resolveFolderLevel($ledgerDefine->tenant_id, $ledgerDefine->folder_id);

                    if ($level !== 'public') {
                        continue;
                    }

                    $seenInDefinition = [];

                    foreach ($ledgerDefine->column_define as $column) {
                        $name = trim((string) $column->name);

                        if ($name === '') {
                            continue;
                        }

                        $type = (string) $column->type;
                        $dedupKey = $type."\0".$name;

                        if (isset($seenInDefinition[$dedupKey])) {
                            continue;
                        }

                        $seenInDefinition[$dedupKey] = true;
                        $counts[$type][$name] = ($counts[$type][$name] ?? 0) + 1;
                    }
                }
            });

        return $counts;
    }
}
