<?php

namespace Tests\Feature\Ledger;

use App\Enums\WorkflowStatus;
use App\Models\Ledger;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\DatabaseMigrationsOnce;

/**
 * #498 §2.1: ledgers.changed_at は同期の時刻で、アプリは書かない。
 *
 * MySQL の ON UPDATE CURRENT_TIMESTAMP(6) が Eloquent の save、DB::table の UPDATE、
 * upsert（INSERT ... ON DUPLICATE KEY UPDATE）のどの経路でも進めることを確かめる。
 * 内容が変わらない書き込みでは進まないことも合わせて確かめる（MySQL の仕様どおりだが、
 * BI 転送の増分がこの性質に依存するため回帰として固定する）。
 *
 * ledgers は Mroonga のストレージモードのため DatabaseMigrationsOnce を使う。
 */
#[Group('database-migrations')]
class LedgerChangedAtTest extends TestCase
{
    use DatabaseMigrationsOnce;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDatabaseMigrationsOnce();
    }

    protected function tearDown(): void
    {
        $this->tearDownDatabaseMigrationsOnce();
        parent::tearDown();
    }

    #[Test]
    public function eloquentの保存でchanged_atが進む(): void
    {
        $ledger = Ledger::factory()->create();
        $before = $ledger->fresh()->getRawOriginal('changed_at');

        usleep(10000);
        $ledger->content = [0 => '更新後の値'];
        $ledger->save();

        $after = $ledger->fresh()->getRawOriginal('changed_at');

        $this->assertNotSame($before, $after);
        $this->assertGreaterThan($before, $after);
    }

    #[Test]
    public function db_tableの更新でchanged_atが進む(): void
    {
        $ledger = Ledger::factory()->create();
        $before = DB::table('ledgers')->where('id', $ledger->id)->value('changed_at');

        usleep(10000);
        DB::table('ledgers')->where('id', $ledger->id)->update(['status' => WorkflowStatus::PENDING_INSPECTION->value]);

        $after = DB::table('ledgers')->where('id', $ledger->id)->value('changed_at');

        $this->assertNotSame($before, $after);
        $this->assertGreaterThan($before, $after);
    }

    #[Test]
    public function upsertでchanged_atが進む(): void
    {
        // factory の create() は version など DB 側の DEFAULT で埋まる列を
        // メモリ上の属性へ反映しないため、生の行を DB::table から読み直す。
        $ledger = Ledger::factory()->create();
        $row = (array) DB::table('ledgers')->where('id', $ledger->id)->first();
        $before = $row['changed_at'];

        usleep(10000);
        DB::table('ledgers')->upsert(
            [[
                'id' => $row['id'],
                'ledger_define_id' => $row['ledger_define_id'],
                'creator_id' => $row['creator_id'],
                'modifier_id' => $row['modifier_id'],
                'status' => WorkflowStatus::PENDING_APPROVAL->value,
                'version' => $row['version'],
                'created_at' => $row['created_at'],
                'updated_at' => now(),
            ]],
            ['id'],
            ['status', 'updated_at']
        );

        $after = DB::table('ledgers')->where('id', $ledger->id)->value('changed_at');

        $this->assertNotSame($before, $after);
        $this->assertGreaterThan($before, $after);
    }

    #[Test]
    public function 値が変わらない更新ではchanged_atが進まない(): void
    {
        $ledger = Ledger::factory()->create(['status' => WorkflowStatus::NONE]);
        $before = DB::table('ledgers')->where('id', $ledger->id)->value('changed_at');

        usleep(10000);
        // 同じ値での UPDATE。MySQL は値が変わらない UPDATE では ON UPDATE を発火しない。
        DB::table('ledgers')->where('id', $ledger->id)->update(['status' => WorkflowStatus::NONE->value]);

        $after = DB::table('ledgers')->where('id', $ledger->id)->value('changed_at');

        $this->assertSame($before, $after);
    }
}
