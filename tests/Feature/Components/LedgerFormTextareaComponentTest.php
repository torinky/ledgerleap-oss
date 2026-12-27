<?php

namespace Tests\Feature\Components;

use App\Models\ColumnDefine;
use Tests\TestCase;

class LedgerFormTextareaComponentTest extends TestCase
{
    public function test_textarea_component_renders_plain_textarea_in_demo_mode(): void
    {
        // 部品は ColumnDefine を受け取る（#565 で例示文を placeholderText() から読むようになった）。
        // stdClass を渡すと placeholderText() が無くて落ちる。
        $columnDefine = new ColumnDefine([
            'id' => 7,
            'name' => '複数行テキスト',
            'order' => 1,
            'type' => 'textarea',
            'required' => false,
            'options' => [
                'placeholder' => '複数行で入力',
                'hint' => '補足説明',
            ],
        ]);

        $view = $this->withViewErrors([])->blade('<x-ledger.form.textarea :columnDefine="$columnDefine" :isDemo="true" />', [
            'columnDefine' => $columnDefine,
        ]);

        $view->assertSee('<textarea', false);
        $view->assertSee('name="content[7]"', false);
        $view->assertSee('rows="5"', false);
        $view->assertSee('複数行で入力');
        $view->assertDontSee('wire:model.defer="content.7"', false);
    }
}
