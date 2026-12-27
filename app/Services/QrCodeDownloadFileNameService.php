<?php

namespace App\Services;

use App\Livewire\Common\PageQrCode;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Lang;
use Throwable;

/**
 * QR コードをダウンロードするときのファイル名を作る。
 *
 * ページ共有とプリフィルの 2 経路がある。
 * 経路名、画面種別、対象の台帳定義またはフォルダ名を翻訳キーから取得し、
 * 危険文字を除去して下線区切りの base 名を組む。
 * 末尾に翻訳された接尾辞と Ymd_His タイムスタンプ、拡張子 svg を付ける。
 *
 * @see PageQrCode
 */
class QrCodeDownloadFileNameService
{
    /**
     * ページ共有用のファイル名を返す。
     *
     * URL から画面種別と文脈名を解決し、翻訳された接尾辞とタイムスタンプを付ける。
     *
     * @param  string|null  $url  共有対象のページ URL。null なら現在のリクエスト URL を使う。
     * @return string 下線区切り base 名、接尾辞、Ymd_His タイムスタンプ、svg 拡張子で構成するファイル名。
     */
    public function forPageShare(?string $url = null): string
    {
        $timestamp = now()->format('Ymd_His');
        [$contextName, $screenLabel] = $this->resolvePageShareContext($url);

        $baseName = $this->buildBaseName([
            $contextName,
            $screenLabel,
        ], fallback: $this->translate('ledger.qr_share.filename.contexts.page_share'));

        return "{$baseName}{$this->translate('ledger.qr_share.filename.suffix')}_{$timestamp}.svg";
    }

    /**
     * プリフィル用のファイル名を返す。
     *
     * 台帳定義名（与えられた場合）とプリフィル文脈、接尾辞、タイムスタンプで構成する。
     *
     * @param  string|null  $ledgerDefineName  台帳定義のタイトル。null なら文脈名のみで構成する。
     * @return string 下線区切り base 名、接尾辞、Ymd_His タイムスタンプ、svg 拡張子で構成するファイル名。
     */
    public function forPrefill(?string $ledgerDefineName = null): string
    {
        $timestamp = now()->format('Ymd_His');
        $baseName = $this->buildBaseName([
            $ledgerDefineName,
            $this->translate('ledger.qr_share.filename.contexts.prefill'),
        ], fallback: $this->translate('ledger.qr_share.filename.contexts.prefill'));

        return "{$baseName}{$this->translate('ledger.qr_share.filename.suffix')}_{$timestamp}.svg";
    }

    /**
     * URL から文脈名と画面種別ラベルの組を返す。
     *
     * ルート名が ledger.show、ledger.edit なら台帳名、
     * ledger.create、ledgersByDefineId、ledger.import.show なら台帳定義名、
     * ledgersByFolderId ならフォルダ名を文脈名として解決する。
     *
     * @param  string|null  $url  ルート照合対象の URL。
     * @return array{0: string, 1: string} 0 番が文脈名、1 番が画面種別ラベル。
     */
    protected function resolvePageShareContext(?string $url): array
    {
        $route = $this->matchRouteFromUrl($url);
        $routeName = $route?->getName() ?? '';
        $ledgerListLabel = $this->translate('ledger.qr_share.filename.screen_types.ledger_list');

        $screenLabel = match ($routeName) {
            'ledger.index', 'ledgersByFolderId', 'ledgersByDefineId', 'ledgerV2.index', 'ledgerV2.byFolder', 'ledgerV2.byDefine' => $ledgerListLabel,
            'ledger.show' => $this->translate('ledger.qr_share.filename.screen_types.ledger_detail'),
            'ledger.edit' => $this->translate('ledger.qr_share.filename.screen_types.ledger_edit'),
            'ledger.create' => $this->translate('ledger.qr_share.filename.screen_types.ledger_create'),
            'ledger.import.show' => $this->translate('ledger.qr_share.filename.screen_types.ledger_import'),
            default => $this->translate('ledger.qr_share.filename.screen_types.page_share'),
        };

        $contextName = match ($routeName) {
            'ledger.show', 'ledger.edit' => $this->resolveLedgerName($route),
            'ledger.create', 'ledgersByDefineId', 'ledgerV2.byDefine', 'ledger.import.show' => $this->resolveLedgerDefineName($route),
            'ledgersByFolderId', 'ledgerV2.byFolder' => $this->resolveFolderName($route),
            default => '',
        };

        return [$contextName, $screenLabel];
    }

    /**
     * URL をルーターで照合し、一致したルートを返す。
     *
     * URL が空、または照合に失敗したら null を返す。
     *
     * @param  string|null  $url  照合対象の URL。
     * @return Route|null 照合に成功したルート。
     */
    protected function matchRouteFromUrl(?string $url): ?Route
    {
        if (! is_string($url) || trim($url) === '') {
            return null;
        }

        try {
            return app('router')->getRoutes()->match(Request::create($url, 'GET'));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * ルートパラメータから台帳の定義タイトルを返す。
     *
     * パラメータが Ledger モデルならその define->title、
     * 数値なら withoutTenancy で検索して define->title を返す。
     *
     * @param  Route  $route  台帳パラメータを含むルート。
     * @return string 台帳の定義タイトル。見つからなければ空文字。
     */
    protected function resolveLedgerName(Route $route): string
    {
        $ledger = $route->parameter('ledgerId') ?? $route->parameter('ledger');

        if ($ledger instanceof Ledger) {
            return $ledger->define?->title ?? '';
        }

        if (is_numeric($ledger)) {
            return Ledger::withoutTenancy()->with('define')->find($ledger)?->define?->title ?? '';
        }

        return '';
    }

    /**
     * ルートパラメータから台帳定義のタイトルを返す。
     *
     * パラメータが LedgerDefine モデルならその title、
     * 数値なら withoutTenancy で検索して title を返す。
     *
     * @param  Route  $route  台帳定義パラメータを含むルート。
     * @return string 台帳定義のタイトル。見つからなければ空文字。
     */
    protected function resolveLedgerDefineName(Route $route): string
    {
        $ledgerDefine = $route->parameter('ledgerDefineId') ?? $route->parameter('defineId');

        if ($ledgerDefine instanceof LedgerDefine) {
            return $ledgerDefine->title ?? '';
        }

        if (is_numeric($ledgerDefine)) {
            return LedgerDefine::withoutTenancy()->find($ledgerDefine)?->title ?? '';
        }

        return '';
    }

    /**
     * ルートパラメータからフォルダのタイトルを返す。
     *
     * パラメータが Folder モデルならその title、
     * 数値なら withoutTenancy で検索して title を返す。
     *
     * @param  Route  $route  フォルダパラメータを含むルート。
     * @return string フォルダのタイトル。見つからなければ空文字。
     */
    protected function resolveFolderName(Route $route): string
    {
        $folder = $route->parameter('folderId') ?? $route->parameter('folder');

        if ($folder instanceof Folder) {
            return $folder->title ?? '';
        }

        if (is_numeric($folder)) {
            return Folder::withoutTenancy()->find($folder)?->title ?? '';
        }

        return '';
    }

    /**
     * セグメント列を正規化して下線で結合する。
     *
     * 空セグメントを除いた後、1 個以上あれば下線で結合し、
     * なければフォールバック文字列を返す。
     *
     * @param  array<int, string|null>  $segments  結合するセグメント（文脈名、画面種別ラベル等）。
     * @param  string  $fallback  有効なセグメントがないときの名前。
     * @return string 下線区切り base 名またはフォールバック。
     */
    protected function buildBaseName(array $segments, string $fallback): string
    {
        $normalizedSegments = array_values(array_filter(array_map(
            fn (?string $segment) => $this->sanitizeSegment($segment),
            $segments
        )));

        return $normalizedSegments !== [] ? implode('_', $normalizedSegments) : $fallback;
    }

    /**
     * ファイル名セグメントを安全な形にする。
     *
     * HTML タグを除去し、制御文字を削除、パス区切り記号をアンダースコアに置き換える。
     * 連続空白を 1 つのアンダースコアに圧縮、先頭と末尾のアンダースコアと空白を除去する。
     *
     * @param  string|null  $value  正規化するセグメント。
     * @return string 最大 80 文字の安全なセグメント。
     */
    protected function sanitizeSegment(?string $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        $sanitized = trim(strip_tags($value));
        $sanitized = preg_replace('/[[:cntrl:]]+/u', '', $sanitized) ?? '';
        $sanitized = preg_replace('/[\\/:*?"<>|]+/u', '_', $sanitized) ?? '';
        $sanitized = preg_replace('/\s+/u', '_', $sanitized) ?? '';
        $sanitized = preg_replace('/_+/u', '_', $sanitized) ?? '';
        $sanitized = trim($sanitized, "_. \t\n\r\0\x0B");

        return mb_substr($sanitized, 0, 80);
    }

    /**
     * 翻訳キーを日本語の翻訳テキストに変換する。
     *
     * @param  string  $key  翻訳キー（ledger.qr_share.filename 配下）。
     * @return string 翻訳されたテキスト。
     */
    protected function translate(string $key): string
    {
        return Lang::get($key);
    }
}
