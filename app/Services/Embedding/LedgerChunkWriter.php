<?php

namespace App\Services\Embedding;

use App\Models\AttachedFile;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * ledger_chunks への書き込みの口。索引づけのジョブと、アーカイブの削除が同じ鍵で順序を保つ。
 *
 * 索引づけは「行を読む、本文を組む、埋め込む（遅い）、チャンクを入れる」の順で動く。
 * 埋め込みの最中は、次の取り込みのジョブが同じ行を索引し終えたり、行が新しい版へ書き換わったり、
 * アーカイブで消えたりできる。そのあとで入れると、古い版や消えた行のチャンクが残る。
 * ledger_chunks は Mroonga でトランザクションが効かないため、次の 3 つで守る。
 *
 * 1. 埋め込みは鍵の外で行い、鍵の中は「版の照合、入れる、古いのを消す」だけにする（短い）。
 * 2. 鍵の中で、行がまだ有るか、本文なら索引に使う content が読んだときのままかを照らす。
 *    変わっていれば捨てる。content を書き換えた側が自分の索引を積むため、捨てても索引が欠けない。
 *    版（version、latest_diff_id）では照らさない。承認の操作は content を変えずに latest_diff_id だけを
 *    更新し、観測者は索引を積み直さないため、捨てると索引が欠けたままになる。
 *    添付のチャンクは行の content と関係がないため、行と添付が有るかだけを見る。
 * 3. 先に入れてから、前のチャンクの id だけを消す。途中で止まると重複は残るが、チャンクが
 *    全部消えて検索できなくなる傷は出ない（重複は次の索引づけで直る）。
 *
 * アーカイブも同じ鍵の中でチャンクと行を消すため、版の照合のあとに行が消えて入れ違うことが無い。
 */
class LedgerChunkWriter
{
    /** 鍵を持てる最長の秒数と、待つ最長の秒数。鍵の中は DB の操作だけなので短くてよい。 */
    private const LOCK_SECONDS = 30;

    private const LOCK_WAIT_SECONDS = 15;

    /** 同じ版を索引済みと覚える期間（秒）。外れても再索引になるだけで、害は費用だけ。 */
    private const INDEXED_TTL_SECONDS = 86400;

    /**
     * 行ごとの鍵の中で処理を行う。テナントを含め、他のテナントの同じ ID と衝突させない。
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function withLock(string|int|null $tenantId, int $ledgerId, Closure $callback): mixed
    {
        return Cache::lock("rag-chunks:{$tenantId}:{$ledgerId}", self::LOCK_SECONDS)
            ->block(self::LOCK_WAIT_SECONDS, $callback);
    }

    /**
     * 本文の索引に使う content の印（生の列値のハッシュ）。照合と「索引済み」の記録に使う。行が無ければ null。
     * 生の列値で比べるのは、Eloquent のキャストを通すと形が往復で変わりうるため（設計書 §4.12）。
     * 呼び出し側は、モデルを読む前にこの印を取る。順序が逆だと、古い本文に新しい印が付く。
     */
    public static function currentVersionMark(int $ledgerId): ?string
    {
        $row = DB::table('ledgers')->where('id', $ledgerId)->first(['content']);

        return $row === null ? null : md5((string) $row->content);
    }

    /**
     * 本文のチャンクを、この版で索引済みか。
     */
    public static function isBodyIndexed(string|int|null $tenantId, int $ledgerId): bool
    {
        $mark = self::currentVersionMark($ledgerId);

        return $mark !== null && Cache::get(self::indexedKey($tenantId, $ledgerId)) === $mark;
    }

    /**
     * チャンクを入れ替える。$versionMark は本文のとき、行を読む前に取った印（currentVersionMark）。
     * 添付のときは null で、content の照合を省く。
     * 本文が変わっていた、行が消えていた、添付が消えていたときは何もせず false を返す。
     *
     * @param  list<array<string, mixed>>  $rows  入れる行。空なら今のチャンクを消すだけ
     * @param  int  $attachedFileId  本文は 0（Mroonga は NULL を 0 にする、#443）
     */
    public function replace(string|int|null $tenantId, int $ledgerId, int $attachedFileId, ?string $versionMark, array $rows): bool
    {
        return self::withLock($tenantId, $ledgerId, function () use ($tenantId, $ledgerId, $attachedFileId, $versionMark, $rows): bool {
            if ($attachedFileId === 0) {
                if ($versionMark === null || self::currentVersionMark($ledgerId) !== $versionMark) {
                    return false;
                }
            } elseif (! DB::table('ledgers')->where('id', $ledgerId)->exists()) {
                return false;
            }

            if ($attachedFileId !== 0 && ! AttachedFile::whereKey($attachedFileId)->exists()) {
                return false;
            }

            $oldIds = DB::table('ledger_chunks')
                ->where('ledger_id', $ledgerId)
                ->where('attached_file_id', $attachedFileId)
                ->pluck('id')
                ->all();

            if ($rows !== []) {
                DB::table('ledger_chunks')->insert($rows);
            }

            foreach (array_chunk($oldIds, 500) as $ids) {
                DB::table('ledger_chunks')->whereIn('id', $ids)->delete();
            }

            if ($attachedFileId === 0) {
                $rows === []
                    ? Cache::forget(self::indexedKey($tenantId, $ledgerId))
                    : Cache::put(self::indexedKey($tenantId, $ledgerId), $versionMark, self::INDEXED_TTL_SECONDS);
            }

            return true;
        });
    }

    private static function indexedKey(string|int|null $tenantId, int $ledgerId): string
    {
        return "rag-body-indexed:{$tenantId}:{$ledgerId}";
    }
}
