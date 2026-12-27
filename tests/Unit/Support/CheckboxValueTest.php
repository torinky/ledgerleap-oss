<?php

namespace Tests\Unit\Support;

use App\Support\CheckboxValue;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * チェックボックスの値の 2 つの形（並びと対応表）から、選ばれた表示名を取り出す（#564）。
 */
class CheckboxValueTest extends TestCase
{
    #[Test]
    public function a_list_gives_its_labels(): void
    {
        $this->assertSame(['あり', 'なし'], CheckboxValue::labels(['あり', 'なし']));
    }

    #[Test]
    public function a_map_gives_the_labels_that_are_selected(): void
    {
        $this->assertSame(['あり'], CheckboxValue::labels(['あり' => true, 'なし' => false]));
        $this->assertSame(['あり'], CheckboxValue::labels(['あり' => '1', 'なし' => '0']), '事前入力のリンクは 1 を書く');
    }

    #[Test]
    public function a_mix_of_both_is_read_as_both(): void
    {
        $this->assertSame(['あり', 'なし'], CheckboxValue::labels([0 => 'あり', 'なし' => true]));
    }

    #[Test]
    public function empty_values_give_nothing(): void
    {
        $this->assertSame([], CheckboxValue::labels([]));
        $this->assertSame([], CheckboxValue::labels(''));
        $this->assertSame([], CheckboxValue::labels(null));
        $this->assertSame([], CheckboxValue::labels(['あり' => false, '' => true, 0 => '']));
    }

    #[Test]
    public function a_single_string_is_one_label_and_repeats_are_dropped(): void
    {
        $this->assertSame(['あり'], CheckboxValue::labels('あり'));
        $this->assertSame(['あり'], CheckboxValue::labels(['あり', 'あり']));
    }
}
