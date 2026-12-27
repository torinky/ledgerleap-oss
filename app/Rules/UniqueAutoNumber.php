<?php

namespace App\Rules;

use App\Traits\MroongaSearchableColumn;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

class UniqueAutoNumber implements ValidationRule
{
    use MroongaSearchableColumn;

    protected int $ledgerDefineId;

    protected object $columnDefine;

    protected ?int $ignoreLedgerId;

    public function __construct(int $ledgerDefineId, object $columnDefine, ?int $ignoreLedgerId = null)
    {
        $this->ledgerDefineId = $ledgerDefineId;
        $this->columnDefine = $columnDefine;
        $this->ignoreLedgerId = $ignoreLedgerId;
    }

    /**
     * Run the validation rule.
     *
     * 自動採番カラムの重複をチェックします。
     * 「接頭辞 + 連番」の組み合わせで重複を判定し、版記号は無視します。
     * 編集時は自身のレコードを除外します。
     * Mroongaの全文検索で候補を高速に絞り込み、その後PHPで厳密に比較します。
     *
     * @param  Closure(string): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $this->isDuplicate($value)) {
            return;
        }

        if (app()->runningUnitTests()) {
            $fail('validation.unique');
        } else {
            $fail('validation.unique')->translate();
        }
    }

    /**
     * 値が、同じ台帳定義の別のレコードの「接頭辞 + 連番」と重なるか。
     * 空の値と、自動採番の形に合わない値は、重なりとは見ない（必須と形式は別のルールの役目）。
     * 保存前の確認が、重なった番号を次の番号へ振り直すためにも使う（#527 の決定 20）。
     */
    public function isDuplicate(mixed $value): bool
    {
        if ($value === null || $value === '') {
            return false;
        }

        $prefix = $this->columnDefine->options['prefix'] ?? '';
        $columnId = $this->columnDefine->id;
        $delimiter = '#';
        $inputPattern = $delimiter.'^'.preg_quote($prefix, $delimiter).'(\d+)(.*)$'.$delimiter;

        if (! preg_match($inputPattern, (string) $value, $inputMatches)) {
            return false;
        }

        $inputSearchKey = $prefix.$inputMatches[1];

        // Mroongaの全文検索で候補を高速に絞り込み、PHPで厳密に比較する
        $potentialMatches = $this->getPotentialMatches($inputSearchKey, $columnId, $this->ledgerDefineId, $this->ignoreLedgerId);

        foreach ($potentialMatches as $ledger) {
            if (! is_array($ledger->content) || ! array_key_exists($columnId, $ledger->content)) {
                continue;
            }
            $storedValue = $ledger->content[$columnId];
            if (is_string($storedValue) && preg_match($inputPattern, $storedValue, $storedMatches)
                && $inputSearchKey === $prefix.$storedMatches[1]) {
                return true;
            }
        }

        return false;
    }
}
