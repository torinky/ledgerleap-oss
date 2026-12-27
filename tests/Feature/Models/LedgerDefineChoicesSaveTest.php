<?php

namespace Tests\Feature\Models;

use App\Models\LedgerDefine;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 選択肢（#566）の保存。今の定義の編集画面は `options`（表示名の並び）だけを送るので、
 * 保存のときに `choices` を組み直し、画面が知らない廃止済みの選択肢を消さないこと。
 */
class LedgerDefineChoicesSaveTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
    }

    private function stored(LedgerDefine $define): array
    {
        return json_decode(DB::table('ledger_defines')->where('id', $define->id)->value('column_define'), true);
    }

    #[Test]
    public function a_new_define_gets_choices_from_its_options(): void
    {
        $define = LedgerDefine::factory()->create([
            'column_define' => [['id' => 1, 'name' => '区分', 'type' => 'select', 'order' => 1, 'options' => ['日常', '週次']]],
        ]);

        $column = $this->stored($define)[0];
        $this->assertSame(['日常', '週次'], $column['options']);
        $this->assertSame(['c1', 'c2'], array_column($column['choices'], 'id'));
    }

    #[Test]
    public function saving_options_only_keeps_ids_descriptions_and_the_retired_choice(): void
    {
        $define = LedgerDefine::factory()->create([
            'column_define' => [['id' => 1, 'name' => '区分', 'type' => 'select', 'order' => 1, 'options' => [], 'choices' => [
                ['id' => 'c1', 'label' => '日常', 'description' => '毎朝', 'retired' => false],
                ['id' => 'c2', 'label' => '旧区分', 'description' => '', 'retired' => true],
            ]]],
        ]);

        // 今の編集画面: 廃止済みは見えず、`options` の並びだけで保存する
        $define->column_define = [['id' => 1, 'name' => '区分', 'type' => 'select', 'order' => 1, 'options' => ['週次', '日常']]];
        $define->save();

        $column = $this->stored($define)[0];
        $this->assertSame(['週次', '日常'], $column['options']);
        $this->assertSame(['週次', '日常', '旧区分'], array_column($column['choices'], 'label'));
        $this->assertSame(['c3', 'c1', 'c2'], array_column($column['choices'], 'id'));
        $this->assertSame('毎朝', $column['choices'][1]['description']);
        $this->assertTrue($column['choices'][2]['retired']);
    }

    #[Test]
    public function choices_that_arrive_are_the_truth_and_rewrite_options(): void
    {
        $define = LedgerDefine::factory()->create([
            'column_define' => [['id' => 1, 'name' => '区分', 'type' => 'chk', 'order' => 1, 'options' => ['日常', '週次']]],
        ]);

        $define->column_define = [['id' => 1, 'name' => '区分', 'type' => 'chk', 'order' => 1, 'options' => ['無視される'], 'choices' => [
            ['id' => 'c1', 'label' => '日常', 'description' => '', 'retired' => true],
            ['id' => 'c2', 'label' => '週次', 'description' => '', 'retired' => false],
        ]]];
        $define->save();

        $this->assertSame(['週次'], $this->stored($define)[0]['options']);
    }
}
