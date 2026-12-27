<?php

namespace App\Livewire\Traits;

use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Services\ChangeContactService;
use App\Services\Ledger\LedgerListRecords;
use App\Services\Ledger\RelatedLedgerService;
use Livewire\Attributes\Locked;

/**
 * 関連レコードの画面（詳細のタブと右のパネル）が共有する、探し方の状態と、読めない側の出し方（#676 U4）。
 *
 * - 切替（識別番号と名前、語、意味、並び）の状態。
 * - 回数の枠の状態。開くとき（`startRelatedDisclosure()`）に 1 回だけ使い、件数の読み込みは同じ枠を引き継ぐ。
 * - 読めない側（識別の行と件数）は、利用者がその記録のテナントに所属しているときだけ呼ぶ。
 * - 読めない記録の ID とリンクは、HTML にも Livewire の状態にも出さない。出すのは、描画のたびに覚えた結果から切り出した行だけ。
 *
 * 使う側は {@see self::relatedSourceLedger()} を実装する。
 */
trait DiscoversRelatedRecords
{
    /** 語の一致のトグル。 */
    public bool $showWords = true;

    /** 読める関連レコードの並び（relevance か recent）。知らない値は relevance として扱う。 */
    public string $order = RelatedLedgerService::ORDER_RELEVANCE;

    /** 「語 1 つだけで当たったレコード」をたたんだ欄から開いたか。開くまで描かない。 */
    public bool $showWeak = false;

    /** 読めない台帳の識別の行のページ（1 始まり）。範囲は描くときに丸める。 */
    public int $identityPage = 1;

    /** 回数の枠をこの表示ですでに 1 回使ったか。サーバだけが決める。 */
    #[Locked]
    public bool $quotaPaid = false;

    /** 回数の枠で拒まれたか。サーバだけが決める。 */
    #[Locked]
    public bool $quotaDenied = false;

    /** 読めない台帳ごとの件数を、この表示で 1 回数えたか。サーバだけが決める。 */
    #[Locked]
    public bool $countsLoaded = false;

    /** 開いている記録。読めることを確かめて返す。 */
    abstract protected function relatedSourceLedger(): Ledger;

    public function identityPrev(): void
    {
        $this->identityPage = max(1, $this->identityPage - 1);
    }

    public function identityNext(): void
    {
        $this->identityPage++;
    }

    public function toggleWeak(): void
    {
        $this->showWeak = ! $this->showWeak;
    }

    public function updatedOrder(): void
    {
        if (! in_array($this->order, [RelatedLedgerService::ORDER_RELEVANCE, RelatedLedgerService::ORDER_RECENT], true)) {
            $this->order = RelatedLedgerService::ORDER_RELEVANCE;
        }
        $this->afterRelatedSwitch();
    }

    public function updatedShowWords(): void
    {
        $this->afterRelatedSwitch();
    }

    /** 切替を変えたときの後始末。使う側が必要なら上書きする（ページを 1 へ戻すなど）。 */
    protected function afterRelatedSwitch(): void {}

    /** 回数の枠の状態を、サービスへ渡す入れ物にする。 */
    protected function relatedQuota(): \ArrayObject
    {
        return new \ArrayObject(['paid' => $this->quotaPaid, 'denied' => $this->quotaDenied]);
    }

    protected function storeRelatedQuota(\ArrayObject $quota): void
    {
        $this->quotaPaid = (bool) ($quota['paid'] ?? false);
        $this->quotaDenied = (bool) ($quota['denied'] ?? false);
    }

    /**
     * 利用者が、開いた記録のテナントに所属しているか。所属していなければ、読めない側は呼ばない（計画 10.1）。
     * 読めない側のサービスは、読めるフォルダーが無いと全部を読めないものとして扱うので、所属外のスペースでは行が出てしまう。
     */
    protected function belongsToRecordTenant(Ledger $ledger): bool
    {
        $user = auth()->user();

        return $user !== null && app(RelatedLedgerService::class)->belongsToSourceTenant($ledger, $user);
    }

    /**
     * 開くとき（mount、パネルを開くとき）に 1 回だけ呼ぶ。識別の行を数えて覚え、回数の枠を 1 回使う。
     * 件数の読み込みは、ここで残した枠の状態を引き継ぐので、同じ表示で 2 回は使わない。
     */
    protected function startRelatedDisclosure(Ledger $ledger): void
    {
        $this->quotaPaid = false;
        $this->quotaDenied = false;
        $this->countsLoaded = false;
        $this->identityPage = 1;
        $user = auth()->user();
        if (! $user || ! $this->belongsToRecordTenant($ledger)) {
            return;
        }
        $quota = $this->relatedQuota();
        app(RelatedLedgerService::class)->discloseRelatedIdentities($ledger, $user, 'web', 0, null, false, false, $quota);
        $this->storeRelatedQuota($quota);
    }

    /**
     * 読めない台帳ごとの件数を、遅れて 1 回だけ数える（`wire:init`）。描き直しでは呼ばれず、覚えた結果だけを読む。
     * 2 回呼んでも 2 回目は数えない。
     */
    public function loadUnreadableCounts(): void
    {
        if ($this->countsLoaded) {
            return;
        }
        $ledger = $this->relatedSourceLedger();
        $this->countsLoaded = true;
        $user = auth()->user();
        if (! $user || ! $this->belongsToRecordTenant($ledger)) {
            return;
        }
        $quota = $this->relatedQuota();
        app(RelatedLedgerService::class)->countUnreadableByDefine($ledger, $user, 'web', $quota);
        $this->storeRelatedQuota($quota);
    }

    /** 覚えた件数が切れたときの「もう一度読み込む」。枠を新しく使う。 */
    public function reloadUnreadableCounts(): void
    {
        $this->countsLoaded = false;
        $this->quotaPaid = false;
        $this->quotaDenied = false;
        $this->loadUnreadableCounts();
    }

    /**
     * 識別の行の 1 ページ分を、台帳ごとに分けて返す（覚えた結果だけを読む。回数を使わない）。
     * 行の番号 `i` は、問い合わせ先のシートが指す位置で、記録の ID ではない。
     *
     * @return array{groups: list<array{define: LedgerDefine, path: string, rows: list<array{i: int, identifier: string, title: string, column: string, first: string, units: array}>}>, total: int, capped: bool, offset: int, limit: int, expired: bool, limited: bool, count: int}
     */
    protected function relatedDisclosed(Ledger $ledger, bool $enabled): array
    {
        $perPage = RelatedLedgerService::identityPerPage();
        $none = ['groups' => [], 'total' => 0, 'capped' => false, 'offset' => 0, 'limit' => $perPage, 'expired' => false, 'limited' => false, 'count' => 0];
        $user = auth()->user();
        if (! $enabled || ! $user || ! $this->belongsToRecordTenant($ledger)) {
            return $none;
        }
        if ($this->quotaDenied) {
            return ['limited' => true] + $none;
        }

        $window = app(RelatedLedgerService::class)->discloseRelatedIdentities($ledger, $user, 'web', (min(10_000, max(1, $this->identityPage)) - 1) * $perPage, $perPage, cacheOnly: true);
        if ($window['expired']) {
            return ['expired' => true] + $none;
        }

        $contacts = app(ChangeContactService::class);
        $defines = LedgerDefine::query()->whereIn('id', $window['rows']->map(fn (array $r) => (int) $r['ledger']->ledger_define_id)->unique()->all())->with(['folder.ancestors'])->get()->keyBy('id');
        $paths = app(LedgerListRecords::class)->breadcrumbsPerDefine($defines);
        $groups = [];
        $i = 0;
        foreach ($window['rows'] as $row) {
            /** @var Ledger $record */
            $record = $row['ledger'];
            $define = $defines->get((int) $record->ledger_define_id);
            if (! $define) {
                continue;
            }
            $units = $contacts->units($record);
            $groups[$define->id]['define'] = $define;
            $groups[$define->id]['path'] = collect($paths[$define->id] ?? [])->pluck('title')->reject(fn ($t) => $t === '/' || $t === '')->implode(' › ');
            $groups[$define->id]['rows'][] = [
                'i' => $i++,
                'identifier' => $row['identifier'],
                'title' => $row['title'],
                'column' => $this->matchedColumnName($define, $record, $row['matched_keys']),
                'first' => $this->firstContactName($units),
                'units' => $units,
            ];
        }

        return [
            'groups' => array_values($groups), 'total' => $window['total'], 'capped' => $window['capped'],
            'offset' => $window['offset'], 'limit' => $perPage, 'expired' => false, 'limited' => false, 'count' => $i,
        ];
    }

    /**
     * 読めない台帳ごとの件数（覚えた結果だけを読む）。数える前は `pending`、覚えた結果が切れたら `expired`。
     *
     * @return array{pending: bool, expired: bool, limited: bool, rows: list<array{define: LedgerDefine, path: string, numbers_and_names: int, words: int, ask: string, units: array}>}
     */
    protected function relatedUnreadableCounts(Ledger $ledger, bool $enabled): array
    {
        $empty = ['pending' => false, 'expired' => false, 'limited' => false, 'rows' => []];
        $user = auth()->user();
        if (! $enabled || ! $user || ! $this->belongsToRecordTenant($ledger)) {
            return $empty;
        }
        if (! $this->countsLoaded) {
            return ['pending' => true] + $empty;
        }
        if ($this->quotaDenied) {
            return ['limited' => true] + $empty;
        }

        $result = app(RelatedLedgerService::class)->countUnreadableByDefine($ledger, $user, 'web', null, true);
        if ($result['expired'] ?? false) {
            return ['expired' => true] + $empty;
        }

        $contacts = app(ChangeContactService::class);
        $defines = LedgerDefine::query()->whereIn('id', collect($result['defines'])->map(fn (array $r) => (int) $r['define']->id)->all())->with(['folder.ancestors'])->get()->keyBy('id');
        $paths = app(LedgerListRecords::class)->breadcrumbsPerDefine($defines);
        $rows = [];
        foreach ($result['defines'] as $row) {
            $define = $row['define'];
            // 単位 2（台帳の枠組み）と 3（フォルダー）だけ。記録ごとの単位 1 は、1 件ずつの存在が分かるので出さない
            $units = $contacts->units($define);
            $rows[] = [
                'define' => $define,
                'path' => collect($paths[$define->id] ?? [])->pluck('title')->reject(fn ($t) => $t === '/' || $t === '')->implode(' › '),
                'numbers_and_names' => $row['numbers_and_names'],
                'words' => $row['words'],
                'ask' => $this->firstContactName($units),
                'units' => $units,
            ];
        }

        return ['rows' => $rows] + $empty;
    }

    /** 一致した列の名前。印の列のうち、値が一致した最初の列。 */
    private function matchedColumnName(LedgerDefine $define, Ledger $record, array $matchedKeys): string
    {
        $keys = array_map(fn ($k) => RelatedLedgerService::normalizeIdentifier((string) $k), $matchedKeys);
        $content = is_array($record->content) ? $record->content : [];
        foreach ($define->column_define as $column) {
            $value = $content[$column->id] ?? null;
            if ((is_string($value) || is_int($value)) && in_array(RelatedLedgerService::normalizeIdentifier((string) $value), $keys, true)) {
                return (string) $column->name;
            }
        }

        return '';
    }

    /** 最初に聞く人。小さい単位から順にたどり、最初に人がいる単位の最初の人。 */
    private function firstContactName(array $units): string
    {
        foreach ($units as $unit) {
            $person = ($unit['creator'] ?? null) ?? ($unit['modifier'] ?? null) ?? (($unit['holders'] ?? null)?->first()?->user);
            if ($person) {
                return ChangeContactService::displayName($person);
            }
        }

        return '';
    }
}
