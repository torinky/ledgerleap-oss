<?php

namespace Tests\Unit;

use App\Models\ColumnDefine;
use App\Models\LedgerDefine;
use App\Services\Ledger\ValidationErrorSummary;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 検証のエラーを必須の不足と形式の誤りに分ける処理。
 * 旧の x-validation-error-summary と新しいフォームの一覧が同じ分け方を使うことを確かめる（#526 F5）。
 */
class ValidationErrorSummaryStructureTest extends TestCase
{
    #[Test]
    public function 必須の語を含む文は必須の不足に分けられる(): void
    {
        $define = $this->defineWithColumns();

        $summary = ValidationErrorSummary::structure([
            'content.1' => ['点検場所は必須項目です'],
            'content.2' => ['数量は 0 以上で指定してください'],
        ], $define);

        $this->assertSame(['content.1'], array_column($summary['required'], 'field'));
        $this->assertSame(['content.2'], array_column($summary['format'], 'field'));
        $this->assertSame(2, $summary['count']);
    }

    #[Test]
    public function 項目の名前と区切りが読めて_列の番号が付く(): void
    {
        $define = $this->defineWithColumns();

        $summary = ValidationErrorSummary::structure(['content.2' => ['形式が違います']], $define);

        $this->assertSame('点検日', $summary['format'][0]['label']);
        $this->assertSame('点検', $summary['format'][0]['group']);
        $this->assertSame(2, $summary['format'][0]['column_id']);
        $this->assertSame(['形式が違います'], $summary['format'][0]['messages']);
    }

    #[Test]
    public function 項目以外のフィールドは絞り込まずそのまま出す(): void
    {
        $summary = ValidationErrorSummary::structure(['attachment' => ['認証に失敗しました']], null);

        $this->assertSame('attachment', $summary['format'][0]['label']);
        $this->assertNull($summary['format'][0]['column_id']);
        $this->assertNull($summary['format'][0]['group']);
    }

    #[Test]
    public function 定義が無くても件数だけ数えられる(): void
    {
        $summary = ValidationErrorSummary::structure([
            'content.1' => ['1つ目', '2つ目'],
            'content.2' => ['3つ目'],
        ], null);

        // 定義が無いと必須かどうか判定できないので、すべて形式の誤りとして数える
        $this->assertSame(2, $summary['count']);
        $this->assertSame(['content.1', 'content.2'], array_column($summary['format'], 'field'));
        $this->assertSame(['1つ目', '2つ目'], $summary['format'][0]['messages']);
    }

    private function defineWithColumns(): LedgerDefine
    {
        return new LedgerDefine([
            'column_define' => [
                new ColumnDefine((object) [
                    'id' => 1, 'name' => '点検場所', 'type' => 'text', 'order' => 1, 'required' => true,
                    'unique' => false, 'options' => [], 'group' => '点検', 'file' => null, 'sort_index' => null,
                ]),
                new ColumnDefine((object) [
                    'id' => 2, 'name' => '点検日', 'type' => 'YMD', 'order' => 2, 'required' => false,
                    'unique' => false, 'options' => [], 'group' => '点検', 'file' => null, 'sort_index' => null,
                ]),
            ],
        ]);
    }
}
