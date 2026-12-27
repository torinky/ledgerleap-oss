<?php

namespace App\Services\Bi;

use App\Models\ColumnDefine;
use App\Models\CustomActivity;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use Illuminate\Support\Collection;

/**
 * IMP-06b: 監査ログの転送
 *
 * activity_log 1 件をフラットな 1 行（連想配列）へ組み立てる。
 * Monolog の LogstashFormatter が呼び出し側の渡した値を context の下へ入れるため、
 * ここで作る配列がそのまま context の中身になる（config/logging.php の
 * activity_transfer チャンネル、CustomActivity::booted() の created フックから呼ばれる）。
 *
 * 変更前後の値は列名を索引のフィールドにしない。復号はするが、
 * content_changes という 1 つのキーの下へ old/new を列名キーでまとめる
 * （設計書 §4.13、§9.3 の「flattened 型の 1 フィールドへ入れる」決定に対応する、
 * ログ出力側での表現）。
 *
 * 独自の Monolog フォーマッタクラスは書かない。このクラスはログへ渡す
 * 連想配列を組み立てるだけであり、Monolog\Formatter\FormatterInterface を実装しない。
 *
 */
class ActivityTransferLogBuilder
{
    /**
     * activity_log 1 件を、ETL が取り込めるフラットな連想配列へ組み立てる。
     */
    public function build(CustomActivity $activity): array
    {
        $properties = collect($activity->properties ?? []);

        $payload = [
            'activity_id' => $activity->id,
            'log_name' => $activity->log_name,
            'event' => $activity->event,
            'description' => $activity->description,
            'subject_type' => $activity->subject_type,
            'subject_id' => $activity->subject_id,
            'causer_type' => $activity->causer_type,
            'causer_id' => $activity->causer_id,
            'causer_name' => $activity->causer?->name,
            'tenant_id' => $activity->tenant_id,
            'channel' => $properties->get('channel'),
            'group' => $properties->get('group'),
            'created_at' => optional($activity->created_at)->toIso8601String(),
            'folder_id' => null,
            'ledger_define_id' => null,
            'define_title' => null,
            'content_changes' => null,
        ];

        $subject = $activity->subject;

        if ($subject instanceof Ledger) {
            $define = $subject->define;
            $payload['folder_id'] = $define?->folder_id;
            $payload['ledger_define_id'] = $subject->ledger_define_id;
            $payload['define_title'] = $define?->title;
            $payload['content_changes'] = $this->buildContentChanges($activity, $define);
        } elseif ($subject instanceof LedgerDefine) {
            $payload['folder_id'] = $subject->folder_id;
            $payload['ledger_define_id'] = $subject->id;
            $payload['define_title'] = $subject->title;
        }

        return $payload;
    }

    /**
     * attribute_changes.attributes.content / .old.content を、
     * 列名をキーにした old/new の連想配列へ直す。
     *
     * spatie/laravel-activitylog は Model::getAttribute() 経由で値を捕捉するため
     * （LogsActivity::resolveAttributeValue()）、content は AsColumnArrayJson::get() 済み
     * ＝___serialized___ の復号も終わった、インデックス配列の状態で既に届く。
     * ここでは JSON デコードも unserialize もせず、配列インデックス（content[n]）を
     * 列 ID として直接引く対応（§ 4.2）だけを行う。列が削除されて ID が欠番でも、
     * 現存する列だけを ID で引くため位置ずれは起きない。
     */
    private function buildContentChanges(CustomActivity $activity, ?LedgerDefine $define): ?array
    {
        if (! $define) {
            return null;
        }

        $attributeChanges = collect($activity->attribute_changes ?? []);
        if (! $attributeChanges->has('attributes') && ! $attributeChanges->has('old')) {
            return null;
        }

        $newContent = $attributeChanges->get('attributes', [])['content'] ?? null;
        $oldContent = $attributeChanges->get('old', [])['content'] ?? null;

        if ($newContent === null && $oldContent === null) {
            return null;
        }

        $indexToColumn = collect($define->column_define ?? [])
            ->keyBy(fn ($column) => is_array($column) ? ($column['id'] ?? null) : ($column->id ?? null));

        $new = $this->mapContentByColumnName($newContent, $indexToColumn);
        $old = $this->mapContentByColumnName($oldContent, $indexToColumn);

        if ($new === null && $old === null) {
            return null;
        }

        return ['old' => $old, 'new' => $new];
    }

    /**
     * content 列 1 件（インデックス配列、値は復号済み）を、列名をキーにした連想配列へ直す。
     */
    private function mapContentByColumnName(mixed $content, Collection $indexToColumn): ?array
    {
        if (! is_array($content)) {
            return null;
        }

        $result = [];

        foreach ($content as $index => $item) {
            $columnRaw = $indexToColumn->get($index);
            $columnName = null;

            if ($columnRaw !== null) {
                $column = new ColumnDefine($columnRaw);
                $columnName = $column->name;
            }

            $key = $columnName !== null && $columnName !== '' ? $columnName : "column_{$index}";
            $result[$key] = $item;
        }

        return $result;
    }
}
