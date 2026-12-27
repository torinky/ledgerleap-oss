<?php

namespace Tests\Unit\Services;

use App\Models\Folder;
use App\Models\FolderViewHistory;
use App\Models\Tenant;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\FolderViewHistoryService;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

#[CoversClass(FolderViewHistoryService::class)]
class FolderViewHistoryServiceTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private FolderViewHistoryService $service;

    private User $user;

    protected Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->service = app(FolderViewHistoryService::class);
        $this->tenant = $this->getTenant();

        $this->user = User::factory()->create([
            'email' => 'test.'.Str::random(10).'@example.com',
        ]);
        $this->actingAs($this->user);
    }

    #[Test]
    public function it_records_a_new_folder_view(): void
    {
        $folder = Folder::factory()->create();

        $this->service->record($this->user, $this->tenant, $folder);

        $this->assertDatabaseHas('folder_view_histories', [
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->user->id,
            'folder_id' => $folder->id,
        ]);
    }

    #[Test]
    public function it_updates_viewed_at_on_repeat_visit_instead_of_duplicating(): void
    {
        $folder = Folder::factory()->create();

        $this->service->record($this->user, $this->tenant, $folder);
        $first = $this->fetchHistory($folder);

        $this->travel(1)->hours();
        $this->service->record($this->user, $this->tenant, $folder);
        $second = $this->fetchHistory($folder);

        $this->assertSame($first->id, $second->id);
        $this->assertTrue($second->viewed_at->greaterThan($first->viewed_at));
        $this->assertDatabaseCount('folder_view_histories', 1);
    }

    #[Test]
    public function it_returns_recent_folders_newest_first_limited_to_three(): void
    {
        $folders = Folder::factory()->count(4)->create();

        $this->mock(WritableFolderRepository::class, function ($mock) use ($folders) {
            $mock->shouldReceive('getReadableFolderIds')->andReturn($folders->pluck('id')->all());
        });

        foreach ($folders as $index => $folder) {
            $this->service->record($this->user, $this->tenant, $folder);
            $this->travel(1)->minutes();
        }

        // $this->service は setUp() で構築済みで、旧い（モック前の）WritableFolderRepository を
        // 保持しているため、モック後は app() で再解決したインスタンスを使う。
        $recent = app(FolderViewHistoryService::class)->recentFor($this->user, $this->tenant, 3);

        $this->assertCount(3, $recent);
        $this->assertSame(
            [$folders[3]->id, $folders[2]->id, $folders[1]->id],
            $recent->pluck('id')->all()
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

        $this->service->record($this->user, $this->tenant, $child);

        $recent = app(FolderViewHistoryService::class)->recentFor($this->user, $this->tenant, 3);

        $this->assertSame('親フォルダ', $recent->first()->parent?->title);
    }

    #[Test]
    public function it_excludes_folders_without_read_permission(): void
    {
        $folder = Folder::factory()->create();
        $this->service->record($this->user, $this->tenant, $folder);

        $this->mock(WritableFolderRepository::class, function ($mock) {
            $mock->shouldReceive('getReadableFolderIds')->andReturn([]);
        });

        $recent = app(FolderViewHistoryService::class)->recentFor($this->user, $this->tenant, 3);

        $this->assertCount(0, $recent);
    }

    #[Test]
    public function it_excludes_soft_deleted_folders(): void
    {
        $folder = Folder::factory()->create();

        // 権限フィルタが常に許可を返すようにし、削除除外が権限フィルタではなく
        // SoftDeletes によるものであることを検証する。
        $this->mock(WritableFolderRepository::class, function ($mock) use ($folder) {
            $mock->shouldReceive('getReadableFolderIds')->andReturn([$folder->id]);
        });

        $this->service->record($this->user, $this->tenant, $folder);
        $folder->delete();

        $recent = app(FolderViewHistoryService::class)->recentFor($this->user, $this->tenant, 3);

        $this->assertCount(0, $recent);
    }

    private function fetchHistory(Folder $folder)
    {
        return FolderViewHistory::where('folder_id', $folder->id)
            ->where('user_id', $this->user->id)
            ->first();
    }
}
