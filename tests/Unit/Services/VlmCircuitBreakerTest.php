<?php

namespace Tests\Unit\Services;

use App\Services\VlmCircuitBreaker;
use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class VlmCircuitBreakerTest extends TestCase
{
    private VlmCircuitBreaker $circuitBreaker;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            'vlm.circuit_breaker.failure_threshold' => 3,
            'vlm.circuit_breaker.cooldown_seconds' => 300,
            'vlm.circuit_breaker.half_open_max' => 1,
        ]);

        $this->circuitBreaker = new VlmCircuitBreaker;
    }

    #[Test]
    public function closed_by_default(): void
    {
        $this->assertFalse($this->circuitBreaker->isOpen('pdf'));
        $this->assertSame(0, $this->circuitBreaker->getFailureCount('pdf'));
    }

    #[Test]
    public function opens_after_failure_threshold(): void
    {
        $this->circuitBreaker->recordFailure('pdf');
        $this->circuitBreaker->recordFailure('pdf');
        $this->assertFalse($this->circuitBreaker->isOpen('pdf'), 'Should still be closed at 2 failures');

        $this->circuitBreaker->recordFailure('pdf');
        $this->assertTrue($this->circuitBreaker->isOpen('pdf'), 'Should open at 3 failures');
        $this->assertSame(3, $this->circuitBreaker->getFailureCount('pdf'));
    }

    #[Test]
    public function closes_after_success(): void
    {
        $this->circuitBreaker->recordFailure('pdf');
        $this->circuitBreaker->recordFailure('pdf');
        $this->circuitBreaker->recordFailure('pdf');
        $this->assertTrue($this->circuitBreaker->isOpen('pdf'));

        $this->circuitBreaker->recordSuccess('pdf');
        $this->assertFalse($this->circuitBreaker->isOpen('pdf'));
        $this->assertSame(0, $this->circuitBreaker->getFailureCount('pdf'));
    }

    #[Test]
    public function success_resets_failure_count(): void
    {
        $this->circuitBreaker->recordFailure('pdf');
        $this->circuitBreaker->recordFailure('pdf');
        $this->circuitBreaker->recordSuccess('pdf');

        $this->assertSame(0, $this->circuitBreaker->getFailureCount('pdf'));
        $this->assertFalse($this->circuitBreaker->isOpen('pdf'));
    }

    #[Test]
    public function different_backends_are_independent(): void
    {
        $this->circuitBreaker->recordFailure('pdf');
        $this->circuitBreaker->recordFailure('pdf');
        $this->circuitBreaker->recordFailure('pdf');
        $this->assertTrue($this->circuitBreaker->isOpen('pdf'));

        $this->assertFalse($this->circuitBreaker->isOpen('image'));
        $this->assertFalse($this->circuitBreaker->isOpen('pdf_fallback'));
    }

    #[Test]
    public function transitions_to_half_open_after_cooldown(): void
    {
        $cb = new VlmCircuitBreaker;
        $cb->recordFailure('pdf');
        $cb->recordFailure('pdf');
        $cb->recordFailure('pdf');

        // opened_at を cooldown より古くして半開状態を再現（1 秒 TTL に依存しない）
        Cache::store()->put('vlm_cb:pdf:opened_at', time() - 301, 900);

        $this->assertFalse($cb->isOpen('pdf'), 'cooldown 経過後は開いていない');
        $this->assertTrue($cb->isHalfOpen('pdf'), 'cooldown 経過後は半開');
    }

    #[Test]
    public function reopens_on_half_open_failure(): void
    {
        $cb = new VlmCircuitBreaker;
        $cb->recordFailure('pdf');
        $cb->recordFailure('pdf');
        $cb->recordFailure('pdf');
        $this->assertTrue($cb->isOpen('pdf'), 'Should be open before cooldown');

        // opened_at を cooldown より古くして半開状態を再現
        Cache::store()->put('vlm_cb:pdf:opened_at', time() - 301, 900);
        $this->assertTrue($cb->isHalfOpen('pdf'), 'Should be half-open after cooldown');

        $cb->recordFailure('pdf');
        $this->assertFalse($cb->isHalfOpen('pdf'), 'Should exit half-open on failure');
        $this->assertTrue($cb->isOpen('pdf'), 'Should reopen on half-open failure');
    }

    #[Test]
    public function closes_on_half_open_success(): void
    {
        $cb = new VlmCircuitBreaker;
        $cb->recordFailure('pdf');
        $cb->recordFailure('pdf');
        $cb->recordFailure('pdf');
        $this->assertTrue($cb->isOpen('pdf'));

        Cache::store()->put('vlm_cb:pdf:opened_at', time() - 301, 900);
        $this->assertTrue($cb->isHalfOpen('pdf'));

        $cb->recordSuccess('pdf');
        $this->assertFalse($cb->isOpen('pdf'));
        $this->assertFalse($cb->isHalfOpen('pdf'));
        $this->assertSame(0, $cb->getFailureCount('pdf'));
    }

    #[Test]
    public function failure_count_tracks_per_backend(): void
    {
        $this->circuitBreaker->recordFailure('image');
        $this->circuitBreaker->recordFailure('image');
        $this->circuitBreaker->recordFailure('pdf');

        $this->assertSame(2, $this->circuitBreaker->getFailureCount('image'));
        $this->assertSame(1, $this->circuitBreaker->getFailureCount('pdf'));
    }

    #[Test]
    public function transitions_open_to_half_open_to_closed_with_persistence(): void
    {
        $cb = new VlmCircuitBreaker;

        // 閉 → 開
        $cb->recordFailure('pdf');
        $cb->recordFailure('pdf');
        $this->assertFalse($cb->isOpen('pdf'));
        $cb->recordFailure('pdf');
        $this->assertTrue($cb->isOpen('pdf'));

        // 開 → 半開（opened_at を cooldown より古くして cooldown 経過を再現）
        Cache::store()->put('vlm_cb:pdf:opened_at', time() - 301, 900);
        $this->assertFalse($cb->isOpen('pdf'));
        $this->assertTrue($cb->isHalfOpen('pdf'));

        // 半開 → 閉
        $cb->recordSuccess('pdf');
        $this->assertFalse($cb->isOpen('pdf'));
        $this->assertFalse($cb->isHalfOpen('pdf'));
        $this->assertSame(0, $cb->getFailureCount('pdf'));
    }

    #[Test]
    public function half_open_token_allows_only_one_process(): void
    {
        $cb = new VlmCircuitBreaker;
        foreach (range(1, 3) as $_) {
            $cb->recordFailure('pdf');
        }
        Cache::store()->put('vlm_cb:pdf:opened_at', time() - 301, 900);
        $this->assertTrue($cb->isHalfOpen('pdf'));

        // 1 プロセス目は通行許可、2 プロセス目以降は拒否
        $this->assertTrue($cb->tryAcquireHalfOpen('pdf'));
        $this->assertFalse($cb->tryAcquireHalfOpen('pdf'));
        $this->assertFalse($cb->tryAcquireHalfOpen('pdf'));
    }

    #[Test]
    public function half_open_token_excludes_other_circuit_breaker_instances(): void
    {
        // 状態は Cache に永続化されるため、別インスタンス（別プロセス相当）からも
        // 同じ排他が見える。同一プロセス内の連続呼び出しだけではプロセス間排他を検証できない。
        $cb1 = new VlmCircuitBreaker;
        foreach (range(1, 3) as $_) {
            $cb1->recordFailure('pdf');
        }
        Cache::store()->put('vlm_cb:pdf:opened_at', time() - 301, 900);

        $cb2 = new VlmCircuitBreaker;

        $this->assertTrue($cb1->tryAcquireHalfOpen('pdf'), '1 本目は通行許可');
        $this->assertFalse($cb2->tryAcquireHalfOpen('pdf'), '別インスタンスは拒否');
        $this->assertFalse($cb1->tryAcquireHalfOpen('pdf'), '同一インスタンスも再取得不可');
    }

    #[Test]
    public function race_recovery_restores_ttl_when_key_expired_between_add_and_increment(): void
    {
        // add() と increment() の間の TTL 切れは array store の単一プロセスでは発火しない。
        // フェイクストアで「add() は常に false（既存扱い）」を再現し、increment が
        // TTL なしでキーを再作成した状況から put() で TTL が付け直されることを検証する。
        // put() が受けた TTL を記録し、「TTL 付き put が実際に呼ばれた」ことを assert する。
        $store = new class extends ArrayStore
        {
            public ?int $lastPutSeconds = null;

            public function add($key, $value, $seconds = 0): bool
            {
                return false;
            }

            public function put($key, $value, $seconds): bool
            {
                $this->lastPutSeconds = $seconds;

                return parent::put($key, $value, $seconds);
            }
        };

        $repository = Cache::store();
        $originalStore = $repository->getStore();
        $repository->setStore($store);

        try {
            $cb = new VlmCircuitBreaker;
            $cb->recordFailure('pdf');

            $expectedTtl = max(1, (int) config('vlm.circuit_breaker.cooldown_seconds', 300) * 3);

            $this->assertSame(1, $cb->getFailureCount('pdf'));
            $this->assertNotNull($store->lastPutSeconds, 'レース復元の put() が呼ばれていない');
            $this->assertSame($expectedTtl, $store->lastPutSeconds, 'レース復元の put() は stateTtlSeconds() の TTL で呼ばれるべき');
        } finally {
            $repository->setStore($originalStore);
        }
    }

    #[Test]
    public function half_open_token_is_released_on_half_open_failure(): void
    {
        // 回帰保護: recordFailure() の半開分岐がトークンを forget することを検証する。
        // forget が無いと lock TTL > cooldown の構成で次サイクルが残存 lock にブロックされる。
        $cb = new VlmCircuitBreaker;
        foreach (range(1, 3) as $_) {
            $cb->recordFailure('pdf');
        }
        Cache::store()->put('vlm_cb:pdf:opened_at', time() - 301, 900);
        $this->assertTrue($cb->tryAcquireHalfOpen('pdf'), '1 サイクル目は通行許可');

        // 半開プローブ失敗 → 開き直し。トークンが解放されているはず
        $cb->recordFailure('pdf');

        // 再開 → cooldown 再経過 → 再取得できる（残存 lock にブロックされない）
        Cache::store()->put('vlm_cb:pdf:opened_at', time() - 301, 900);
        $this->assertTrue($cb->tryAcquireHalfOpen('pdf'), '半開失敗後もトークンを再取得できるべき');
    }

    #[Test]
    public function half_open_token_is_released_on_success(): void
    {
        // 回帰保護: recordSuccess() がトークンを forget することを検証する。
        // forget が無いと、閉じてから再度開いた次サイクルが残存 lock にブロックされる。
        $cb = new VlmCircuitBreaker;
        foreach (range(1, 3) as $_) {
            $cb->recordFailure('pdf');
        }
        Cache::store()->put('vlm_cb:pdf:opened_at', time() - 301, 900);
        $this->assertTrue($cb->tryAcquireHalfOpen('pdf'), '1 サイクル目は通行許可');

        // 半開プローブ成功 → 閉。トークンが解放されているはず
        $cb->recordSuccess('pdf');

        // 再度 3 失敗 → 開 → cooldown 再経過 → 再取得できる
        foreach (range(1, 3) as $_) {
            $cb->recordFailure('pdf');
        }
        Cache::store()->put('vlm_cb:pdf:opened_at', time() - 301, 900);
        $this->assertTrue($cb->tryAcquireHalfOpen('pdf'), '成功後も次サイクルでトークンを再取得できるべき');
    }

    #[Test]
    public function half_open_token_lock_ttl_is_clamped_to_minimum_when_cooldown_is_zero(): void
    {
        // cooldown=0 では lock TTL を 0 にすると無期限ロックになり 2 回目以降の半開
        // サイクルが永久に通行不可になる。lockTtlSeconds() の max(1, …) クランプを検証する。
        //
        // ready_wait_timeout を負値にすると probeSeconds = -31 + 0 + 30 = -1 になり、
        // max(1, cooldown, probe) のうち正の値を与えるのは max(1, …) の 1 だけになる。
        // この構成で expiresAt が未来時刻なら「クランプが効いた」ことを意味する
        // （クランプを外すと seconds=0 → ArrayLock::acquire が expiresAt=null を書く）。
        config(['vlm.circuit_breaker.cooldown_seconds' => 0]);
        config(['vlm.ready_wait_timeout' => -31]);
        config(['vlm.timeout' => 0]);

        $cb = new VlmCircuitBreaker;
        foreach (range(1, 3) as $_) {
            $cb->recordFailure('pdf');
        }
        Cache::store()->put('vlm_cb:pdf:opened_at', time() - 1, 900);
        $this->assertTrue($cb->isHalfOpen('pdf'));

        $this->assertTrue($cb->tryAcquireHalfOpen('pdf'), '1 本目は通行許可');

        // クランプ検証: expiresAt が null（無期限）でないこと。max(1, …) を外すと
        // seconds=0 になり ArrayLock::acquire が expiresAt=null を書くため落ちる。
        $lockEntry = Cache::store()->getStore()->locks['vlm_cb:pdf:half_open_token'] ?? null;
        $this->assertNotNull($lockEntry, 'lock が保持されている');
        $this->assertNotNull($lockEntry['expiresAt'] ?? null, 'lock TTL は 0（無期限）であってはならない');

        $this->assertFalse($cb->tryAcquireHalfOpen('pdf'), '2 本目は lock 残存で拒否');

        // recordSuccess でトークンが解放され、再取得できる
        $cb->recordSuccess('pdf');
        foreach (range(1, 3) as $_) {
            $cb->recordFailure('pdf');
        }
        Cache::store()->put('vlm_cb:pdf:opened_at', time() - 1, 900);
        $this->assertTrue($cb->tryAcquireHalfOpen('pdf'), 'クランプされた TTL + forceRelease で再取得できるべき');
    }

    #[Test]
    public function half_open_token_lock_ttl_matches_client_backend_timeout_resolution(): void
    {
        // lockTtlSeconds のフォールバックが VlmClientService::backendTimeouts の解決と
        // 一致すること（回帰保護）。既知キーは backend_timeout.{K} ?? vlm.timeout、
        // マップ外キーは backend_timeout.fallback ?? vlm.timeout を参照する。
        // cooldown を 1 に下げ、probe の値が TTL を支配するようにして各参照元を可視化する。
        config(['vlm.ready_wait_timeout' => 10]);
        config(['vlm.circuit_breaker.cooldown_seconds' => 1]);
        config(['vlm.backend_timeout.office' => null]);
        config(['vlm.backend_timeout.fallback' => 120]);
        config(['vlm.timeout' => 300]);

        $cb = new VlmCircuitBreaker;

        // 既知キー・per-backend 設定あり → backend_timeout.{K} を参照
        config(['vlm.backend_timeout.image' => 90]);
        $this->assertSame(130, $this->getLockTtlSeconds($cb, 'image'), 'image は backend_timeout.image=90 を参照: 10 + 90 + 30 = 130');

        // 既知キー・per-backend 未設定 → vlm.timeout を参照（.env.example の office 相当。
        // fallback=120 を参照してしまうと 160 になりテストが落ちる）
        $this->assertSame(340, $this->getLockTtlSeconds($cb, 'office'), 'office は backend_timeout 未設定 → vlm.timeout=300 を参照: 10 + 300 + 30 = 340');

        // マップ外キー → backend_timeout.fallback=120 を参照
        $this->assertSame(160, $this->getLockTtlSeconds($cb, 'custom'), 'マップ外キーは fallback=120 を参照: 10 + 120 + 30 = 160');
    }

    private function getLockTtlSeconds(VlmCircuitBreaker $cb, string $backend): int
    {
        $method = new \ReflectionMethod(VlmCircuitBreaker::class, 'lockTtlSeconds');

        return $method->invoke($cb, $backend);
    }

    #[Test]
    public function opened_at_ttl_covers_cooldown_plus_probe_window(): void
    {
        // opened_at は「open から cooldown + プローブ所要時間」まで生存する必要がある。
        // プローブは open から cooldown 秒後に開始するため、単に lockTtl と等しいと
        // 低 cooldown 構成でプローブ中に切れて「閉回路」と誤認される。
        // 既定構成: cooldown=300, probe=ready_wait(60)+timeout(300)+30=390
        //   max(cooldown×3=900, cooldown+lockTtl=300+390=690) = 900
        $cb = new VlmCircuitBreaker;
        $this->assertSame(900, $this->getOpenedAtTtlSeconds($cb, 'pdf'));

        // 低 cooldown 構成: cooldown=100
        //   max(cooldown×3=300, cooldown+lockTtl=100+390=490) = 490
        config(['vlm.circuit_breaker.cooldown_seconds' => 100]);
        $cb2 = new VlmCircuitBreaker;
        $this->assertSame(
            490,
            $this->getOpenedAtTtlSeconds($cb2, 'pdf'),
            'opened_at は cooldown + プローブ所要時間以上生存すべき'
        );
    }

    private function getOpenedAtTtlSeconds(VlmCircuitBreaker $cb, string $backend): int
    {
        $method = new \ReflectionMethod(VlmCircuitBreaker::class, 'openedAtTtlSeconds');

        return $method->invoke($cb, $backend);
    }
}
