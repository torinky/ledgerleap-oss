<?php

namespace App\Livewire\Profile\V2;

use App\Services\PortalIntroProgress;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * プロフィール v2 の「はじめに」の節（#671）。閉じた案内を、本人がもう一度表示する。
 *
 * 閉じた印（ui_preferences の portal_intro_dismissed。書くのは PortalIntroProgress::dismiss）を外すだけで、
 * 済んだ手順の印（#643）はそのまま残る。
 */
class IntroReopen extends Component
{
    /** 押したあとに出す行き先。開いたときのスペースのポータルか、スペースが無ければ全体のポータル。 */
    #[Locked]
    public string $portalUrl = '';

    public bool $reopened = false;

    public function mount(string $portalUrl): void
    {
        $this->portalUrl = $portalUrl;
    }

    public function reopen(): void
    {
        app(PortalIntroProgress::class)->reopen(Auth::user());

        $this->reopened = true;
    }

    public function render()
    {
        return view('livewire.profile.v2.intro-reopen');
    }
}
