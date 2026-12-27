<?php

namespace Tests\Unit\Services\Ledger;

use App\Models\ColumnDefine;
use App\Services\Ledger\FormSaveSummary;
use App\Services\Ledger\LedgerDiffProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 保存前の確認に載せる変更の一覧（#527 の段階 2、計画 §5.5）。
 *
 * 「変更なし」の決め方は、履歴タブの差分（LedgerDiffProcessor）と同じ「空」の規則を使う。
 * 確認で見えた変更が、保存したあとの履歴で見える変更と食い違わないことを守る。
 */
class FormSaveSummaryTest extends TestCase
{
    /** @return list<ColumnDefine> */
    private function columns(): array
    {
        $make = fn (int $id, string $name, string $type, array $options = []) => new ColumnDefine((object) [
            'id' => $id, 'name' => $name, 'type' => $type, 'order' => $id + 1, 'required' => false,
            'unique' => false, 'options' => $options, 'group' => 'g', 'file' => null, 'sort_index' => null,
        ]);

        return [
            $make(0, '設備名', 'text'),
            $make(1, '圧力', 'number', ['unit' => 'MPa']),
            $make(2, '異常の有無', 'chk', ['a', 'b', 'c']),
            $make(3, '写真', 'files'),
        ];
    }

    private function summary(): FormSaveSummary
    {
        return new FormSaveSummary($this->columns());
    }

    #[Test]
    public function only_changed_columns_are_listed_in_screen_order_with_units(): void
    {
        $rows = $this->summary()->changes(
            [0 => '受変電設備', 1 => '0.4', 2 => ['a']],
            [0 => '受変電設備 No.3', 1 => '0.5', 2 => ['a']],
        );

        $this->assertSame([
            ['id' => 0, 'name' => '設備名', 'before' => '受変電設備', 'after' => '受変電設備 No.3'],
            ['id' => 1, 'name' => '圧力', 'before' => '0.4 MPa', 'after' => '0.5 MPa'],
        ], $rows);
    }

    #[Test]
    public function a_value_put_back_is_not_a_change_and_empties_are_the_same(): void
    {
        $rows = $this->summary()->changes(
            [0 => '元の値', 1 => null, 2 => []],
            [0 => '元の値', 1 => '', 2 => ['', null]],
        );

        $this->assertSame([], $rows);
    }

    #[Test]
    public function the_order_of_multiple_values_does_not_make_a_change_but_a_new_value_does(): void
    {
        $same = $this->summary()->changes([2 => ['a', 'b']], [2 => ['b', 'a']]);
        $this->assertSame([], $same);

        $rows = $this->summary()->changes([2 => ['a']], [2 => ['a', 'c']]);
        $this->assertSame('a', $rows[0]['before']);
        $this->assertSame('a、c', $rows[0]['after']);
    }

    #[Test]
    public function an_empty_side_reads_as_the_empty_label(): void
    {
        $rows = $this->summary()->changes([0 => null], [0 => '新しい値']);

        $this->assertSame('（空）', $rows[0]['before']);
        $this->assertSame('新しい値', $rows[0]['after']);
    }

    #[Test]
    public function files_show_the_count_and_the_names_added_and_removed(): void
    {
        $rows = $this->summary()->changes([], [], [
            3 => ['before' => 2, 'added' => ['新.jpg'], 'removed' => ['旧1.jpg', '旧2.jpg']],
        ]);

        $this->assertSame([[
            'id' => 3, 'name' => '写真', 'before' => '2件', 'after' => '1件（＋新.jpg ／ －旧1.jpg、旧2.jpg）',
        ]], $rows);

        // 足しても外してもいなければ、一覧に出さない
        $this->assertSame([], $this->summary()->changes([], [], [3 => ['before' => 2, 'added' => [], 'removed' => []]]));
    }

    #[Test]
    public function the_filled_list_keeps_only_columns_with_a_value_and_counts_files(): void
    {
        $rows = $this->summary()->filled([0 => '設備', 1 => '', 2 => ['a', 'b']], [3 => 2]);

        $this->assertSame([
            ['id' => 0, 'name' => '設備名', 'value' => '設備'],
            ['id' => 2, 'name' => '異常の有無', 'value' => 'a、b'],
            ['id' => 3, 'name' => '写真', 'value' => '2件'],
        ], $rows);
    }

    #[Test]
    public function a_nested_value_does_not_raise_a_warning_and_still_compares(): void
    {
        // レビュー #527 の nit-3。文字にできない値（入れ子の配列）でも、警告を出さずに比べて書く
        $rows = $this->summary()->changes([2 => [['a'], 'b']], [2 => [['a'], 'c']]);

        $this->assertCount(1, $rows);
        $this->assertSame('["a"]、b', $rows[0]['before']);
        $this->assertSame([], $this->summary()->changes([2 => [['a'], 'b']], [2 => ['b', ['a']]]));
    }

    /**
     * 確認で「変更なし」とする組は、保存したあと履歴タブ（LedgerDiffProcessor）が「変更なし」とする組と同じ。
     * 履歴は `normalizeEmptyValue` のあと JSON で比べる。文字どうしの組で、同じ答えになることを押さえる
     * （複数の値の順序だけは、画面の見え方を優先して確認では同じとする。ここには入れない）。
     *
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    public static function pairs(): array
    {
        return [
            '同じ文字' => ['受変電設備', '受変電設備'],
            '違う文字' => ['受変電設備', '受変電設備 No.3'],
            '空文字と null' => ['', null],
            '空の配列と空文字' => [[], ''],
            '空の要素だけの配列と null' => [['', null], null],
            '値と空' => ['a', ''],
            '数の見た目の違い' => ['1.0', '1'],
            '空白だけと空' => ['  ', null],
            '配列の違い' => [['a', 'b'], ['a', 'c']],
            '配列が同じ' => [['a', 'b'], ['a', 'b']],
        ];
    }

    #[Test]
    #[DataProvider('pairs')]
    public function the_verdict_matches_the_history_diff_for_the_same_pair(mixed $a, mixed $b): void
    {
        $diffs = new LedgerDiffProcessor;
        $history = json_encode($diffs->normalizeEmptyValue($a)) !== json_encode($diffs->normalizeEmptyValue($b));

        $confirm = $this->summary()->changes([0 => $a], [0 => $b]) !== [];

        $this->assertSame($history, $confirm);
    }
}
