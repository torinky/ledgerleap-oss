<?php

namespace App\Support;

/**
 * チェックボックスの列の値（#564）。
 *
 * 保存する形は、選んだ表示名の並び（`["あり"]`）。v2 のフォームとシーダーがこの形で書く。
 * 旧フォームと事前入力のリンクは、表示名をキーにした対応表（`{"あり": true}`）を書く。
 * 読む側は両方を受け、書く側は並びへそろえる。
 */
final class CheckboxValue
{
    /**
     * 値から、選ばれている表示名の並びを取り出す。選んでいないもの（false、空の文字、0）は含めない。
     *
     * @return list<string>
     */
    public static function labels(mixed $value): array
    {
        if (is_string($value)) {
            $value = trim($value) === '' ? [] : [$value];
        }
        if (! is_array($value)) {
            return [];
        }

        $labels = [];
        foreach ($value as $key => $item) {
            if (is_string($item) && is_int($key) && trim($item) !== '') {
                $labels[] = $item; // 並び
            } elseif (self::isSelected($item) && trim((string) $key) !== '') {
                $labels[] = (string) $key; // 対応表（表示名 => 選んだか）
            }
        }

        return array_values(array_unique($labels));
    }

    private static function isSelected(mixed $item): bool
    {
        return is_bool($item) ? $item : in_array($item, [1, '1', 'true', 'on'], true);
    }
}
