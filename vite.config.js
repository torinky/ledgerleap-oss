/// <reference types="vitest/config" />
import {defineConfig, loadEnv} from 'vite';
import tailwindcss from "@tailwindcss/vite";
import laravel from 'laravel-vite-plugin';
import path from 'path'

/**
 * vitest の設定（IMP-11 / Issue #364）。
 *
 * include を明示するのは、既定の exclude が `**\/node_modules/**` と `**\/.git/**` だけで
 * `vendor/` を走査するためである（現時点で `vendor/` 配下の `.test.js` は 0 件だが、
 * Composer パッケージが将来持ち込みうる）。
 *
 * 対象は resources/js/components/ の純粋なロジックで、DOM を触らないため environment は node。
 */
const testConfig = {
    include: ['tests/js/**/*.test.js'],
    environment: 'node',
};

export default defineConfig(({ mode }) => {
    const env = loadEnv(mode, process.cwd(), '');

    // vitest 実行中はアセットのビルド用プラグインを外す（IMP-11 / Issue #364）。
    //
    // vitest は Vite の dev server を立てて実行する。laravel-vite-plugin は
    // config フックで ensureCommandShouldRunInEnvironment() を呼び、CI=true の環境で
    // dev server が立つと "You should not run the Vite HMR server in CI environments"
    // を throw する。HMR を動かしているわけではないが、プラグインからは区別が付かない。
    // ローカルでは CI が未設定のため通り、GitHub Actions でだけ落ちる
    // （2026-08-09 に develop の js-unit ジョブで実際に発生した）。
    //
    // LARAVEL_BYPASS_ENV_CHECK=1 で黙らせることもできるが、それは検査を抑えるだけで、
    // 単体テストに不要なアセットパイプライン（Laravel の入口解決、Tailwind、Sass、
    // テーマ注入）を毎回走らせる点は変わらない。vitest 公式が案内する
    // process.env.VITEST での分岐を使い、プラグインごと外す。
    // https://vitest.dev/config/ 「Use process.env.VITEST or mode property on defineConfig
    // to conditionally apply different configuration in vite.config.ts」
    //
    // 対象は resources/js/components/ の純粋なロジックのみで、CSS も Blade も読み込まない。
    // プラグインが要るテストを将来書くなら、この分岐ではなく別の設定を切ること。
    if (process.env.VITEST) {
        return {
            test: testConfig,
        };
    }

    return {
        base: '/build/',
        plugins: [
            laravel({
                input: [
                    // 'resources/css/app.css',
                    'resources/sass/app.scss',
                    'resources/sass/ledgerIndex.scss',
                    'resources/css/ledger-list-v2.css',
                    'resources/css/ledger-view-prefs.css',
                    'resources/css/ledger-form-v2.css',
                    'resources/sass/ledgerEdit.scss',
                    'resources/sass/ledgerDefineEdit.scss',
                    'resources/sass/ledgerShow.scss',
                    'resources/css/filament/admin/theme.css',
                    'resources/js/nav-group-state.js',
                    'resources/sass/filamentCustom.scss',
                    'resources/css/tree.css',
                    'resources/css/portal-v2.css',
                    'resources/js/app.js',
                    'resources/js/app-with-sortable.js',
                    'resources/js/ledgerEdit.js',
                    'resources/js/ledgerIndex.js',
                    'resources/js/ledger-list-v2.js',
                    'resources/js/app-v2.js',
                    'resources/js/define-v2-sortable.js',
                    'resources/js/ledgerDefinePreview.js',
                    'resources/js/ledgerShow.js',
                    'resources/js/ledgerDefineEdit.js',
                    'resources/js/admin-announcement-banner-preview.js',
                    'resources/js/filament-tree.js',
                ],
                refresh: true,
            }),
            {
                name: 'daisyui-theme-injector',
                transform(code, id) {
                    // dev server では <link> 経由のリクエストに `?direct` が付与されるため、
                    // クエリ文字列を除いたパスで判定する（endsWith だと dev サーバーでのみマッチせず、
                    // daisyUI がテーマ未設定のデフォルト light/dark にフォールバックしてしまう）
                    if (id.split('?')[0].endsWith('resources/css/filament/admin/theme.css')) {
                        const light = env.DAISYUI_THEME_LIGHT || 'corporate';
                        const dark = env.DAISYUI_THEME_DARK || 'coffee';
                        return {
                            code: code.replace(
                                '@plugin \'daisyui\';',
                                `@plugin 'daisyui' { themes: ${light} --default, ${dark}; }`
                            ),
                            map: null,
                        };
                    }
                },
                enforce: 'pre',
            },
            tailwindcss(),
        ],
        css: {
            devSourcemap: true,
            preprocessorOptions: {
                scss: {
                    additionalData: `
                        $daisyui-light: "${env.DAISYUI_THEME_LIGHT || 'corporate'}";
                        $daisyui-dark: "${env.DAISYUI_THEME_DARK || 'coffee'}";
                    `,
                    implementation: 'sass',
                    sassOptions: {
                        fiber: false,
                    },
                    css: {
                        includePaths: [path.resolve(import.meta.dirname, 'node_modules/easymde/dist')],
                    },
                }
            }
        },
        resolve: {
            alias: {
                '$': 'jQuery',
            }
        },
        // 上の VITEST 分岐で使う。ここにも置くのは、--config で本ファイルを
        // 名指しされた場合や、エディタの vitest 連携が読む場合に備えてである。
        test: testConfig,
        server: {
            hmr: {
                host: 'localhost'
            }
        },
    }
});
