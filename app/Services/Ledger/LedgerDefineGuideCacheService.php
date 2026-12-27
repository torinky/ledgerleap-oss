<?php

namespace App\Services\Ledger;

use App\Models\LedgerDefine;
use App\Services\AutoLinkService;
use Illuminate\Support\Facades\Cache;
use Spatie\LaravelMarkdown\MarkdownRenderer;

/**
 * 台帳定義の説明文（list_description）を Markdown + 自動リンク変換した HTML をキャッシュする。
 *
 * IMP-01b 対策2: RecordsTable の update リクエストのたびに同じ台帳定義の説明文が
 * 再変換・再送されていた（フォルダ切替、ソート、フィルタなど台帳行データが変わる
 * 操作のたびに定義単位の静的コンテンツも巻き込まれて再描画される）。
 * 説明文の変換結果はテナントと台帳定義（と locale）にのみ依存し、検索条件・
 * ソート順・閲覧ユーザーの権限には依存しないため、フラグメントキャッシュの対象にできる。
 *
 * キャッシュキーに ledger_define.updated_at のタイムスタンプを含めることで、
 * 定義が更新されればキーが自然に変わる設計。ただし変換結果には AutoLink 定義由来の
 * アンカーが焼き込まれるため、定義更新だけではキーが変わらない AutoLink 側の変更に
 * 追従できない。そこで保存先を auto_links タグに載せ、AutoLinkObserver /
 * LedgerDefineObserver の flush で変換済み HTML も同時に無効化されるようにしている。
 *
 * updated_at は秒単位の精度しか持たないため、作成直後の更新など同一秒内での
 * 変更ではタイムスタンプだけではキーが変わらない（テストで実際に検出した）。
 * これを防ぐため、バージョン要素には updated_at に加えて list_description の
 * 内容ハッシュも含める。
 *
 */
class LedgerDefineGuideCacheService
{
    public function __construct(
        private readonly MarkdownRenderer $markdownRenderer,
        private readonly AutoLinkService $autoLinkService,
    ) {}

    /**
     * 台帳定義の説明文を Markdown + 自動リンク変換した HTML を返す（キャッシュあり）。
     *
     * 台帳行データや閲覧ユーザーの権限には一切依存しない、定義単位の静的コンテンツのみを扱う。
     */
    public function renderDescriptionHtml(LedgerDefine $ledgerDefine, ?string $tenantId = null): string
    {
        if (($ledgerDefine->list_description ?? '') === '') {
            return '';
        }

        $cacheKey = $this->buildCacheKey($ledgerDefine, $tenantId);
        $ttl = config('ledgerleap.cache.ledger_define_guide_html_ttl', 3600);

        return Cache::tags(['auto_links'])->remember($cacheKey, $ttl, function () use ($ledgerDefine) {
            return $this->autoLinkService->convert(
                $this->markdownRenderer->toHtml($ledgerDefine->list_description ?? ''),
                null,
                $ledgerDefine
            );
        });
    }

    /**
     * キャッシュキーを構築する。
     *
     * tenant id + ledger_define id + バージョン（updated_at + 内容ハッシュ） + locale で一意化する。
     * クロステナントリークを防ぐため tenant id は必ず含める。
     */
    private function buildCacheKey(LedgerDefine $ledgerDefine, ?string $tenantId): string
    {
        $resolvedTenantId = $tenantId ?? tenant()?->id ?? $ledgerDefine->tenant_id ?? 'global';
        $timestamp = $ledgerDefine->updated_at?->timestamp ?? 0;
        // updated_at は秒精度のため、同一秒内の更新を確実に区別できるよう内容ハッシュを併用する。
        $contentHash = substr(md5($ledgerDefine->list_description ?? ''), 0, 12);
        $version = "{$timestamp}-{$contentHash}";
        $locale = app()->getLocale();

        return "ledger_define_guide_html:{$resolvedTenantId}:{$ledgerDefine->id}:{$version}:{$locale}";
    }
}
