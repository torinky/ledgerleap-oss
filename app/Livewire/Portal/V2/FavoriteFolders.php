<?php

namespace App\Livewire\Portal\V2;

use App\Livewire\BaseLivewireComponent;
use App\Livewire\Traits\InitializesTenantContext;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\Tenant;
use App\Services\FavoriteFolderService;
use App\Support\LedgerListUrl;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Lazy;

/**
 * ポータル（v2）の「お気に入りのフォルダー」。
 *
 * 星を付けたフォルダーごとに、最後に見てから増えた、または変わったレコードの件数と、最終更新を出す。
 * 前回の時刻は FolderViewHistory の viewed_at（FolderViewHistoryService が記録する）。比べる時刻が無い
 * フォルダーは 0 件にする（初めて見る前に、過去の更新を新着として数えない）。
 * 並びは、新着のあるフォルダーを先に、次に最終更新の新しい順。画面は先頭の 5 件を見せ、残りは押すと出す。
 */
#[Lazy]
class FavoriteFolders extends BaseLivewireComponent
{
    use InitializesTenantContext;

    /** 星の数の上限。画面の表が使える量に抑える。 */
    private const LIMIT = 200;

    /** @var array<int, array{folder_id:int, name:string, parent:?string, updates:int, last:string, url:string}> */
    public array $rows = [];

    public function mount(FavoriteFolderService $favorites): void
    {
        $user = Auth::user();
        $tenant = tenant();
        if (! $tenant instanceof Tenant) {
            return;
        }

        $folders = $favorites->listFor($user, $tenant, self::LIMIT);
        if ($folders->isEmpty()) {
            return;
        }

        $tenantId = (string) $this->resolveTenantId();
        // フォルダーごとに引くと星の数だけ問い合わせが増えるので、1 回でまとめて数える。
        $stats = Ledger::query()
            ->join('ledger_defines', 'ledger_defines.id', '=', 'ledgers.ledger_define_id')
            ->leftJoin('folder_view_histories', fn (JoinClause $join) => $join
                ->on('folder_view_histories.folder_id', '=', 'ledger_defines.folder_id')
                ->where('folder_view_histories.user_id', $user->id))
            ->whereNull('ledger_defines.deleted_at')
            ->whereIn('ledger_defines.folder_id', $folders->pluck('id'))
            ->groupBy('ledger_defines.folder_id')
            ->selectRaw('ledger_defines.folder_id, MAX(ledgers.updated_at) AS last_at, SUM(ledgers.updated_at > folder_view_histories.viewed_at) AS updates')
            ->toBase()
            ->get()
            ->keyBy('folder_id');

        $this->rows = $folders->map(function (Folder $folder) use ($stats, $tenantId): array {
            $last = $stats->get($folder->id)?->last_at;

            return [
                'folder_id' => (int) $folder->id,
                'name' => (string) $folder->name,
                // 木の根（題は「/」）は親として出さない（G3-a R6 の D11）。
                'parent' => $folder->parent && ! $folder->parent->isRoot() ? $folder->parent->name : null,
                'updates' => (int) ($stats->get($folder->id)->updates ?? 0),
                'last' => $last ? Carbon::parse($last)->format('Y-m-d H:i') : '',
                'url' => LedgerListUrl::byFolder($folder->id, $tenantId),
            ];
        })->sortBy([fn (array $a, array $b) => ($b['updates'] > 0) <=> ($a['updates'] > 0), ['last', 'desc']])->values()->all();
    }

    public function placeholder()
    {
        return view('livewire.portal.v2.partials.skeleton', [
            'title' => __('ledger.portal_v2.favorites.title'),
            'lines' => 3,
        ]);
    }

    public function render()
    {
        return view('livewire.portal.v2.favorite-folders');
    }
}
