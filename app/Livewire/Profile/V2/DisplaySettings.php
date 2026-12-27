<?php

namespace App\Livewire\Profile\V2;

use App\Livewire\Ledger\V2\ViewSettingsMenu;

/**
 * プロフィール v2 の「表示の設定」の節（#671）。
 *
 * 値の持ち方と保存は、利用者メニューの ViewSettingsMenu と同じ。描き方だけが違う。
 * 同じ画面に 2 つ並ぶので、片方の変更は `ll-view-prefs` を受けた Blade がもう片方の値へ写す。
 */
class DisplaySettings extends ViewSettingsMenu
{
    public function render()
    {
        return view('livewire.profile.v2.display-settings');
    }
}
