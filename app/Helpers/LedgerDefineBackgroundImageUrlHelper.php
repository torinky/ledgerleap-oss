<?php

namespace App\Helpers;

class LedgerDefineBackgroundImageUrlHelper
{
    public static function downloadUrl(
        int $ledgerDefineId,
        int $columnId,
        ?string $tenantId = null,
        bool $thumbnail = false,
        ?int $page = null,
    ): string {
        $tenantId = $tenantId ?? (string) (tenant()?->id ?? '');

        if (! $tenantId) {
            return '';
        }

        $parameters = [
            'tenant' => $tenantId,
            'ledgerDefineId' => $ledgerDefineId,
            'columnId' => $columnId,
        ];

        if ($thumbnail) {
            $parameters['thumbnail'] = true;
        }

        if ($page !== null) {
            $parameters['page'] = $page;
        }

        return route('ledgerDefine.background-image', $parameters);
    }

    public static function thumbnailUrl(int $ledgerDefineId, int $columnId, ?string $tenantId = null): string
    {
        return self::downloadUrl($ledgerDefineId, $columnId, $tenantId, true);
    }

    /**
     * PDF の参考資料の 1 ページ分の画像の URL（$page は 1 始まり）。
     */
    public static function pageUrl(int $ledgerDefineId, int $columnId, int $page, ?string $tenantId = null): string
    {
        return self::downloadUrl($ledgerDefineId, $columnId, $tenantId, false, $page);
    }

    /**
     * PDF の参考資料の全ページ分の画像の URL。
     *
     * @return array<int, string>
     */
    public static function pageUrls(int $ledgerDefineId, int $columnId, int $pages, ?string $tenantId = null): array
    {
        return array_map(
            fn (int $page) => self::pageUrl($ledgerDefineId, $columnId, $page, $tenantId),
            $pages > 0 ? range(1, $pages) : [],
        );
    }
}
