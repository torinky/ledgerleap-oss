<?php

namespace App\Services\Ledger;

use App\Models\AttachedFile;
use App\Models\Ledger;
use App\Models\LedgerDeletion;
use App\Services\Embedding\LedgerChunkWriter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 台帳レコードの削除をアーカイブ経由で行うサービス。
 *
 * Mroonga のストレージモードはトランザクションを支えないため、
 * アーカイブ表（InnoDB）への書き込みと ledgers の物理削除は
 * 同じトランザクションに入らない。
 * 順序を固定し、completed_at で中断を検出できるようにする。
 * 破壊的な段（2 から 5）より前にスナップショットを書き終えることが、
 * 「消えたのに記録が無い」状態を防ぐ唯一の手段である。
 *
 * 中断した削除は捨てずに引き継ぎ、続きから完了させる（ADR 7、#493）。
 *
 */
class LedgerArchiveService
{
    /**
     * 台帳レコードをアーカイブしてから物理削除する。
     *
     * 同じ ledger_id の未完了アーカイブ行があれば、その行を引き継いで続きから完了させる。
     * 2 から 5 の段は ledger_id で絞った削除なので、何度実行しても結果は変わらない。
     *
     * @param  Ledger  $ledger  削除するレコード
     * @param  string  $reason  define_cascade（定義削除に伴う）、manual（個別削除）、import_replace（インポートの全件削除）
     * @return int 作成した、または引き継いだアーカイブ行の id
     */
    public function archiveAndDelete(Ledger $ledger, string $reason): int
    {
        $ledgerId = $ledger->id;

        // 0. 前回の中断で残った未完了のアーカイブ行を探す。
        //    捨てると、差分を消したあとで止まった場合に差分の唯一の写しが失われる（#493）。
        $interrupted = LedgerDeletion::where('ledger_id', $ledgerId)
            ->whereNull('completed_at')
            ->orderBy('id')
            ->get();

        // 1. 生の列値を読む。Eloquent のキャストを通すと
        //    COLUMN_VECTOR の形が往復で変わりうる（設計書 §4.12）。
        $rawLedger = DB::table('ledgers')->where('id', $ledgerId)->first();
        $rawDiffs = $this->mergeDiffs(
            $interrupted,
            DB::table('ledger_diffs')->where('ledger_id', $ledgerId)->get()
        );

        $attributes = [
            'tenant_id' => $rawLedger->tenant_id ?? null,
            'ledger_id' => $ledgerId,
            'ledger_define_id' => $ledger->ledger_define_id,
            'deleted_reason' => $reason,
            // 引き継いだ行も今の時刻で書き直す。行が若返り、片付けのコマンドが並走しなくなる。
            'deleted_at' => now(),
            'completed_at' => null,
            'ledger_snapshot' => json_encode($rawLedger, JSON_UNESCAPED_UNICODE),
            'diffs_snapshot' => json_encode($rawDiffs, JSON_UNESCAPED_UNICODE),
        ];

        $archive = $interrupted->first();

        // 本体がもう無いのに呼ばれたときは、引き継ぐ行の本体の写しを null で潰さない。
        if ($rawLedger === null && $archive) {
            unset($attributes['tenant_id'], $attributes['ledger_snapshot']);
        }

        if ($archive) {
            // 最も小さい id の行へまとめる。ETL の削除の口はこの id の手前で待っている。
            $archive->update($attributes);
            LedgerDeletion::whereIn('id', $interrupted->skip(1)->pluck('id'))->delete();
        } else {
            $archive = LedgerDeletion::create($attributes);
        }

        // 2 から 5 は、索引づけのジョブと同じ行ごとの鍵の中で行う。ジョブは埋め込みのあとに、
        // 鍵の中で行の有無を照らしてからチャンクを入れる。鍵が無いと、照合のあとに行が消えて
        // 消えた行のチャンクが残る。鍵の待ちが切れて例外になっても、1 の未完了のアーカイブ行から再開できる。
        LedgerChunkWriter::withLock($ledger->tenant_id, $ledgerId, function () use ($ledgerId): void {
            // 2. 派生データを消す。アーカイブには含めず復元時に作り直す。
            //    LedgerObserver::deleted() は config('rag.enabled') を見るが、
            //    ここでは条件を付けずに常に消す（無効時に作られた孤児を残さないため）。
            DB::table('ledger_chunks')->where('ledger_id', $ledgerId)->delete();

            // 3. 添付ファイルを論理削除する。attached_files は InnoDB で SoftDeletes を持つ。
            AttachedFile::where('ledger_id', $ledgerId)->delete();

            // 4. 差分を物理削除する。
            DB::table('ledger_diffs')->where('ledger_id', $ledgerId)->delete();

            // 5. 本体を物理削除する。
            DB::table('ledgers')->where('id', $ledgerId)->delete();

            // 6. 名前の逆引きの控え。監視を通らない削除なので、ここで消す（#676 U2）。
            DB::table(IdentityValueIndex::VALUES_TABLE)->where('ledger_id', $ledgerId)->delete();
        });

        // 6. ここまで終えて初めて完了とする。
        //    エクスポートキャッシュの破棄は呼び出し側の責務とする。
        //    ExportCacheService::clearByLedgerDefineId() は出力ディレクトリ全体を走査するため、
        //    ここから呼ぶと ArchiveLedgersForDefineJob の chunkById ループで
        //    最大 10 万回呼ばれ、7.16ms/件の見積もりを大きく超える。
        $archive->update(['completed_at' => now()]);

        return $archive->id;
    }

    /**
     * 中断したアーカイブ行を続きから完了させる。
     *
     * 本体が無い行は 5 段目まで終えている（2 から 4 も済んでいる）ので、完了を付けるだけにする。
     * 本体が残る行は archiveAndDelete() を元の理由で呼び直し、行を引き継いで完了させる。
     * 呼び出し側はテナントを初期化しておく。
     *
     * 削除の開始後に版（ledger_diffs）ができた行は、止まったあとに人が手を入れた行として消さない。
     * CSV 取り込み（#498）も画面の編集も利用者の意思で版を作り、抽出のジョブは版を作らない。
     * changed_at は抽出のジョブの書き込みでも進むため判定に使わない。
     * 迷う場面は残す側に倒す（残した行は画面から消し直せるが、消した行の復元には手順が要る）。
     * 残す行は完了だけ付ける。未完了のままだと deletions() の口を塞ぎ続ける。
     *
     * @return string completed（完了を付けただけ）、resumed（削除をやり直した）、rewritten（削除の後に版ができていたので消さず完了だけ付けた）
     */
    public function recoverInterrupted(LedgerDeletion $deletion): string
    {
        $ledger = Ledger::query()->whereKey($deletion->ledger_id)->first();

        if (! $ledger) {
            $deletion->update(['completed_at' => now()]);

            return 'completed';
        }

        if ($this->hasVersionAfterDeletion($deletion)) {
            $deletion->update(['completed_at' => now()]);

            return 'rewritten';
        }

        $this->archiveAndDelete($ledger, $deletion->deleted_reason);

        return 'resumed';
    }

    /**
     * 削除の開始後に、同じ ledger_id の版（ledger_diffs）ができているか。
     *
     * 段 4 で差分を消したあとに止まっても、その後にできた版は残っているので判定できる。
     * 時刻は DB の値どうしで比べる。アプリと DB のタイムゾーンが UTC である前提である。
     * ledger_diffs は Mroonga で created_at が秒精度なので、deleted_at も秒へ切り捨てて比べ、
     * 同じ秒の版は「後」に数えない（削除の開始と同じ秒に版ができることは実運用では起きない）。
     */
    public function hasVersionAfterDeletion(LedgerDeletion $deletion): bool
    {
        return DB::table('ledger_diffs')
            ->where('ledger_id', $deletion->ledger_id)
            ->where('created_at', '>', $deletion->deleted_at->format('Y-m-d H:i:s'))
            ->exists();
    }

    /**
     * 引き継ぐ未完了行の差分の写しと、今残っている差分を id で合わせる。
     *
     * 同じ id は今の値を採る。差分を消したあとで止まった場合、古い写しだけが履歴を持っている。
     *
     * @param  Collection<int, LedgerDeletion>  $interrupted
     * @param  Collection<int, object>  $currentDiffs
     * @return list<array<string, mixed>>
     */
    private function mergeDiffs(Collection $interrupted, Collection $currentDiffs): array
    {
        $byId = [];

        foreach ($interrupted as $deletion) {
            foreach (json_decode($deletion->diffs_snapshot ?? '[]', true) ?: [] as $diff) {
                if (isset($diff['id'])) {
                    $byId[(int) $diff['id']] = $diff;
                }
            }
        }

        foreach ($currentDiffs as $diff) {
            $byId[(int) $diff->id] = (array) $diff;
        }

        ksort($byId);

        return array_values($byId);
    }

    /**
     * 中断したアーカイブ行（completed_at が NULL）を数える。
     *
     * 復元コマンドの事前確認で使う。片付けは ledger:recover-interrupted-deletions が行う。
     */
    public function countIncomplete(?int $ledgerDefineId = null): int
    {
        return LedgerDeletion::query()
            ->whereNull('completed_at')
            ->when($ledgerDefineId, fn ($q) => $q->where('ledger_define_id', $ledgerDefineId))
            ->count();
    }
}
