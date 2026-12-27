<?php

namespace Tests\Unit\Helpers;

use App\Helpers\FilenameHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(FilenameHelper::class)]
class FilenameHelperTest extends TestCase
{
    #[Test]
    public function 二行に収まる名前はそのまま返す(): void
    {
        $name = '会議室利用ルールの見直しについて_総務会議.pdf';

        $this->assertSame($name, FilenameHelper::shortenMiddle($name));
    }

    #[Test]
    public function 長い名前は中央を省き末尾と拡張子を残す(): void
    {
        $prefix = '2026年度上期 会議室と共用設備の利用申請に関する取り扱い要領の改定案';
        $a = FilenameHelper::shortenMiddle($prefix.'_総務会議.docx');
        $b = FilenameHelper::shortenMiddle($prefix.'_営業会議.docx');

        $this->assertStringStartsWith('2026年度', $a);
        $this->assertStringEndsWith('_総務会議.docx', $a);
        $this->assertStringEndsWith('_営業会議.docx', $b);
        $this->assertSame(1, mb_substr_count($a, '…'));
    }

    #[Test]
    public function 濁点が別の文字の名前でも濁点を切り離さない(): void
    {
        // macOS の「が」は「か」と濁点の 2 文字で届く
        $short = FilenameHelper::shortenMiddle(str_repeat("か\u{3099}", 40).'.pdf');

        $this->assertDoesNotMatchRegularExpression('/(^|…)\x{3099}/u', $short);
        $this->assertStringNotContainsString('か…', $short);
        $this->assertStringEndsWith('.pdf', $short);
    }
}
