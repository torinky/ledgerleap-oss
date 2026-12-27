<?php

namespace App\Livewire\Portal\V2;

use App\Enums\FolderPermissionType;
use App\Livewire\BaseLivewireComponent;
use App\Livewire\Traits\InitializesTenantContext;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Services\Search\SearchScopeCandidateService;
use App\Support\Folder\FolderBranchIndexBuilder;
use App\Support\Folder\FolderPermissionLevel;
use App\Support\LedgerListUrl;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Lazy;
use Livewire\Attributes\Locked;

/**
 * ポータル（v2）の「フォルダーから探す」。絞り込みと、全フォルダーの表。
 *
 * 1 行は、フォルダーの名前（段は字下げ）、直下のレコードの件数、最終更新、自分の権限。
 * 読めないフォルダーも名前と件数を出す（件数はメタデータの層、ADD-19）。最終更新は中身の動きなので出さない。
 * 管理できるフォルダーの権限の欄は、アクセスと権限のダイアログ（AccessDialog）を開く。
 */
#[Lazy]
class FolderSearch extends BaseLivewireComponent
{
    use InitializesTenantContext;

    /** @var list<array{id: int, name: string, depth: int, parent: ?int, branch: bool, records: int, last: string, permission: ?string, url: string}> */
    #[Locked]
    public array $rows = [];

    /** @var array{terms: array<int, mixed>, parents: array<int, ?int>} */
    #[Locked]
    public array $folderFilterIndex = ['terms' => [], 'parents' => []];

    public function mount(SearchScopeCandidateService $candidateService): void
    {
        $user = Auth::user();
        // 全フォルダーを 1 回で読み、木に組む。階層を決め打ちで先読みすると、深いフォルダーが 1 件ずつ読まれる（#647）。
        $folders = Folder::query()->with('ledgerDefines')->defaultOrder()->get();
        $defines = $folders->flatMap(fn (Folder $folder) => $folder->ledgerDefines);

        // レコードの件数と最終更新は、ledgers を数えるので重い（記録 60 万件で 1 回 3 秒、#647）。
        // 表と絞り込みの索引で同じ数を使い、台帳ごとに 1 回だけ数える。
        $stats = Ledger::query()
            ->fromIndex(Ledger::INDEX_DEFINE_UPDATED)
            ->whereIn('ledger_define_id', $defines->pluck('id'))
            ->groupBy('ledger_define_id')
            ->selectRaw('ledger_define_id, COUNT(*) AS records, MAX(updated_at) AS last_at')
            ->toBase()
            ->get()
            ->keyBy('ledger_define_id');

        $roots = $folders->toTree();
        $this->folderFilterIndex = FolderBranchIndexBuilder::build(
            $roots,
            $candidateService->displayableScopeIndexByFolder($user, $defines
                ->mapWithKeys(fn (LedgerDefine $define) => [(int) $define->id => (int) ($stats->get($define->id)->records ?? 0)])
                ->all()),
        );

        // 木の根（題は「/」）は出さず、子から始める（G3-a R6 の D11）。
        $top = $roots->count() === 1 && $roots->first()->isRoot() ? $roots->first()->children : $roots;
        $this->addRows($top, null, 0, $stats, FolderPermissionLevel::highestFor($user));
    }

    /**
     * @param  iterable<int, Folder>  $folders
     * @param  Collection<int|string, \stdClass>  $stats
     * @param  array<int, FolderPermissionType>  $levels
     */
    private function addRows(iterable $folders, ?int $parent, int $depth, Collection $stats, array $levels): void
    {
        foreach ($folders as $folder) {
            $own = $folder->ledgerDefines->toBase()->map(fn (LedgerDefine $define) => $stats->get($define->id))->filter();
            $permission = $levels[(int) $folder->id] ?? null;
            $last = $permission ? $own->max('last_at') : null;
            $this->rows[] = [
                'id' => (int) $folder->id,
                'name' => (string) $folder->title,
                'depth' => $depth,
                'parent' => $parent,
                'branch' => $folder->children->isNotEmpty(),
                'records' => (int) $own->sum('records'),
                'last' => $last ? Carbon::parse($last)->format('Y-m-d H:i') : '',
                'permission' => $permission?->value,
                'url' => LedgerListUrl::byFolder($folder->id),
            ];
            $this->addRows($folder->children, (int) $folder->id, $depth + 1, $stats, $levels);
        }
    }

    public function placeholder()
    {
        return view('livewire.portal.v2.partials.skeleton', [
            'title' => __('ledger.portal_v2.folders.title'),
            'lines' => 5,
        ]);
    }

    public function render()
    {
        return view('livewire.portal.v2.folder-search');
    }
}
