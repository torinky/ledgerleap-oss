<?php

namespace Tests\Unit\Services\Ledger;

use App\Models\Tenant;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\Ledger\SavedSearchService;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mockery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

#[CoversClass(SavedSearchService::class)]
class SavedSearchServiceTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private SavedSearchService $service;

    private User $user;

    protected Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->service = app(SavedSearchService::class);
        $this->tenant = $this->getTenant();

        $this->user = User::factory()->create([
            'email' => 'test.'.Str::random(10).'@example.com',
        ]);
        $this->actingAs($this->user);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function conditions(array $overrides = []): array
    {
        return array_merge([
            'q' => '点検',
            'sort' => 'composite_score',
            'dir' => 'desc',
            'status' => '',
            'filter' => [],
            'l' => [],
            'f' => [],
            'cf' => null,
            'dl' => 1,
            'pp' => 100,
            'sem' => false,
            'syn' => true,
            'tt' => true,
        ], $overrides);
    }

    #[Test]
    public function it_saves_conditions_with_a_name(): void
    {
        $saved = $this->service->save($this->user, '月次点検の未処理', $this->conditions());

        $this->assertDatabaseHas('saved_searches', [
            'id' => $saved->id,
            'user_id' => $this->user->id,
            'name' => '月次点検の未処理',
        ]);
        $this->assertSame('点検', $saved->fresh()->conditions['q']);
    }

    #[Test]
    public function it_rejects_saving_beyond_the_configured_limit(): void
    {
        config()->set('ledgerleap.saved_search.max_per_user', 3);

        foreach (range(1, 3) as $i) {
            $this->service->save($this->user, "検索 {$i}", $this->conditions(['q' => "q{$i}"]));
        }

        $this->expectException(ValidationException::class);
        $this->service->save($this->user, '4 件目', $this->conditions());
    }

    #[Test]
    public function it_rejects_duplicated_names(): void
    {
        $this->service->save($this->user, '重複名', $this->conditions());

        $this->expectException(ValidationException::class);
        $this->service->save($this->user, '重複名', $this->conditions(['q' => '別条件']));
    }

    #[Test]
    public function it_rejects_duplicated_conditions(): void
    {
        $this->service->save($this->user, '最初の検索', $this->conditions());

        $this->expectException(ValidationException::class);
        $this->service->save($this->user, '別名だが同じ条件', $this->conditions());
    }

    #[Test]
    public function it_allows_saving_different_conditions_under_any_name(): void
    {
        $this->service->save($this->user, '検索A', $this->conditions(['q' => '点検']));

        $saved = $this->service->save($this->user, '検索B', $this->conditions(['q' => '別条件']));

        $this->assertDatabaseHas('saved_searches', [
            'id' => $saved->id,
            'name' => '検索B',
        ]);
    }

    #[Test]
    public function it_rejects_empty_names(): void
    {
        $this->expectException(ValidationException::class);
        $this->service->save($this->user, '   ', $this->conditions());
    }

    #[Test]
    public function it_lists_saved_searches_ordered_by_name(): void
    {
        $this->service->save($this->user, 'b の検索', $this->conditions(['q' => 'b']));
        $this->service->save($this->user, 'a の検索', $this->conditions(['q' => 'a']));

        $names = $this->service->list($this->user)->pluck('name')->all();

        $this->assertSame(['a の検索', 'b の検索'], $names);
    }

    #[Test]
    public function it_excludes_unrestorable_conditions_from_list(): void
    {
        // 読取権限のないフォルダ ID を含む条件は canRestore() が false を返す。
        // SearchHistoryServiceTest::it_filters_recent_searches_by_restore_permission と
        // 同じ WritableFolderRepository のモック手法を流用する。
        $this->service->save($this->user, '読めるフォルダ', $this->conditions());
        $this->service->save($this->user, '読めないフォルダ', $this->conditions(['f' => [999999]]));

        $this->mock(WritableFolderRepository::class, function ($mock) {
            $mock->shouldReceive('getReadableFolderIds')->andReturn([]);
        });

        $names = $this->service->list($this->user)->pluck('name')->all();

        $this->assertSame(['読めるフォルダ'], $names);
    }

    #[Test]
    public function it_deletes_only_own_saved_searches(): void
    {
        $other = User::factory()->create([
            'email' => 'other.'.Str::random(10).'@example.com',
        ]);
        $saved = $this->service->save($other, '他人の検索', $this->conditions());

        $this->assertFalse($this->service->delete($this->user, $saved->id));
        $this->assertDatabaseHas('saved_searches', ['id' => $saved->id]);

        $this->assertTrue($this->service->delete($other, $saved->id));
        $this->assertDatabaseMissing('saved_searches', ['id' => $saved->id]);
    }

    #[Test]
    public function it_marks_last_used_at(): void
    {
        $saved = $this->service->save($this->user, '再実行対象', $this->conditions());
        $this->assertNull($saved->last_used_at);

        $this->service->markUsed($this->user, $saved->id);

        $this->assertNotNull($saved->fresh()->last_used_at);
    }

    /**
     * NAV-08: ナビの「保存済み検索」用に、最新順・limit 件数で返す recentFor() を検証する。
     */
    #[Test]
    public function it_returns_recent_saved_searches_newest_first_limited_to_five(): void
    {
        foreach (range(1, 6) as $i) {
            $this->service->save($this->user, "保存検索{$i}", $this->conditions(['q' => "q{$i}"]));
        }

        $recent = $this->service->recentFor($this->user);

        $this->assertCount(5, $recent);
        $this->assertSame(
            ['保存検索6', '保存検索5', '保存検索4', '保存検索3', '保存検索2'],
            $recent->pluck('name')->all()
        );
    }

    #[Test]
    public function it_excludes_other_users_saved_searches_from_recent_for_nav(): void
    {
        $other = User::factory()->create([
            'email' => 'other.'.Str::random(10).'@example.com',
        ]);
        $this->service->save($other, '他人の検索', $this->conditions());
        $this->service->save($this->user, '自分の検索', $this->conditions(['q' => '別条件']));

        $recent = $this->service->recentFor($this->user);

        $this->assertSame(['自分の検索'], $recent->pluck('name')->all());
    }
}
