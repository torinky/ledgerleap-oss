<?php

namespace App\Services;

use App\Livewire\Traits\LogPerformance;

/**
 * 性能計測データをメモリにバッファリングし、ファイルへ一括書き出す。
 *
 * 計測のたびにファイル I/O を行わないため、バッファとして溜めて flush 時にまとめて書き出す。
 *
 * @see LogPerformance
 */
class PerformanceLogBuffer
{
    /**
     * 書き出していない性能計測データの列。
     *
     * @var array<int, array<string, mixed>>
     */
    private static array $buffer = [];

    /**
     * 性能計測データをバッファに追加する。
     *
     * @param  array<string, mixed>  $data  1 件の性能計測データ。
     */
    public static function push(array $data): void
    {
        self::$buffer[] = $data;
    }

    /**
     * バッファのデータを performance_stats.json に書き出す。
     */
    public static function flush(): void
    {
        if (empty(self::$buffer)) {
            return;
        }

        $statsFile = storage_path('logs/performance_stats.json');
        $stats = file_exists($statsFile) ? json_decode(file_get_contents($statsFile), true) : [];
        if (! is_array($stats)) {
            $stats = [];
        }

        foreach (self::$buffer as $data) {
            $stats[] = $data;
        }

        file_put_contents($statsFile, json_encode($stats, JSON_PRETTY_PRINT));
        self::$buffer = [];
    }

    /**
     * バッファを空にする。
     */
    public static function clear(): void
    {
        self::$buffer = [];
    }
}
