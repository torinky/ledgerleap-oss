<?php

namespace Tests\Feature\Services;

use App\Models\LedgerDefine;
use App\Services\LedgerDefine\ChoiceValueValidator;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * MCP と REST の書き込みに当てる、選択肢の検査（#566 段階 2、旧 P2 の 3）。
 */
class ChoiceValueValidatorTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private LedgerDefine $define;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->define = LedgerDefine::factory()->create([
            'column_define' => [
                ['id' => 0, 'name' => '区分', 'type' => 'select', 'order' => 1, 'options' => [], 'choices' => [
                    ['id' => 'c1', 'label' => '日常', 'description' => '', 'retired' => false],
                    ['id' => 'c2', 'label' => '旧区分', 'description' => '', 'retired' => true],
                ]],
                ['id' => 1, 'name' => '点検項目', 'type' => 'chk', 'order' => 2, 'options' => ['外観', '動作']],
                ['id' => 2, 'name' => '備考', 'type' => 'text', 'order' => 3],
            ],
        ]);
    }

    private function validate(array $content, array $current = []): void
    {
        app(ChoiceValueValidator::class)->validate($this->define->fresh(), $content, $current);
    }

    #[Test]
    public function values_that_are_choices_pass(): void
    {
        $this->validate([0 => '日常', 1 => ['外観', '動作'], 2 => '自由']);
        $this->validate([0 => '', 1 => []]);

        $this->assertTrue(true);
    }

    #[Test]
    public function a_value_that_is_not_a_choice_is_refused_with_the_usable_values(): void
    {
        try {
            $this->validate([0 => '毎日']);
            $this->fail('拒まれなかった');
        } catch (ValidationException $e) {
            $message = $e->errors()['content.0'][0];
            $this->assertStringContainsString('毎日', $message);
            $this->assertStringContainsString('日常', $message, '選べる値を知らせる');
            $this->assertStringNotContainsString('旧区分', $message, '廃止した選択肢は選べる値に出さない');
        }
    }

    #[Test]
    public function a_retired_choice_is_refused_for_a_new_value_but_kept_when_the_record_already_has_it(): void
    {
        $this->expectException(ValidationException::class);
        try {
            $this->validate([0 => '旧区分']);
        } finally {
            $this->validate([0 => '旧区分'], [0 => '旧区分']);
        }
    }

    #[Test]
    public function a_checkbox_label_that_is_not_a_choice_is_refused_in_either_value_shape(): void
    {
        foreach ([['外観', '清掃'], ['外観' => true, '清掃' => true]] as $value) {
            try {
                $this->validate([1 => $value]);
                $this->fail('拒まれなかった');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('content.1', $e->errors());
            }
        }
    }

    #[Test]
    public function columns_that_are_not_written_are_not_judged(): void
    {
        $this->validate([2 => '備考だけ']);

        $this->assertTrue(true);
    }
}
