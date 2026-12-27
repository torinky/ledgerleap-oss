<?php

namespace App\Livewire\Ledger\V2;

use App\Livewire\Ledger\RelatedLedgers as LegacyRelatedLedgers;
use App\Livewire\Traits\DiscoversRelatedRecords;
use App\Livewire\Traits\HandlesFileInspectorSelection;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Services\Ledger\LedgerImportActivityService;
use App\Services\Ledger\LedgerListRecords;
use App\Services\Ledger\RecordDisplayName;
use App\Services\Ledger\RelatedEvidence;
use App\Services\Ledger\RelatedLedgerService;
use App\Services\TenantAccessService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Lazy;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/**
 * 関連レコード v2（G4 S2 #668、探し方の見直し #676 U4。モック `内部の設計メモ`）。
 *
 * 関連の判定は `RelatedLedgerService::discover()`（手がかり、読める記録、語 1 つだけの記録）に任せる。
 * 読めない側は `discloseRelatedIdentities()`（識別番号や名前が一致した記録）と `countUnreadableByDefine()`（台帳ごとの件数）。
 * 読めない側の呼び方（所属の確認、回数の枠、件数の覚え）は {@see DiscoversRelatedRecords}。
 * - 開く前に、その記録を読めるかを確かめる。読めない記録の関連は出さない。
 * - 台帳ごとのグループは台帳リストの部品（x-ledger-v2.define-section、行とカード）をそのまま使う（案 R5、2026-12-06）。
 *   列は詳細画面の表示レベルに従う（一覧の「列の表示」の個別設定は使わない）。
 * - ページ送りは「前へ」「次へ」と範囲の文字。Livewire の往復でページが進む（CM-R18）。
 */
#[Lazy]
class RelatedLedgers extends LegacyRelatedLedgers
{
    use DiscoversRelatedRecords;
    use HandlesFileInspectorSelection;

    /** 内容が似ている群に、はじめに出す件数。関係の無いものも混ざるので、先に並ぶ番号と名前の群を押し下げない。 */
    private const SIMILAR_FIRST = 3;

    private const SIMILAR_STEP = 20;

    /** 内容が似ている群に出す件数。 */
    #[Locked]
    public int $similarShown = self::SIMILAR_FIRST;

    /** 遅延読み込みの待ちは、タブ側の骨組み（x-v2.related-skeleton）と同じ。2 種類の骨組みが続けて出ないようにする。 */
    public function placeholder()
    {
        return view('livewire.ledger.v2.related-placeholder');
    }

    /** 添付を選んでも関連の一覧は描き直さない。行の強調は画面側（ledger-list-v2.js）が付け替える。 */
    protected function rendersOnInspectorSelection(): bool
    {
        return false;
    }

    /** 保存（シート、別タブ）と承認の結果を、行へ映す。描き直すだけで、判定は render が改めて行う。 */
    #[On('ledgerStored')]
    #[On('workflowUpdated')]
    public function refreshRows(): void {}

    public function mount(int $ledgerId, bool $levelControl = false): void
    {
        parent::mount($ledgerId, $levelControl);
        $ledger = $this->authorizeLedger();
        $this->ensureTenancyFor($ledger);
        $this->startRelatedDisclosure($ledger);
    }

    protected function relatedSourceLedger(): Ledger
    {
        $ledger = $this->authorizeLedger();
        $this->ensureTenancyFor($ledger);

        return $ledger;
    }

    /** 切替を変えたら、読める側の 1 ページ目へ戻す。読めない側は呼び直さず、隠すだけ。 */
    protected function afterRelatedSwitch(): void
    {
        $this->resetPage('related_page');
        $this->similarShown = self::SIMILAR_FIRST;
    }

    public function moreSimilar(): void
    {
        $this->similarShown += self::SIMILAR_STEP;
    }

    /**
     * 遅延読み込みの部品は /livewire/update で組まれ、ルートに {tenant} が無いので、テナントが決まっていないことがある。
     * 読める側の検索は TenantScope が唯一の境界なので、決まっていなければ、開いた記録のテナントで決める（記録は ledgerView で確かめ済み）。
     */
    private function ensureTenancyFor(Ledger $ledger): void
    {
        if (tenancy()->initialized || ! $ledger->tenant_id) {
            return;
        }
        // 記録のテナントへ決める前に、利用者がそのテナントに所属することを確かめる（所属しなければ決めない）
        $user = auth()->user();
        if (! $user || ! app(TenantAccessService::class)->getAccessibleTenants($user)->contains(fn ($t) => (string) $t->id === (string) $ledger->tenant_id)) {
            return;
        }
        if ($tenant = Tenant::find($ledger->tenant_id)) {
            tenancy()->initialize($tenant);
        }
    }

    /** 開くときと、描くたびに、記録を読めるかを確かめる。更新の往復でも、読めない記録の関連は返さない。 */
    private function authorizeLedger(): Ledger
    {
        $ledger = Ledger::query()->with('define')->find($this->ledgerId);
        if (! $ledger || ! $ledger->define || ! Gate::allows('ledgerView', $ledger->define)) {
            throw new AuthorizationException;
        }

        return $ledger;
    }

    /** Livewire の往復でも進むよう、ページは部品の状態から読む。 */
    public function buildPaginator(array $filtered): LengthAwarePaginator
    {
        $total = count($filtered);
        $lastPage = max(1, (int) ceil($total / $this->perPage));
        $currentPage = min(max(1, (int) $this->getPage('related_page')), $lastPage);

        return new LengthAwarePaginator(
            items: array_slice($filtered, ($currentPage - 1) * $this->perPage, $this->perPage),
            total: $total,
            perPage: $this->perPage,
            currentPage: $currentPage,
            options: ['path' => request()->url(), 'pageName' => 'related_page'],
        );
    }

    public function render()
    {
        $user = auth()->user();
        $ledger = $this->relatedSourceLedger();

        $discovery = app(RelatedLedgerService::class)->discover($ledger, $user, $this->showIdentifier, $this->showWords, $this->showSemantic, $this->order);
        $clues = $discovery['clues'];
        $ragUsable = $this->showSemantic ? (bool) $discovery['rag_available'] : (bool) config('rag.enabled', false);

        // 関係の種類で分ける。番号と名前の群はページで送り、内容が似ている群は件数を増やして見る
        $groups = RelatedEvidence::split($discovery['items']);
        $paginator = $this->buildPaginator([...$groups[RelatedEvidence::NUMBER], ...$groups[RelatedEvidence::NAME]]);
        $page = RelatedEvidence::split($paginator->items());
        $similar = array_slice($groups[RelatedEvidence::SIMILAR], 0, $this->similarShown);
        $weakItems = $this->showWeak ? $discovery['weak'] : [];

        $defineIds = collect($paginator->items())->merge($similar)->merge($weakItems)->map(fn (array $i) => (int) $i['ledger']->ledger_define_id)->unique()->values()->all();
        $defines = LedgerDefine::whereIn('id', $defineIds)->with(['folder.ancestors', 'tags'])->get()->keyBy('id');
        $activeImportRuns = app(LedgerImportActivityService::class)->activeRunsFor($defineIds);

        // 台帳ごとのグループの件数は、ページ内でなく群の全体の数。
        $defineTotals = collect([...$groups, 'weak' => $discovery['weak']])
            ->map(fn (array $items) => collect($items)->countBy(fn (array $i) => (int) $i['ledger']->ledger_define_id)->all())
            ->all();
        $sections = collect([...$page, RelatedEvidence::SIMILAR => $similar, 'weak' => $weakItems])
            ->map(fn (array $items) => $this->groupByDefine($items))
            ->all();

        // 列と場所は台帳リストと同じ部品で求める（表示レベルで絞った列、フォルダーの経路）。
        $listRecords = app(LedgerListRecords::class);
        $columnsPerDefine = $listRecords->visibleColumns($defines, (int) $this->displayLevel)->map(fn ($columns) => $columns->values());
        $breadcrumbsPerDefine = $listRecords->breadcrumbsPerDefine($defines);
        $perms = $defines->map(fn (LedgerDefine $d) => [
            'canUpdate' => $user?->can('ledgerUpdate', $d) ?? false,
            'canView' => $user?->can('ledgerView', $d) ?? false,
            'canCreate' => $user?->can('ledgerCreate', $d) ?? false,
        ]);

        $currentTenantId = $this->tenantId ?? tenant()?->id ?? $ledger->tenant_id;
        $this->dispatch('relatedCountUpdated', count: $discovery['counts']['items']);

        // 読めない側。トグル「識別番号と名前の一致」が切れていれば識別の行を隠し、件数は「語の一致」も切れていれば隠す（呼び直さない）。
        $disclosed = $this->relatedDisclosed($ledger, $this->showIdentifier);
        $unreadable = $this->relatedUnreadableCounts($ledger, $this->showIdentifier || $this->showWords);

        return view('livewire.ledger.v2.related-ledgers', [
            'discovery' => $discovery,
            'clues' => $clues,
            // 旧の部品の公開プロパティ ragAvailable と名前が重なると、そちらが勝つので別の名前にする
            'ragUsable' => $ragUsable,
            'sourceName' => app(RecordDisplayName::class)->describe($ledger, collect($ledger->define->column_define)->sortBy('order'), (string) $ledger->define->title),
            'summary' => RelatedEvidence::summarize($clues, $groups),
            'similarShownCount' => count($similar),
            'similarRest' => count($groups[RelatedEvidence::SIMILAR]) - count($similar),
            'sections' => $sections,
            'defineTotals' => $defineTotals,
            'defines' => $defines,
            'activeImportRuns' => $activeImportRuns,
            'filteredColumnDefinesPerDefine' => $columnsPerDefine,
            'breadcrumbsPerDefine' => $breadcrumbsPerDefine,
            'permissionsPerDefine' => $perms,
            'paginator' => $paginator,
            'currentTenantId' => $currentTenantId,
            'disclosed' => $disclosed,
            'unreadable' => $unreadable,
            // 所属していないテナントでは、読めない側を探していない。「見つかりませんでした」とも言わない
            'searchedUnreadable' => $this->belongsToRecordTenant($ledger),
        ]);
    }
}
