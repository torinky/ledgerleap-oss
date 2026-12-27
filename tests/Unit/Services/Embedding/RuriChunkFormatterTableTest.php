<?php

namespace Tests\Unit\Services\Embedding;

use App\Models\AttachedFile;
use App\Services\AttachedFile\MarkdownTableFormatter;
use App\Services\Embedding\KeywordEnhancedTextGenerator;
use App\Services\Embedding\RuriChunkFormatter;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RuriChunkFormatterTableTest extends TestCase
{
    #[Test]
    public function 添付ファイルのチャンクは_html_テーブルをパイプ記法へ変換する(): void
    {
        $keywordGenerator = $this->createMock(KeywordEnhancedTextGenerator::class);
        $keywordGenerator->method('extract')->willReturn([]);

        $formatter = new RuriChunkFormatter($keywordGenerator, new MarkdownTableFormatter);

        $file = new AttachedFile([
            'filename' => 'invoice.pdf',
            'mime' => 'application/pdf',
        ]);

        $content = '<table><tr><td colspan="2">合計</td><td>1,000</td></tr><tr><td>a</td><td>b</td><td>c</td></tr></table>';

        $result = $formatter->formatForAttachedFile($file, $content);

        $this->assertStringContainsString('| 合計 | < | 1,000 |', $result);
        $this->assertStringNotContainsString('<table>', $result);
        $this->assertStringContainsString('[Metadata]', $result);
        $this->assertStringContainsString('[Body]', $result);
    }
}
