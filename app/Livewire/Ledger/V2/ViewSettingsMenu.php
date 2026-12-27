<?php

namespace App\Livewire\Ledger\V2;

use App\Services\Ledger\LedgerListPreferences;
use Livewire\Component;

/**
 * 利用者メニューの「表示の設定」（見やすさの 2 項目: 表示と文字）を、台帳リストの外の単独画面へ出す部品（#577 X13、DF-H08）。
 *
 * 台帳定義の作成、編集、フォルダーの全画面は、上部バーが Livewire の部品の外にあるので、一覧やフォームのように
 * 親の wire:model へ繋げない。この部品が 2 つの値を持ち、同じ利用者設定（LedgerListPreferences）へ保存する。
 * 画面の見た目（.ll-shell の data-density、data-text）は、保存のあとの `ll-view-prefs` で画面側が書き換える。
 */
class ViewSettingsMenu extends Component
{
    public string $density = 'standard';

    public string $textSize = 'standard';

    public function mount(): void
    {
        $this->syncPreferences();
    }

    /** 保存済みの値を読み直す。同じ画面のもう 1 つの部品（プロフィール v2 の表示の設定、#671）が変えたときに呼ぶ。保存も通知もしない。 */
    public function syncPreferences(): void
    {
        $prefs = app(LedgerListPreferences::class)->forUser(auth()->user());
        $this->density = $prefs['density'];
        $this->textSize = $prefs['text_size'];
    }

    public function updatedDensity(): void
    {
        $this->density = in_array($this->density, IndexManager::DENSITIES, true) ? $this->density : 'standard';
        $this->persist(['density' => $this->density]);
    }

    public function updatedTextSize(): void
    {
        $this->textSize = in_array($this->textSize, IndexManager::TEXT_SIZES, true) ? $this->textSize : 'standard';
        $this->persist(['text_size' => $this->textSize]);
    }

    /** @param  array<string, string>  $patch */
    private function persist(array $patch): void
    {
        $saved = app(LedgerListPreferences::class)->save(auth()->user(), $patch);
        $this->dispatch('ll-view-prefs', density: $saved['density'], text: $saved['text_size']);
    }

    public function render()
    {
        return view('livewire.ledger.v2.view-settings-menu');
    }
}
