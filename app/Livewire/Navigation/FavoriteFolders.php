<?php

namespace App\Livewire\Navigation;

use App\Livewire\BaseLivewireComponent;
use App\Livewire\Traits\InitializesTenantContext;
use App\Services\FavoriteFolderService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\On;

/**
 * ユーザーのお気に入りフォルダを管理し、ナビゲーションメニューに表示するコンポーネント。
 */
class FavoriteFolders extends BaseLivewireComponent
{
    use InitializesTenantContext;

    public Collection $folders;

    /**
     * コンポーネントの読み込み時に、認証ユーザーのテナント内の登録済みお気に入りを表示用に読み込む。
     */
    public function mount(FavoriteFolderService $favoriteFolderService): void
    {
        $this->loadFavorites($favoriteFolderService);
    }

    /**
     * `favorite-folders-updated` イベントを受信したら、表示用のお気に入りリストを再取得する。
     */
    #[On('favorite-folders-updated')]
    public function refresh(FavoriteFolderService $favoriteFolderService): void
    {
        $this->loadFavorites($favoriteFolderService);
    }

    /**
     * テナントが初期化されていない場合は空のコレクションで初期化し、その場合は認証ユーザーのテナント内のお気に入りを表示用に読み込む。
     */
    private function loadFavorites(FavoriteFolderService $favoriteFolderService): void
    {
        if (! tenant()) {
            $this->folders = collect();

            return;
        }

        $this->folders = $favoriteFolderService->listFor(Auth::user(), tenant());
    }

    /**
     * お気に入りフォルダの表示ビューを返す。
     */
    public function render()
    {
        return view('livewire.navigation.favorite-folders');
    }
}
