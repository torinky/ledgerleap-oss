<?php

namespace App\Livewire\Portal\V2\Concerns;

use App\Models\Ledger;
use App\Services\Ledger\RecordDisplayName;
use App\Services\Ledger\ReturnReason;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * ポータル（v2）の記録 1 行の表示値を組み立てる（G3-a R6）。
 *
 * 待っている作業、続きから、チームの作業は同じ記録を別の文脈で出す。呼び名、状態の札、
 * 滞留の語、行き先を 3 つの部品で書き分けると、同じ記録が画面ごとに違う見た目になる。
 * 組み立てはここ 1 か所に置く。
 *
 * 差し戻しは状態ではなく、作成中のうち直近の履歴に差し戻し日時があるものの印である
 * （{@see Ledger::STATUS_RETURNED}）。札の語も一覧 v2 の札に揃える。
 * 判定と理由は詳細 v2 と同じ {@see ReturnReason} に任せる。Mroonga は空の日時を 0000-00-00 で返すため、
 * `returned_at !== null` で判定すると作成中の記録がすべて差し戻しに見える（G3-a R6 の D12）。
 */
trait BuildsRecordRows
{
    /**
     * 記録 1 行の表示値。
     *
     * @param  string  $tenantId  行き先の URL に使うテナント ID
     * @param  bool  $withAge  true なら滞留の語（diffForHumans）を入れる。差し戻しは日付だけにする
     * @return array{ledger_id:int, tenant_id:string, identifier:?string, unnamed:bool, title:string, status_label:string, status_color:string, status_icon:string, age:string, date:string, reason:?string, returned:bool, url:string, edit_url:string}
     */
    protected function recordRow(Ledger $ledger, string $tenantId, bool $withAge = true): array
    {
        $define = $ledger->define;
        $returnReason = app(ReturnReason::class)->forLedger($ledger);
        $returned = $returnReason !== null;

        $identifier = null;
        $unnamed = false;
        if ($define) {
            $columns = $define->column_define->filter(fn ($column) => ($column->display_level ?? 1) <= 1);
            $name = app(RecordDisplayName::class)->describe($ledger, $columns, (string) $define->title);
            $identifier = $name->label;
            $unnamed = $name->isUnnamed();
        }

        $updated = $ledger->updated_at;

        return [
            'ledger_id' => (int) $ledger->id,
            'tenant_id' => $tenantId,
            'identifier' => $identifier,
            'unnamed' => $unnamed,
            'title' => (string) ($define->title ?? ''),
            'status_label' => $returned
                ? __('ledger.status_chip.returned')
                : ($ledger->status?->label() ?? ''),
            'status_color' => $returned ? 'badge-ghost' : ($ledger->status?->colorClass() ?? 'badge-ghost'),
            'status_icon' => $ledger->status?->heroicon() ?? 'o-document-text',
            'age' => $withAge && ! $returned && $updated ? $this->portalAge($updated) : '',
            'date' => $updated ? $updated->format('Y-m-d H:i') : '',
            'reason' => $returnReason['reason'] ?? null,
            'returned' => $returned,
            'url' => route('ledger.show', ['tenant' => $tenantId, 'ledgerId' => $ledger->id]),
            'edit_url' => route('ledger.edit', ['tenant' => $tenantId, 'ledgerId' => $ledger->id]),
        ];
    }

    /** 依頼からの経過の語。1 部品だけで表し、月の表記は「か月」に揃える（G2 のその他の関連タスクと同じ）。 */
    protected function portalAge(CarbonInterface|string $at): string
    {
        $age = str_replace('ヶ月', 'か月', Carbon::parse($at)->locale('ja')
            ->diffForHumans(['parts' => 1, 'syntax' => CarbonInterface::DIFF_ABSOLUTE]));

        return __('ledger.portal_v2.waiting.requested', ['age' => $age]);
    }
}
