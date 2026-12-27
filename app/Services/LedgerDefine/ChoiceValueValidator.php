<?php

namespace App\Services\LedgerDefine;

use App\Models\LedgerDefine;
use App\Support\CheckboxValue;
use Illuminate\Validation\ValidationException;

/**
 * 選択とチェックボックスの列に書く値を、選択肢と照らす（#566、設計 §6）。
 *
 * MCP と REST の書き込みはフォームの検査を通らないので、サービスの入口で同じ規則を当てる。
 * 書いてよい値は、廃止していない選択肢の表示名。ただし、記録が今持っている値は、廃止した選択肢でも保てる（更新で触らない値を拒まない）。
 */
class ChoiceValueValidator
{
    /**
     * @param  array<int|string, mixed>  $content  書こうとする値（列の ID => 値）。更新では、書き換える列だけ
     * @param  array<int|string, mixed>  $currentContent  記録が今持っている値。作成では空
     *
     * @throws ValidationException
     */
    public function validate(LedgerDefine $define, array $content, array $currentContent = []): void
    {
        $errors = [];

        foreach ($define->column_define as $column) {
            if (! in_array($column->type, ['select', 'chk'], true) || ! array_key_exists($column->id, $content)) {
                continue;
            }

            $written = $column->type === 'chk'
                ? CheckboxValue::labels($content[$column->id])
                : $this->singleLabel($content[$column->id]);

            $kept = $column->type === 'chk'
                ? CheckboxValue::labels($currentContent[$column->id] ?? [])
                : $this->singleLabel($currentContent[$column->id] ?? '');

            $allowed = array_merge($column->options, $kept);
            foreach ($written as $label) {
                if (! in_array($label, $allowed, true)) {
                    $errors['content.'.$column->id][] = __('ledger.error.choice_not_allowed', [
                        'column' => $column->name,
                        'value' => $label,
                        'choices' => implode('、', $column->options),
                    ]);
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** @return list<string> */
    private function singleLabel(mixed $value): array
    {
        return is_scalar($value) && trim((string) $value) !== '' ? [(string) $value] : [];
    }
}
