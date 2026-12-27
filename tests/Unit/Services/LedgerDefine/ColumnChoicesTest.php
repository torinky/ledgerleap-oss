<?php

namespace Tests\Unit\Services\LedgerDefine;

use App\Models\ColumnDefine;
use App\Models\ColumnTypes\CheckboxType;
use App\Services\LedgerDefine\ColumnChoices;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * 選択肢（#566）。表示名の並びと選択肢の組み直し、`ColumnDefine` での `options` との一致を押さえる。
 */
class ColumnChoicesTest extends TestCase
{
    #[Test]
    public function labels_become_choices_with_ids_in_order(): void
    {
        $choices = ColumnChoices::fromLabels(['日常', '週次', '月次']);

        $this->assertSame(['c1', 'c2', 'c3'], array_column($choices, 'id'));
        $this->assertSame(['日常', '週次', '月次'], array_column($choices, 'label'));
        $this->assertSame([false, false, false], array_column($choices, 'retired'));
    }

    #[Test]
    public function empty_and_repeated_labels_are_dropped(): void
    {
        $this->assertSame(['日常', '週次'], array_column(ColumnChoices::fromLabels(['日常', '', ' ', '日常', '週次']), 'label'));
    }

    #[Test]
    public function rebuilding_from_labels_keeps_ids_and_descriptions_of_the_same_label(): void
    {
        $original = [
            ['id' => 'c1', 'label' => '日常', 'description' => '毎朝', 'retired' => false],
            ['id' => 'c2', 'label' => '週次', 'description' => '', 'retired' => false],
        ];

        $choices = ColumnChoices::fromLabels(['週次', '日常', '臨時'], $original);

        $this->assertSame(['c2', 'c1', 'c3'], array_column($choices, 'id'));
        $this->assertSame('毎朝', $choices[1]['description']);
    }

    #[Test]
    public function a_removed_label_is_deleted_and_its_id_is_not_reused(): void
    {
        $original = [
            ['id' => 'c1', 'label' => '日常', 'description' => '', 'retired' => false],
            ['id' => 'c2', 'label' => '週次', 'description' => '', 'retired' => false],
        ];

        $choices = ColumnChoices::fromLabels(['日常', '臨時'], $original);

        $this->assertSame(['日常', '臨時'], array_column($choices, 'label'));
        $this->assertSame(['c1', 'c3'], array_column($choices, 'id'));
    }

    #[Test]
    public function a_retired_choice_the_screen_cannot_see_is_kept_after_the_active_ones(): void
    {
        $original = [
            ['id' => 'c1', 'label' => '日常', 'description' => '', 'retired' => false],
            ['id' => 'c2', 'label' => '旧区分', 'description' => '古い', 'retired' => true],
        ];

        $choices = ColumnChoices::fromLabels(['日常', '週次'], $original);

        $this->assertSame(['日常', '週次', '旧区分'], array_column($choices, 'label'));
        $this->assertSame([false, false, true], array_column($choices, 'retired'));
        $this->assertSame(['日常', '週次'], ColumnChoices::activeLabels($choices));
    }

    #[Test]
    public function a_retired_label_that_comes_back_is_revived_with_the_same_id(): void
    {
        $original = [['id' => 'c2', 'label' => '旧区分', 'description' => '古い', 'retired' => true]];

        $choices = ColumnChoices::fromLabels(['旧区分'], $original);

        $this->assertSame([['id' => 'c2', 'label' => '旧区分', 'description' => '古い', 'retired' => false]], $choices);
    }

    #[Test]
    public function column_define_without_choices_builds_them_and_keeps_options_the_same(): void
    {
        $column = new ColumnDefine(['id' => 1, 'name' => '区分', 'order' => 1, 'type' => 'select', 'options' => ['日常', '週次']]);

        $this->assertSame(['日常', '週次'], $column->options);
        $this->assertSame(['c1', 'c2'], array_column($column->choices, 'id'));
        $this->assertSame(['日常', '週次'], $column->getInputType()->options);
        $this->assertArrayHasKey('choices', $column->toArray());
    }

    #[Test]
    public function column_define_with_choices_takes_them_as_the_truth_and_hides_the_retired_from_options(): void
    {
        $column = new ColumnDefine(['id' => 1, 'name' => '区分', 'order' => 1, 'type' => 'chk', 'options' => ['古い値'], 'choices' => [
            ['id' => 'c1', 'label' => '日常', 'description' => '毎朝', 'retired' => false],
            ['id' => 'c2', 'label' => '旧区分', 'description' => '', 'retired' => true],
        ]]);

        $this->assertSame(['日常'], $column->options);
        $this->assertSame(['日常'], $column->getInputType() instanceof CheckboxType ? $column->options : []);
        $this->assertCount(2, $column->choices);
    }

    #[Test]
    public function other_types_have_no_choices(): void
    {
        $column = new ColumnDefine(['id' => 1, 'name' => '備考', 'order' => 1, 'type' => 'text']);

        $this->assertSame([], $column->choices);
        $this->assertArrayNotHasKey('choices', $column->toArray());
    }

    #[Test]
    public function renames_lists_only_the_choices_whose_label_changed_under_the_same_id(): void
    {
        $before = [
            ['id' => 'c1', 'label' => '日常', 'description' => '', 'retired' => false],
            ['id' => 'c2', 'label' => '週次', 'description' => '', 'retired' => false],
            ['id' => 'c3', 'label' => '月次', 'description' => '', 'retired' => false],
        ];
        $after = [
            ['id' => 'c1', 'label' => '毎日', 'description' => '説明だけ足した', 'retired' => false],
            ['id' => 'c2', 'label' => '週次', 'description' => '', 'retired' => true],
            ['id' => 'c4', 'label' => '臨時', 'description' => '', 'retired' => false],
        ];

        $this->assertSame(['日常' => '毎日'], ColumnChoices::renames($before, $after));
    }

    #[Test]
    public function a_swap_of_two_labels_is_applied_in_one_pass(): void
    {
        $renames = ['A' => 'B', 'B' => 'A'];

        $this->assertSame('B', ColumnChoices::applyRenames('select', 'A', $renames));
        $this->assertSame(['B', 'A'], ColumnChoices::applyRenames('chk', ['A', 'B'], $renames));
    }

    #[Test]
    public function values_that_do_not_change_give_null(): void
    {
        $this->assertNull(ColumnChoices::applyRenames('select', '週次', ['日常' => '毎日']));
        $this->assertNull(ColumnChoices::applyRenames('chk', ['週次'], ['日常' => '毎日']));
        $this->assertNull(ColumnChoices::applyRenames('select', '', ['日常' => '毎日']));
    }

    #[Test]
    public function a_checkbox_in_the_map_shape_is_rewritten_as_a_list(): void
    {
        $this->assertSame(['毎日', '週次'], ColumnChoices::applyRenames('chk', ['日常' => true, '週次' => true], ['日常' => '毎日']));
    }
}
