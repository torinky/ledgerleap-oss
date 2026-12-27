<?php

namespace Tests\Feature\Services\Ledger;

use App\Enums\LedgerImportMode;
use App\Enums\LedgerImportStatus;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\LedgerImportRun;
use App\Models\User;
use App\Services\Ledger\LedgerImportActivityService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * #501 スプリント 1: 取り込みの実行中の判定。
 */
class LedgerImportActivityServiceTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private LedgerDefine $define;

    private LedgerDefine $otherDefine;

    private User $user;

    private LedgerImportActivityService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        tenancy()->initialize($this->getTenant());

        $folder = Folder::factory()->create();
        $this->define = LedgerDefine::factory()->create(['folder_id' => $folder->id]);
        $this->otherDefine = LedgerDefine::factory()->create(['folder_id' => $folder->id]);
        $this->user = User::factory()->create();
        $this->service = app(LedgerImportActivityService::class);
    }

    private function run_(LedgerImportStatus $status, array $overrides = [], ?LedgerDefine $define = null): LedgerImportRun
    {
        return LedgerImportRun::create(array_merge([
            'tenant_id' => tenancy()->tenant->id,
            'ledger_define_id' => ($define ?? $this->define)->id,
            'user_id' => $this->user->id,
            'mode' => LedgerImportMode::OVERWRITE,
            'original_filename' => 'a.csv',
            'stored_path' => 'imports/csv/a.csv',
            'status' => $status,
        ], $overrides));
    }

    #[Test]
    public function queued_counts_as_active(): void
    {
        $run = $this->run_(LedgerImportStatus::QUEUED);

        $this->assertSame($run->id, $this->service->activeRunFor($this->define->id)?->id);
    }

    #[Test]
    public function running_within_retry_after_counts_as_active(): void
    {
        $run = $this->run_(LedgerImportStatus::RUNNING, ['started_at' => now()->subSeconds(3000)]);

        $this->assertSame($run->id, $this->service->activeRunFor($this->define->id)?->id);
    }

    #[Test]
    public function running_with_null_started_at_counts_as_active(): void
    {
        $run = $this->run_(LedgerImportStatus::RUNNING, ['started_at' => null]);

        $this->assertSame($run->id, $this->service->activeRunFor($this->define->id)?->id);
    }

    #[Test]
    public function running_past_retry_after_is_treated_as_stopped(): void
    {
        $this->run_(LedgerImportStatus::RUNNING, ['started_at' => now()->subSeconds(3901)]);

        $this->assertNull($this->service->activeRunFor($this->define->id));
    }

    #[Test]
    public function the_threshold_is_read_from_queue_config(): void
    {
        config(['queue.connections.redis-long-running.retry_after' => 60]);
        $this->run_(LedgerImportStatus::RUNNING, ['started_at' => now()->subSeconds(120)]);

        $this->assertNull($this->service->activeRunFor($this->define->id));

        config(['queue.connections.redis-long-running.retry_after' => 600]);
        $this->assertNotNull($this->service->activeRunFor($this->define->id));
    }

    #[Test]
    public function completed_and_failed_are_not_active(): void
    {
        $this->run_(LedgerImportStatus::COMPLETED, ['finished_at' => now()]);
        $this->run_(LedgerImportStatus::FAILED, ['finished_at' => now()]);

        $this->assertNull($this->service->activeRunFor($this->define->id));
    }

    #[Test]
    public function active_runs_for_is_keyed_by_define_in_one_query(): void
    {
        $a = $this->run_(LedgerImportStatus::QUEUED);
        $b = $this->run_(LedgerImportStatus::RUNNING, ['started_at' => now()], $this->otherDefine);

        \DB::enableQueryLog();
        $runs = $this->service->activeRunsFor([$this->define->id, $this->otherDefine->id, 99999]);
        $queries = count(\DB::getQueryLog());
        \DB::disableQueryLog();

        $this->assertSame(1, $queries);
        $this->assertSame([$this->define->id, $this->otherDefine->id], $runs->keys()->sort()->values()->all());
        $this->assertSame($a->id, $runs[$this->define->id]->id);
        $this->assertSame($b->id, $runs[$this->otherDefine->id]->id);
    }

    #[Test]
    public function active_runs_for_returns_oldest_active_run_per_define(): void
    {
        $first = $this->run_(LedgerImportStatus::RUNNING, ['started_at' => now()->subMinutes(5)]);
        $this->run_(LedgerImportStatus::QUEUED);

        $this->assertSame($first->id, $this->service->activeRunFor($this->define->id)?->id);
    }
}
