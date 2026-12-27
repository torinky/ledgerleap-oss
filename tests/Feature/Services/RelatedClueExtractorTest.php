<?php

namespace Tests\Feature\Services;

use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Synonym\TechnicalTermGroup;
use App\Models\Tag;
use App\Models\User;
use App\Services\Ledger\RelatedClueExtractor;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/** #676 U1: RelatedClueExtractor の列の型ごとの取り方、重複の除き方、並び。 */
class RelatedClueExtractorTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->actingAs(User::factory()->create());
    }

    private function make(array $content, array $extraColumns = []): Ledger
    {
        $define = LedgerDefine::factory()->create(['column_define' => array_merge([
            ['id' => 0, 'name' => '管理番号', 'type' => 'auto_number', 'order' => 1, 'options' => ['prefix' => 'EQ-', 'digits' => 3, 'revision' => ''], 'display_level' => 1],
            ['id' => 1, 'name' => '題', 'type' => 'text', 'order' => 2, 'options' => [], 'display_level' => 1],
            ['id' => 2, 'name' => '担当', 'type' => 'user_name', 'order' => 3, 'options' => [], 'display_level' => 2],
            ['id' => 3, 'name' => '本文', 'type' => 'textarea', 'order' => 4, 'options' => [], 'display_level' => 3],
            ['id' => 4, 'name' => '備考', 'type' => 'textarea', 'order' => 5, 'options' => [], 'display_level' => 3],
        ], $extraColumns)]);

        return Ledger::factory()->create(['ledger_define_id' => $define->id, 'content' => $content]);
    }

    private function extract(Ledger $ledger): array
    {
        return app(RelatedClueExtractor::class)->extract($ledger);
    }

    private function values(array $clues, string $kind): array
    {
        return array_values(array_column(array_filter($clues, fn ($c) => $c['kind'] === $kind), 'value'));
    }

    #[Test]
    public function it_takes_numbers_names_and_words_by_column_type_with_their_source(): void
    {
        $ledger = $this->make([0 => 'EQ-100', 1 => '冷却ポンプの異常振動', 2 => '田中太郎', 3 => 'タービンの軸受', 4 => '潤滑油の交換']);

        $clues = $this->extract($ledger);
        $bySource = [];
        foreach ($clues as $c) {
            $bySource[$c['source']][] = $c['value'];
        }

        $this->assertSame(['EQ-100'], $bySource['auto_number']);
        $this->assertContains('田中太郎', $bySource['name_column']);
        $this->assertContains('冷却ポンプ', $bySource['title']);
        $this->assertContains('軸受', $bySource['term']);
        $this->assertContains('潤滑油', $bySource['term']);
        $this->assertSame('題', collect($clues)->firstWhere('value', '冷却ポンプ')['column']);
    }

    #[Test]
    public function names_must_be_two_to_forty_characters_and_exclude_numbers_and_duplicates(): void
    {
        $long = str_repeat('あ', 41);
        $ledger = $this->make([0 => 'EQ-100', 1 => 'EQ-100', 2 => $long, 3 => '山', 4 => '', 5 => ' 山田製作所 '], [['id' => 5, 'name' => '取引先', 'type' => 'text', 'order' => 6, 'options' => [], 'display_level' => 3]]);

        $names = $this->values($this->extract($ledger), 'name');

        $this->assertSame(['山田製作所'], $names);
    }

    #[Test]
    public function a_choice_such_as_a_status_is_not_a_name(): void
    {
        $status = ['id' => 5, 'name' => '商談ステータス', 'type' => 'select', 'order' => 6, 'options' => ['提案中', '受注'], 'display_level' => 2];

        $clues = $this->extract($this->make([0 => '', 1 => '', 2 => '田中太郎', 3 => '', 4 => '', 5 => '提案中'], [$status]));

        $this->assertSame(['田中太郎'], $this->values($clues, 'name'));
    }

    #[Test]
    public function words_are_taken_from_the_text_without_markdown_marks_and_urls(): void
    {
        $ledger = $this->make([0 => '', 1 => '', 2 => '', 3 => "## 点検\n\n---\n- **軸受**の摩耗\n- https://example.com/manual/index.html\n\n|項目|値|\n|---|---|\n|温度|⭐⭐⭐|\n|湿度|42|"]);

        $words = $this->values($this->extract($ledger), 'word');

        $this->assertEqualsCanonicalizing(['点検', '軸受', '摩耗', '項目', '温度', '湿度'], $words, '記号と URL が無く、となりの行とつながらない');
        foreach ($words as $word) {
            $this->assertDoesNotMatchRegularExpression('/[*#|\/]|-{2,}|https|example/', $word);
        }
    }

    #[Test]
    public function words_skip_stop_words_one_character_words_and_values_already_taken_as_names(): void
    {
        $ledger = $this->make([0 => '', 1 => '山田製作所', 2 => '山田製作所', 3 => '確認と対応。油。山田製作所の軸受']);

        $words = $this->values($this->extract($ledger), 'word');

        $this->assertNotContains('確認', $words);
        $this->assertNotContains('対応', $words);
        $this->assertNotContains('油', $words);
        $this->assertNotContains('山田製作所', $words);
        $this->assertContains('軸受', $words);
    }

    #[Test]
    public function dictionary_words_come_first_then_longer_words(): void
    {
        TechnicalTermGroup::create(['synonyms' => ['軸受', 'ベアリング'], 'creator_id' => auth()->id(), 'modifier_id' => auth()->id()]);
        $ledger = $this->make([1 => '別件', 3 => '冷却ポンプの異常振動と軸受の交換']);

        $words = $this->values($this->extract($ledger), 'word');

        $this->assertSame('軸受', $words[0]);
        $this->assertLessThan(array_search('交換', $words, true), array_search('異常振動', $words, true));
    }

    #[Test]
    public function tags_become_words_and_the_word_limit_is_kept(): void
    {
        $ledger = $this->make([1 => '別件']);
        foreach (range(1, 14) as $i) {
            Tag::create(['creator_id' => auth()->id(), 'modifier_id' => auth()->id(), 'folder_id' => $ledger->define->folder_id, 'ledger_define_id' => $ledger->ledger_define_id, 'name' => 'タグ種'.$i]);
        }

        $clues = $this->extract($ledger->refresh());
        $words = array_filter($clues, fn ($c) => $c['kind'] === 'word');

        $this->assertCount(10, $words);
        $this->assertSame('tag', array_values($words)[0]['source']);
    }
}
