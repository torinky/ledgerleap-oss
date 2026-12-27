<?php

namespace App\Console\Commands\Bi;

use Tests\Support\ForcedGzipFailure;

/**
 * App\Console\Commands\Bi 名前空間内での無修飾 gzwrite() 呼び出しを横取りする。
 *
 * PHP は名前空間内の未修飾関数呼び出しを、まず同名前空間内の関数として解決し、
 * 無ければグローバル関数へフォールバックする。ArchiveActivityTransferLogs::compress()
 * が書き込み失敗を正しく検知するかを、実際の zlib ストリームを壊さずに検証するために使う。
 *
 * @see ForcedGzipFailure
 */
function gzwrite($stream, string $data): int|false
{
    if (ForcedGzipFailure::$active) {
        return false;
    }

    return \gzwrite($stream, $data);
}
