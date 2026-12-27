<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * VLM backend の障害を検知し、一時的にその backend への投入を止める回路ブレーカー。
 *
 * 状態は Cache::store()（素ストア）に永続化し、キュー worker やジョブをまたいで共有する。
 * Cache::store() を意図的に使うのは、テナント初期化中でも CB 状態をグローバルに共有し、
 * 半開トークンの排他を全テナント横断で効かせるためである。
 * このアプリは tenancy の bootstrapper を使っておらず、ファサード直呼びにもテナントタグは
 * 付かない（#624）。それでも将来タグ付けを有効にすると CB 状態と lock がテナントごとに
 * 分離して壊れるため、テナント横断で共有する意図はここに残す。
 * テナント横断で共有する旨は tests/Unit/Services/VlmClientServiceFallbackTest.php の
 * circuit_breaker_state_is_shared_across_tenants が固定する。
 */
class VlmCircuitBreaker
{
    private const KEY_PREFIX = 'vlm_cb:';

    /**
     * 半開トークン lock TTL への安全マージン（秒）。
     *
     * waitUntilReady はループ内で health チェック（最大 5 秒）を 1 回分
     * オーバーランし得る。プローブ上限の推定にこれだけの余裕を足し、
     * lock TTL がプローブ所要時間の厳密な上界になるようにする。
     */
    private const LOCK_TTL_MARGIN_SECONDS = 30;

    private int $failureThreshold;

    private int $cooldownSeconds;

    private string $logChannel;

    public function __construct()
    {
        $this->failureThreshold = (int) config('vlm.circuit_breaker.failure_threshold', 3);
        $this->cooldownSeconds = (int) config('vlm.circuit_breaker.cooldown_seconds', 300);
        $this->logChannel = config('vlm.log_channel', 'stack');
    }

    private function openedAtKey(string $backend): string
    {
        return self::KEY_PREFIX.$backend.':opened_at';
    }

    private function failureCountKey(string $backend): string
    {
        return self::KEY_PREFIX.$backend.':failure_count';
    }

    private function halfOpenTokenKey(string $backend): string
    {
        return self::KEY_PREFIX.$backend.':half_open_token';
    }

    private function stateTtlSeconds(): int
    {
        // Laravel の Repository::put() は TTL <= 0 を「キー削除（forget）」として扱うため、
        // cooldown_seconds => 0（テスト用）でも最低 1 秒を保証する。
        return max(1, $this->cooldownSeconds * 3);
    }

    /**
     * opened_at の TTL（秒）。
     *
     * 半開プローブ実行中に opened_at が TTL 切れすると CB が閉回路に見え、トークン
     * 未取得の別 worker が extractSingle に直行して並行プローブが起きる。
     * プローブは open から cooldown 秒後に開始し、最長 probeMax 秒かかるため、
     * opened_at は「open から cooldown + probeMax」まで生存する必要がある。
     * そこで opened_at の TTL は cooldown + lockTtlSeconds（= cooldown + probeMax + マージン）以上にし、
     * 失敗カウンタの TTL（cooldown × 3）がより長い場合はそれを使う。
     */
    private function openedAtTtlSeconds(string $backend): int
    {
        return max(
            $this->stateTtlSeconds(),
            $this->cooldownSeconds + $this->lockTtlSeconds($backend)
        );
    }

    /**
     * 半開トークン lock の TTL（秒）。
     *
     * 半開プローブは health 待ち（ready_wait_timeout 既定 60s）と抽出 HTTP
     * （timeout 既定 300s、per-backend 上書きあり）で最長約 360 秒かかり得る。
     * lock の TTL がプローブより短いと、ハング中のプローブの間に別プロセスが
     * 新規 acquire して並行プローブが起きる。そこで cooldown とプローブ所要時間の
     * 少なくとも一方を lock の TTL にする。probe 対象 backend の backend_timeout.*
     * が vlm.timeout を上書きする構成にも対応し、実プローブの上限で計算する。
     * フォールバックの順序は VlmClientService の解決に合わせる:
     * 既知キー（image/pdf/pdf_fallback/office/fallback）は backend_timeout.{backend} ?? vlm.timeout。
     * マップ外キーは backendTimeouts['fallback']（= backend_timeout.fallback ?? vlm.timeout）に落ちる。
     * fallback 層を全キーに適用すると、既知キーで per-backend 未設定のときに VlmClientService が
     * vlm.timeout を使うのに lock TTL は backend_timeout.fallback を使ってしまい、lock TTL が
     * プローブ上界を下回って並行プローブが起きる（.env.example の office はこの経路に該当する）。
     * さらに LOCK_TTL_MARGIN_SECONDS の余裕を足し、waitUntilReady の health チェック
     * オーバーラン（最大 5 秒）にも lock TTL がプローブの上界であり続けるようにする。
     */
    private function lockTtlSeconds(string $backend): int
    {
        $knownBackends = ['image', 'pdf', 'pdf_fallback', 'office', 'fallback'];

        $backendTimeout = in_array($backend, $knownBackends, true)
            ? (int) (config("vlm.backend_timeout.{$backend}") ?? config('vlm.timeout', 300))
            : (int) (config('vlm.backend_timeout.fallback') ?? config('vlm.timeout', 300));

        $probeSeconds = (int) config('vlm.ready_wait_timeout', 60)
            + $backendTimeout
            + self::LOCK_TTL_MARGIN_SECONDS;

        return max(1, $this->cooldownSeconds, $probeSeconds);
    }

    private function openedAt(string $backend): ?int
    {
        $openedAt = Cache::store()->get($this->openedAtKey($backend));

        return $openedAt === null ? null : (int) $openedAt;
    }

    public function isOpen(string $backend): bool
    {
        $openedAt = $this->openedAt($backend);

        return $openedAt !== null && time() - $openedAt < $this->cooldownSeconds;
    }

    public function isHalfOpen(string $backend): bool
    {
        $openedAt = $this->openedAt($backend);

        return $openedAt !== null && time() - $openedAt >= $this->cooldownSeconds;
    }

    /**
     * 半開状態で、このプロセスが通行を許可されるかを原子的に判定する。
     * atomic lock が成功した 1 プロセスだけが true を得る。
     */
    public function tryAcquireHalfOpen(string $backend): bool
    {
        if (! $this->isHalfOpen($backend)) {
            return false;
        }

        // seconds=0 は RedisLock / ArrayLock の両方で無期限ロックになる。
        // stateTtlSeconds() と同じクランプを施さないと、cooldown=0 構成で
        // 2 回目以降の半開サイクルが永久に通行不可になる。
        // TTL は lockTtlSeconds() でプローブ所要時間以上を確保する（§ lockTtlSeconds）。
        return Cache::store()
            ->lock($this->halfOpenTokenKey($backend), $this->lockTtlSeconds($backend))
            ->get();
    }

    /**
     * 半開トークン lock の解放。
     *
     * forget() は Redis では効くが、ArrayStore の lock は storage とは別の
     * $store->locks 配列に保持されるため forget() では解放されない（テスト環境で
     * 「次サイクル再取得」を検証できなくなる）。forceRelease() は Redis（DEL）と
     * Array（unset）の両方で確実に解放する。owner 非検査だが、lock TTL が
     * プローブ所要時間以上あるため、解放時点でその lock を取得していたのは
     * このプローブだけであり実質安全である。
     */
    private function releaseHalfOpenToken(string $backend): void
    {
        Cache::store()
            ->lock($this->halfOpenTokenKey($backend), $this->lockTtlSeconds($backend))
            ->forceRelease();
    }

    public function recordSuccess(string $backend): void
    {
        $store = Cache::store();

        $wasOpen = $store->get($this->openedAtKey($backend)) !== null;
        $store->forget($this->openedAtKey($backend));
        $store->forget($this->failureCountKey($backend));
        $this->releaseHalfOpenToken($backend);

        // 閉回路での成功（= 通常時）にも毎回ログすると無意味な行が並ぶため、
        // 実際に開いていた（半開プローブの成功）ときだけ「closed」を出す。
        if ($wasOpen) {
            Log::channel($this->logChannel)->info('[VLM] Circuit breaker closed', [
                'backend' => $backend,
            ]);
        }
    }

    public function recordFailure(string $backend): void
    {
        $store = Cache::store();
        $key = $this->failureCountKey($backend);
        $ttl = $this->stateTtlSeconds();

        // 失敗回数は RateLimiter::increment() と同じ 3 段構えで原子的に加算する（計画 §2.3）。
        // 1. add(): キーが無ければ TTL 付きで 0 を原子的に作成（Redis は SETNX + EXPIRE の Lua）。
        // 2. increment(): 加算はストア側で原子的。Redis の INCRBY は既存キーの TTL を保持する。
        // 3. レース復元: add() で false（既存）だったのに count == 1 なら、add() と increment() の間に
        //    TTL 切れでキーが消え、increment が TTL なしで再作成したことを意味する。put() で TTL を付け直す。
        $added = $store->add($key, 0, $ttl);
        $count = (int) $store->increment($key, 1);

        if (! $added && $count === 1) {
            $store->put($key, 1, $ttl);
        }

        // 半開中の失敗 → 開き直し
        if ($this->isHalfOpen($backend)) {
            $store->put($this->openedAtKey($backend), time(), $this->openedAtTtlSeconds($backend));
            // 半開プローブの失敗で lock を解放する。TTL 頼みだと lock TTL > cooldown の
            // 構成で次サイクルが残存 lock にブロックされる（可用性劣化）。
            $this->releaseHalfOpenToken($backend);

            Log::channel($this->logChannel)->warning('[VLM] Circuit breaker reopened after half-open failure', [
                'backend' => $backend,
                'failures' => $count,
                'cooldown_seconds' => $this->cooldownSeconds,
            ]);

            return;
        }

        if ($count >= $this->failureThreshold) {
            $store->put($this->openedAtKey($backend), time(), $this->openedAtTtlSeconds($backend));

            Log::channel($this->logChannel)->warning('[VLM] Circuit breaker opened', [
                'backend' => $backend,
                'failures' => $count,
                'cooldown_seconds' => $this->cooldownSeconds,
            ]);
        }
    }

    public function getFailureCount(string $backend): int
    {
        return (int) Cache::store()->get($this->failureCountKey($backend), 0);
    }
}
