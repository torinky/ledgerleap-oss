<?php

namespace Tests\Unit\Services;

use App\Jobs\RefreshColumnNameSuggestionsCache;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ColumnNameSuggestionService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * ADD-21 コードレビュー指摘への対応を検証する。
 *
 * 1. 【重要】保存のたびに同期で約2.3秒の再集計が走らない（stale-while-revalidate）
 * 2. 【重要】ロック取得のタイムアウトで Livewire がエラーにならず、空で落ちる
 * 4. 【軽微】キャッシュストアを差し替え可能にし、この振る舞いをテストで固定する
 *
 * 集計そのもの（type 一致・テナント横断・使用数順・秘密区分除外・応答の限定）は
 * {@see ColumnNameSuggestionServiceTest} で検証済み。
 */
class ColumnNameSuggestionServiceCacheTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private Tenant $fixtureTenant;

    private User $user;

    private Folder $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->fixtureTenant = $this->getTenant();
        $this->user = User::factory()->create();

        $this->folder = Folder::factory()->create([
            'tenant_id' => $this->fixtureTenant->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);

        // ArrayStore はプロセス内で共有されるため、前のテストの集計を持ち越さない。
        Cache::store()->flush();
    }

    private function makeDefine(string $name, string $type): LedgerDefine
    {
        return LedgerDefine::factory()->create([
            'tenant_id' => $this->fixtureTenant->id,
            'folder_id' => $this->folder->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'column_define' => [
                new ColumnDefine((object) ['id' => 0, 'name' => $name, 'type' => $type, 'order' => 1]),
            ],
        ]);
    }

    #[Test]
    public function it_serves_a_cached_value_without_recomputing_when_present()
    {
        $this->makeDefine('金額', 'text');

        $service = new ColumnNameSuggestionService;
        $warm = $service->suggest('text', '金');
        $this->assertSame(1, $warm[0]['count']);

        // キャッシュの中身を直接書き換え、次の suggest() がこの値をそのまま返すこと
        // （＝実データを再集計していないこと）を確認する。
        $tampered = Cache::store()->get(ColumnNameSuggestionService::CACHE_KEY);
        $tampered['text']['金額'] = 999;
        Cache::store()->put(ColumnNameSuggestionService::CACHE_KEY, $tampered, 86400);

        $hit = $service->suggest('text', '金');
        $this->assertSame(999, $hit[0]['count'], 'キャッシュヒット時は再集計せずキャッシュの値をそのまま返す');
    }

    #[Test]
    public function saving_a_ledger_define_dispatches_a_background_refresh_job()
    {
        Queue::fake();

        $this->makeDefine('金額', 'text');

        Queue::assertPushed(RefreshColumnNameSuggestionsCache::class);
    }

    #[Test]
    public function deleting_a_ledger_define_dispatches_a_background_refresh_job()
    {
        $define = $this->makeDefine('金額', 'text');

        Queue::fake();
        $define->delete();

        Queue::assertPushed(RefreshColumnNameSuggestionsCache::class);
    }

    #[Test]
    public function it_keeps_serving_stale_data_until_the_refresh_job_actually_runs()
    {
        $this->makeDefine('金額', 'text');

        $service = new ColumnNameSuggestionService;
        $before = $service->suggest('text', '金');
        $this->assertSame(1, $before[0]['count']);

        // 無効化はここではキューへ積むだけで、キャッシュはまだ書き換わらない。
        Queue::fake();
        $this->makeDefine('金額', 'text');

        $stillStale = $service->suggest('text', '金');
        $this->assertSame(1, $stillStale[0]['count'], 'ジョブが動くまでは直前の集計を返し続ける');

        // ジョブが実際に動くと集計が更新される。
        (new RefreshColumnNameSuggestionsCache)->handle();

        $refreshed = $service->suggest('text', '金');
        $this->assertSame(2, $refreshed[0]['count'], 'ジョブの実行後は最新の集計に置き換わる');
    }

    #[Test]
    public function rapid_successive_saves_dispatch_the_refresh_job_only_once()
    {
        Queue::fake();

        $this->makeDefine('金額', 'text');
        $this->makeDefine('代金', 'text');
        $this->makeDefine('単価', 'text');

        Queue::assertPushed(RefreshColumnNameSuggestionsCache::class, 1);
    }

    #[Test]
    public function it_returns_empty_and_logs_a_warning_when_the_lock_times_out()
    {
        // キャッシュを空のままにし（初回コールドパス）、ロックを先に他プロセス相当で握る。
        $lock = Cache::store()->lock(ColumnNameSuggestionService::LOCK_KEY, 10);
        $this->assertTrue($lock->get(), '前提: ロックを取得できること');

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(fn (string $message) => str_contains($message, 'タイムアウト'));

        $service = new ColumnNameSuggestionService(lockWaitSeconds: 0);
        $result = $service->suggest('text', '金');

        $this->assertSame([], $result, 'ロック取得に失敗しても例外を投げず空で落ちる');

        $lock->release();
    }
}
