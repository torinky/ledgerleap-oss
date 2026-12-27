<?php

namespace Tests\Unit\Services\Search;

use App\Services\Search\SearchScopeQuery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * 検索範囲の構文解釈（ADD-20b / Issue #360、設計 §4）。
 */
#[CoversClass(SearchScopeQuery::class)]
class SearchScopeQueryTest extends TestCase
{
    #[Test]
    public function 素の語はキーワードとして残る(): void
    {
        $query = SearchScopeQuery::parse('営業 日報');

        $this->assertSame(['営業', '日報'], $query->keywords);
        $this->assertSame([], $query->scopeGroups);
        $this->assertFalse($query->hasScope());
    }

    #[Test]
    public function 空白区切りの検索範囲トークンは_and_になる(): void
    {
        $query = SearchScopeQuery::parse('#営業部 #月次');

        $this->assertSame([], $query->keywords);
        $this->assertSame([['営業部'], ['月次']], $query->scopeGroups);
        $this->assertTrue($query->hasScope());
    }

    #[Test]
    public function 縦棒は_or_として同じグループにまとめる(): void
    {
        $query = SearchScopeQuery::parse('#月次|#週次');

        $this->assertSame([['月次', '週次']], $query->scopeGroups);
    }

    #[Test]
    public function or_キーワードは縦棒と同義(): void
    {
        $query = SearchScopeQuery::parse('#月次 OR #週次');

        $this->assertSame([['月次', '週次']], $query->scopeGroups);
    }

    #[Test]
    public function 縦棒は隣接するトークンだけを結ぶ(): void
    {
        // 設計 §4: `#a|#b #c` は「a または b、かつ c」と一意に読める
        $query = SearchScopeQuery::parse('#月次|#週次 #営業部');

        $this->assertSame([['月次', '週次'], ['営業部']], $query->scopeGroups);
    }

    #[Test]
    public function ハイフンは除外を表す(): void
    {
        $query = SearchScopeQuery::parse('請求 -#完了');

        $this->assertSame(['請求'], $query->keywords);
        $this->assertSame([], $query->scopeGroups);
        $this->assertSame(['完了'], $query->excluded);
        $this->assertTrue($query->hasScope());
    }

    #[Test]
    public function キーワードと検索範囲と除外が混在できる(): void
    {
        $query = SearchScopeQuery::parse('請求書 #経理|#会計 #2026 -#完了');

        $this->assertSame(['請求書'], $query->keywords);
        $this->assertSame([['経理', '会計'], ['2026']], $query->scopeGroups);
        $this->assertSame(['完了'], $query->excluded);
    }

    #[Test]
    public function 全角のシャープと縦棒も解釈する(): void
    {
        $query = SearchScopeQuery::parse('＃月次｜＃週次');

        $this->assertSame([['月次', '週次']], $query->scopeGroups);
    }

    #[Test]
    public function トークンの追加は置換ではなく末尾へ足す(): void
    {
        // 設計 §2 W-2: 置換にすると利用者が打った素の語による本文検索が消える
        $this->assertSame('営業 #営業日報', SearchScopeQuery::addToken('営業', '営業日報'));
    }

    #[Test]
    public function 同じトークンは二重に足さない(): void
    {
        $this->assertSame('営業 #営業日報', SearchScopeQuery::addToken('営業 #営業日報', '営業日報'));
    }

    #[Test]
    public function 空文字のトークンは足さない(): void
    {
        $this->assertSame('営業', SearchScopeQuery::addToken('営業', '   '));
    }

    #[Test]
    public function トークンの除去はキーワードを残す(): void
    {
        $this->assertSame('営業', SearchScopeQuery::removeToken('営業 #営業日報', '営業日報'));
    }

    #[Test]
    public function or_グループから_1_件だけ外すと残りが維持される(): void
    {
        $this->assertSame('#週次', SearchScopeQuery::removeToken('#月次|#週次', '月次'));
    }

    #[Test]
    public function 除外トークンも除去できる(): void
    {
        $this->assertSame('請求', SearchScopeQuery::removeToken('請求 -#完了', '完了'));
    }

    #[Test]
    public function 種類ごとの一括除去ができる(): void
    {
        $result = SearchScopeQuery::removeTokens('営業 #経理 #会計 #月次', ['経理', '会計']);

        $this->assertSame('営業 #月次', $result);
    }

    #[Test]
    public function 全トークンを平坦に取り出せる(): void
    {
        $query = SearchScopeQuery::parse('#経理|#会計 #月次 -#完了');

        $this->assertSame(['経理', '会計', '月次', '完了'], $query->allTokens());
    }

    #[Test]
    public function 空の検索文字列でも壊れない(): void
    {
        $query = SearchScopeQuery::parse(null);

        $this->assertSame([], $query->keywords);
        $this->assertSame([], $query->scopeGroups);
        $this->assertSame([], $query->excluded);
        $this->assertFalse($query->hasScope());
    }

    #[Test]
    public function 引用符で囲んだ名前は空白を含んでも_1_トークンになる(): void
    {
        $query = SearchScopeQuery::parse('#"[DEMO] 営業日報" 請求');

        $this->assertSame(['請求'], $query->keywords);
        $this->assertSame([['[DEMO] 営業日報']], $query->scopeGroups);
    }

    #[Test]
    public function 引用符を閉じ忘れても末尾までを_1_トークンとして読む(): void
    {
        $query = SearchScopeQuery::parse('#"[DEMO] 営業日報');

        $this->assertSame([], $query->keywords);
        $this->assertSame([['[DEMO] 営業日報']], $query->scopeGroups);
    }

    #[Test]
    public function 引用符は素の語には効かない(): void
    {
        $query = SearchScopeQuery::parse('"営業 日報"');

        $this->assertSame(['"営業', '日報"'], $query->keywords);
        $this->assertSame([], $query->scopeGroups);
    }

    #[Test]
    public function 除外と_or_も引用符に対応する(): void
    {
        $query = SearchScopeQuery::parse('-#"[DEMO] 経費申請" #"[DEMO] 営業日報"|#月次');

        $this->assertSame(['[DEMO] 経費申請'], $query->excluded);
        $this->assertSame([['[DEMO] 営業日報', '月次']], $query->scopeGroups);
    }

    #[Test]
    public function 空白を含む名前を足すと引用符で包まれる(): void
    {
        $this->assertSame(
            '請求 #"[DEMO] 営業日報"',
            SearchScopeQuery::addToken('請求', '[DEMO] 営業日報')
        );
    }

    #[Test]
    public function 空白を含まない名前は引用符で包まない(): void
    {
        $this->assertSame('請求 #月次', SearchScopeQuery::addToken('請求', '月次'));
    }

    #[Test]
    public function 同じトークンは引用の有無に関わらず二重に足さない(): void
    {
        $this->assertSame(
            '#"[DEMO] 営業日報"',
            SearchScopeQuery::addToken('#"[DEMO] 営業日報"', '[DEMO] 営業日報')
        );
    }

    #[Test]
    public function 引用符付きのトークンを外せる(): void
    {
        $this->assertSame(
            '請求',
            SearchScopeQuery::removeToken('請求 #"[DEMO] 営業日報"', '[DEMO] 営業日報')
        );
    }

    #[Test]
    public function or_グループから外した残りは引用符を保つ(): void
    {
        $this->assertSame(
            '#"[DEMO] 営業日報"',
            SearchScopeQuery::removeToken('#"[DEMO] 営業日報"|#月次', '月次')
        );
    }

    #[Test]
    public function 完全一致は名前がぴったり一致したときだけ真になる(): void
    {
        $this->assertTrue(SearchScopeQuery::matchesName('日報', '日報'));
        $this->assertFalse(SearchScopeQuery::matchesName('[DEMO] 営業日報', '日報'));
        $this->assertFalse(SearchScopeQuery::matchesName('日次報告', '日報'));
    }

    #[Test]
    public function 部分一致は名前に含まれていれば真になる(): void
    {
        $this->assertTrue(SearchScopeQuery::matchesName('日報', '日', partialMatch: true));
        $this->assertTrue(SearchScopeQuery::matchesName('[DEMO] 営業日報', '日報', partialMatch: true));
        $this->assertFalse(SearchScopeQuery::matchesName('顧客対応', '日報', partialMatch: true));
    }

    #[Test]
    public function 完全一致は全角と半角の揺れを吸収する(): void
    {
        // 正規化は label と token の両方へ当たる
        $this->assertTrue(SearchScopeQuery::matchesName('ＤＥＭＯ', 'DEMO'));
        $this->assertTrue(SearchScopeQuery::matchesName('demo', 'DEMO'));
    }

    #[Test]
    public function 空のトークンはどの名前にも当たらない(): void
    {
        $this->assertFalse(SearchScopeQuery::matchesName('日報', ''));
        $this->assertFalse(SearchScopeQuery::matchesName('日報', '   '));
        $this->assertFalse(SearchScopeQuery::matchesName('日報', '', partialMatch: true));
    }
}
