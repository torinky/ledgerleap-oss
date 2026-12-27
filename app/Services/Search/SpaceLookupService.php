<?php

namespace App\Services\Search;

use App\Models\Ledger;
use App\Models\User;
use App\Services\Ledger\LedgerShareUrlService;
use App\Services\TenantAccessService;
use App\Services\UserService;

/**
 * 識別番号などの値を、所属するスペースの、読める台帳から完全一致で探す（`/l/{値}`、`/ledgers/lookup/{値}`、#653、#669）。
 *
 * 旧は `Tenant::all()` を全部回し、所属も読む権限も見ずに台帳名とリンクを返していた（#653）。
 * ここは、所属するスペース（`TenantAccessService`）だけを回り、view_ledgers とフォルダーの閲覧権限がある範囲（`UserService::readableFolderIdsForLedgers`）の
 * 台帳の記録だけを返す。読めない範囲（所属するスペースの読めない台帳と、所属していないスペース）は、
 * ここで黙って落とさず、件数と問い合わせ先を {@see OutsideSpaceHitService} が受け持つ。
 */
class SpaceLookupService
{
    public function __construct(
        private readonly TenantAccessService $tenantAccess,
        private readonly UserService $users,
    ) {}

    /**
     * @return list<array{tenant_id: string, tenant_name: string, ledger_id: int, ledger_title: string, identifier: string, url: string}>
     */
    public function exactMatches(User $user, string $query): array
    {
        $rows = [];

        foreach ($this->tenantAccess->getAccessibleTenants($user) as $tenant) {
            array_push($rows, ...$tenant->run(function () use ($user, $query, $tenant): array {
                $readable = array_map('intval', $this->users->readableFolderIdsForLedgers($user));
                if ($readable === []) {
                    return [];
                }

                $found = [];
                $ledgers = Ledger::query()->search($query)
                    ->whereHas('define', fn ($q) => $q->whereIn('folder_id', $readable))
                    ->with('define:id,title,folder_id')
                    ->get();

                foreach ($ledgers as $ledger) {
                    $values = is_array($ledger->content) ? array_values($ledger->content) : [];
                    // 全文検索で当たった記録のうち、値が検索語と完全に同じものだけ
                    if (! $ledger->define || ! in_array($query, $values, true)) {
                        continue;
                    }

                    $found[] = [
                        'tenant_id' => (string) $tenant->id,
                        'tenant_name' => (string) ($tenant->name ?? $tenant->id),
                        'ledger_id' => (int) $ledger->id,
                        'ledger_title' => (string) $ledger->define->title,
                        'identifier' => $query,
                        'url' => app(LedgerShareUrlService::class)->buildAbsoluteRouteUrl(
                            'ledger.show',
                            ['tenant' => $tenant->id, 'ledgerId' => $ledger->id],
                            ['highlight' => $query]
                        ),
                    ];
                }

                return $found;
            }));
        }

        return $rows;
    }
}
