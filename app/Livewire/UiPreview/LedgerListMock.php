<?php

namespace App\Livewire\UiPreview;

use Fruitcake\LaravelDebugbar\Facades\Debugbar;
use Livewire\Component;

/**
 * 台帳リスト再設計 S1 の本番 Blade 試作（決定 8: Livewire 1 つ）。
 *
 * 争点3: ガラス（blur 1.5px + 操作中の 1 面だけ不透明）が Livewire 再描画のあとも保たれることを確認する。
 * 争点6: 表示 5 段（密度）と文字の大きさで、押す対象の下限を割らないことを確認する。
 *
 * サンプルデータはハードコード（ビューの @php）。DB / モデル / マイグレーションは作らない。
 * 既存 IndexManager / RecordsTable には触れない。
 *
 * TODO(#510-S2): 実データ（scopedQuery() / listFilters()）への接続と、records/grid・records/cards の分割。
 */
class LedgerListMock extends Component
{
    /** 検索語。wire:model.live で入力のたびに同期する（再描画の確認にも使う）。 */
    public string $query = '';

    /** 検索状態: before（検索前）/ typing（入力中）/ applied（確定後）。 */
    public string $searchState = 'before';

    /** 意味検索のオン・オフ。オンで検索語の確定後だけ、行に関連度の帯を出す（§33）。 */
    public bool $semantic = true;

    /** フォルダドロワーの開閉。Livewire 状態に載せ、再描画後も開いたまま保つ。 */
    public bool $drawerOpen = false;

    /** ページ番号（ダミー。ページャの active 表示と件数範囲に反映）。 */
    public int $page = 1;

    /** 表示（密度と現場を 1 つにした 5 段）。§33: tight/standard/comfortable/glove/thick。 */
    public string $density = 'standard';

    /** 文字の大きさ（§26 の別設定）。standard / large（大 = ルート 115%）。 */
    public string $textSize = 'standard';

    /** 一覧の形（決定 8）。auto / table / card。auto は初回にブラウザの pointer 判定で確定する。 */
    public string $shape = 'auto';

    /**
     * 検証用の pointer 上書き（URL クエリ）。?pointer=coarse で粗いポインタ（カード）、?pointer=fine で
     * 細いポインタ（表）を強制する。実端末の pointer:coarse は Chrome DevTools MCP で再現できないため。
     * Debugbar は下端（モバイルの下部バー）を覆うため、この画面では無効にする。
     * TODO(#510-S2): 検証用。本番では削除し、@media (pointer:coarse) に委ねる。
     */
    public function mount(): void
    {
        // Debugbar が下端（モバイルの下部バー）を覆うため、試作では無効にする。
        if (class_exists(Debugbar::class)) {
            Debugbar::disable();
        }

        $pointer = request()->query('pointer');
        if ($pointer === 'coarse') {
            $this->shape = 'card';
        } elseif ($pointer === 'fine') {
            $this->shape = 'table';
        }
    }

    /** 検索入力にフォーカスしたとき（検索前のみ「入力中」へ）。 */
    public function startTyping(): void
    {
        if ($this->searchState !== 'applied') {
            $this->searchState = 'typing';
        }
    }

    /** 検索を確定（入力中 → 検索後）。 */
    public function applySearch(): void
    {
        $this->searchState = 'applied';
    }

    /** 条件をクリア（検索後 → 検索前）。 */
    public function clearSearch(): void
    {
        $this->searchState = 'before';
        $this->query = '';
    }

    /** 意味検索の切り替え。 */
    public function toggleSemantic(): void
    {
        $this->semantic = ! $this->semantic;
    }

    /** フォルダドロワーの開閉。 */
    public function toggleDrawer(): void
    {
        $this->drawerOpen = ! $this->drawerOpen;
    }

    /** ページ移動（ダミー。248 件 / 20 件 ≒ 13 ページ）。 */
    public function gotoPage(int $page): void
    {
        $this->page = max(1, min(13, $page));
    }

    /**
     * ブラウザの pointer 判定（初回のみ）。auto のときだけ反映する。
     * 細いポインタ（マウス）は表、粗いポインタ（タッチ）はカード（決定 8）。
     */
    public function resolveShape(bool $coarse): void
    {
        if ($this->shape === 'auto') {
            $this->shape = $coarse ? 'card' : 'table';
        }
    }

    public function render()
    {
        return view('ui-previews.ledger-list-blade-mock')
            ->layout('layouts.ui-preview', ['title' => '台帳リスト Blade 試作（争点3: Livewire 再描画後のガラス）']);
    }
}
