<?php

namespace Tests\Unit\Services;

use App\Services\JpDatetimeService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * JpDatetimeService のユニットテスト
 *
 * Phase 2 Sprint 1: 純粋PHPクラスのテスト（DBアクセスなし）
 *
 * @see app/Services/JpDatetimeService.php
 */
class JpDatetimeServiceTest extends TestCase
{
    // 固定タイムスタンプ: 2024-01-15 09:30:00 月曜日（令和6年）
    protected int $reiwa6Timestamp;

    // 固定タイムスタンプ: 2019-05-01 00:00:00（令和元年 5月1日）
    protected int $reiwa1Timestamp;

    // 固定タイムスタンプ: 2019-04-30 00:00:00（平成31年 4月30日）
    protected int $heisei31Timestamp;

    // 固定タイムスタンプ: 1990-06-15 14:00:00（平成2年）
    protected int $heisei2Timestamp;

    // 固定タイムスタンプ: 1980-04-01 03:00:00（昭和55年）
    protected int $showa55Timestamp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reiwa6Timestamp = mktime(9, 30, 0, 1, 15, 2024);    // 月曜日
        $this->reiwa1Timestamp = mktime(0, 0, 0, 5, 1, 2019);      // 令和元年
        $this->heisei31Timestamp = mktime(0, 0, 0, 4, 30, 2019);   // 平成31年
        $this->heisei2Timestamp = mktime(14, 0, 0, 6, 15, 1990);   // 平成2年
        $this->showa55Timestamp = mktime(3, 0, 0, 4, 1, 1980);     // 昭和55年
    }

    // -------------------------------------------------------
    // 元号 (J) テスト
    // -------------------------------------------------------

    #[Test]
    public function it_returns_reiwa_for_2024(): void
    {
        $result = JpDatetimeService::date('J', $this->reiwa6Timestamp);
        $this->assertEquals('令和', $result);
    }

    #[Test]
    public function it_returns_heisei_for_1990(): void
    {
        $result = JpDatetimeService::date('J', $this->heisei2Timestamp);
        $this->assertEquals('平成', $result);
    }

    #[Test]
    public function it_returns_showa_for_1980(): void
    {
        $result = JpDatetimeService::date('J', $this->showa55Timestamp);
        $this->assertEquals('昭和', $result);
    }

    // -------------------------------------------------------
    // 元号略称 (b) テスト
    // -------------------------------------------------------

    #[Test]
    public function it_substitutes_name_short_for_b_token(): void
    {
        // b トークンは元号略称（'R', 'H', 'S' 等）に置換される
        // ただし変換後の文字列が PHP 標準 date() でも解釈されるため
        // 実用的には他のリテラルと組み合わせて使う
        // ここでは令和の略称が 'R' であることを確認（Rは date() で未使用）
        $result = JpDatetimeService::date('b', $this->reiwa6Timestamp);
        // R は PHP date() の特殊文字でないため元号略称がそのまま返る
        $this->assertEquals('R', $result);
    }

    #[Test]
    public function it_keeps_the_era_abbreviations_literal_even_when_they_are_date_format_characters(): void
    {
        // 平成の略称 H、昭和の S、大正の T、明治の M は date() の書式文字でもある。
        // 以前は、置換のあとの date() が時、序数の接尾辞、タイムゾーン、月へ化かしていた（(H31) が (0031) になる）。
        $heisei = mktime(14, 0, 0, 6, 15, 1990); // 平成2年 14:00
        $this->assertEquals('H', JpDatetimeService::date('b', $heisei));
        $this->assertEquals('(H2)', JpDatetimeService::date('(bk)', $heisei));
        $this->assertEquals('(S55)', JpDatetimeService::date('(bk)', mktime(0, 0, 0, 6, 15, 1980)));
        $this->assertEquals('(T5)', JpDatetimeService::date('(bk)', mktime(0, 0, 0, 6, 15, 1916)));
        $this->assertEquals('(M30)', JpDatetimeService::date('(bk)', mktime(0, 0, 0, 6, 15, 1897)));
    }

    // -------------------------------------------------------
    // 和暦年(元年表示) (K) テスト
    // -------------------------------------------------------

    #[Test]
    public function it_returns_gannen_for_reiwa_first_year(): void
    {
        $result = JpDatetimeService::date('K', $this->reiwa1Timestamp);
        $this->assertEquals('元', $result);
    }

    #[Test]
    public function it_returns_numeric_year_for_reiwa_6(): void
    {
        $result = JpDatetimeService::date('K', $this->reiwa6Timestamp);
        $this->assertEquals('6', $result);
    }

    #[Test]
    public function it_returns_gannen_for_heisei_first_year(): void
    {
        // 平成元年: 1989-01-08
        $heisei1 = mktime(0, 0, 0, 1, 8, 1989);
        $result = JpDatetimeService::date('K', $heisei1);
        $this->assertEquals('元', $result);
    }

    // -------------------------------------------------------
    // 和暦年(数値) (k) テスト
    // -------------------------------------------------------

    #[Test]
    public function it_returns_numeric_k_for_reiwa_first_year(): void
    {
        $result = JpDatetimeService::date('k', $this->reiwa1Timestamp);
        $this->assertEquals('1', $result);
    }

    #[Test]
    public function it_returns_showa_55_for_1980(): void
    {
        $result = JpDatetimeService::date('k', $this->showa55Timestamp);
        $this->assertEquals('55', $result);
    }

    // -------------------------------------------------------
    // 日本語曜日 (x) テスト
    // -------------------------------------------------------

    #[Test]
    public function it_returns_monday_in_japanese(): void
    {
        // 2024-01-15 は月曜日
        $result = JpDatetimeService::date('x', $this->reiwa6Timestamp);
        $this->assertEquals('月', $result);
    }

    #[Test]
    public function it_returns_sunday_in_japanese(): void
    {
        // 2024-01-14 は日曜日
        $sunday = mktime(0, 0, 0, 1, 14, 2024);
        $result = JpDatetimeService::date('x', $sunday);
        $this->assertEquals('日', $result);
    }

    #[Test]
    public function it_returns_saturday_in_japanese(): void
    {
        // 2024-01-13 は土曜日
        $saturday = mktime(0, 0, 0, 1, 13, 2024);
        $result = JpDatetimeService::date('x', $saturday);
        $this->assertEquals('土', $result);
    }

    // -------------------------------------------------------
    // 午前午後 (E) テスト
    // -------------------------------------------------------

    #[Test]
    public function it_returns_gozen_for_am(): void
    {
        // 09:30 → 午前
        $result = JpDatetimeService::date('E', $this->reiwa6Timestamp);
        $this->assertEquals('午前', $result);
    }

    #[Test]
    public function it_returns_gogo_for_pm(): void
    {
        // 14:00 → 午後
        $result = JpDatetimeService::date('E', $this->heisei2Timestamp);
        $this->assertEquals('午後', $result);
    }

    // -------------------------------------------------------
    // 12時間表示・先頭ゼロなし (p) テスト
    // -------------------------------------------------------

    #[Test]
    public function it_returns_hour_without_leading_zero_for_p(): void
    {
        // 09:30 → 9
        $result = JpDatetimeService::date('p', $this->reiwa6Timestamp);
        $this->assertEquals('9', $result);
    }

    #[Test]
    public function it_returns_zero_for_p_when_hour_is_12(): void
    {
        // 12:00 → 0 (0-11 表記)
        $noon = mktime(12, 0, 0, 1, 15, 2024);
        $result = JpDatetimeService::date('p', $noon);
        $this->assertEquals('0', $result);
    }

    // -------------------------------------------------------
    // 12時間表示・ゼロパディング (q) テスト
    // -------------------------------------------------------

    #[Test]
    public function it_returns_zero_padded_hour_for_q(): void
    {
        // 09:30 → 09
        $result = JpDatetimeService::date('q', $this->reiwa6Timestamp);
        $this->assertEquals('09', $result);
    }

    #[Test]
    public function it_returns_00_for_q_when_hour_is_12(): void
    {
        // 12:00 → 00
        $noon = mktime(12, 0, 0, 1, 15, 2024);
        $result = JpDatetimeService::date('q', $noon);
        $this->assertEquals('00', $result);
    }

    // -------------------------------------------------------
    // 複合フォーマット テスト
    // -------------------------------------------------------

    #[Test]
    public function it_combines_multiple_format_tokens(): void
    {
        // 令和6年1月15日（月）午前
        $result = JpDatetimeService::date('JkY年m月d日（x）E', $this->reiwa6Timestamp);
        $this->assertStringContainsString('令和', $result);
        $this->assertStringContainsString('月', $result);  // 曜日
        $this->assertStringContainsString('午前', $result);
    }

    #[Test]
    public function it_handles_null_timestamp(): void
    {
        // timestamp=null の場合は現在時刻を使用
        $result = JpDatetimeService::date('Y');
        $this->assertNotEmpty($result);
        $this->assertMatchesRegularExpression('/^\d{4}$/', $result);
    }

    #[Test]
    public function it_passes_through_standard_date_formats(): void
    {
        // 和暦記号を含まない場合は通常の date() として動作
        $result = JpDatetimeService::date('Y-m-d', $this->reiwa6Timestamp);
        $this->assertEquals('2024-01-15', $result);
    }

    // -------------------------------------------------------
    // 境界値・エラーケース テスト
    // -------------------------------------------------------

    #[Test]
    public function it_throws_exception_when_timestamp_is_too_old(): void
    {
        // 元号リストの範囲外（1800年代初頭）は \Exception が発生する（#455 で use Exception を追加）
        $this->expectException(\Throwable::class);
        $oldTimestamp = mktime(0, 0, 0, 1, 1, 1800); // 明治より前
        JpDatetimeService::date('J', $oldTimestamp);
    }

    #[Test]
    public function it_throws_global_exception_when_timestamp_is_too_old(): void
    {
        // #455 A: use Exception 欠如で App\Services\Exception 解決→Error になっていた回帰。
        // グローバル \Exception で投げられることを厳密に確認する。
        $oldTimestamp = mktime(0, 0, 0, 1, 1, 1800); // 明治より前
        try {
            JpDatetimeService::date('J', $oldTimestamp);
            $this->fail('Expected \Exception was not thrown.');
        } catch (\Exception $e) {
            $this->assertStringContainsString((string) $oldTimestamp, $e->getMessage());
        }
    }

    #[Test]
    public function it_returns_heisei_for_last_heisei_day(): void
    {
        // 平成最終日: 2019-04-30
        $result = JpDatetimeService::date('J', $this->heisei31Timestamp);
        $this->assertEquals('平成', $result);
    }

    #[Test]
    public function it_returns_reiwa_from_first_day(): void
    {
        // 令和初日: 2019-05-01
        $result = JpDatetimeService::date('J', $this->reiwa1Timestamp);
        $this->assertEquals('令和', $result);
    }
}
