<?php

return [
    'enabled' => (bool) env('VLM_ENABLED', false),

    'url' => env('VLM_URL', 'http://vlm:8000'),

    'max_file_size' => env('VLM_MAX_FILE_SIZE', 10 * 1024 * 1024),

    'default_model' => env('VLM_DEFAULT_MODEL', 'PaddleOCR-VL-1.6'),

    'timeout' => env('VLM_TIMEOUT', 300),

    'ready_wait_timeout' => env('VLM_READY_WAIT_TIMEOUT', 60),

    'log_channel' => env('VLM_LOG_CHANNEL', 'stack'),

    'retry' => [
        'times' => env('VLM_RETRY_TIMES', 2),
        'backoff' => env('VLM_RETRY_BACKOFF', 300),
    ],

    'backends' => [
        'image' => env('VLM_IMAGE_URL', 'http://vlm:8000'),
        'pdf' => env('VLM_PDF_URL', 'http://vlm-marker:8000'),
        'pdf_fallback' => env('VLM_PDF_FALLBACK_URL', 'http://vlm-mineru:8000'),
        'office' => env('VLM_OFFICE_URL', 'http://vlm-mineru:8000'),
        'fallback' => env('VLM_FALLBACK_URL', 'http://vlm:8000'),
    ],

    'backend_timeout' => [
        'image' => env('VLM_IMAGE_TIMEOUT'),
        'pdf' => env('VLM_PDF_TIMEOUT'),
        'pdf_fallback' => env('VLM_PDF_FALLBACK_TIMEOUT'),
        'office' => env('VLM_OFFICE_TIMEOUT'),
        'fallback' => env('VLM_FALLBACK_TIMEOUT'),
    ],

    'fallback_chain' => [
        'image' => ['image'],
        'pdf' => env('VLM_PDF_FALLBACK_ORDER')
            ? array_map('trim', explode(',', env('VLM_PDF_FALLBACK_ORDER')))
            : null,
        'office' => ['office'],
    ],

    'circuit_breaker' => [
        'failure_threshold' => env('VLM_CB_FAILURE_THRESHOLD', 3),
        'cooldown_seconds' => env('VLM_CB_COOLDOWN_SECONDS', 300),
        // 後方互換のため残す。半開の通行数は atomic lock の 1 プロセスに固定されており、
        // この設定は実装から参照されない（VlmCircuitBreaker は 1 本トークンのみ対応）。
        'half_open_max' => env('VLM_CB_HALF_OPEN_MAX', 1),
    ],

    'job_timeout' => [
        'image' => env('VLM_JOB_TIMEOUT_IMAGE', 120),
        'pdf' => env('VLM_JOB_TIMEOUT_PDF', 3600),
        'office' => env('VLM_JOB_TIMEOUT_OFFICE', 3600),
    ],

    'quality' => [
        'repetition_threshold' => (float) env('VLM_REPETITION_THRESHOLD', 0.2),

        // Issue #435: 信頼度null時の突合（MinerUとのクロスチェック）
        'consensus_check_enabled' => (bool) env('VLM_CONSENSUS_CHECK_ENABLED', false),
        'consensus_agreement_threshold' => (float) env('VLM_CONSENSUS_AGREEMENT_THRESHOLD', 0.6),
        'consensus_min_chars' => (int) env('VLM_CONSENSUS_MIN_CHARS', 20),
        'consensus_semantic_max_chars' => (int) env('VLM_CONSENSUS_SEMANTIC_MAX_CHARS', 2000),
        'consensus_job_timeout' => (int) env('VLM_CONSENSUS_JOB_TIMEOUT', 900),

        // 副指標の編集距離。純PHPのDPで3000文字あたり2秒かかるため既定は無効（§2.4）
        'consensus_edit_distance_enabled' => (bool) env('VLM_CONSENSUS_EDIT_DISTANCE_ENABLED', false),
        'consensus_edit_distance_max_chars' => (int) env('VLM_CONSENSUS_EDIT_DISTANCE_MAX_CHARS', 1000),
    ],
];
