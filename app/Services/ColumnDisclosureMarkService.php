<?php

namespace App\Services;

use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * 列の「権限が無くても見せる」印（#660、ADR 10 §4）の付け外しを見分け、注意の行を残す。
 *
 * 付けられる人は `LedgerDefinePolicy::update` を満たす人（呼び手が Gate で通す）。
 * 付けるときも外すときも、画面で確認を求め、保存したら活動履歴に `severity: warning` の行を残す。
 * 確認はガードレールであって認可ではない。確認を経ずに保存が呼ばれても、行は必ず残る。
 * 型は {@see ColumnDefine::DISCLOSABLE_TYPES} だけ。ConfidentialityLoweringService と同じ型に合わせた。
 */
class ColumnDisclosureMarkService
{
    public const EVENT_ENABLED = 'column_disclosure_enabled';

    public const EVENT_DISABLED = 'column_disclosure_disabled';

    /**
     * 保存前の列と、保存しようとする列の差から、付けた列と外した列を求める。
     * 列を消した場合も、印があった列は「外した」に入れる。
     *
     * @param  iterable<ColumnDefine>  $before  保存済みの列
     * @param  array<int|string, array<string, mixed>>  $after  画面の columns
     * @return array{enabled: list<array{id: int, name: string}>, disabled: list<array{id: int, name: string}>}
     */
    public static function diff(iterable $before, array $after): array
    {
        $was = [];
        foreach ($before as $column) {
            if ($column->disclose_identity) {
                $was[(int) $column->id] = (string) $column->name;
            }
        }

        $now = [];
        foreach ($after as $column) {
            if (self::isMarked($column)) {
                $now[(int) $column['id']] = (string) ($column['name'] ?? '');
            }
        }

        $enabled = [];
        foreach (array_diff_key($now, $was) as $id => $name) {
            $enabled[] = ['id' => $id, 'name' => $name];
        }
        $disabled = [];
        foreach (array_diff_key($was, $now) as $id => $name) {
            $disabled[] = ['id' => $id, 'name' => $name];
        }

        return ['enabled' => $enabled, 'disabled' => $disabled];
    }

    /**
     * 印が立っているが、付けられない型の列の ID。保存の検査が断る。
     *
     * @param  array<int|string, array<string, mixed>>  $columns
     * @return list<int>
     */
    public static function ineligibleIds(array $columns): array
    {
        $ids = [];
        foreach ($columns as $column) {
            if (self::isMarked($column) && ! ColumnDefine::canDiscloseType($column['type'] ?? null)) {
                $ids[] = (int) $column['id'];
            }
        }

        return $ids;
    }

    /**
     * 付けた行と外した行を、変更の行とは別の注意の行として残す。
     *
     * @param  array{enabled: list<array{id: int, name: string}>, disabled: list<array{id: int, name: string}>}  $changes
     */
    public static function record(LedgerDefine $define, User $causer, array $changes): void
    {
        $level = ConfidentialityLevelService::getEffectiveLevel($define);
        $levelLabel = ($level['level'] ?? 'public') === 'public' ? null : ConfidentialityLevelService::label($level['level']);

        foreach ([self::EVENT_ENABLED => $changes['enabled'], self::EVENT_DISABLED => $changes['disabled']] as $event => $columns) {
            if ($columns === []) {
                continue;
            }
            activity('ledger_define')
                ->performedOn($define)
                ->causedBy($causer)
                ->event($event)
                ->withProperties([
                    'severity' => 'warning',
                    'columns' => $columns,
                    'confidentiality_level' => $level['level'] ?? null,
                ])
                ->log(__('ledger.activity.event.'.$event, [
                    'columns' => implode('、', array_map(fn (array $c) => '「'.$c['name'].'」', $columns)),
                    'level' => $levelLabel ?? '',
                ]));
        }
    }

    /**
     * フォルダーとその配下の定義にある印の一覧（単位 3 の人が見る。批判 5）。
     * 呼び手が、フォルダーを変えられる人かを確かめてから呼ぶ。
     *
     * @return Collection<int, array{define_id: int, define_title: string, folder_title: string, columns: list<string>}>
     */
    public static function marksUnder(Folder $folder): Collection
    {
        $folderIds = $folder->descendantsAndSelf($folder->id)->pluck('id');

        return LedgerDefine::query()
            ->with('folder')
            ->whereIn('folder_id', $folderIds)
            ->get()
            ->map(function (LedgerDefine $define) {
                $names = collect($define->column_define)
                    ->filter(fn (ColumnDefine $c) => $c->disclose_identity)
                    ->map(fn (ColumnDefine $c) => (string) $c->name)
                    ->values()
                    ->all();

                return $names === [] ? null : [
                    'define_id' => $define->id,
                    'define_title' => (string) $define->title,
                    'folder_title' => (string) ($define->folder?->isRoot() ? __('ledger.folder.root') : $define->folder?->title),
                    'columns' => $names,
                ];
            })
            ->filter()
            ->values();
    }

    /** @param  array<string, mixed>  $column */
    private static function isMarked(array $column): bool
    {
        return isset($column['id']) && filter_var($column['disclose_identity'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }
}
