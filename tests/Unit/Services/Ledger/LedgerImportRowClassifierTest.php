<?php

namespace Tests\Unit\Services\Ledger;

use App\Services\Ledger\LedgerImportRowClassifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * 空の表し方の違い（'' と [] と null、列そのものが無い）を同じとみなすことを確かめる（#498 S3 のレビュー）。
 * 厳密な一致だけで比べると、値が同じ行にも版ができ、空欄の補填が値の書き換えに数えられた。
 */
#[CoversClass(LedgerImportRowClassifier::class)]
class LedgerImportRowClassifierTest extends TestCase
{
    #[Test]
    public function 空の表し方が違うだけなら内容は変わらない(): void
    {
        $classifier = new LedgerImportRowClassifier;

        $this->assertTrue($classifier->isUnchanged([0 => 'A', 1 => '', 2 => []], [0 => 'A', 1 => null, 2 => '']));
        $this->assertTrue($classifier->isUnchanged([0 => 'A'], [0 => 'A', 1 => '', 2 => []]));
        $this->assertFalse($classifier->isUnchanged([0 => 'A', 1 => ''], [0 => 'A', 1 => 'B']));
    }

    #[Test]
    public function 空の表し方の違いと空欄の補填だけなら補填に当たる(): void
    {
        $classifier = new LedgerImportRowClassifier;

        $this->assertTrue($classifier->isFillOnly([0 => '', 1 => '', 2 => ''], [0 => 'FILLED', 1 => '', 2 => []]));
        $this->assertFalse($classifier->isFillOnly([0 => 'OLD', 2 => ''], [0 => 'NEW', 2 => []]));
    }
}
