<?php

namespace Tests\Unit\Models;

use App\Models\ColumnDefine;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 列の例示文（#565）。列の直下の `placeholder` を読み、textarea は以前の `options['placeholder']` へ戻る。
 */
class ColumnDefinePlaceholderTest extends TestCase
{
    private function column(array $extra): ColumnDefine
    {
        return new ColumnDefine(array_merge(['id' => 1, 'name' => '設備名', 'order' => 1, 'type' => 'text'], $extra));
    }

    #[Test]
    public function the_placeholder_is_read_and_written_back_with_the_column(): void
    {
        $column = $this->column(['placeholder' => '例: 主射出機 No.3']);

        $this->assertSame('例: 主射出機 No.3', $column->placeholderText());
        $this->assertSame('例: 主射出機 No.3', $column->toArray()['placeholder']);
    }

    #[Test]
    public function a_column_without_one_has_an_empty_placeholder(): void
    {
        $column = $this->column([]);

        $this->assertSame('', $column->placeholderText());
        $this->assertSame('', $column->toArray()['placeholder']);
    }

    #[Test]
    public function a_textarea_falls_back_to_the_placeholder_it_used_to_keep_in_options(): void
    {
        $this->assertSame('旧', $this->column(['type' => 'textarea', 'options' => ['placeholder' => '旧']])->placeholderText());
        $this->assertSame('新', $this->column(['type' => 'textarea', 'placeholder' => '新', 'options' => ['placeholder' => '旧']])->placeholderText());
    }
}
