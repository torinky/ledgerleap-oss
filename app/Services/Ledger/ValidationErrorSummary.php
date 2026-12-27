<?php

namespace App\Services\Ledger;

use App\Models\ColumnDefine;
use App\Models\LedgerDefine;
use Illuminate\Support\Str;

/**
 * 検証のエラーを、必須の不足と形式の誤りに分ける。
 *
 * 旧の `x-validation-error-summary` と、新しいフォームの `livewire/ledger/v2/partials/validation-summary` が
 * 同じ分け方を使う（#526 F5）。画面ごとに分け方が分かれると、一覧と項目の下の文で示す状態が食い違う。
 */
class ValidationErrorSummary
{
    /**
     * 必須の不足と形式の誤りに分けた一覧を作る。
     *
     * `count` は誤りのある項目の数（フィールド数）である。1 項目に複数の文が付くことはある。
     *
     * @param  array<string, array<int, string>>  $errors  Livewire の $validationErrors
     * @return array{required: array<int, array<string, mixed>>, format: array<int, array<string, mixed>>, count: int}
     */
    public static function structure(array $errors, ?LedgerDefine $ledgerDefine): array
    {
        $items = [];
        foreach ($errors as $field => $messages) {
            $items[] = [
                'field' => $field,
                'column_id' => self::columnId($field),
                'messages' => $messages,
                'label' => self::label($field, $ledgerDefine),
                'group' => self::group($field, $ledgerDefine),
                'is_required' => self::isRequired($field, $messages, $ledgerDefine),
            ];
        }

        return [
            'required' => array_values(array_filter($items, fn (array $item): bool => $item['is_required'])),
            'format' => array_values(array_filter($items, fn (array $item): bool => ! $item['is_required'])),
            'count' => count($errors),
        ];
    }

    /** 項目のフィールド（content.{列ID}）から列 ID を拾う。項目以外は null。 */
    private static function columnId(string $field): ?int
    {
        return str_starts_with($field, 'content.') ? (int) str_replace('content.', '', $field) : null;
    }

    /** 一覧に出す項目の名前。定義に無いフィールドはそのままのキーを出す。 */
    private static function label(string $field, ?LedgerDefine $ledgerDefine): string
    {
        $column = self::column($field, $ledgerDefine);

        return $column->name ?? $field;
    }

    /** 区切りの名前。区切りの無い列は既定名。 */
    private static function group(string $field, ?LedgerDefine $ledgerDefine): ?string
    {
        $column = self::column($field, $ledgerDefine);

        return $column === null ? null : ($column->group ?? __('ledger.form.group_default'));
    }

    /** 必須の不足かどうか。文に必須の語を含むかで決める（旧の x-validation-error-summary の分け方）。 */
    private static function isRequired(string $field, array $messages, ?LedgerDefine $ledgerDefine): bool
    {
        if (self::column($field, $ledgerDefine) === null) {
            return false;
        }

        $keywords = __('ledger.validation.required_keywords');

        return is_array($keywords) && Str::contains(implode(' ', $messages), $keywords);
    }

    private static function column(string $field, ?LedgerDefine $ledgerDefine): ?ColumnDefine
    {
        $columnId = self::columnId($field);

        if ($columnId === null || ! $ledgerDefine) {
            return null;
        }

        /** @var ColumnDefine|null $column */
        $column = collect($ledgerDefine->column_define)->firstWhere('id', $columnId);

        return $column;
    }
}
