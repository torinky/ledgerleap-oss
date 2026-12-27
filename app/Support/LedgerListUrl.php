<?php

namespace App\Support;

/**
 * 台帳リストの行き先を、フラグ ledger_v2 で新旧に振り分ける（#576 X12）。
 *
 * 台帳定義とフォルダの新しい画面（定義の編集、作成、フォルダのシート）から「一覧へ戻る」リンクが、
 * 旧の一覧（ledgersByDefineId、ledgersByFolderId）へ落ちないようにする。旧の一覧は X14 で消える。
 */
final class LedgerListUrl
{
    /**
     * 台帳リストの入口。
     *
     * @param  array<string, scalar>  $query  URL の末尾に付けるクエリ（例: 今いるフォルダーの cf）
     */
    public static function index(?string $tenantId = null, array $query = []): string
    {
        $tenantId ??= (string) tenant()->getTenantKey();

        return route(config('ledgerleap.features.ledger_v2') ? 'ledgerV2.index' : 'ledger.index', ['tenant' => $tenantId] + $query);
    }

    public static function byFolder(int|string $folderId, ?string $tenantId = null): string
    {
        $tenantId ??= (string) tenant()->getTenantKey();

        return config('ledgerleap.features.ledger_v2')
            ? route('ledgerV2.byFolder', ['tenant' => $tenantId, 'folderId' => $folderId])
            : route('ledgersByFolderId', ['tenant' => $tenantId, 'folderId' => $folderId]);
    }

    /**
     * @param  array<string, scalar>  $query  URL の末尾に付けるクエリ（例: 取り込みの結果を開く openImportRun）
     */
    public static function byDefine(int|string $defineId, ?string $tenantId = null, array $query = []): string
    {
        $tenantId ??= (string) tenant()->getTenantKey();

        return config('ledgerleap.features.ledger_v2')
            ? route('ledgerV2.byDefine', ['tenant' => $tenantId, 'defineId' => $defineId] + $query)
            : route('ledgersByDefineId', ['tenant' => $tenantId, 'defineId' => $defineId] + $query);
    }

    /** 台帳定義の管理の入口（メインメニューの「台帳定義」、Filament のカード）。v2 では新しい一覧が入口になる。 */
    public static function defineEntry(?string $tenantId = null): string
    {
        $tenantId ??= (string) tenant()->getTenantKey();

        return config('ledgerleap.features.ledger_v2')
            ? route('ledgerV2.index', ['tenant' => $tenantId])
            : route('ledgerDefine.index', ['tenant' => $tenantId]);
    }
}
