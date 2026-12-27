<?php

namespace Tests\Feature\Livewire\Ledger;

use App\Livewire\Ledger\IndexManager;
use App\Models\Folder;
use App\Models\User;
use App\Services\FavoriteFolderService;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class IndexManagerFavoriteTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private User $user;

    private Folder $folder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRefreshDatabaseWithTenant();

        if ($this->getTenant()) {
            tenancy()->initialize($this->getTenant());
        }

        $this->user = User::factory()->create();
        $this->folder = Folder::factory()->create(['title' => 'お気に入りテストフォルダ']);
    }

    #[Test]
    public function it_renders_favorite_star_button_on_title_card(): void
    {
        $this->actingAs($this->user);

        Livewire::test(IndexManager::class, ['folderId' => $this->folder->id])
            ->assertSeeHtml('toggleCurrentFolderFavorite')
            ->assertSee(__('ledger.folder.add_to_favorites'));
    }

    #[Test]
    public function it_shows_filled_star_when_current_folder_is_favorited(): void
    {
        app(FavoriteFolderService::class)->toggle($this->user, $this->getTenant(), $this->folder);

        $this->actingAs($this->user);

        Livewire::test(IndexManager::class, ['folderId' => $this->folder->id])
            ->assertSet('isCurrentFolderFavorite', true)
            ->assertSee(__('ledger.folder.remove_from_favorites'));
    }

    #[Test]
    public function toggling_favorite_from_title_card_dispatches_event(): void
    {
        $this->actingAs($this->user);

        Livewire::test(IndexManager::class, ['folderId' => $this->folder->id])
            ->call('toggleCurrentFolderFavorite')
            ->assertDispatched('favorite-folders-updated')
            ->assertSet('isCurrentFolderFavorite', true)
            ->assertSee(__('ledger.folder.remove_from_favorites'));
    }

    #[Test]
    public function toggling_favorite_again_reverts_state(): void
    {
        app(FavoriteFolderService::class)->toggle($this->user, $this->getTenant(), $this->folder);

        $this->actingAs($this->user);

        Livewire::test(IndexManager::class, ['folderId' => $this->folder->id])
            ->assertSet('isCurrentFolderFavorite', true)
            ->assertSee(__('ledger.folder.remove_from_favorites'))
            ->call('toggleCurrentFolderFavorite')
            ->assertSet('isCurrentFolderFavorite', false)
            ->assertSee(__('ledger.folder.add_to_favorites'))
            ->assertDispatched('favorite-folders-updated');
    }

    #[Test]
    public function it_updates_star_state_when_favorite_folders_updated_is_received(): void
    {
        $this->actingAs($this->user);

        $component = Livewire::test(IndexManager::class, ['folderId' => $this->folder->id]);
        $component->assertSet('isCurrentFolderFavorite', false);
        $component->assertSee(__('ledger.folder.add_to_favorites'));

        app(FavoriteFolderService::class)->toggle($this->user, $this->getTenant(), $this->folder);

        $component->dispatch('favorite-folders-updated');

        $component->assertSet('isCurrentFolderFavorite', true)
            ->assertSee(__('ledger.folder.remove_from_favorites'));
    }
}
