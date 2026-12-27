<?php

namespace Tests\Feature\Models;

use App\Models\Ledger;
use App\Models\LedgerDefine;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * チェックボックスの値は、保存のときに選んだ表示名の並びへそろう（#564）。
 */
class LedgerCheckboxValueShapeTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
    }

    private function define(): LedgerDefine
    {
        return LedgerDefine::factory()->create([
            'column_define' => [
                ['id' => 0, 'name' => '件名', 'type' => 'text', 'order' => 1],
                ['id' => 1, 'name' => '点検項目', 'type' => 'chk', 'order' => 2, 'options' => ['外観', '動作', '清掃']],
            ],
        ]);
    }

    #[Test]
    public function a_map_from_the_old_form_is_saved_as_a_list(): void
    {
        $define = $this->define();

        $ledger = Ledger::factory()->create(['ledger_define_id' => $define->id, 'content' => ['件名', ['外観' => true, '動作' => false, '清掃' => true]]]);

        $this->assertSame(['外観', '清掃'], $ledger->fresh()->content[1]);
    }

    #[Test]
    public function a_list_stays_a_list(): void
    {
        $define = $this->define();

        $ledger = Ledger::factory()->create(['ledger_define_id' => $define->id, 'content' => ['件名', ['動作']]]);

        $this->assertSame(['動作'], $ledger->fresh()->content[1]);
    }

    #[Test]
    public function nothing_selected_is_an_empty_list(): void
    {
        $define = $this->define();

        $ledger = Ledger::factory()->create(['ledger_define_id' => $define->id, 'content' => ['件名', ['外観' => false]]]);

        $this->assertSame([], $ledger->fresh()->content[1]);
    }
}
