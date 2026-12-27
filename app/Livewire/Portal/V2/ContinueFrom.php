<?php

namespace App\Livewire\Portal\V2;

use App\Enums\WorkflowStatus;
use App\Livewire\BaseLivewireComponent;
use App\Livewire\Portal\V2\Concerns\BuildsRecordRows;
use App\Livewire\Traits\InitializesTenantContext;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerImportRun;
use App\Models\Tenant;
use App\Repositories\WritableFolderRepository;
use App\Services\FolderViewHistoryService;
use App\Support\LedgerListUrl;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Lazy;

/**
 * ポータル（v2）の「続きから」（G3-a R6、承認済みモックの「ポータル: 続きから」）。
 *
 * 2 つのタブを持つ。最近編集は、自分が作成または最後に直した作成中の記録（差し戻しを含む）を
 * 更新の新しい順に最大 4 件（375px では 3 件）。最近見たフォルダーは FolderViewHistoryService の
 * 記録をそのまま使う。
 *
 * 取り込みで作った記録は 1 行にまとめる。判別は記録の直近の履歴の ledger_import_id で行う
 * （LedgerImportWriter が取り込みの行に書く）。記録そのものと取り込みの対応は列を足さずに済む。
 */
#[Lazy]
class ContinueFrom extends BaseLivewireComponent
{
    use BuildsRecordRows;
    use InitializesTenantContext;

    /** 表示中のタブ。work = 最近編集、recent = 最近見たフォルダー。 */
    public string $tab = 'work';

    /** @var array<int, array<string, mixed>> */
    public array $workRows = [];

    /** @var array<int, array{import_id:int, count:int, define:string, at:string, url:string}> */
    public array $importRows = [];

    /** @var array<int, array{folder_id:int, name:string, parent:?string, count:int, url:string}> */
    public array $recentFolders = [];

    /** 作業中の行の上限。狭い画面では 1 件減らす（モックの 4 件 / 3 件）。 */
    public int $workLimit = 4;

    public function mount(): void
    {
        $user = Auth::user();
        $tenant = tenant();
        $tenantId = (string) $this->resolveTenantId();
        $readable = app(WritableFolderRepository::class)->getReadableFolderIds($user);

        // 作業中の記録。取り込みで作った記録が先に並んでも手で作った記録が押し出されないよう、
        // 手作業と取り込みを別の問い合わせで数える（G3-a R6 の D13。取り込み 6,000 件で手作業の行が 0 になった）。
        $drafts = fn () => Ledger::query()
            ->where('ledgers.status', WorkflowStatus::DRAFT->value)
            ->where(fn ($query) => $query->where('ledgers.creator_id', $user->id)->orWhere('ledgers.modifier_id', $user->id))
            ->whereHas('define', fn ($query) => $query->whereIn('folder_id', $readable));

        // 先に ID だけを取り、表示する数件だけを全列で読む。ledgers は本文の列が大きく、
        // 候補を全列で読むと取り込み 6,000 件の利用者で 850 ms かかった（ID だけなら 200 ms）。
        // whereDoesntHave の相関サブクエリより結合のほうが速い。
        $workIds = $drafts()
            ->leftJoin('ledger_diffs AS portal_latest', 'portal_latest.id', '=', 'ledgers.latest_diff_id')
            ->where(fn ($query) => $query->whereNull('portal_latest.ledger_import_id')->orWhere('portal_latest.ledger_import_id', '<=', 0))
            ->latest('ledgers.updated_at')
            ->limit($this->workLimit)
            ->pluck('ledgers.id');

        $ledgers = Ledger::query()
            ->whereIn('id', $workIds)
            ->with(['define', 'latestDiff'])
            ->get()
            ->sortBy(fn (Ledger $ledger) => $workIds->search($ledger->id));

        foreach ($ledgers as $ledger) {
            $this->workRows[] = $this->recordRow($ledger, $tenantId);
        }

        // 取り込みごとに、まだ作業中の記録の数。件数は取り込みの全件を数える（先頭の数件で打ち切らない）。
        $imports = $drafts()
            ->join('ledger_diffs', 'ledger_diffs.id', '=', 'ledgers.latest_diff_id')
            ->where('ledger_diffs.ledger_import_id', '>', 0)
            ->groupBy('ledger_diffs.ledger_import_id')
            ->selectRaw('ledger_diffs.ledger_import_id AS import_id, COUNT(*) AS draft_count, MAX(ledgers.updated_at) AS last_at')
            ->orderByDesc('last_at')
            ->limit(3)
            ->toBase()
            ->get();

        if ($imports->isNotEmpty()) {
            $runs = LedgerImportRun::query()->whereIn('id', $imports->pluck('import_id'))->get()->keyBy('id');
            $titles = LedgerDefine::query()->whereIn('id', $runs->pluck('ledger_define_id'))->pluck('title', 'id');
            foreach ($imports as $import) {
                $run = $runs->get((int) $import->import_id);
                $this->importRows[] = [
                    'import_id' => (int) $import->import_id,
                    'count' => (int) $import->draft_count,
                    'define' => (string) ($titles[$run?->ledger_define_id] ?? ''),
                    'at' => $run?->finished_at?->format('Y-m-d H:i') ?? '',
                    // 取り込んだ台帳の一覧へ。作成中の記録はタスク（点検待ちと承認待ち）に出ないので、タスクのタブへ送ると何も見つからない（#646）。
                    'url' => $run?->ledger_define_id
                        ? LedgerListUrl::byDefine($run->ledger_define_id, $tenantId)
                        : LedgerListUrl::defineEntry($tenantId),
                ];
            }
        }

        if ($tenant instanceof Tenant) {
            $recent = app(FolderViewHistoryService::class)->recentFor($user, $tenant, 4);
            $counts = Folder::query()
                ->whereIn('id', $recent->pluck('id'))
                ->with(['ledgerDefines' => fn ($query) => $query->withLedgersCount()])
                ->get()
                ->keyBy('id');

            foreach ($recent as $folder) {
                $this->recentFolders[] = [
                    'folder_id' => (int) $folder->id,
                    'name' => (string) $folder->name,
                    // 木の根（題は「/」）は親として出さない（G3-a R6 の D11）。
                    'parent' => $folder->parent && ! $folder->parent->isRoot() ? $folder->parent->name : null,
                    'count' => (int) ($counts->get($folder->id)?->ledgerDefines->sum('ledgers_count') ?? 0),
                    'url' => LedgerListUrl::byFolder($folder->id, $tenantId),
                ];
            }
        }

        // 作業中が無く、最近見たフォルダーがあるときは、そちらのタブで開く（空の枠を先に見せない）。
        if ($this->workRows === [] && $this->importRows === [] && $this->recentFolders !== []) {
            $this->tab = 'recent';
        }
    }

    public function selectTab(string $tab): void
    {
        $this->tab = $tab === 'recent' ? 'recent' : 'work';
    }

    public function placeholder()
    {
        return view('livewire.portal.v2.partials.skeleton', [
            'title' => __('ledger.portal_v2.continue.title'),
            'lines' => 3,
        ]);
    }

    public function render()
    {
        return view('livewire.portal.v2.continue-from');
    }
}
