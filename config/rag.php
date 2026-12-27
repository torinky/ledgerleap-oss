<?php

return [
    /*
    |--------------------------------------------------------------------------
    | RAG (Retrieval-Augmented Generation) Settings
    |--------------------------------------------------------------------------
    |
    | This file contains all the settings related to the RAG functionality,
    | including semantic search, embedding models, and performance tuning.
    |
    */

    // Feature Flag for Semantic Search
    'enabled' => env('RAG_ENABLED', true),

    // Service settings for the embedding Python container
    'embedding_service' => [
        'url' => env('EMBEDDING_SERVICE_URL', 'http://embedding:8000'),
        'timeout' => env('EMBEDDING_SERVICE_TIMEOUT', 60), // seconds

        // Query suggestions run while the user types. A stopped service must cost a moment, not the
        // 60 seconds an indexing job may wait for the model to load (#545).
        'suggestion_wait_seconds' => (int) env('RAG_SUGGESTION_WAIT_SECONDS', 2),

        // After a suggestion fails because the service is unavailable, skip the service for this long
        // instead of asking again on every keystroke.
        'unavailable_memory_seconds' => (int) env('RAG_UNAVAILABLE_MEMORY_SECONDS', 30),
    ],

    // Model selection and configuration
    'model' => [
        // The currently active embedding model.
        // This value should match one of the keys in the 'available_models' array (the model 'name' also resolves).
        // 'prefix' has three roles: query / passage / similarity (App\Enums\EmbeddingPurpose::prefixRole()).
        // Changing a prefix changes the vectors, so rebuild the index after swapping models.
        'active' => env('RAG_MODEL', 'ruri-v3-310m'),

        // A list of available embedding models and their configurations.
        'available_models' => [
            // Recommended for ARM64 development environments
            'ruri-v3-310m' => [
                'name' => 'cl-nagoya/ruri-v3-310m',
                'dimension' => 768,
                'description' => 'Fast and lightweight Japanese model with excellent performance (recommended for ARM64 dev).',
                'prefix' => [
                    'query' => '検索クエリ: ',
                    'passage' => '検索文書: ',
                    'similarity' => '',
                ],
                // 関連レコードの発見で、意味の近さの点数がこの値未満の候補を捨てる。
                // 関係あり 82.0 以上、関係なし 80.9 以下に分かれた間の値（内部の設計メモ の 5 節）。
                'related_min_score' => 0.815,
            ],

            'ruri-v3-30m' => [
                'name' => 'cl-nagoya/ruri-v3-30m',
                'dimension' => 256,
                'description' => 'Fast and lightweight Japanese model with excellent performance (recommended for ARM64 dev).',
                'prefix' => [
                    'query' => '検索クエリ: ',
                    'passage' => '検索文書: ',
                    'similarity' => '',
                ],
                // 測っていない。値が無いあいだ、関連の発見は意味の近さの候補を使わない。
                'related_min_score' => null,
            ],

            // Multilingual models - Lightweight
            'multilingual-e5-small' => [
                'name' => 'intfloat/multilingual-e5-small',
                'dimension' => 384,
                'description' => 'Lightweight multilingual model with good performance.',
                // e5 は query: と passage: が要る。対称の比較は query: （モデルカードの FAQ）。入れ替えたら索引を作り直す。
                'prefix' => [
                    'query' => 'query: ',
                    'passage' => 'passage: ',
                    'similarity' => 'query: ',
                ],
                // 測っていない。値が無いあいだ、関連の発見は意味の近さの候補を使わない。
                'related_min_score' => null,
            ],
            'all-minilm-l6-v2' => [
                'name' => 'sentence-transformers/all-MiniLM-L6-v2',
                'dimension' => 384,
                'description' => 'Ultra-fast lightweight model (English-focused).',
                'prefix' => [
                    'query' => '',
                    'passage' => '',
                    'similarity' => '',
                ],
                // 測っていない。値が無いあいだ、関連の発見は意味の近さの候補を使わない。
                'related_min_score' => null,
            ],

            // Multilingual models - Balanced
            'multilingual-e5-base' => [
                'name' => 'intfloat/multilingual-e5-base',
                'dimension' => 768,
                'description' => 'Balanced multilingual model with high quality.',
                // e5 は query: と passage: が要る。対称の比較は query: （モデルカードの FAQ）。入れ替えたら索引を作り直す。
                'prefix' => [
                    'query' => 'query: ',
                    'passage' => 'passage: ',
                    'similarity' => 'query: ',
                ],
                // 測っていない。値が無いあいだ、関連の発見は意味の近さの候補を使わない。
                'related_min_score' => null,
            ],

            // Special purpose models
            'granite-embedding-107m' => [
                'name' => 'ibm/granite-embedding-107m-multilingual',
                'dimension' => 1024,
                'description' => 'Unique multilingual model that also supports code search.',
                'prefix' => [
                    'query' => '',
                    'passage' => '',
                    'similarity' => '',
                ],
                // 測っていない。値が無いあいだ、関連の発見は意味の近さの候補を使わない。
                'related_min_score' => null,
            ],

            // High-quality models (x86_64 recommended)
            'bge-m3' => [
                'name' => 'BAAI/bge-m3',
                'dimension' => 1024,
                'description' => 'High-quality multilingual model (slow on ARM64, use x86_64).',
                'prefix' => [
                    'query' => '',
                    'passage' => '',
                    'similarity' => '',
                ],
                // 測っていない。値が無いあいだ、関連の発見は意味の近さの候補を使わない。
                'related_min_score' => null,
            ],
        ],
    ],

    // Chunking process configuration
    'chunking' => [
        'size' => env('RAG_CHUNK_SIZE', 2000), // Target characters per chunk
        'overlap' => env('RAG_CHUNK_OVERLAP', 400), // Characters to overlap between chunks
        'max_attached_text_length' => env('RAG_MAX_ATTACHED_TEXT_LENGTH', 50000), // Maximum length of attached file text to include
        'auto_update_chunks' => env('RAG_AUTO_UPDATE_CHUNKS', true),
        'prefer_vlm_markdown' => env('RAG_PREFER_VLM_MARKDOWN', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Performance & ONNX Runtime Settings
    |--------------------------------------------------------------------------
    |
    | These settings are passed to the Python embedding service to tune
    | performance. They allow for dynamic adjustment of ONNX Runtime
    | session options without changing the Python code.
    |
    */
    'performance' => [
        // Batch size for encoding texts (affects throughput and memory usage)
        // Lower values = more stable but slower
        // Higher values = faster but may cause crashes on large models
        // Recommended: 1 for BGE-M3 on ARM64, 4-8 for smaller models or x86_64
        'batch_size' => env('RAG_BATCH_SIZE', 1),

        // PyTorch thread settings for CPU parallelism
        // Set to 0 to use all available CPU cores
        // Lower values may improve stability on constrained systems
        'num_threads' => env('RAG_NUM_THREADS', 0),

        // Number of threads for inter-operation parallelism
        // Controls parallelization of independent operations
        'num_interop_threads' => env('RAG_NUM_INTEROP_THREADS', 0),

        // Convert embeddings to numpy arrays (vs PyTorch tensors)
        // True = compatibility, False = slightly faster
        'convert_to_numpy' => env('RAG_CONVERT_TO_NUMPY', true),

        // Device to use for inference (cpu, cuda, mps)
        // cpu = CPU only, cuda = NVIDIA GPU, mps = Apple Silicon GPU
        'device' => env('RAG_DEVICE', 'cpu'),

        // Whether to use ONNX Runtime for inference.
        'use_onnx' => env('RAG_USE_ONNX', true),

        // ONNX graph optimization level.
        // Options: 'disabled', 'basic', 'extended', 'all'
        'graph_optimization_level' => env('RAG_ONNX_OPT_LEVEL', 'all'),

        // Number of threads to use for parallelizing the execution of operators.
        // Set to 0 to let ONNX Runtime decide (usually defaults to all available cores).
        'intra_op_num_threads' => env('RAG_INTRA_OP_THREADS', 0),

        // Number of threads to use for parallelizing the execution of the graph.
        'inter_op_num_threads' => env('RAG_INTER_OP_THREADS', 0),

        // Execution mode.
        // Options: 'sequential', 'parallel'
        'execution_mode' => env('RAG_EXECUTION_MODE', 'sequential'),

        // Enable dynamic quantization for CPU.
        // This can significantly speed up inference at the cost of a minor precision loss.
        'quantize' => env('RAG_QUANTIZE', false),
    ],

    // Logging channel for RAG related processes
    'log_channel' => 'rag',

    /*
    |--------------------------------------------------------------------------
    | Search Settings
    |--------------------------------------------------------------------------
    |
    | Configuration for the search behavior, including similarity thresholds.
    |
    */
    'search' => [
        // Cosine distance threshold for hybrid search.
        // Only chunks with a distance LESS than this value will be considered.
        // A lower value means higher similarity (0.0 = identical, 1.0 = opposite).
        // This is only applied when a keyword is provided in the search.
        'similarity_threshold' => env('RAG_SIMILARITY_THRESHOLD', 0.2),
    ],

    // 関連レコードの発見の足切りは、モデルごとに `model.available_models.<鍵>.related_min_score` へ置く（測ったモデルだけ値を持つ）。
    // 埋め込みモデルを替えたら、測り直してその値を入れる。値が null のモデルでは、意味の近さの候補を使わない。
    // ここは env で全モデル共通に上書きしたいときの値（既定 null で上書きしない）。
    // 旧の関連タブ（searchBySemantic を直接呼ぶ画面）には掛けない。
    // 空の値（RAG_RELATED_MIN_SCORE=）は 0 にせず、上書きなしとして扱う
    'related_min_score_override' => is_numeric(env('RAG_RELATED_MIN_SCORE')) ? (float) env('RAG_RELATED_MIN_SCORE') : null,

    // Related-ledger tab tuning
    'related_ledger' => [
        // Lower the semantic result count so the detail page stays readable.
        'semantic_limit' => env('RAG_RELATED_LEDGER_SEMANTIC_LIMIT', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Keyword Enhancement Settings (Phase 2.5)
    |--------------------------------------------------------------------------
    |
    | Configuration for keyword extraction and enhancement.
    |
    */
    'keyword_enhancement' => [
        // Default stopwords (common words to exclude from keyword extraction)
        // These can be overridden per tenant
        'default_stopwords' => [
            // 一般的な除外語
            'こと', 'もの', 'ため', 'について', 'により', 'など',
            'これ', 'それ', 'あれ', 'この', 'その', 'あの',

            // TODO: テナント固有のストップワード
            // 例: '株式会社○○', '当社', '弊社'
            // → テナントごとの設定テーブルまたはキャッシュから取得
        ],

        // Maximum number of keywords to extract
        'max_keywords' => env('RAG_MAX_KEYWORDS', 20),

        // Minimum frequency for a keyword to be included
        'min_frequency' => env('RAG_MIN_FREQUENCY', 2),

        // Target POS (Part of Speech) types
        'target_types' => ['固有名詞', '名詞', '記号', '数'],
    ],
];
