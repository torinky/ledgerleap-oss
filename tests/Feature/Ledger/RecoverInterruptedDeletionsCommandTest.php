<?php

namespace Tests\Feature\Ledger;

use App\Console\Commands\Ledger\RecoverInterruptedDeletions;
use App\Models\ColumnDefine;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDeletion;
use App\Models\LedgerDiff;
use App\Models\User;
use App\Services\Bi\LedgerTransferService;
use App\Services\Ledger\LedgerArchiveService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\DatabaseMigrationsOnce;

/**
 * `ledger:recover-interrupted-deletions` の統合テスト（#493）。
 *
 * ledgers / ledger_diffs は Mroonga であり、削除の副作用をロールバックで
 * 切り離せないため DatabaseMigrationsOnce を使う。
 */
#[CoversClass(RecoverInterruptedDeletions::class)]
#[Group('database-migrations')]
class RecoverInterruptedDeletionsCommandTest extends TestCase
{
    use DatabaseMigrationsOnce;

    protected bool $tenancy = true;

    protected LedgerDefine $ledgerDefine;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $this->setUpDatabaseMigrationsOnce();
        $this->tenant = static::$sharedTenantForMigrationsOnce;
        $this->app[Kernel::class]->bootstrap();

        $this->actingAs(User::factory()->create());

        $this->ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'column_define' => [
                new ColumnDefine(0, 'タイトル', 'text', 1, [], false, false, 1, '', [], 1, null),
            ],
        ]);
    }

    protected function getTablesToTruncateForMigrationsOnce(): array
    {
        return [
            'ledgers',
            'ledger_diffs',
            'ledger_deletions',
            'ledger_chunks',
            'attached_files',
            'activity_log',
            'taggables',
            'tags',
        ];
    }

    protected function tearDown(): void
    {
        $this->tearDownDatabaseMigrationsOnce();
        parent::tearDown();
    }

    /**
     * archiveAndDelete() の 1 段目（アーカイブ行の書き込み）まで進んで止まった状態を作る。
     */
    private function interruptAfterArchiveRow(Ledger $ledger, int $minutesAgo): LedgerDeletion
    {
        // 削除が始まった時点で、本体の changed_at はそれより前である（入れ直されていない通常の止まり方）。
        $this->setChangedAt($ledger, now()->subMinutes($minutesAgo + 1));

        return LedgerDeletion::create([
            'tenant_id' => $this->tenant->id,
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $ledger->ledger_define_id,
            'deleted_reason' => 'manual',
            'deleted_at' => now()->subMinutes($minutesAgo),
            'completed_at' => null,
            'ledger_snapshot' => json_encode(DB::table('ledgers')->where('id', $ledger->id)->first()),
            'diffs_snapshot' => json_encode(DB::table('ledger_diffs')->where('ledger_id', $ledger->id)->get()),
        ]);
    }

    /**
     * changed_at は ON UPDATE CURRENT_TIMESTAMP(6) だが、明示した値はそのまま入る。
     */
    private function setChangedAt(Ledger $ledger, \DateTimeInterface $at): void
    {
        DB::table('ledgers')->where('id', $ledger->id)->update([
            'changed_at' => $at->format('Y-m-d H:i:s.u'),
        ]);
    }

    /**
     * 版（ledger_diffs）を作り、created_at を指定の時刻にする。
     */
    private function addVersion(Ledger $ledger, \DateTimeInterface $createdAt, string $source = 'edit'): LedgerDiff
    {
        $diff = LedgerDiff::factory()->for($ledger)->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'change_source' => $source,
        ]);
        DB::table('ledger_diffs')->where('id', $diff->id)->update(['created_at' => $createdAt->format('Y-m-d H:i:s')]);

        return $diff;
    }

    private function recover(array $options = []): string
    {
        $exitCode = Artisan::call('ledger:recover-interrupted-deletions', $options);
        $output = Artisan::output();
        $this->assertSame(0, $exitCode, $output);

        return $output;
    }

    #[Test]
    public function 本体を消したあとで止まった行は完了になる(): void
    {
        $ledger = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);
        $deletion = $this->interruptAfterArchiveRow($ledger, 120);
        DB::table('ledger_diffs')->where('ledger_id', $ledger->id)->delete();
        DB::table('ledgers')->where('id', $ledger->id)->delete();

        $this->recover();

        $this->assertNotNull($deletion->fresh()->completed_at);
    }

    #[Test]
    public function 本体が残る行は削除をやり直して完了する(): void
    {
        $ledger = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);
        $this->addVersion($ledger, now()->subMinutes(300));
        $deletion = $this->interruptAfterArchiveRow($ledger, 120);
        DB::table('ledger_diffs')->where('ledger_id', $ledger->id)->delete();

        $this->recover();

        $deletion->refresh();
        $this->assertNotNull($deletion->completed_at);
        $this->assertSame('manual', $deletion->deleted_reason);
        $this->assertCount(1, json_decode($deletion->diffs_snapshot, true));
        $this->assertDatabaseMissing('ledgers', ['id' => $ledger->id]);
        $this->assertSame(1, LedgerDeletion::where('ledger_id', $ledger->id)->count());
    }

    #[Test]
    public function 閾値より若い行には触れない(): void
    {
        $ledger = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);
        $deletion = $this->interruptAfterArchiveRow($ledger, 10);

        $this->recover();

        $this->assertNull($deletion->fresh()->completed_at);
        $this->assertDatabaseHas('ledgers', ['id' => $ledger->id]);
    }

    #[Test]
    public function dry_runでは何も書き換えない(): void
    {
        $ledger = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);
        $deletion = $this->interruptAfterArchiveRow($ledger, 120);

        $output = $this->recover(['--dry-run' => true]);

        $this->assertNull($deletion->fresh()->completed_at);
        $this->assertDatabaseHas('ledgers', ['id' => $ledger->id]);
        $this->assertStringContainsString((string) $deletion->id, $output);
    }

    #[Test]
    public function 片付けると削除の転送が先へ進む(): void
    {
        $stuck = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);
        $stuckDeletion = $this->interruptAfterArchiveRow($stuck, 120);
        DB::table('ledgers')->where('id', $stuck->id)->delete();

        $later = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);
        app(LedgerArchiveService::class)->archiveAndDelete($later, 'manual');

        $before = app(LedgerTransferService::class)->deletions([]);
        $this->assertSame($stuckDeletion->id, $before['meta']['blocked_by_incomplete_deletion_id']);
        $this->assertSame([], array_column($before['data'], 'record_id'));

        $this->recover();

        $after = app(LedgerTransferService::class)->deletions([]);
        $this->assertNull($after['meta']['blocked_by_incomplete_deletion_id']);
        $this->assertSame([$stuck->id, $later->id], array_column($after['data'], 'record_id'));
    }

    #[Test]
    public function 削除の開始後に取り込みの版ができた行は消さない(): void
    {
        $ledger = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);
        $deletion = $this->interruptAfterArchiveRow($ledger, 120);
        $this->addVersion($ledger, now()->subMinutes(30), 'import_update');

        $output = $this->recover();

        $this->assertDatabaseHas('ledgers', ['id' => $ledger->id]);
        $this->assertNotNull($deletion->fresh()->completed_at, '止まった削除は完了扱いにして口を塞がない');
        $this->assertStringContainsString('版ができていた', $output);
    }

    #[Test]
    public function 削除の開始後に画面の編集の版ができた行は消さない(): void
    {
        $ledger = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);
        $deletion = $this->interruptAfterArchiveRow($ledger, 120);
        $this->addVersion($ledger, now()->subMinutes(30), 'edit');

        $this->recover();

        $this->assertDatabaseHas('ledgers', ['id' => $ledger->id]);
        $this->assertNotNull($deletion->fresh()->completed_at);
    }

    #[Test]
    public function 差分を消したあとに止まり版ができた行も判定できて消さない(): void
    {
        $ledger = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);
        $this->addVersion($ledger, now()->subMinutes(300));
        $deletion = $this->interruptAfterArchiveRow($ledger, 120);
        // 段 4 で古い差分は消えた。その後に取り込みが新しい版を作った。
        DB::table('ledger_diffs')->where('ledger_id', $ledger->id)->delete();
        $this->addVersion($ledger, now()->subMinutes(30), 'import_update');

        $this->recover();

        $this->assertDatabaseHas('ledgers', ['id' => $ledger->id]);
        $this->assertNotNull($deletion->fresh()->completed_at);
    }

    #[Test]
    public function 入れ直された行を残しても削除の転送は先へ進む(): void
    {
        $ledger = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);
        $this->interruptAfterArchiveRow($ledger, 120);
        $this->addVersion($ledger, now()->subMinutes(30), 'import_update');

        $this->recover();

        $result = app(LedgerTransferService::class)->deletions([]);
        $this->assertNull($result['meta']['blocked_by_incomplete_deletion_id']);
    }

    #[Test]
    public function 削除の開始後に抽出のジョブが書き換えただけの行は版が無いので消す(): void
    {
        $ledger = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);
        $deletion = $this->interruptAfterArchiveRow($ledger, 120);
        // 抽出のジョブ相当: content_attached だけ書き換わり changed_at は進むが、版は作られない。
        DB::table('ledgers')->where('id', $ledger->id)->update(['content_attached' => json_encode([])]);
        $this->setChangedAt($ledger, now()->subMinutes(30));

        $this->recover();

        $this->assertNotNull($deletion->fresh()->completed_at);
        $this->assertDatabaseMissing('ledgers', ['id' => $ledger->id]);
    }

    #[Test]
    public function 削除の開始前の版だけの行は消す(): void
    {
        $ledger = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);
        $this->addVersion($ledger, now()->subMinutes(500), 'import_update');
        $deletion = $this->interruptAfterArchiveRow($ledger, 120);

        $this->recover();

        $this->assertNotNull($deletion->fresh()->completed_at);
        $this->assertDatabaseMissing('ledgers', ['id' => $ledger->id]);
    }

    #[Test]
    public function dry_runは残す行と消す行を分けて表示する(): void
    {
        $keep = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);
        $drop = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);
        $keepDeletion = $this->interruptAfterArchiveRow($keep, 120);
        $dropDeletion = $this->interruptAfterArchiveRow($drop, 120);
        $this->addVersion($keep, now()->subMinutes(30), 'edit');

        $output = $this->recover(['--dry-run' => true]);

        $this->assertMatchesRegularExpression("/deletion_id={$keepDeletion->id} .*残す/", $output);
        $this->assertMatchesRegularExpression("/deletion_id={$dropDeletion->id} .*消す/", $output);
        $this->assertDatabaseHas('ledgers', ['id' => $drop->id]);
    }
}
