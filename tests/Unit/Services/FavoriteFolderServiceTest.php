<?php

namespace Tests\Unit\Services;

use App\Models\Folder;
use App\Models\Tenant;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\FavoriteFolderService;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

#[CoversClass(FavoriteFolderService::class)]
class FavoriteFolderServiceTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private FavoriteFolderService $service;

    private User $user;

    protected Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->service = app(FavoriteFolderService::class);
        $this->tenant = $this->getTenant();

        $this->user = User::factory()->create([
            'email' => 'test.'.Str::random(10).'@example.com',
        ]);
        $this->actingAs($this->user);
    }

    #[Test]
    public function it_registers_a_favorite_on_first_toggle(): void
    {
        $folder = Folder::factory()->create();

        $result = $this->service->toggle($this->user, $this->tenant, $folder);

        $this->assertTrue($result);
        $this->assertDatabaseHas('favorite_folders', [
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->user->id,
            'folder_id' => $folder->id,
        ]);
    }

    #[Test]
    public function it_unregisters_a_favorite_on_second_toggle(): void
    {
        $folder = Folder::factory()->create();

        $this->service->toggle($this->user, $this->tenant, $folder);
        $result = $this->service->toggle($this->user, $this->tenant, $folder);

        $this->assertFalse($result);
        $this->assertDatabaseMissing('favorite_folders', [
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->user->id,
            'folder_id' => $folder->id,
        ]);
    }

    #[Test]
    public function it_re_registers_after_unregistering(): void
    {
        $folder = Folder::factory()->create();

        $this->service->toggle($this->user, $this->tenant, $folder);
        $this->service->toggle($this->user, $this->tenant, $folder);
        $result = $this->service->toggle($this->user, $this->tenant, $folder);

        $this->assertTrue($result);
        $this->assertDatabaseCount('favorite_folders', 1);
    }

    #[Test]
    public function it_returns_favorites_newest_first_limited_to_five(): void
    {
        $folders = Folder::factory()->count(6)->create();

        $this->mock(WritableFolderRepository::class, function ($mock) use ($folders) {
            $mock->shouldReceive('getReadableFolderIds')->andReturn($folders->pluck('id')->all());
        });

        foreach ($folders as $folder) {
            app(FavoriteFolderService::class)->toggle($this->user, $this->tenant, $folder);
            $this->travel(1)->minutes();
        }

        $favorites = app(FavoriteFolderService::class)->listFor($this->user, $this->tenant, 5);

        $this->assertCount(5, $favorites);
        $this->assertSame(
            [$folders[5]->id, $folders[4]->id, $folders[3]->id, $folders[2]->id, $folders[1]->id],
            $favorites->pluck('id')->all()
        );
    }

    #[Test]
    public function it_includes_the_parent_folder_relation(): void
    {
        $parent = Folder::factory()->create(['title' => '親フォルダ']);
        $child = Folder::factory()->create(['title' => '子フォルダ', 'parent_id' => $parent->id]);

        $this->mock(WritableFolderRepository::class, function ($mock) use ($parent, $child) {
            $mock->shouldReceive('getReadableFolderIds')->andReturn([$parent->id, $child->id]);
        });

        app(FavoriteFolderService::class)->toggle($this->user, $this->tenant, $child);

        $favorites = app(FavoriteFolderService::class)->listFor($this->user, $this->tenant);

        $this->assertSame('親フォルダ', $favorites->first()->parent?->title);
    }

    #[Test]
    public function it_excludes_folders_without_read_permission(): void
    {
        $folder = Folder::factory()->create();
        $this->service->toggle($this->user, $this->tenant, $folder);

        $this->mock(WritableFolderRepository::class, function ($mock) {
            $mock->shouldReceive('getReadableFolderIds')->andReturn([]);
        });

        $favorites = app(FavoriteFolderService::class)->listFor($this->user, $this->tenant);

        $this->assertCount(0, $favorites);
    }

    #[Test]
    public function it_excludes_soft_deleted_folders(): void
    {
        $folder = Folder::factory()->create();

        $this->mock(WritableFolderRepository::class, function ($mock) use ($folder) {
            $mock->shouldReceive('getReadableFolderIds')->andReturn([$folder->id]);
        });

        $this->service->toggle($this->user, $this->tenant, $folder);
        $folder->delete();

        $favorites = app(FavoriteFolderService::class)->listFor($this->user, $this->tenant);

        $this->assertCount(0, $favorites);
    }

    #[Test]
    public function it_excludes_other_users_favorites(): void
    {
        $otherUser = User::factory()->create([
            'email' => 'other.'.Str::random(10).'@example.com',
        ]);
        $folder = Folder::factory()->create();

        $this->mock(WritableFolderRepository::class, function ($mock) use ($folder) {
            $mock->shouldReceive('getReadableFolderIds')->andReturn([$folder->id]);
        });

        app(FavoriteFolderService::class)->toggle($otherUser, $this->tenant, $folder);

        $favorites = app(FavoriteFolderService::class)->listFor($this->user, $this->tenant);

        $this->assertCount(0, $favorites);
    }

    #[Test]
    public function it_excludes_other_tenants_favorites(): void
    {
        $folder = Folder::factory()->create();

        $this->mock(WritableFolderRepository::class, function ($mock) use ($folder) {
            $mock->shouldReceive('getReadableFolderIds')->andReturn([$folder->id]);
        });

        $this->service->toggle($this->user, $this->tenant, $folder);

        $otherTenant = Tenant::create(['id' => 'nav07-'.Str::random(8)]);

        $favorites = app(FavoriteFolderService::class)->listFor($this->user, $otherTenant);

        $this->assertCount(0, $favorites);
    }

    #[Test]
    public function favorite_states_for_returns_map_of_registered_folders(): void
    {
        $folderA = Folder::factory()->create();
        $folderB = Folder::factory()->create();

        $this->service->toggle($this->user, $this->tenant, $folderA);

        $states = $this->service->favoriteStatesFor($this->user, $this->tenant, [$folderA->id, $folderB->id]);

        $this->assertTrue($states[$folderA->id]);
        $this->assertFalse($states[$folderB->id]);
    }

    #[Test]
    public function favorite_states_for_returns_empty_array_for_empty_folder_ids(): void
    {
        $states = $this->service->favoriteStatesFor($this->user, $this->tenant, []);

        $this->assertSame([], $states);
    }
}
