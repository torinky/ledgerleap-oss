<?php

use Monolog\Formatter\LogstashFormatter;
use Monolog\Handler\NullHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\SyslogUdpHandler;
use Monolog\Processor\PsrLogMessageProcessor;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Log Channel
    |--------------------------------------------------------------------------
    |
    | This option defines the default log channel that gets used when writing
    | messages to the logs. The name specified in this option should match
    | one of the channels defined in the "channels" configuration array.
    |
    */

    'default' => env('LOG_CHANNEL', 'stack'),

    /*
    |--------------------------------------------------------------------------
    | Deprecations Log Channel
    |--------------------------------------------------------------------------
    |
    | This option controls the log channel that should be used to log warnings
    | regarding deprecated PHP and library features. This allows you to get
    | your application ready for upcoming major versions of dependencies.
    |
    */

    'deprecations' => [
        'channel' => env('LOG_DEPRECATIONS_CHANNEL', 'null'),
        'trace' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Log Channels
    |--------------------------------------------------------------------------
    |
    | Here you may configure the log channels for your application. Out of
    | the box, Laravel uses the Monolog PHP logging library. This gives
    | you a variety of powerful log handlers / formatters to utilize.
    |
    | Available Drivers: "single", "daily", "slack", "syslog",
    |                    "errorlog", "monolog",
    |                    "custom", "stack"
    |
    */

    'channels' => [
        'stack' => [
            'driver' => 'stack',
            'channels' => ['single'],
            'ignore_exceptions' => false,
        ],

        'single' => [
            'driver' => 'single',
            'path' => storage_path('logs/laravel.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'replace_placeholders' => true,
        ],

        'daily' => [
            'driver' => 'daily',
            'path' => storage_path('logs/laravel.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'days' => 14,
            'replace_placeholders' => true,
        ],

        'slack' => [
            'driver' => 'slack',
            'url' => env('LOG_SLACK_WEBHOOK_URL'),
            'username' => 'Laravel Log',
            'emoji' => ':boom:',
            'level' => env('LOG_LEVEL', 'critical'),
            'replace_placeholders' => true,
        ],

        'papertrail' => [
            'driver' => 'monolog',
            'level' => env('LOG_LEVEL', 'debug'),
            'handler' => env('LOG_PAPERTRAIL_HANDLER', SyslogUdpHandler::class),
            'handler_with' => [
                'host' => env('PAPERTRAIL_URL'),
                'port' => env('PAPERTRAIL_PORT'),
                'connectionString' => 'tls://'.env('PAPERTRAIL_URL').':'.env('PAPERTRAIL_PORT'),
            ],
            'processors' => [PsrLogMessageProcessor::class],
        ],

        'stderr' => [
            'driver' => 'monolog',
            'level' => env('LOG_LEVEL', 'debug'),
            'handler' => StreamHandler::class,
            'formatter' => env('LOG_STDERR_FORMATTER'),
            'with' => [
                'stream' => 'php://stderr',
            ],
            'processors' => [PsrLogMessageProcessor::class],
        ],

        'syslog' => [
            'driver' => 'syslog',
            'level' => env('LOG_LEVEL', 'debug'),
            'facility' => LOG_USER,
            'replace_placeholders' => true,
        ],

        'errorlog' => [
            'driver' => 'errorlog',
            'level' => env('LOG_LEVEL', 'debug'),
            'replace_placeholders' => true,
        ],

        'performance' => [
            'driver' => 'daily',
            'path' => storage_path('logs/performance.log'),
            'level' => 'info',
            'days' => 7,
            'replace_placeholders' => true,
        ],

        'null' => [
            'driver' => 'monolog',
            'handler' => NullHandler::class,
        ],

        'emergency' => [
            'path' => storage_path('logs/laravel.log'),
        ],

        'queue' => [
            'driver' => 'daily',
            'path' => storage_path('logs/queue.log'),
            'level' => 'debug',
            'days' => 14, // ログを保持する日数
        ],
        'scheduler' => [
            'driver' => 'daily',
            'path' => storage_path('logs/scheduler.log'),
            'level' => 'debug',
            'days' => 14, // ログを保持する日数
        ],
        'rag' => [
            'driver' => 'daily',
            'path' => storage_path('logs/rag.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'days' => 14,
            'replace_placeholders' => true,
        ],

        // API/MCP のデバッグログ専用チャンネル。stack/stderr/slack と分離し、ファイル出力のみに限定する。
        'mcp' => [
            'driver' => 'daily',
            'path' => storage_path('logs/mcp.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'days' => 14,
            'replace_placeholders' => true,
        ],

        // IMP-06b: BI 連携の監査ログ転送専用チャンネル。ETL (Filebeat/Logstash) がこのファイルを読む。
        // Monolog 同梱の LogstashFormatter を設定だけで差し替える（独自のフォーマッタクラスは書かない）。
        // 出力は ECS ではなく Logstash event format v1 であり、渡した値は context の下へ入る。
        //
        // days=0 と activitylog:clean の clean_after_days=365 の関係（設計書 §8.7「定期削除は
        // 既製のものを使う」への回答、IMP-06b 完了条件）:
        // このチャンネルは activity_log 作成と同時（CustomActivity::booted() の created フック）に
        // 書くため、activitylog:clean が DB 行を消す前に必ずファイルへ出し切っている。
        // ファイル側は削除しない（2026-08-30 追補、days=0）。archive_after_days を超えた分は
        // bi:archive-activity-transfer-logs が gzip 圧縮するだけで、DB 側の 365 日保持とは独立して
        // 無期限に残る。ETL がファイルを読み切れず停止した場合は bi:backfill-activity-log-transfer
        // が DB（365 日以内なら残っている）から再度流し込める。DB 側の 365 日を超えて消えた行は
        // ファイル側にも復元できない。
        'activity_transfer' => [
            'driver' => 'daily',
            'path' => storage_path('logs/activity-transfer.log'),
            'level' => 'info',
            // 削除せず保管する（2026-08-30 ユーザー指示）。世代の掃除は
            // `bi:archive-activity-transfer-logs`（archive_after_days 経過後に
            // gzip 圧縮するだけで削除はしない）に委ねる。
            'days' => 0,
            'archive_after_days' => env('BI_ACTIVITY_TRANSFER_ARCHIVE_AFTER_DAYS', 14),
            'formatter' => LogstashFormatter::class,
            'formatter_with' => [
                'applicationName' => 'ledgerleap',
            ],
        ],
    ],

];
