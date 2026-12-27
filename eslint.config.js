import js from '@eslint/js';
import globals from 'globals';

// LedgerLeap の JavaScript 検査。規則は eslint の recommended を土台にし、
// この環境で意味を持たない 2 件だけを緩める。緩めた理由は各 rules の直上に書く。
export default [
    {
        ignores: [
            // 依存とビルド生成物
            '**/node_modules/**',
            'vendor/**',
            'public/build/**',
            'public/vendor/**',
            'public/js/**',
            'packages/*/*/resources/dist/**',
            'third_party/**',
            'coverage/**',
            'storage/**',
            'bootstrap/cache/**',
            '.venv/**',
            '.venv-mlx/**',
            // 検査自身の fixture は違反を含むことが目的なので対象外にする
            'bin/checks/tests/fixtures/**',
            'docs/**',
        ],
    },
    js.configs.recommended,
    {
        rules: {
            // 全角空白は日本語コメントの例示で使う（「営業　日報」など）。
            // 実行されるコードの中の全角空白は従来どおり error にする。
            'no-irregular-whitespace': ['error', { skipComments: true }],
            // Alpine の data ファクトリは Blade から引数を受けるが、
            // 本体で読まない引数がある。`_` 始まりで「受けるが読まない」を明示する。
            'no-unused-vars': [
                'error',
                { argsIgnorePattern: '^_', varsIgnorePattern: '^_', caughtErrorsIgnorePattern: '^_' },
            ],
        },
    },
    {
        files: ['resources/**/*.js'],
        languageOptions: {
            ecmaVersion: 2023,
            sourceType: 'module',
            globals: {
                ...globals.browser,
                Alpine: 'readonly',
                Livewire: 'readonly',
                axios: 'readonly',
            },
        },
    },
    {
        // ルートの画面確認用スクリプトも Node とブラウザーの両方で動く。
        files: ['tests/js/**/*.js', '.tmp-*.mjs'],
        languageOptions: {
            ecmaVersion: 2023,
            sourceType: 'module',
            globals: {
                ...globals.browser,
                ...globals.node,
            },
        },
    },
    {
        // bin の検査は Node で動く。
        files: [
            'bin/checks/**/*.js',
            'bin/checks/**/*.mjs',
            'bin/*.mjs',
        ],
        languageOptions: {
            ecmaVersion: 2023,
            sourceType: 'module',
            globals: globals.node,
        },
    },
    {
        files: ['vite.config.js', 'postcss.config.js', 'tailwind.config.js'],
        languageOptions: {
            ecmaVersion: 2023,
            sourceType: 'module',
            globals: globals.node,
        },
    },
];
