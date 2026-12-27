<?php

namespace Tests\Feature\Ledger;

use App\Models\AttachedFile;
use App\Models\ColumnDefine;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDeletion;
use App\Models\LedgerDiff;
use App\Models\User;
use App\Services\Ledger\LedgerArchiveService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\DatabaseMigrationsOnce;

/**
 * LedgerArchiveService::archiveAndDelete() の統合テスト。
 *
 * ledgers / ledger_diffs は Mroonga であり、削除・全文検索の副作用を
 * トランザクションのロールバックでは切り離せないため DatabaseMigrationsOnce を使う
 * （内部の設計メモ §2.10）。
 */
#[CoversClass(LedgerArchiveService::class)]
#[Group('database-migrations')]
class LedgerArchiveServiceTest extends TestCase
{
    use DatabaseMigrationsOnce;

    protected bool $tenancy = true;

    protected User $user;

    protected LedgerDefine $ledgerDefine;

    protected function setUp(): void
    {
        parent::setUp();

        // AttachedFile / Ledger のオブザーバが ProcessLedgerForRagJob を dispatch する。
        // 実際の埋め込みコンテナは呼ばせない。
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

    #[Test]
    public function 削除するとアーカイブが作られ本体が消える(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'ProjectAlpha Document'],
        ]);
        $ledgerId = $ledger->id;

        $archiveId = app(LedgerArchiveService::class)->archiveAndDelete($ledger, 'manual');

        $this->assertDatabaseHas('ledger_deletions', [
            'id' => $archiveId,
            'ledger_id' => $ledgerId,
            'ledger_define_id' => $this->ledgerDefine->id,
            'deleted_reason' => 'manual',
        ]);
        $this->assertDatabaseMissing('ledgers', ['id' => $ledgerId]);
        $this->assertDatabaseMissing('ledger_diffs', ['ledger_id' => $ledgerId]);
    }

    #[Test]
    public function アーカイブは生の列値を保持する(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'ProjectAlpha Document'],
        ]);
        $ledgerId = $ledger->id;

        $rawBefore = DB::table('ledgers')->where('id', $ledgerId)->first();

        $archiveId = app(LedgerArchiveService::class)->archiveAndDelete($ledger, 'manual');

        $snapshot = json_decode(
            DB::table('ledger_deletions')->where('id', $archiveId)->value('ledger_snapshot'),
            true
        );

        $this->assertSame($rawBefore->content, $snapshot['content']);
        $this->assertSame($rawBefore->id, $snapshot['id']);
    }

    #[Test]
    public function 添付ファイルは論理削除される(): void
    {
        $ledger = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);
        $attachedFile = AttachedFile::factory()->create([
            'ledger_id' => $ledger->id,
            'tenant_id' => $this->tenant->id,
        ]);

        app(LedgerArchiveService::class)->archiveAndDelete($ledger, 'manual');

        $this->assertSoftDeleted('attached_files', ['id' => $attachedFile->id]);
    }

    #[Test]
    public function ragチャンクは物理削除される(): void
    {
        $ledger = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);
        DB::table('ledger_chunks')->insert([
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'folder_id' => $this->ledgerDefine->folder_id,
            'chunk_index' => 0,
            'chunk_text' => 'dummy',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(LedgerArchiveService::class)->archiveAndDelete($ledger, 'manual');

        $this->assertDatabaseMissing('ledger_chunks', ['ledger_id' => $ledger->id]);
    }

    #[Test]
    public function 完了フラグが立つ(): void
    {
        $ledger = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);

        $archiveId = app(LedgerArchiveService::class)->archiveAndDelete($ledger, 'manual');

        $completedAt = DB::table('ledger_deletions')->where('id', $archiveId)->value('completed_at');
        $this->assertNotNull($completedAt);
    }

    #[Test]
    public function 差分の全履歴もアーカイブされる(): void
    {
        $ledger = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);
        LedgerDiff::factory()->for($ledger)->create(['ledger_define_id' => $this->ledgerDefine->id]);
        LedgerDiff::factory()->for($ledger)->create(['ledger_define_id' => $this->ledgerDefine->id]);

        $archiveId = app(LedgerArchiveService::class)->archiveAndDelete($ledger, 'manual');

        $diffsSnapshot = json_decode(
            DB::table('ledger_deletions')->where('id', $archiveId)->value('diffs_snapshot'),
            true
        );

        $this->assertCount(2, $diffsSnapshot);
    }

    #[Test]
    public function 差分を消したあとで止まった削除をやり直しても差分の履歴が残る(): void
    {
        $ledger = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);
        LedgerDiff::factory()->for($ledger)->create(['ledger_define_id' => $this->ledgerDefine->id]);
        LedgerDiff::factory()->for($ledger)->create(['ledger_define_id' => $this->ledgerDefine->id]);

        // 4 段目（差分の物理削除）まで進み、5 段目の前で止まった状態を作る（#493）。
        $interruptedId = LedgerDeletion::create([
            'tenant_id' => $this->tenant->id,
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $ledger->ledger_define_id,
            'deleted_reason' => 'manual',
            'deleted_at' => now()->subHours(2),
            'completed_at' => null,
            'ledger_snapshot' => json_encode(DB::table('ledgers')->where('id', $ledger->id)->first()),
            'diffs_snapshot' => json_encode(DB::table('ledger_diffs')->where('ledger_id', $ledger->id)->get()),
        ])->id;
        DB::table('ledger_diffs')->where('ledger_id', $ledger->id)->delete();

        $archiveId = app(LedgerArchiveService::class)->archiveAndDelete($ledger, 'manual');

        $this->assertSame($interruptedId, $archiveId);
        $this->assertSame(1, DB::table('ledger_deletions')->where('ledger_id', $ledger->id)->count());
        $archive = DB::table('ledger_deletions')->where('id', $archiveId)->first();
        $this->assertNotNull($archive->completed_at);
        $this->assertCount(2, json_decode($archive->diffs_snapshot, true));
        $this->assertDatabaseMissing('ledgers', ['id' => $ledger->id]);
    }

    #[Test]
    public function やり直しでは古い写しと今の差分を合わせて残す(): void
    {
        $ledger = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);
        $oldDiff = LedgerDiff::factory()->for($ledger)->create(['ledger_define_id' => $this->ledgerDefine->id]);

        LedgerDeletion::create([
            'tenant_id' => $this->tenant->id,
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $ledger->ledger_define_id,
            'deleted_reason' => 'manual',
            'deleted_at' => now()->subHours(2),
            'completed_at' => null,
            'ledger_snapshot' => json_encode(DB::table('ledgers')->where('id', $ledger->id)->first()),
            'diffs_snapshot' => json_encode(DB::table('ledger_diffs')->where('ledger_id', $ledger->id)->get()),
        ]);
        DB::table('ledger_diffs')->where('ledger_id', $ledger->id)->delete();

        // 止まったあと本体が残っていたので、利用者が編集して差分が 1 件増えた。
        $newDiff = LedgerDiff::factory()->for($ledger)->create(['ledger_define_id' => $this->ledgerDefine->id]);

        $archiveId = app(LedgerArchiveService::class)->archiveAndDelete($ledger, 'manual');

        $diffIds = array_column(
            json_decode(DB::table('ledger_deletions')->where('id', $archiveId)->value('diffs_snapshot'), true),
            'id'
        );
        sort($diffIds);
        $this->assertSame([$oldDiff->id, $newDiff->id], $diffIds);
    }
}
