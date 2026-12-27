<?php

namespace Tests\Feature\Console;

use App\Models\Ledger;
use App\Services\RagSearchService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 点検の入口で、ベクトル検索の土台（Mroonga の UDF mroonga_command）の有無が分かること（#616）。
 */
class RagChunkStatusCommandTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected bool $fakeQueue = true;

    #[Test]
    public function 土台が無いときは理由と直し方を出す(): void
    {
        config(['rag.enabled' => true]);
        $this->mock(RagSearchService::class, function ($mock) {
            $mock->shouldReceive('vectorSearchReady')->once()->andReturnFalse();
        });

        $this->artisan('rag:chunk-status')
            ->expectsOutputToContain('Vector search: unavailable')
            ->expectsOutputToContain("CREATE FUNCTION mroonga_command RETURNS STRING SONAME 'ha_mroonga.so';")
            ->assertExitCode(0);
    }

    #[Test]
    public function 土台があるときは使えると出す(): void
    {
        config(['rag.enabled' => true]);
        $this->mock(RagSearchService::class, function ($mock) {
            $mock->shouldReceive('vectorSearchReady')->once()->andReturnTrue();
        });

        $this->artisan('rag:chunk-status')
            ->expectsOutputToContain('Vector search: ready')
            ->assertExitCode(0);
    }

    #[Test]
    public function ragが無効のときは土台を確かめない(): void
    {
        config(['rag.enabled' => false]);
        $this->mock(RagSearchService::class, function ($mock) {
            $mock->shouldReceive('vectorSearchReady')->never();
        });

        $this->artisan('rag:chunk-status')
            ->expectsOutputToContain('Vector search: RAG is disabled')
            ->assertExitCode(0);
    }

    /**
     * `Ledger::whereHas('chunks')` は存在しない関係を指していて、台帳が 1 件でもあると落ちていた。
     * 件数の表まで出すことを固定する（#616 の点検の入口として使える状態に戻す）。
     */
    #[Test]
    public function 台帳があるときもチャンクの件数を出せる(): void
    {
        config(['rag.enabled' => false]);
        Ledger::factory()->create();

        $this->artisan('rag:chunk-status')
            ->expectsOutputToContain('Total Ledgers')
            ->expectsOutputToContain('Chunked Ledgers')
            ->expectsOutputToContain('Pending Ledgers')
            ->assertExitCode(0);
    }
}
