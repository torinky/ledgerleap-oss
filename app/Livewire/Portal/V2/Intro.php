<?php

namespace App\Livewire\Portal\V2;

use App\Livewire\BaseLivewireComponent;
use App\Livewire\Portal\V2\Concerns\DescribesUserIdentity;
use App\Livewire\Traits\InitializesTenantContext;
use App\Models\Tenant;
use App\Services\FavoriteFolderService;
use App\Services\MembershipContactService;
use App\Services\PortalIntroProgress;
use Illuminate\Support\Facades\Auth;

/**
 * ポータル（v2）の「はじめに」（G3-a R6、承認済みモックの「ポータル: はじめに」）。
 *
 * 手順 5 つのうち、権限とお気に入りは今のデータから導く。残る 3 つ（レコードを開く、通知の受け取り方を決める、
 * 問い合わせ先を見る）と、閉じたことは、利用者ごとに残す（{@see PortalIntroProgress}、#643）。
 * ロールも権限も無い人の手順 1 は、管理者への連絡にする。
 *
 * 手順 1 は、画面の下の「あなたの役割と、できること」へ移る。所属とできることを 2 か所に書かない。
 */
class Intro extends BaseLivewireComponent
{
    use DescribesUserIdentity;
    use InitializesTenantContext;

    public bool $dismissed = false;

    public int $done = 0;

    public int $total = 5;

    /** 所属かできることが 1 つでもあるか。無ければ管理者への連絡を出す。 */
    public bool $hasIdentity = false;

    /** お気に入りのフォルダーが 1 つでもあるか（手順 2 の達成）。 */
    public bool $starred = false;

    public bool $recordOpened = false;

    public bool $notificationSet = false;

    public bool $contactSeen = false;

    /** 権限が無い人が連絡する相手。権限がある人には求めない。 @var array{name: string, email: string}|null */
    public ?array $contact = null;

    public function mount(FavoriteFolderService $favorites, PortalIntroProgress $progress, MembershipContactService $contacts): void
    {
        $user = Auth::user();
        $this->dismissed = $progress->isDismissed($user);
        $this->recordOpened = $progress->isDone($user, PortalIntroProgress::RECORD);
        $this->notificationSet = $progress->isDone($user, PortalIntroProgress::NOTIFICATION);
        $this->contactSeen = $progress->isDone($user, PortalIntroProgress::CONTACT);

        $this->hasIdentity = $user->getAllUniqueRoles()->isNotEmpty()
            || $this->describePermissions($user) !== [];

        $this->starred = false;
        if (tenant() instanceof Tenant) {
            $this->starred = $favorites->listFor($user, tenant(), 1)->isNotEmpty();
        }

        if (! $this->hasIdentity && ! $this->dismissed && $contact = $contacts->for($user)) {
            $this->contact = ['name' => $contact['name'], 'email' => $contact['email']];
        }

        $this->countDone();
    }

    /** 「問い合わせ先を見る」のリンクを押した。移る先は同じ画面の中なので、印はその場で付ける。 */
    public function seeContact(): void
    {
        app(PortalIntroProgress::class)->complete(Auth::user(), PortalIntroProgress::CONTACT);
        $this->contactSeen = true;
        $this->countDone();
    }

    private function countDone(): void
    {
        $this->done = count(array_filter([$this->hasIdentity, $this->starred, $this->recordOpened, $this->notificationSet, $this->contactSeen]));
    }

    public function dismiss(): void
    {
        app(PortalIntroProgress::class)->dismiss(Auth::user());

        $this->dismissed = true;
    }

    public function render()
    {
        return view('livewire.portal.v2.intro');
    }
}
