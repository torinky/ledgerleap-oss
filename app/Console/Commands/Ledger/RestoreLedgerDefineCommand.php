<?php

namespace App\Console\Commands\Ledger;

use App\Jobs\ProcessLedgerForRagJob;
use App\Models\AttachedFile;
use App\Models\LedgerDefine;
use App\Models\LedgerDeletion;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 論理削除した台帳定義と、それに巻き込まれて消えた台帳レコードを復元する。
 *
 * テナントを引数に取る理由は、artisan コマンドが HTTP のミドルウェアを通らず
 * BelongsToTenant が働かないためである。
 * テナントを初期化しないと TenantScope が掛からず、
 * 他テナントの定義を復元でき、復元行の tenant_id も入らない（設計書 §4.12）。
 */
class RestoreLedgerDefineCommand extends Command
{
    protected $signature = 'ledger-define:restore {tenant : テナント ID} {id : 台帳定義 ID} {--by= : 実行者の識別子（依頼元とのやり取りで使う名前・メールアドレスなど）}';

    protected $description = '台帳定義と、定義削除に巻き込まれて消えた台帳レコードを復元する';

    public function handle(): int
    {
        $operator = $this->option('by');

        if (empty($operator)) {
            // このコマンドは Laravel の認可を経由しない
            // （実行できること自体がサーバへ入れる者に限られる、という統制。設計書 §4.12）。
            // 記録の実効性はここで担保する。--by を必須にしないと、
            // activity_log を見ても誰が実行したかを追えない。
            $this->error('--by=<実行者の識別子> を指定してください。');

            return self::FAILURE;
        }

        $tenant = Tenant::find($this->argument('tenant'));

        if (! $tenant) {
            $this->error("テナント [{$this->argument('tenant')}] が見つかりません。");

            return self::FAILURE;
        }

        return $tenant->run(fn () => $this->restore((int) $this->argument('id'), $operator));
    }

    private function restore(int $ledgerDefineId, string $operator): int
    {
        $ledgerDefine = LedgerDefine::onlyTrashed()->find($ledgerDefineId);

        if (! $ledgerDefine) {
            $this->error("削除済みの台帳定義 [{$ledgerDefineId}] がこのテナントにありません。");

            return self::FAILURE;
        }

        // 中断した削除が残っていると、既存の id へ復元 INSERT しようとする。
        $incomplete = LedgerDeletion::query()
            ->whereNull('completed_at')
            ->where('ledger_define_id', $ledgerDefineId)
            ->count();

        if ($incomplete > 0) {
            $this->error("完了していない削除が {$incomplete}件あります。先に php artisan ledger:recover-interrupted-deletions で片付けてください。");

            return self::FAILURE;
        }

        $archives = LedgerDeletion::query()
            ->completed()
            ->where('ledger_define_id', $ledgerDefineId)
            ->where('deleted_reason', 'define_cascade')
            ->get();

        // 何も書き換える前に、対象アーカイブすべての id 衝突を先に確認する。
        // ここで初めて DB::insert() を呼ぶ構成だと、複数件のうち後方の 1 件が
        // 衝突しただけで「定義は復元済みだが一部レコードだけ戻っていない」という
        // 手動 SQL でしか直せない中途半端な状態を作ってしまう。
        $snapshots = [];
        foreach ($archives as $archive) {
            $ledgerRow = json_decode($archive->ledger_snapshot, true);

            if (! $ledgerRow) {
                $this->warn("アーカイブ {$archive->id} にスナップショットがありません。保持期限で消された可能性があります。");

                continue;
            }

            // 採番は戻らないと実測済みだが、MySQL 再起動をまたぐ挙動は未確認のため
            // 復元の直前に id が空いていることを確かめる（設計書 §4.12）。
            if (DB::table('ledgers')->where('id', $ledgerRow['id'])->exists()) {
                $this->error("台帳レコード id={$ledgerRow['id']} が既に存在します。復元を中止します。");

                return self::FAILURE;
            }

            $snapshots[] = ['archive' => $archive, 'row' => $ledgerRow];
        }

        $ledgerDefine->restore();

        $restoredLedgerIds = [];

        foreach ($snapshots as $snapshot) {
            // 生の列値をそのまま書き戻す。Eloquent を経由すると
            // COLUMN_VECTOR の形が変わりうる。
            // 復元は変更として扱い、updated_at を今にする。BI 転送（IMP-06c）は changed_at
            // （同期の時刻）を外部バージョン（external_gte）に使い、削除の記録は削除の時刻を版にする。
            // 元の時刻のままだと復元したレコードが削除の記録に負けて受け側から消え、増分の取得にも載らない。
            // changed_at はスナップショットの値を捨てる。ledgers は Mroonga のストレージモードで
            // ON UPDATE CURRENT_TIMESTAMP(6) は INSERT にも効くため、列を渡さなければ
            // 挿入した今の時刻になり、復元を新しい変更として転送させられる（計画書 #498 §2.1）。
            // アプリからは changed_at を書かない、という方針とも一致する。
            // 挿入と同じ 1 文で入れ、途中で落ちても元の時刻のまま残らないようにする。
            $row = $this->normalizeZeroDates($snapshot['row']);
            unset($row['changed_at']);
            DB::table('ledgers')->insert(array_merge($row, ['updated_at' => now()]));
            $restoredLedgerIds[] = $snapshot['row']['id'];

            foreach (json_decode($snapshot['archive']->diffs_snapshot, true) ?? [] as $diffRow) {
                DB::table('ledger_diffs')->insert($this->normalizeZeroDates($diffRow));
            }
        }

        // 添付は ledger_define_id ではなく、復元した ledger_id の集合で絞る。
        // ledger_define_id で絞ると、定義が生きている間に個別削除された
        // レコードの添付まで戻り、deleted_reason の絞り込みと食い違う。
        $restoredFiles = AttachedFile::onlyTrashed()
            ->whereIn('ledger_id', $restoredLedgerIds)
            ->restore();

        // RAG のチャンクは派生データであり、アーカイブしていない。
        // 復元後に作り直す。生の INSERT ではオブザーバが発火しないため明示的に dispatch する。
        foreach ($restoredLedgerIds as $ledgerId) {
            ProcessLedgerForRagJob::dispatch($ledgerId);
        }

        activity()
            ->performedOn($ledgerDefine)
            ->withProperties([
                'operator' => $operator,
                'restored_ledger_count' => count($restoredLedgerIds),
                'restored_attached_file_count' => $restoredFiles,
            ])
            ->log('ledger_define_restored_from_archive');

        $this->info("台帳定義 [{$ledgerDefineId}] を復元しました。レコード ".count($restoredLedgerIds).' 件、添付 '.$restoredFiles.' 件。');

        return self::SUCCESS;
    }

    /**
     * Mroonga ストレージモードが NULL を変換した零値の日時を、書き戻せる形に戻す。
     *
     * アーカイブは生の列値（例: `0000-00-00 00:00:00`）をそのまま写しているが、
     * MySQL の strict モードはこの文字列を INSERT の値として受け付けない
     * （2026-09-01 の実測は content の往復と id 再利用だけを確かめており、
     * 零値の日時が INSERT を拒否されることは計画時点で検証されていなかった）。
     * NULL に戻せば、Mroonga が書き込み時に同じ零値へ変換し直すため、
     * 結果は元の行と変わらない。
     */
    private function normalizeZeroDates(array $row): array
    {
        foreach ($row as $column => $value) {
            if (is_string($value) && preg_match('/^0000-00-00([ T]00:00:00)?$/', $value)) {
                $row[$column] = null;
            }
        }

        return $row;
    }
}
