<?php

namespace Tests\Unit\Models\AttachedFile;

use App\Models\AttachedFile;
use App\Models\Ledger;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class VlmMarkdownQualityTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
    }

    #[Test]
    public function it_returns_false_for_null_markdown()
    {
        $file = AttachedFile::make(['vlm_markdown' => null]);

        $this->assertFalse($file->hasMeaningfulVlmMarkdown());
    }

    #[Test]
    public function it_returns_false_for_empty_markdown()
    {
        $file = AttachedFile::make(['vlm_markdown' => '']);

        $this->assertFalse($file->hasMeaningfulVlmMarkdown());
    }

    #[Test]
    public function it_returns_false_for_image_reference_only()
    {
        $file = AttachedFile::make(['vlm_markdown' => '![](images/abc.jpg)']);

        $this->assertFalse($file->hasMeaningfulVlmMarkdown());
    }

    #[Test]
    public function it_returns_false_for_image_reference_with_newlines()
    {
        $file = AttachedFile::make(['vlm_markdown' => "![](images/abc.jpg)\n\n"]);

        $this->assertFalse($file->hasMeaningfulVlmMarkdown());
    }

    #[Test]
    public function it_returns_true_for_image_reference_with_text()
    {
        $file = AttachedFile::make(['vlm_markdown' => "![](images/abc.jpg)\n\nこれはテキストです"]);

        $this->assertTrue($file->hasMeaningfulVlmMarkdown());
    }

    #[Test]
    public function it_returns_true_for_text_only()
    {
        $file = AttachedFile::make(['vlm_markdown' => "# 見出し\n\n本文です"]);

        $this->assertTrue($file->hasMeaningfulVlmMarkdown());
    }

    #[Test]
    public function it_returns_false_for_multiple_image_references_only()
    {
        $file = AttachedFile::make(['vlm_markdown' => "![](a.jpg)\n![](b.jpg)"]);

        $this->assertFalse($file->hasMeaningfulVlmMarkdown());
    }

    // ========================================
    // Test A: getPreviewableTextAttribute — VLM image reference fallback
    // ========================================

    #[Test]
    public function previewable_text_falls_back_to_content_attached_when_vlm_has_only_image_reference(): void
    {
        $ledger = Ledger::factory()->create([
            'content_attached' => [
                0 => [],
                1 => [
                    'hashed.jpg' => [
                        'meta' => ['content' => 'OCR抽出テキスト'],
                    ],
                ],
            ],
        ]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $ledger->id,
            'column_id' => 1,
            'hashedbasename' => 'hashed.jpg',
            'processing_finalized_at' => now(),
            'finalized_source' => 'vlm',
            'vlm_markdown' => '![](images/abc.jpg)',
        ]);

        $file->load('ledger');

        $this->assertSame("```\nOCR抽出テキスト\n```", $file->previewableText);
    }

    #[Test]
    public function previewable_text_returns_vlm_markdown_when_meaningful(): void
    {
        $file = AttachedFile::factory()->create([
            'processing_finalized_at' => now(),
            'finalized_source' => 'vlm',
            'vlm_markdown' => '# 実テキストがあります',
        ]);

        $this->assertSame('# 実テキストがあります', $file->previewableText);
    }

    #[Test]
    public function previewable_text_returns_ocr_text_when_finalized_source_is_ocr(): void
    {
        $ledger = Ledger::factory()->create([
            'content_attached' => [
                0 => [],
                1 => [
                    'hashed.pdf' => [
                        'meta' => ['content' => 'OCR抽出のテキスト'],
                    ],
                ],
            ],
        ]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $ledger->id,
            'column_id' => 1,
            'hashedbasename' => 'hashed.pdf',
            'processing_finalized_at' => now(),
            'finalized_source' => 'ocr',
        ]);

        $file->load('ledger');

        $this->assertSame("```\nOCR抽出のテキスト\n```", $file->previewableText);
    }

    // ========================================
    // Test B: isVlmOrOcrTarget — Office MIME types
    // ========================================

    #[Test]
    public function is_vlm_or_ocr_target_returns_true_for_docx(): void
    {
        $file = AttachedFile::make(['mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document']);
        $this->assertTrue($file->isVlmOrOcrTarget());
    }

    #[Test]
    public function is_vlm_or_ocr_target_returns_true_for_xlsx(): void
    {
        $file = AttachedFile::make(['mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
        $this->assertTrue($file->isVlmOrOcrTarget());
    }

    #[Test]
    public function is_vlm_or_ocr_target_returns_true_for_pptx(): void
    {
        $file = AttachedFile::make(['mime' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation']);
        $this->assertTrue($file->isVlmOrOcrTarget());
    }

    #[Test]
    public function is_vlm_or_ocr_target_returns_true_for_image(): void
    {
        $file = AttachedFile::make(['mime' => 'image/jpeg']);
        $this->assertTrue($file->isVlmOrOcrTarget());
    }

    #[Test]
    public function is_vlm_or_ocr_target_returns_true_for_pdf(): void
    {
        $file = AttachedFile::make(['mime' => 'application/pdf']);
        $this->assertTrue($file->isVlmOrOcrTarget());
    }

    #[Test]
    public function is_vlm_or_ocr_target_returns_false_for_text_plain(): void
    {
        $file = AttachedFile::make(['mime' => 'text/plain']);
        $this->assertFalse($file->isVlmOrOcrTarget());
    }

    // ========================================
    // isOfficeFile tests
    // ========================================

    #[Test]
    public function is_office_file_returns_true_for_docx(): void
    {
        $file = AttachedFile::make(['mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document']);
        $this->assertTrue($file->isOfficeFile());
    }

    #[Test]
    public function is_office_file_returns_true_for_xlsx_via_original_mime(): void
    {
        $file = AttachedFile::make([
            'mime' => 'application/pdf',
            'original_mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
        $this->assertTrue($file->isOfficeFile());
    }

    #[Test]
    public function is_office_file_returns_false_for_image(): void
    {
        $file = AttachedFile::make(['mime' => 'image/jpeg']);
        $this->assertFalse($file->isOfficeFile());
    }

    #[Test]
    public function is_office_file_returns_false_for_pdf(): void
    {
        $file = AttachedFile::make(['mime' => 'application/pdf']);
        $this->assertFalse($file->isOfficeFile());
    }

    #[Test]
    public function is_office_file_returns_false_when_mime_is_null(): void
    {
        $file = AttachedFile::make(['mime' => null]);
        $this->assertFalse($file->isOfficeFile());
    }

    // ========================================
    // Legacy / macro / template MIME coverage
    // ========================================

    #[Test]
    public function is_vlm_or_ocr_target_returns_true_for_legacy_doc(): void
    {
        $file = AttachedFile::make(['mime' => 'application/msword']);
        $this->assertTrue($file->isVlmOrOcrTarget());
    }

    #[Test]
    public function is_vlm_or_ocr_target_returns_true_for_legacy_xls(): void
    {
        $file = AttachedFile::make(['mime' => 'application/vnd.ms-excel']);
        $this->assertTrue($file->isVlmOrOcrTarget());
    }

    #[Test]
    public function is_vlm_or_ocr_target_returns_true_for_legacy_ppt(): void
    {
        $file = AttachedFile::make(['mime' => 'application/vnd.ms-powerpoint']);
        $this->assertTrue($file->isVlmOrOcrTarget());
    }

    #[Test]
    public function is_vlm_or_ocr_target_returns_true_for_docm(): void
    {
        $file = AttachedFile::make(['mime' => 'application/vnd.ms-word.document.macroEnabled.12']);
        $this->assertTrue($file->isVlmOrOcrTarget());
    }

    #[Test]
    public function is_vlm_or_ocr_target_returns_true_for_xlsm(): void
    {
        $file = AttachedFile::make(['mime' => 'application/vnd.ms-excel.sheet.macroEnabled.12']);
        $this->assertTrue($file->isVlmOrOcrTarget());
    }

    #[Test]
    public function is_vlm_or_ocr_target_returns_true_for_pptm(): void
    {
        $file = AttachedFile::make(['mime' => 'application/vnd.ms-powerpoint.presentation.macroEnabled.12']);
        $this->assertTrue($file->isVlmOrOcrTarget());
    }

    #[Test]
    public function is_vlm_or_ocr_target_returns_true_for_dotx(): void
    {
        $file = AttachedFile::make(['mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.template']);
        $this->assertTrue($file->isVlmOrOcrTarget());
    }

    #[Test]
    public function is_vlm_or_ocr_target_returns_true_for_xltx(): void
    {
        $file = AttachedFile::make(['mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.template']);
        $this->assertTrue($file->isVlmOrOcrTarget());
    }

    #[Test]
    public function is_vlm_or_ocr_target_returns_true_for_potx(): void
    {
        $file = AttachedFile::make(['mime' => 'application/vnd.openxmlformats-officedocument.presentationml.template']);
        $this->assertTrue($file->isVlmOrOcrTarget());
    }

    #[Test]
    public function is_vlm_or_ocr_target_returns_true_for_dotm(): void
    {
        $file = AttachedFile::make(['mime' => 'application/vnd.ms-word.template.macroEnabled.12']);
        $this->assertTrue($file->isVlmOrOcrTarget());
    }

    #[Test]
    public function is_vlm_or_ocr_target_returns_true_for_xltm(): void
    {
        $file = AttachedFile::make(['mime' => 'application/vnd.ms-excel.template.macroEnabled.12']);
        $this->assertTrue($file->isVlmOrOcrTarget());
    }

    #[Test]
    public function is_vlm_or_ocr_target_returns_true_for_potm(): void
    {
        $file = AttachedFile::make(['mime' => 'application/vnd.ms-powerpoint.template.macroEnabled.12']);
        $this->assertTrue($file->isVlmOrOcrTarget());
    }

    // ========================================
    // isVlmOutputRepetitive — repetition detection
    // ========================================

    #[Test]
    public function is_vlm_output_repetitive_returns_true_for_repeated_content(): void
    {
        $lines = array_fill(0, 100, '検討書 | 償収書');
        $lines[] = '項目 | 値';
        $lines[] = '検討書 | 2022年11月19日';
        $markdown = implode("\n", $lines);

        $file = AttachedFile::make(['vlm_markdown' => $markdown]);

        $this->assertTrue($file->isVlmOutputRepetitive());
    }

    #[Test]
    public function is_vlm_output_repetitive_returns_false_for_diverse_content(): void
    {
        $markdown = "# 見出し\n\n本文です。\n\n続きの文章。\n\nさらに別の段落。\n\n最後の行。";

        $file = AttachedFile::make(['vlm_markdown' => $markdown]);

        $this->assertFalse($file->isVlmOutputRepetitive());
    }

    #[Test]
    public function is_vlm_output_repetitive_returns_true_for_empty_markdown(): void
    {
        $file = AttachedFile::make(['vlm_markdown' => '']);

        $this->assertTrue($file->isVlmOutputRepetitive());
    }

    #[Test]
    public function is_vlm_output_repetitive_returns_true_for_null_markdown(): void
    {
        $file = AttachedFile::make(['vlm_markdown' => null]);

        $this->assertTrue($file->isVlmOutputRepetitive());
    }

    #[Test]
    public function is_vlm_output_repetitive_returns_false_for_short_content(): void
    {
        $file = AttachedFile::make(['vlm_markdown' => "line1\nline2\nline3\nline4"]);

        $this->assertFalse($file->isVlmOutputRepetitive());
    }

    #[Test]
    public function is_vlm_output_repetitive_uses_provided_markdown_over_model_property(): void
    {
        $modelMarkdown = implode("\n", array_fill(0, 100, '繰り返し行'));
        $providedMarkdown = "一意な行1\n一意な行2\n一意な行3\n一意な行4\n一意な行5\n一意な行6";

        $file = AttachedFile::make(['vlm_markdown' => $modelMarkdown]);

        $this->assertTrue($file->isVlmOutputRepetitive());
        $this->assertFalse($file->isVlmOutputRepetitive($providedMarkdown));
    }

    // ========================================
    // getConfidenceBadgeInfo — 信頼度null時のバッジ分岐（Issue #435）
    // ========================================

    #[Test]
    public function vlm_badge_without_confidence_and_without_consensus_uses_neutral_label(): void
    {
        $file = AttachedFile::make([
            'processing_finalized_at' => now(),
            'finalized_source' => 'vlm',
            'vlm_confidence' => null,
            'vlm_consensus_score' => null,
        ]);

        $badge = $file->getConfidenceBadgeInfo();

        $this->assertSame(__('ledger.vlm.source.vlm_unverified'), $badge['label']);
        $this->assertSame('info', $badge['color']);
        $this->assertNotSame(__('ledger.vlm.source.vlm'), $badge['label']);
    }

    #[Test]
    public function vlm_badge_without_confidence_and_high_consensus_stays_neutral_info(): void
    {
        Config::set('vlm.quality.consensus_agreement_threshold', 0.6);

        $file = AttachedFile::make([
            'processing_finalized_at' => now(),
            'finalized_source' => 'vlm',
            'vlm_confidence' => null,
            'vlm_consensus_score' => 0.95,
        ]);

        $badge = $file->getConfidenceBadgeInfo();

        $this->assertSame(__('ledger.vlm.source.vlm_unverified'), $badge['label']);
        $this->assertSame('info', $badge['color']);
        $this->assertSame(__('ledger.attached_file.badge.vlm_consensus_agree'), $badge['tooltip']);
    }

    #[Test]
    public function vlm_badge_without_confidence_and_low_consensus_warns(): void
    {
        Config::set('vlm.quality.consensus_agreement_threshold', 0.6);

        $file = AttachedFile::make([
            'processing_finalized_at' => now(),
            'finalized_source' => 'vlm',
            'vlm_confidence' => null,
            'vlm_consensus_score' => 0.2,
        ]);

        $badge = $file->getConfidenceBadgeInfo();

        $this->assertSame('warning', $badge['color']);
        $this->assertSame(__('ledger.attached_file.badge.vlm_consensus_disagree'), $badge['tooltip']);
    }

    #[Test]
    public function vlm_badge_with_numeric_confidence_is_unaffected_by_consensus_score(): void
    {
        // 既存データ（vlm_confidenceが実値を持つ行）の回帰確認。
        // vlm_consensus_scoreが後から追加されたnullable列であっても、数値confidence分岐に影響しない。
        $file = AttachedFile::make([
            'processing_finalized_at' => now(),
            'finalized_source' => 'vlm',
            'vlm_confidence' => 0.85,
            'vlm_consensus_score' => null,
        ]);

        $badge = $file->getConfidenceBadgeInfo();

        $this->assertSame('success', $badge['color']);
        $this->assertSame('85.0%', $badge['score']);
    }
}
