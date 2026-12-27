<?php

use App\Helpers\Version;

return [
    /*
    |--------------------------------------------------------------------------
    | Branding Configuration
    |--------------------------------------------------------------------------
    | システムのブランディング設定。.env で上書き可能。
    */
    'branding' => [
        'app_name' => env('APP_NAME', 'LedgerLeap'),
        'short_name' => env('APP_SHORT_NAME', null),
        'logo' => env('APP_LOGO', 'images/icon.svg'),
        'logo_dark' => env('APP_LOGO_DARK', null),
        'logo_height' => '1.75rem',
        'favicon' => env('APP_FAVICON', 'favicon.svg'),
        'copyright_owner' => env('APP_COPYRIGHT_OWNER', env('APP_NAME', 'LedgerLeap')),
        'copyright_year_start' => (int) env('APP_COPYRIGHT_YEAR', date('Y')),
        'tagline' => env('APP_TAGLINE', null),
        'support_url' => env('APP_SUPPORT_URL', null),
        'support_email' => env('APP_SUPPORT_EMAIL', null),
        'forum_url' => env('APP_FORUM_URL', null),
    ],

    /*
    |--------------------------------------------------------------------------
    | Application Version
    |--------------------------------------------------------------------------
    | バージョン文字列。優先順位: APP_VERSION env > .version ファイル > git describe > '0.0.0'
    | #231 の git tag 運用と自動連動し、config:cache 時に解決される。
    */
    'version' => Version::resolve(),

    /*
    |--------------------------------------------------------------------------
    | フィーチャーフラグ
    |--------------------------------------------------------------------------
    | 新機能を既存画面と並べて出し分ける。既定は ON。止めたいときは env で false にする。
    | ledger_v2: 台帳 v2（台帳リスト再設計 #503、台帳フォーム再設計 #521、台帳定義とフォルダの再設計 #542）の切替。1 つのフラグで、すべてを切り替える。
    |   ON: 新一覧（ledgerV2.*、ナビのリンク、サイドシート）と、新フォーム（ledger.create、ledger.edit、ledger.duplicate。URL は同じ）。
    |   OFF: 旧の画面。旧の画面を消すまでは、これで戻せる（手順は docs/runbooks/ledger-v2-rollback.md）。
    |   2026-12-26 に既定を ON へ変えた。
    |   env は LEDGER_V2_ENABLED。旧の名前 LEDGER_LIST_V2_ENABLED と LEDGER_FORM_V2_ENABLED は廃止した（読まない）。
    | ledger_v2_scope_exclave: 新一覧（#551）のフォルダドロワーで、対象を今いるフォルダの外のフォルダにも広げる切替。
    |   ON: ツリーの全フォルダ行とお気に入り行に対象チェックが出て、離れたフォルダを同時に対象にできる。今いるフォルダを移るときだけ、飛地の扱いを尋ねる。
    |   OFF: 対象チェックは今いるフォルダ配下の行にだけ出る（現行のまま）。
    |   切り戻しの第一手段。選択の状態は保存しないため、戻してもデータの巻き戻しは要らない。env は LEDGER_V2_SCOPE_EXCLAVE。
    |   2026-10-18 に既定を ON へ変えた。実機の確認を終えたためである。止めたいときは env で false にする。
    */
    'features' => [
        'ledger_v2' => (bool) env('LEDGER_V2_ENABLED', true),
        'ledger_v2_scope_exclave' => (bool) env('LEDGER_V2_SCOPE_EXCLAVE', true),
    ],

    /*
    | 所属していないスペースの件数と問い合わせ先（#472、ADR 4 批判 3、ADR 10）。
    | spaces_are_departments が true のとき、キーワード検索に当たった件数と情報オーナーを、所属していないスペースについて返す。
    | false（別々の組織）のときは何も返さない。既定は私用版が部門（true）、公開版が別々の組織（false）。
    | 利用者の回数の上限は 1 分あたり。AI エージェント（REST、MCP）は人より厳しくする（批判 1）。
    */
    'outside_space_hits' => [
        'spaces_are_departments' => (bool) env('LEDGERLEAP_SPACES_ARE_DEPARTMENTS', true),
        'limit_per_minute_human' => (int) env('LEDGERLEAP_OUTSIDE_HITS_LIMIT_HUMAN', 30),
        'limit_per_minute_agent' => (int) env('LEDGERLEAP_OUTSIDE_HITS_LIMIT_AGENT', 6),
        // 件数を数えるスペースの数の上限。超えたら件数の多い順に切る。
        'max_spaces' => (int) env('LEDGERLEAP_OUTSIDE_HITS_MAX_SPACES', 50),
        // 1 つのスペースの一致がこの件数を超えたら、件数は返さず「多数」と示す。根拠は 2026-12-07_s3a-lookup/scale-100x.md。
        'max_count' => (int) env('LEDGERLEAP_OUTSIDE_HITS_MAX_COUNT', 1000),
    ],

    /*
    | 識別番号の完全一致の行（#661、ADR 10 §4）。読めない台帳の、印を付けた列の識別番号と題だけを返す。
    | 回数の上限は、所属していないスペースの件数（outside_space_hits）とは別の入れ物で数える。人（web）と AI エージェント（rest、mcp）で分ける。
    */
    'identity_rows' => [
        'limit_per_minute_human' => (int) env('LEDGERLEAP_IDENTITY_ROWS_LIMIT_HUMAN', 60),
        'limit_per_minute_agent' => (int) env('LEDGERLEAP_IDENTITY_ROWS_LIMIT_AGENT', 6),
        // 1 ページの行数。関連タブの読める関連レコード（RelatedLedgers::$perPage）と同じ値にそろえる
        'per_page' => (int) env('LEDGERLEAP_IDENTITY_ROWS_PER_PAGE', 20),
        // 安全のための上限。完全一致を数える途中で、Mroonga の候補をこの数まで読んだら、続きを数えずに「N 件以上」とする（黙って切らない）
        'max_scan' => (int) env('LEDGERLEAP_IDENTITY_ROWS_MAX_SCAN', 10000),
        // 同じく、完全一致をこの件数まで数えたら止めて「N 件以上」とする（サーバに短く覚える大きさの上限でもある）
        'max_matches' => (int) env('LEDGERLEAP_IDENTITY_ROWS_MAX_MATCHES', 500),
        // 数えた結果を覚える秒数。ページ送りでは検索し直さず、回数も使わない。長くしすぎると、権限の変更の反映が遅れる
        'cache_seconds' => (int) env('LEDGERLEAP_IDENTITY_ROWS_CACHE_SECONDS', 600),
    ],

    /*
    | 新一覧の段階読み込み（モバイル、#514）で読み込む件数の上限。超えたら条件で絞ってもらう。
    | 読み込むたびに先頭から取り直すので、大きくすると応答が重くなる。
    */
    'ledger_list_v2_load_max' => (int) env('LEDGER_LIST_V2_LOAD_MAX', 1000),

    'announcement_banner' => [
        'current' => null,
        'feed' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Auto Links Configuration
    |--------------------------------------------------------------------------
    */
    'auto_links' => [
        /*
        | 仮想AutoLinkのベースURL設定
        |
        | テナント識別方式によって適切なホストを設定:
        | - パスベース: 'http://localhost' (推奨)
        | - サブドメイン: null (相対URLを使用)
        */
        'base_url' => env('AUTO_LINK_BASE_URL', 'http://localhost'),

        'link_types' => [
            'default' => [
                'icon' => 'o-link',
                'label_key' => 'auto_links.link_types.default', // 翻訳キー
            ],
            'external' => [
                'icon' => 'o-arrow-top-right-on-square',
                'label_key' => 'auto_links.link_types.external',
            ],
            'document' => [
                'icon' => 'o-document-text',
                'label_key' => 'auto_links.link_types.document',
            ],
            'ticket' => [
                'icon' => 'o-ticket',
                'label_key' => 'auto_links.link_types.ticket',
            ],
            // 他のタイプを追加可能
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | File Processing Configuration
    |--------------------------------------------------------------------------
    |
    | 添付ファイル処理に関する設定
    |
    */
    'processing_timeout_hours' => env('FILE_PROCESSING_TIMEOUT_HOURS', 24),

    /*
    |--------------------------------------------------------------------------
    | Scoring System Configuration
    |--------------------------------------------------------------------------
    |
    | ハイブリッド型情報価値評価システムの設定
    | Phase 1: 簡素化版（活動・新鮮度・重要度のみ）
    |
    */
    'scoring' => [
        /*
        | 活動スコア設定
        | 期間別カウント方式: 直近の活動を評価
        */
        'activity' => [
            'windows' => [
                ['days' => 7, 'multiplier' => 10],   // 直近7日間のイベント × 10点
                ['days' => 30, 'multiplier' => 3],   // 直近30日間のイベント × 3点
            ],
        ],

        /*
        | 複合スコアの重み付け
        | 合計が1.0になるように設定
        */
        'weights' => [
            'activity' => 0.40,      // 活動スコア: 今使われている情報を優先
            'freshness' => 0.30,     // 新鮮度スコア: 新しい情報を優先
            'importance' => 0.30,    // 重要度スコア: 承認待ち等を優先
            'relevance' => 0.00,     // 関連性スコア: Phase 3で有効化
            'popularity' => 0.00,    // 人気度スコア: Phase 5で有効化
        ],

        /*
        | バッチ処理設定
        */
        'batch' => [
            'chunk_size' => 100,     // 一度に処理するレコード数
            'schedule' => 'daily',   // 実行頻度（daily: 日次）
        ],

        /*
        | スコア計算の実行頻度
        |
        | 環境別推奨値:
        | - 開発/デモ: 'everyFiveMinutes' - リアルタイムに近い動作確認
        | - 本番（小〜中規模）: 'hourly' - 活発な環境
        | - 本番（通常）: 'daily' - 標準設定
        | - 本番（大規模）: 'weekly' - データ量が多い場合
        |
        | 注意: 'everyMinute' はデバッグ時のみ使用すること
        */
        'schedule_frequency' => env('SCORING_SCHEDULE_FREQUENCY', 'daily'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Hang Monitor Configuration
    |--------------------------------------------------------------------------
    |
    | 添付処理ハングの監視（Issue #283）
    |
    */
    'hang_monitor' => [
        /*
        | 処理中停滞とみなす経過時間（分）。
        | 再投入から派生するジョブのユニクロックより長く取る必要がある。
        | 経路は ProcessAttachedFile / ProcessVlmExtraction / OcrAndOptimizeFile
        | （各 3900 秒）と GenerateThumbnail（900 秒）で、worst case は 3900 秒。
        | 既定 70 分 = 4200 秒はこれを上回る。関係はテストで固定する
        | （threshold_minutes_exceeds_max_unique_for）。
        */
        'threshold_minutes' => (int) env('HANG_MONITOR_THRESHOLD_MINUTES', 70),

        /*
        | 自動リカバリの再投入上限。超過したレコードは再投入せず通知のみにする。
        */
        'max_retry' => (int) env('HANG_MONITOR_MAX_RETRY', 3),

        /*
        | 通知本文に含めるレコード数の上限。
        */
        'max_listed' => (int) env('HANG_MONITOR_MAX_LISTED', 20),

        /*
        | 通知先メールアドレス（テナント横断の運用通知）。
        */
        'notify_emails' => array_filter(array_map('trim', explode(',', env('HANG_MONITOR_NOTIFY_EMAILS', '')))),

        /*
        | Slack webhook URL。口だけ用意し、実装は後続チケット（#415 / #276）で行う。
        */
        'slack_webhook_url' => env('HANG_MONITOR_SLACK_WEBHOOK_URL', null),

        /*
        | 管理画面の一括再処理で 1 操作あたりに許す件数の上限。
        | 超過した選択は実行せず拒否する。既定 20 は max_listed と揃えてある。
        */
        'max_bulk_retry' => (int) env('HANG_MONITOR_MAX_BULK_RETRY', 20),
    ],

    /*
    |--------------------------------------------------------------------------
    | Cache Configuration
    |--------------------------------------------------------------------------
    |
    | 台帳一覧の textarea カラム HTML キャッシュ設定
    |
    */
    'cache' => [
        'textarea_html_ttl' => env('LEDGERLEAP_TEXTAREA_CACHE_TTL', 86400),
        // 台帳定義の説明文（list_description）を Markdown+自動リンク変換した HTML のキャッシュ TTL。
        // 定義の更新はキーの updated_at + 内容ハッシュで自然に切れ、AutoLink 定義の変更は
        // auto_links タグの flush（AutoLinkObserver / LedgerDefineObserver）で無効化される。
        'ledger_define_guide_html_ttl' => env('LEDGERLEAP_LEDGER_DEFINE_GUIDE_CACHE_TTL', 3600),
    ],

    /*
    |--------------------------------------------------------------------------
    | Import Configuration
    |--------------------------------------------------------------------------
    */
    'import' => [
        // 取り込み前の確認（RunImportPreflightJob）を流すキューの接続。専用のキュー名 `ledger-import` と
        // 組で使う。試験は 'sync' にして、確認をその場で終わらせる。
        'preflight_connection' => env('LEDGERLEAP_IMPORT_PREFLIGHT_CONNECTION', 'redis-long-running'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Saved Search Configuration
    |--------------------------------------------------------------------------
    */
    'saved_search' => [
        // 1 ユーザー 1 テナントあたりの保存済み検索の上限件数
        'max_per_user' => (int) env('LEDGERLEAP_SAVED_SEARCH_MAX_PER_USER', 20),
    ],

    /*
    |--------------------------------------------------------------------------
    | Performance Monitoring Configuration
    |--------------------------------------------------------------------------
    */
    'performance' => [
        /*
        | パフォーマンス測定の有効化
        |
        | 環境別推奨値:
        | - 開発環境: true - パフォーマンス測定・改善のため
        | - ステージング: true - 本番環境前の検証のため
        | - 本番環境: false - オーバーヘッド削減のため（必要に応じてtrue）
        */
        'enabled' => env('PERFORMANCE_MONITORING_ENABLED', env('APP_ENV') === 'local'),

        /*
        | パフォーマンスログの出力先
        |
        | 'log': Laravel標準ログ（storage/logs/laravel-*.log）
        | 'json': JSON統計ファイル（storage/logs/performance_stats.json）
        | 'both': 両方に出力
        | 'none': ログ出力なし（コンソールのみ）
        */
        'log_destination' => env('PERFORMANCE_LOG_DESTINATION', 'both'),

        /*
        | AttachmentHtml の詳細ログ出力
        |
        | 既定では false。調査時のみ true にして [AttachmentHtml] ログを復活させる。
        */
        'attachment_html_debug_logs' => env('ATTACHMENT_HTML_DEBUG_LOGS', false),

        /*
        | file_inspector_diag_logs: FileInspector / RecordsTable の診断ログ
        |
        | true にすると以下のログが出力される:
        |   [FI-DIAG]  ブラウザ: ドロワー開閉・isLoading・イベント受信タイミング
        |   [SW-DIAG]  ブラウザ: ソース切替 (currentSource / $wire.activeSource / switchTab / .then())
        |   [RT-DIAG]  サーバー: RecordsTable・switchSource・render の実行タイミング
        |
        | 既定では false。調査時のみ .env で FILE_INSPECTOR_DIAG_LOGS=true を設定する。
        | ブラウザログは DevTools Console、サーバーログは storage/logs/laravel.log に出力される。
        */
        'file_inspector_diag_logs' => env('FILE_INSPECTOR_DIAG_LOGS', false),

        /*
        |--------------------------------------------------------------------------
        | 常時モニタ / 調査用メトリクス
        |--------------------------------------------------------------------------
        |
        | always_on_metrics: 回帰検知で常に追う軽量メトリクス
        | investigation_metrics: 調査時にだけ詳しく追う内部メトリクス
        | thresholds_ms: 回帰検知の警告閾値（ms）
        */
        'monitoring' => [
            'always_on_metrics' => [
                'ledger_records_render',
                'ledger_records_query_prep_ms',
                'ledger_records_query_paginate_ms',
                'ledger_init_overlay_hidden',
                'ledger_init_overlay_painted',
            ],

            'investigation_metrics' => [
                'prepare_folder_asset_ms',
                'display_ledger_defines_ms',
                'display_ledger_defines_query_ms',
                'display_ledger_defines_load_ms',
                'breadcrumbs_prepared_ms',
                'ledger_records_query_ms',
                'attachments_fetch_ms',
                'search_hit_mark_ms',
                'current_user_permission_ms',
                'filtered_column_defines_ms',
                'score_stats_ms',
                'grouping_ms',
                'view_prepare_ms',
                'column_html_show_ms',
                'column_html_get_file_html_ms',
                'column_html_prepare_files_ms',
                'column_html_blade_render_ms',
                'ledger_records_query_count_ms',
                'ledger_records_define_load_ms',
                'search_target_ledger_define_ids_ms',
                // IMP-01b 対策2: render() 完了からレスポンス直前までの未計測区間
                'ledger_records_blade_render_ms',
                'ledger_records_dehydrate_ms',
            ],

            'thresholds_ms' => [
                'ledger_records_render' => 1000,
                'ledger_records_query_prep_ms' => 250,
                'ledger_records_query_paginate_ms' => 250,
                'ledger_init_overlay_hidden' => 300,
                'ledger_init_overlay_painted' => 350,
            ],

            'threshold_alert_channel' => env('PERFORMANCE_THRESHOLD_ALERT_CHANNEL', 'performance'),
        ],

        /*
        | パフォーマンスメトリクスの種類
        |
        | 測定する項目を選択（配列形式）
        | 'drawer_open': ドロワー開閉時間
        | 'tab_switch': タブ切り替え時間
        | 'search_keyword_update': キーワード検索更新時間（サーバー側）
        | 'search_render': 検索結果のレンダリング時間（フロントエンド側）
        | 'image_preview_load': 画像プレビュー読み込み時間
        */
        'metrics' => [
            'drawer_open' => env('PERFORMANCE_METRIC_DRAWER_OPEN', true),
            'tab_switch' => env('PERFORMANCE_METRIC_TAB_SWITCH', true),
            'search_keyword_update' => env('PERFORMANCE_METRIC_SEARCH', true),
            'search_render' => env('PERFORMANCE_METRIC_SEARCH', true),
            'image_preview_load' => env('PERFORMANCE_METRIC_IMAGE_PREVIEW', true),
            'ledger_diff_render' => env('PERFORMANCE_METRIC_LEDGER_DIFF', true),
            'ledger_load_more' => env('PERFORMANCE_METRIC_LEDGER_LOAD_MORE', true),
            'ledger_mount' => env('PERFORMANCE_METRIC_LEDGER_MOUNT', true),
            'ledger_toggle_selection' => env('PERFORMANCE_METRIC_LEDGER_TOGGLE', true),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | 文字の読み取り（ocrmypdf）を実行するコンテナの名前
    |--------------------------------------------------------------------------
    | docker-compose.yml の queue サービスが、プロジェクト名に合わせて渡す。
    */
    'ocr' => [
        'container' => env('OCRMYPDF_CONTAINER', 'ledgerleap-ocrmypdf-1'),
    ],

    /*
    |--------------------------------------------------------------------------
    | 関連する記録の探し方（#676）
    |--------------------------------------------------------------------------
    | 開いている記録から手がかりを取り、読める記録を順位で混ぜて探す（RelatedClueExtractor、RelatedLedgerService::discover()）。
    */
    'related_discovery' => [
        'max_numbers' => 5,
        'max_names' => 10,
        'max_words' => 10,
        'candidate_limit' => 200,
        'frequent_word_ratio' => 0.2,
        'rrf_k' => 60,
        // 読めない台帳の「2 語以上」の件数に使う語の数（先頭から）。2 つ組を作るので、増やすと検索式が 2 乗で伸びる
        'count_words' => 5,
        'stop_words' => [
            '確認', '対応', '件', 'について', 'こと', 'もの', 'ため', 'よう', '場合', '予定',
            '実施', '完了', '作業', '内容', '以下', '以上', '今回', '前回', 'お願い', 'ご確認',
        ],
    ],
];
