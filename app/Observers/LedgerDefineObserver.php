<?php

namespace App\Observers;

use App\Jobs\Ledger\RegenerateLedgerSortValuesJob;
use App\Jobs\LedgerDefine\RebuildIdentityValuesForDefine;
use App\Jobs\LedgerDefine\RenameChoiceValuesJob;
use App\Models\ColumnDefine;
use App\Models\LedgerDefine;
use App\Services\Ledger\ExportCacheService;
use App\Services\Ledger\IdentityValueIndex;
use App\Services\LedgerDefine\ColumnChoices;
use Illuminate\Support\Facades\Cache;

class LedgerDefineObserver
{
    /**
     * Handle the LedgerDefine "saved" event.
     */
    public function saved(LedgerDefine $ledgerDefine): void
    {
        // column_define が変更された場合
        if ($ledgerDefine->wasChanged('column_define')) {
            app(ExportCacheService::class)->clearByLedgerDefineId($ledgerDefine->id);
            Cache::tags(['auto_links'])->flush();

            // sort_indexの変更を検知
            $oldColumns = $ledgerDefine->getOriginal('column_define');
            $newColumns = $ledgerDefine->column_define;

            $oldSortMap = collect($oldColumns)->pluck('sort_index', 'id')->toArray();
            $newSortMap = collect($newColumns)->pluck('sort_index', 'id')->toArray();

            $this->dispatchChoiceRenames($ledgerDefine, $oldColumns, $newColumns);

            // 新しい定義（前の列が空）には記録が無いので、作り直すのは更新のときだけ（列の削除を含む）
            if (collect($oldColumns)->isNotEmpty()
                && IdentityValueIndex::markedColumnIds($oldColumns) !== IdentityValueIndex::markedColumnIds($newColumns)) {
                RebuildIdentityValuesForDefine::dispatch($ledgerDefine->id);
            }

            if ($oldSortMap !== $newSortMap) {
                // sort_indexが変更された場合のみ再生成
                RegenerateLedgerSortValuesJob::dispatch($ledgerDefine->id)
                    ->delay(now()->addSeconds(5)); // 連続変更対策
            }
        }
    }

    /**
     * 同じ `id` の選択肢の表示名が変わった列があれば、記録と版の値を書き換えるジョブを積む（#566 段階 3）。
     *
     * @param  iterable<int, ColumnDefine|array<string, mixed>>|null  $oldColumns
     * @param  iterable<int, ColumnDefine|array<string, mixed>>|null  $newColumns
     */
    private function dispatchChoiceRenames(LedgerDefine $ledgerDefine, mixed $oldColumns, mixed $newColumns): void
    {
        $oldChoices = collect($oldColumns ?? [])->mapWithKeys(fn ($c) => [(int) data_get($c, 'id') => (array) data_get($c, 'choices', [])]);

        foreach ($newColumns ?? [] as $column) {
            $type = (string) data_get($column, 'type');
            if (! in_array($type, ['select', 'chk'], true)) {
                continue;
            }

            $columnId = (int) data_get($column, 'id');
            $renames = ColumnChoices::renames($oldChoices->get($columnId, []), (array) data_get($column, 'choices', []));
            if ($renames !== []) {
                RenameChoiceValuesJob::dispatch($ledgerDefine->id, $columnId, $type, $renames, auth()->id());
            }
        }
    }

    /**
     * Handle the LedgerDefine "deleted" event.
     */
    public function deleted(LedgerDefine $ledgerDefine): void
    {
        app(ExportCacheService::class)->clearByLedgerDefineId($ledgerDefine->id);
        Cache::tags(['auto_links'])->flush();
        app(IdentityValueIndex::class)->forgetDefine($ledgerDefine->id);
    }
}
