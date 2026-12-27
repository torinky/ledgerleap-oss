<?php

namespace App\Services\LedgerDefine;

use App\Support\CheckboxValue;

/**
 * 選択とチェックボックスの選択肢（#566）。
 *
 * 選択肢は `{id, label, description, retired}` の並びで持つ。`id` は列の中で見分けるための値で、画面にも契約にも出さない。
 * 記録に保存する値は表示名のまま（全文検索の索引が記録の JSON に張られているため。設計 §4）。
 * `options` は今の読み手のために残し、廃止していない選択肢の表示名の並びとして、ここから作る。
 */
final class ColumnChoices
{
    /**
     * 保存された `choices` を、決まった形に整える。表示名が空のものと、重なった表示名の 2 つ目以降は捨てる。
     *
     * @return list<array{id: string, label: string, description: string, retired: bool}>
     */
    public static function normalize(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $choices = [];
        $labels = [];
        foreach ($raw as $item) {
            $item = (array) $item;
            $label = isset($item['label']) && is_scalar($item['label']) ? trim((string) $item['label']) : '';
            if ($label === '' || isset($labels[$label])) {
                continue;
            }
            $labels[$label] = true;
            $choices[] = [
                'id' => isset($item['id']) && is_scalar($item['id']) && (string) $item['id'] !== '' ? (string) $item['id'] : '',
                'label' => $label,
                'description' => isset($item['description']) && is_scalar($item['description']) ? (string) $item['description'] : '',
                'retired' => (bool) ($item['retired'] ?? false),
            ];
        }

        return self::fillIds($choices);
    }

    /**
     * 表示名の並びから選択肢を作る。元の選択肢があれば、同じ表示名のものの `id`、説明、廃止の別を引き継ぐ。
     *
     * 今の定義の編集画面は廃止した選択肢を知らない（`options` に出てこない）。
     * そのため、並びに無い廃止済みの選択肢は、消さずに後ろへ残す。廃止済みの表示名がまた並びに来たら、廃止を解いて同じ `id` を使う。
     *
     * @param  list<mixed>  $labels
     * @param  list<array<string, mixed>>  $original
     * @return list<array{id: string, label: string, description: string, retired: bool}>
     */
    public static function fromLabels(array $labels, array $original = []): array
    {
        $original = self::normalize($original);
        $byLabel = [];
        foreach ($original as $choice) {
            $byLabel[$choice['label']] = $choice;
        }

        $choices = [];
        $used = [];
        foreach ($labels as $label) {
            $label = is_scalar($label) ? trim((string) $label) : '';
            if ($label === '' || isset($used[$label])) {
                continue;
            }
            $used[$label] = true;
            $choices[] = isset($byLabel[$label])
                ? array_merge($byLabel[$label], ['retired' => false])
                : ['id' => '', 'label' => $label, 'description' => '', 'retired' => false];
        }

        foreach ($original as $choice) {
            if ($choice['retired'] && ! isset($used[$choice['label']])) {
                $choices[] = $choice;
            }
        }

        return self::fillIds($choices, $original);
    }

    /**
     * 定義の更新で、同じ `id` の選択肢の表示名が変わったものを、古い表示名 => 新しい表示名の対応で返す（#566 段階 3）。
     * 記録には表示名を保存するので、これを記録と版の値へ当てて書き換える。
     *
     * @param  list<array<string, mixed>>  $before
     * @param  list<array<string, mixed>>  $after
     * @return array<string, string>
     */
    public static function renames(array $before, array $after): array
    {
        $oldLabelById = [];
        foreach (self::normalize($before) as $choice) {
            $oldLabelById[$choice['id']] = $choice['label'];
        }

        $renames = [];
        foreach (self::normalize($after) as $choice) {
            $old = $oldLabelById[$choice['id']] ?? null;
            if ($old !== null && $old !== $choice['label']) {
                $renames[$old] = $choice['label'];
            }
        }

        return $renames;
    }

    /**
     * 記録の列の値に、表示名の変更を当てる。選択は文字列、チェックボックスは選んだ表示名の並びを返す。変わらなければ null。
     * 変更は 1 回の写しで当てる（A→B と B→A の入れ替えでも、書いた値をもう一度写さない）。
     *
     * @param  array<string, string>  $renames
     */
    public static function applyRenames(string $type, mixed $value, array $renames): string|array|null
    {
        if ($type === 'select') {
            return is_string($value) && isset($renames[$value]) ? $renames[$value] : null;
        }

        $labels = CheckboxValue::labels($value);
        $mapped = array_values(array_unique(array_map(fn (string $label) => $renames[$label] ?? $label, $labels)));

        return $mapped === $labels ? null : $mapped;
    }

    /**
     * 廃止していない選択肢の表示名の並び。`options` の値になる。
     *
     * @param  list<array{label: string, retired: bool}>  $choices
     * @return list<string>
     */
    public static function activeLabels(array $choices): array
    {
        return array_values(array_map(
            fn (array $choice) => $choice['label'],
            array_filter($choices, fn (array $choice) => ! $choice['retired'])
        ));
    }

    /**
     * `id` の無い選択肢に、列の中で重ならない `c<番号>` を振る。番号は、既にあるものの最大の次から数える。
     *
     * @param  list<array<string, mixed>>  $choices
     * @param  list<array<string, mixed>>  $alsoTaken  同じ列の元の選択肢。消えた選択肢の `id` を再び使い回さない
     * @return list<array<string, mixed>>
     */
    private static function fillIds(array $choices, array $alsoTaken = []): array
    {
        $max = 0;
        foreach ([...$choices, ...$alsoTaken] as $choice) {
            if (preg_match('/^c(\d+)$/', (string) ($choice['id'] ?? ''), $m)) {
                $max = max($max, (int) $m[1]);
            }
        }

        $seen = [];
        foreach ($choices as $i => $choice) {
            $id = (string) ($choice['id'] ?? '');
            if ($id === '' || isset($seen[$id])) {
                $id = 'c'.(++$max);
            }
            $seen[$id] = true;
            $choices[$i]['id'] = $id;
        }

        return $choices;
    }
}
