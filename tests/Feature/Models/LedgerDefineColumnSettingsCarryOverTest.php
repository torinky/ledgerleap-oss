<?php

namespace Tests\Feature\Models;

use App\Models\LedgerDefine;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 今の定義の編集画面は、列の項目を名前で拾い直して保存する。その画面が知らない列の設定（#565 の例示文）が、保存で消えないこと。
 */
class LedgerDefineColumnSettingsCarryOverTest extends TestCase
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
                ['id' => 1, 'name' => '設備名', 'type' => 'text', 'order' => 1, 'placeholder' => '例: 主射出機 No.3'],
                ['id' => 2, 'name' => '備考', 'type' => 'text', 'order' => 2],
            ],
        ]);
    }

    #[Test]
    public function saving_columns_that_lack_the_item_keeps_the_stored_placeholder(): void
    {
        $define = $this->define();

        $define->column_define = [
            ['id' => 1, 'name' => '設備名（改）', 'type' => 'text', 'order' => 1],
            ['id' => 2, 'name' => '備考', 'type' => 'text', 'order' => 2],
        ];
        $define->save();

        $columns = $define->fresh()->column_define;
        $this->assertSame('設備名（改）', $columns[1]->name);
        $this->assertSame('例: 主射出機 No.3', $columns[1]->placeholder);
        $this->assertSame('', $columns[2]->placeholder);
    }

    #[Test]
    public function sending_an_empty_placeholder_clears_it(): void
    {
        $define = $this->define();

        $define->column_define = [
            ['id' => 1, 'name' => '設備名', 'type' => 'text', 'order' => 1, 'placeholder' => ''],
        ];
        $define->save();

        $this->assertSame('', $define->fresh()->column_define[1]->placeholder);
    }

    #[Test]
    public function a_new_column_does_not_inherit_from_a_removed_one(): void
    {
        $define = $this->define();

        $define->column_define = [
            ['id' => 3, 'name' => '別の列', 'type' => 'text', 'order' => 1],
        ];
        $define->save();

        $this->assertSame('', $define->fresh()->column_define[3]->placeholder);
    }
}
