<?php

namespace App\Helpers;

class DurationFormatter
{
    public static function humanReadable(?int $milliseconds): string
    {
        if ($milliseconds === null) {
            return '-';
        }

        $seconds = abs($milliseconds) / 1000;

        if ($seconds < 1) {
            return round($milliseconds).'ms';
        }

        if ($seconds < 60) {
            return $seconds < 10
                ? number_format($seconds, 2).'s'
                : number_format($seconds, 1).'s';
        }

        $minutes = floor($seconds / 60);
        $remainingSeconds = $seconds - ($minutes * 60);

        return $remainingSeconds > 0
            ? $minutes.'m '.round($remainingSeconds).'s'
            : $minutes.'m';
    }
}
