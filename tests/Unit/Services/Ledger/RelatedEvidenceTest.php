<?php

namespace Tests\Unit\Services\Ledger;

use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Services\Ledger\RelatedEvidence;
use App\Support\PlainText;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** 関係の種類の分け方と、つながりの根拠の抜粋。 */
class RelatedEvidenceTest extends TestCase
{
    private function ledger(array $content): Ledger
    {
        $define = (new LedgerDefine)->forceFill(['column_define' => [
            ['id' => 0, 'name' => '顧客名', 'type' => 'text', 'order' => 1, 'options' => []],
            ['id' => 1, 'name' => '用途説明', 'type' => 'textarea', 'order' => 2, 'options' => []],
        ]]);

        return (new Ledger)->forceFill(['content' => $content])->setRelation('define', $define);
    }

    private function hit(string $kind, ?string $value = null, ?string $column = null): array
    {
        return ['kind' => $kind, 'value' => $value, 'column' => $column, 'score' => null];
    }

    #[Test]
    public function one_record_goes_only_to_its_clearest_relation(): void
    {
        $num = ['hits' => [$this->hit('sem'), $this->hit('name', 'A商事'), $this->hit('num', 'EQ-1')]];
        $name = ['hits' => [$this->hit('sem'), $this->hit('name', 'A商事')]];
        $similar = ['hits' => [$this->hit('sem'), $this->hit('word', '見積')]];

        $groups = RelatedEvidence::split([$similar, $name, $num]);

        $this->assertSame(['num' => [$num], 'name' => [$name], 'similar' => [$similar]], $groups);
    }

    #[Test]
    public function the_excerpt_marks_the_matched_text_and_drops_markdown(): void
    {
        $ledger = $this->ledger([0 => '', 1 => "## 出張の経費\n\n訪問先の企業名は次のとおり。**株式会社A商事** 所在地は東京都千代田区丸の内の本社ビルの三階です。"]);

        [$evidence] = RelatedEvidence::for($ledger, [$this->hit('name', '株式会社A商事', '用途説明')]);

        $this->assertSame('用途説明', $evidence['column']);
        $this->assertSame('株式会社A商事', $evidence['match']);
        $this->assertStringStartsWith('…', $evidence['before']);
        $this->assertStringEndsWith('…', $evidence['after']);
        $this->assertStringNotContainsString('*', $evidence['before'].$evidence['after']);
    }

    #[Test]
    public function a_full_width_match_is_still_excerpted(): void
    {
        [$evidence] = RelatedEvidence::for($this->ledger([0 => '株式会社Ａ商事', 1 => '']), [$this->hit('name', '株式会社A商事', '顧客名')]);

        $this->assertSame(['', '株式会社A商事', ''], [$evidence['before'], $evidence['match'], $evidence['after']]);
    }

    #[Test]
    public function a_similar_record_shows_shared_words_or_the_beginning_of_the_body(): void
    {
        $ledger = $this->ledger([0 => '', 1 => '新規案件の初回訪問']);

        $this->assertSame(['見積'], RelatedEvidence::for($ledger, [$this->hit('sem'), $this->hit('word', '見積', '用途説明')])[0]['words']);
        $this->assertSame('新規案件の初回訪問', RelatedEvidence::for($ledger, [$this->hit('sem')])[0]['before']);
    }

    #[Test]
    public function plain_text_keeps_inline_words_together_and_separates_blocks(): void
    {
        $this->assertSame('見出し 重要な件 a b', PlainText::fromMarkdown("# 見出し\n**重要**な件 https://example.com/x?a=1\n\n- a\n- b"));
    }
}
