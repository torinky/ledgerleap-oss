<?php

namespace App\Support;

use App\Enums\WorkflowStatus;
use App\Models\CustomActivity;

/**
 * 活動履歴 v2 の「変更内容」を、利用者が読める項目だけの一覧にする（#667、CM-A37）。
 *
 * 旧の `ActivityLogFormatter::formatChanges()` は、翻訳の無い項目も英語の項目名のまま並べた
 * （`activity_score`、`composite_score`、`default_sort_value`、`ledger_define_id` など）。
 * こちらは、画面の言葉を持つ項目（`ledger.activity_v2.attribute.*`）だけを出し、持たない項目は出さない。
 * 値の中身を出さない項目（記録の内容、台帳定義の列、パスワード）は、変わったことだけを言う。
 * 内容層を読めない人かどうかは、呼び手が決める（ここは項目の選別だけをする）。
 */
final class ActivityChangeSummary
{
    /** 値を出さず、変わったことだけを言う項目。 */
    private const OPAQUE = ['content', 'content_attached', 'column_define', 'completed_inspector_role_ids', 'completed_approver_role_ids', 'folder_required_roles', 'password'];

    /** 利用者に意味のない記録用の項目。ラベルがあっても出さない。 */
    private const SKIP = ['latest_diff_id', 'updated_at', 'created_at', 'modifier_id', 'creator_id', 'deleted_at'];

    private const MAX_LENGTH = 60;

    /**
     * @return list<array{label: string, kind: 'changed'|'added'|'removed'|'opaque', old: ?string, new: ?string}>
     */
    public static function items(CustomActivity $activity): array
    {
        $changes = $activity->attribute_changes ?? collect();
        $new = collect($changes->get('attributes', []));
        $old = collect($changes->get('old', []));

        $items = [];
        foreach ($new->keys()->merge($old->keys())->unique() as $key) {
            if (in_array($key, self::SKIP, true)) {
                continue;
            }
            $label = self::label((string) $key);
            if ($label === null) {
                continue;
            }
            $before = $old->get($key);
            $after = $new->get($key);
            if ($before === $after) {
                continue;
            }
            if (in_array($key, self::OPAQUE, true)) {
                $items[] = ['label' => $label, 'kind' => 'opaque', 'old' => null, 'new' => null];

                continue;
            }
            $items[] = [
                'label' => $label,
                'kind' => (! $old->has($key) || $before === null || $before === '') ? 'added' : (! $new->has($key) ? 'removed' : 'changed'),
                'old' => self::value($before, (string) $key),
                'new' => self::value($after, (string) $key),
            ];
        }

        return $items;
    }

    /** 画面の言葉があれば返す。無ければ null（その項目は出さない）。 */
    public static function label(string $key): ?string
    {
        foreach (['ledger.activity_v2.attribute.', 'ledger.activity.changes.attribute_label.'] as $prefix) {
            $text = __($prefix.$key);
            if (is_string($text) && $text !== $prefix.$key) {
                return $text;
            }
        }

        return null;
    }

    private static function value(mixed $value, string $key = ''): string
    {
        if ($value === null || $value === '') {
            return __('ledger.activity_v2.value_empty');
        }
        if ($key === 'status' && is_string($value) && ($status = WorkflowStatus::tryFrom($value))) {
            return $status->label();
        }
        if (is_bool($value)) {
            return $value ? __('ledger.activity_v2.value_yes') : __('ledger.activity_v2.value_no');
        }
        if (is_array($value) || is_object($value)) {
            return __('ledger.activity_v2.value_complex');
        }

        return mb_strimwidth((string) $value, 0, self::MAX_LENGTH, '…');
    }
}
