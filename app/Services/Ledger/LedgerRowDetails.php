<?php

namespace App\Services\Ledger;

use App\Enums\LedgerDiffChangeSource;
use App\Models\AttachedFile;
use App\Models\LedgerDiff;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 新一覧の行の展開（モック v15 の .detail-row）に出す「変更履歴」と「添付の合計」（#514 §5-23）。
 *
 * 表示中のページの記録 ID をまとめて受け取り、記録ごとの問い合わせはしない（添付は 1 回の GROUP BY、
 * 履歴は記録ごとに新しい 3 件を 1 回の ROW_NUMBER で取る）。表示してよい記録（閲覧権限のある台帳）に対してだけ呼ぶ。
 * 履歴は誰がいつ編集したかの要約で、本文（content）は読まない。
 */
class LedgerRowDetails
{
    /** 記録ごとに出す履歴の件数。全件は詳細画面の履歴で見る。 */
    public const HISTORY_LIMIT = 3;

    /**
     * @param  array<int, int>  $ledgerIds
     * @return array{attachments: array<int, array{files: int, bytes: int}>, history: array<int, array<int, array{version: int|null, who: string, at: string|null, source: string|null}>>}
     */
    public function forLedgers(array $ledgerIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $ledgerIds)));
        if ($ids === []) {
            return ['attachments' => [], 'history' => []];
        }

        $attachments = AttachedFile::query()
            ->whereIn('ledger_id', $ids)
            ->selectRaw('ledger_id, COUNT(*) as files, COALESCE(SUM(size), 0) as bytes')
            ->groupBy('ledger_id')
            ->get()
            ->mapWithKeys(fn ($row) => [(int) $row->ledger_id => ['files' => (int) $row->files, 'bytes' => (int) $row->bytes]])
            ->all();

        $ranked = LedgerDiff::query()
            ->whereIn('ledger_id', $ids)
            ->selectRaw('ledger_id, version, modifier_id, change_source, created_at, ROW_NUMBER() OVER (PARTITION BY ledger_id ORDER BY id DESC) as rn');
        $rows = DB::query()->fromSub($ranked, 'd')->where('rn', '<=', self::HISTORY_LIMIT)->orderBy('ledger_id')->orderBy('rn')->get();

        $names = User::query()->whereIn('id', $rows->pluck('modifier_id')->filter()->unique()->all())->pluck('name', 'id');

        $history = [];
        foreach ($rows as $row) {
            $source = LedgerDiffChangeSource::tryFrom((string) $row->change_source);
            $history[(int) $row->ledger_id][] = [
                'version' => $row->version !== null ? (int) $row->version : null,
                'who' => (string) ($names[$row->modifier_id] ?? ''),
                'at' => $row->created_at ? Carbon::parse($row->created_at)->format('Y-m-d H:i') : null,
                'source' => $source && $source !== LedgerDiffChangeSource::EDIT ? __($source->labelKey()) : null,
            ];
        }

        return ['attachments' => $attachments, 'history' => $history];
    }
}
