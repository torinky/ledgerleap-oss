<?php

namespace App\Livewire\Navigation;

use App\Livewire\BaseLivewireComponent;
use App\Livewire\Traits\InitializesTenantContext;
use App\Services\FolderViewHistoryService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\On;

/**
 * ユーザーが最近アクセスしたフォルダの履歴を管理し、ナビゲーションメニューに表示するコンポーネント。
 */
class RecentFolders extends BaseLivewireComponent
{
    use InitializesTenantContext;

    public Collection $folders;

    /**
     * コンポーネントの読み込み時に、認証ユーザーのテナント内の直近の閲覧履歴を表示用に読み込む。
     */
    public function mount(FolderViewHistoryService $folderViewHistoryService): void
    {
        $this->loadRecent($folderViewHistoryService);
    }

    /**
     * `recent-folders-updated` イベントを受信したら、表示用の直近の閲覧履歴を再取得する。
     */
    #[On('recent-folders-updated')]
    public function refresh(FolderViewHistoryService $folderViewHistoryService): void
    {
        $this->loadRecent($folderViewHistoryService);
    }

    /**
     * テナントが初期化されていない場合は空のコレクションで初期化し、その場合は認証ユーザーのテナント内の直近の閲覧履歴を表示用に読み込む。
     */
    private function loadRecent(FolderViewHistoryService $folderViewHistoryService): void
    {
        if (! tenant()) {
            $this->folders = collect();

            return;
        }

        $this->folders = $folderViewHistoryService->recentFor(Auth::user(), tenant(), 3);
    }

    /**
     * 最近使ったフォルダの表示ビューを返す。
     */
    public function render()
    {
        return view('livewire.navigation.recent-folders');
    }
}
