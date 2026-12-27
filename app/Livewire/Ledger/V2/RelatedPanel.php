<?php

namespace App\Livewire\Ledger\V2;

use App\Livewire\BaseLivewireComponent;
use App\Livewire\Traits\DiscoversRelatedRecords;
use App\Livewire\Traits\InitializesTenantContext;
use App\Models\Ledger;
use App\Services\Ledger\LedgerListPreferences;
use App\Services\Ledger\RecordDisplayName;
use App\Services\Ledger\RelatedEvidence;
use App\Services\Ledger\RelatedLedgerService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Stancl\Tenancy\Tenancy;

/**
 * 新一覧（#514）の関連案件のパネル（モック v15 の #relpanel）。
 *
 * 読むパネルの見出しから開き、詳細の関連タブと同じ並びで出す（#676 U4）。探し方の帯、読める関連レコード、語 1 つだけで当たったレコード、読めないレコード。
 * 関連の判定は RelatedLedgerService::discover()、読めない側は discloseRelatedIdentities() と countUnreadableByDefine()（呼び方は {@see DiscoversRelatedRecords}）。
 * この部品は、開かれた記録を閲覧できるかの確認と、見せ方だけを持つ。
 *
 * 親の V2\IndexManager とは独立した部品にしてある。親の描画（記録の全セルを組み直す数秒の往復）を起こさず、
 * 関連の検索（意味検索を含む）だけをこの部品の往復で行うため。件数は行ごとには数えない（行ごとに意味検索を回すことになる）。
 */
class RelatedPanel extends BaseLivewireComponent
{
    use DiscoversRelatedRecords;
    use InitializesTenantContext;

    /** 開いている記録。サーバだけが決める（クライアントからは書き換えられない）。 */
    #[Locked]
    public ?int $ledgerId = null;

    /** 識別番号と名前の一致のトグル。 */
    public bool $showIdentifier = true;

    /** 意味の近さのトグル。 */
    public bool $showSemantic = true;

    public function mount(Tenancy $tenancy): void
    {
        if (is_null($this->tenantId)) {
            $this->tenantId = request()->route()?->originalParameters()['tenant'] ?? null;
        }
    }

    /**
     * 記録の関連案件を開く。閲覧権限（ledgerView）の無い記録は開かない。
     */
    #[On('open-related')]
    public function open(int $ledgerId): void
    {
        $ledger = Ledger::query()->with('define')->find($ledgerId);

        if (! $ledger || ! $ledger->define || ! Auth::user()?->can('ledgerView', $ledger->define)) {
            $this->ledgerId = null;
            $this->dispatch('related-loaded');

            return;
        }

        $this->ledgerId = $ledger->id;
        $this->showIdentifier = true;
        $this->showWords = true;
        $this->showSemantic = true;
        $this->order = RelatedLedgerService::ORDER_RELEVANCE;
        $this->showWeak = false;
        // 開くときに 1 回だけ、識別の行を数えて回数の枠を使う。件数の読み込みは同じ枠を引き継ぐ
        $this->startRelatedDisclosure($ledger);
        // 画面側の待ち表示を外す合図。open-related はブラウザのイベントで、wire:loading の対象にならないため。
        $this->dispatch('related-loaded');
    }

    protected function relatedSourceLedger(): Ledger
    {
        $ledger = Ledger::query()->with('define')->find($this->ledgerId);
        if (! $ledger || ! $ledger->define || ! Auth::user()?->can('ledgerView', $ledger->define)) {
            throw new AuthorizationException;
        }

        return $ledger;
    }

    /** 閉じる。画面側が先に閉じるので、サーバは値を捨てるだけで描き直さない。 */
    public function close(): void
    {
        $this->ledgerId = null;
        $this->skipRender();
    }

    public function render()
    {
        return view('livewire.ledger.v2.related-panel', ['panel' => $this->panel()]);
    }

    /** パネルに出す読める関連レコードの数（今までと同じ。続きは詳細の関連タブで見る）。 */
    private const PANEL_LIMIT = 20;

    /**
     * @return array{ledger: Ledger, name: string, clues: list<array<string, mixed>>, groups: array<string, list<array<string, mixed>>>, summary: array<string, array<string, mixed>>, weak: array<int, array<string, mixed>>, weakTotal: int, itemsTotal: int, ragAvailable: bool, order: string, disclosed: array<string, mixed>, unreadable: array<string, mixed>}|null
     */
    private function panel(): ?array
    {
        if ($this->ledgerId === null) {
            return null;
        }

        $user = Auth::user();
        $ledger = Ledger::query()->with('define')->find($this->ledgerId);
        if (! $ledger || ! $ledger->define || ! $user?->can('ledgerView', $ledger->define)) {
            return null;
        }

        $discovery = app(RelatedLedgerService::class)->discover($ledger, $user, $this->showIdentifier, $this->showWords, $this->showSemantic, $this->order);
        $names = app(RecordDisplayName::class);

        // 呼び名と抜粋に使う列は、一覧の本文と同じ可視性に揃える（既定の表示レベル 2 以下、利用者が隠した列を除く）。
        $hiddenByDefine = app(LedgerListPreferences::class)->forUser($user)['columns'];
        $columnsFor = [];
        $present = function (array $item) use ($names, $hiddenByDefine, &$columnsFor): array {
            /** @var Ledger $related */
            $related = $item['ledger'];
            $define = $related->define;
            $columns = $columnsFor[$define->id] ??= collect($define->column_define)
                ->filter(fn ($c) => ($c->display_level ?? 3) <= 2)
                ->reject(fn ($c) => in_array((int) ($c->id ?? -1), $hiddenByDefine[$define->id]['hidden'] ?? [], true))
                ->sortBy('order')
                ->values();
            $defineTitle = (string) ($define->title ?? '');
            $name = $names->describe($related, $columns, $defineTitle);
            // 呼び名が無い記録は、同じ名前が並んで見分けがつかない。表示中の文字の値を 2 つまで添える（呼び名の有無で見分ける）。
            $snippets = $name->isUnnamed()
                ? $columns->filter(fn ($c) => in_array($c->type ?? null, ['text', 'textarea', 'memo', 'user_name'], true))
                    ->map(fn ($c) => $related->content[$c->id] ?? null)
                    ->filter(fn ($v) => is_string($v) && trim(strip_tags($v)) !== '')
                    ->map(fn ($v) => Str::limit(trim(strip_tags($v)), 40))
                    ->take(2)->values()->all()
                : [];

            return [
                'id' => $related->id,
                'ledger' => $related,
                'defineTitle' => $defineTitle,
                'name' => $name,
                'snippets' => $snippets,
                'updatedAt' => $related->updated_at?->format('Y-m-d'),
                'hits' => $item['hits'] ?? [],
            ];
        };

        // 詳細の関連タブと同じ分け方。はっきりした関係から順に、合わせて PANEL_LIMIT 件まで出す
        $groups = RelatedEvidence::split($discovery['items']);
        $shown = RelatedEvidence::split(array_slice(array_merge(...array_values($groups)), 0, self::PANEL_LIMIT));

        return [
            'ledger' => $ledger,
            'name' => $names->describe($ledger, collect($ledger->define->column_define)->sortBy('order'), (string) $ledger->define->title),
            'clues' => $discovery['clues'],
            'groups' => array_map(fn (array $items) => array_map($present, $items), $shown),
            'summary' => RelatedEvidence::summarize($discovery['clues'], $groups),
            'itemsTotal' => $discovery['counts']['items'],
            'weak' => $this->showWeak ? array_map($present, array_slice($discovery['weak'], 0, self::PANEL_LIMIT)) : [],
            'weakTotal' => $discovery['counts']['weak'],
            'ragAvailable' => $this->showSemantic ? (bool) $discovery['rag_available'] : (bool) config('rag.enabled', false),
            'order' => $discovery['order'],
            'disclosed' => $this->relatedDisclosed($ledger, $this->showIdentifier),
            'unreadable' => $this->relatedUnreadableCounts($ledger, $this->showIdentifier || $this->showWords),
            'searchedUnreadable' => $this->belongsToRecordTenant($ledger),
        ];
    }
}
