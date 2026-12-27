<?php

namespace Tests\Feature\Ledger;

use App\Jobs\ProcessLedgerForRagJob;
use App\Models\AttachedFile;
use App\Models\ColumnDefine;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDeletion;
use App\Models\LedgerDiff;
use App\Models\User;
use App\Services\Ledger\LedgerArchiveService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\DatabaseMigrationsOnce;

/**
 * `ledger-define:restore` コマンドの統合テスト（IMP-12 / #438）。
 *
 * 復元後に MATCH AGAINST でヒットすることを確かめるため DatabaseMigrationsOnce を使う。
 */
#[Group('database-migrations')]
class RestoreLedgerDefineCommandTest extends TestCase
{
    use DatabaseMigrationsOnce;

    protected bool $tenancy = true;

    protected User $user;

    protected LedgerDefine $ledgerDefine;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $this->setUpDatabaseMigrationsOnce();
        $this->tenant = static::$sharedTenantForMigrationsOnce;

        $this->user = User::factory()->create();
        $this->actingAs($this->user);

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
     * 定義を論理削除し、レコードをアーカイブ経由で物理削除した状態を作る。
     *
     * @return array{ledgerIds: array<int, int>}
     */
    private function deleteDefineWithLedgers(int $ledgerCount, string $reason = 'define_cascade'): array
    {
        $ledgers = Ledger::factory()->count($ledgerCount)->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'ProjectAlpha Document'],
        ]);

        $archiveService = app(LedgerArchiveService::class);
        $ledgerIds = [];
        foreach ($ledgers as $ledger) {
            $ledgerIds[] = $ledger->id;
            $archiveService->archiveAndDelete($ledger, $reason);
        }

        $this->ledgerDefine->delete();

        return ['ledgerIds' => $ledgerIds];
    }

    #[Test]
    public function 定義とレコードと差分と添付がまとめて戻る(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'ProjectAlpha Document'],
        ]);
        LedgerDiff::factory()->for($ledger)->create(['ledger_define_id' => $this->ledgerDefine->id]);
        $attachedFile = AttachedFile::factory()->create([
            'ledger_id' => $ledger->id,
            'tenant_id' => $this->tenant->id,
        ]);

        app(LedgerArchiveService::class)->archiveAndDelete($ledger, 'define_cascade');
        $this->ledgerDefine->delete();

        $exitCode = Artisan::call('ledger-define:restore', [
            'tenant' => $this->tenant->id,
            'id' => $this->ledgerDefine->id,
            '--by' => 'test-operator',
        ]);

        $this->assertSame(0, $exitCode, Artisan::output());
        $this->assertNotSoftDeleted('ledger_defines', ['id' => $this->ledgerDefine->id]);
        $this->assertDatabaseHas('ledgers', ['id' => $ledger->id]);
        $this->assertDatabaseHas('ledger_diffs', ['ledger_id' => $ledger->id]);
        $this->assertNotSoftDeleted('attached_files', ['id' => $attachedFile->id]);
    }

    #[Test]
    public function 復元した行のchanged_atが今になる(): void
    {
        // #498 §2.1: 復元はスナップショットの changed_at を捨てて入れる。ledgers は
        // Mroonga のストレージモードでも INSERT に ON UPDATE CURRENT_TIMESTAMP(6) が効くため、
        // 列を渡さなければ挿入した今の時刻になり、BI 転送は復元を新しい変更として拾える。
        $ledger = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);
        $originalChangedAt = DB::table('ledgers')->where('id', $ledger->id)->value('changed_at');

        app(LedgerArchiveService::class)->archiveAndDelete($ledger, 'define_cascade');
        $this->ledgerDefine->delete();

        $this->travel(5)->seconds();
        Artisan::call('ledger-define:restore', [
            'tenant' => $this->tenant->id,
            'id' => $this->ledgerDefine->id,
            '--by' => 'test-operator',
        ]);

        $restoredChangedAt = DB::table('ledgers')->where('id', $ledger->id)->value('changed_at');

        $this->assertNotSame($originalChangedAt, $restoredChangedAt);
        $this->assertGreaterThan($originalChangedAt, $restoredChangedAt);
    }

    #[Test]
    public function 復元後に全文検索でヒットする(): void
    {
        $state = $this->deleteDefineWithLedgers(1);

        $exitCode = Artisan::call('ledger-define:restore', [
            'tenant' => $this->tenant->id,
            'id' => $this->ledgerDefine->id,
            '--by' => 'test-operator',
        ]);
        $this->assertSame(0, $exitCode, Artisan::output());

        $results = Ledger::search('ProjectAlpha')->get();
        $this->assertTrue($results->contains('id', $state['ledgerIds'][0]));
    }

    #[Test]
    public function manualは定義復元に巻き込まれない(): void
    {
        $manualLedger = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);
        app(LedgerArchiveService::class)->archiveAndDelete($manualLedger, 'manual');

        $cascadeState = $this->deleteDefineWithLedgers(1);

        Artisan::call('ledger-define:restore', [
            'tenant' => $this->tenant->id,
            'id' => $this->ledgerDefine->id,
            '--by' => 'test-operator',
        ]);

        $this->assertDatabaseHas('ledgers', ['id' => $cascadeState['ledgerIds'][0]]);
        $this->assertDatabaseMissing('ledgers', ['id' => $manualLedger->id]);
    }

    #[Test]
    public function ragジョブが復元件数だけdispatchされる(): void
    {
        $state = $this->deleteDefineWithLedgers(3);

        Artisan::call('ledger-define:restore', [
            'tenant' => $this->tenant->id,
            'id' => $this->ledgerDefine->id,
            '--by' => 'test-operator',
        ]);

        Queue::assertPushed(ProcessLedgerForRagJob::class, 3);
    }

    #[Test]
    public function 完了していない削除があると中止する(): void
    {
        $ledger = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);

        LedgerDeletion::factory()->incomplete()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $this->ledgerDefine->id,
        ]);
        $this->ledgerDefine->delete();

        $exitCode = Artisan::call('ledger-define:restore', [
            'tenant' => $this->tenant->id,
            'id' => $this->ledgerDefine->id,
            '--by' => 'test-operator',
        ]);

        $this->assertSame(1, $exitCode);
        $this->assertSoftDeleted('ledger_defines', ['id' => $this->ledgerDefine->id]);
    }

    #[Test]
    public function 復元先のidが埋まっていると中止する(): void
    {
        $state = $this->deleteDefineWithLedgers(1);
        $archivedLedgerId = $state['ledgerIds'][0];

        // 復元対象の id を、復元前に別レコードが再利用した状態を模す。
        $snapshot = json_decode(
            DB::table('ledger_deletions')->where('ledger_id', $archivedLedgerId)->value('ledger_snapshot'),
            true
        );
        DB::table('ledgers')->insert($snapshot);

        $exitCode = Artisan::call('ledger-define:restore', [
            'tenant' => $this->tenant->id,
            'id' => $this->ledgerDefine->id,
            '--by' => 'test-operator',
        ]);

        $this->assertSame(1, $exitCode);
        // id 衝突は他のレコードの復元 INSERT より前に検知されるべきで、
        // 定義が「復元済みだが一部レコードだけ戻っていない」という中途半端な
        // 状態のまま止まってはならない（コードレビュー blocking #3 の回帰確認）。
        $this->assertSoftDeleted('ledger_defines', ['id' => $this->ledgerDefine->id]);
    }
}
