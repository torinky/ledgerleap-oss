<?php

namespace Tests\Unit\Services;

use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ColumnNameSuggestionService;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * ADD-21 完了条件を検証する。
 *
 * ColumnNameSuggestionService は `Cache::store()`（テナントタグを付けない素のストア）を
 * 既定で使うため、`.env.testing` の `CACHE_DRIVER=array` でもキャッシュは実際に効く。
 * `Illuminate\Cache\ArrayStore` はプロセス内で共有されテスト間で持ち越されるため、
 * 各テストの前に明示的に `Cache::store()->flush()` して前のテストの集計を持ち越さない。
 * 集計そのもの（type 一致・テナント横断・使用数順・秘密区分除外・応答の限定）を扱うこの
 * クラスでは、都度キャッシュを空にした状態から検証する。キャッシュ戦略自体（stale-while-
 * revalidate、ジョブ投入、ロックタイムアウト）は {@see ColumnNameSuggestionServiceCacheTest} で扱う。
 */
class ColumnNameSuggestionServiceTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private Tenant $tenant1;

    private Tenant $tenant2;

    private User $user;

    private Folder $folder1;

    private Folder $folder2;

    private ColumnNameSuggestionService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->tenant1 = $this->getTenant();
        $this->tenant2 = Tenant::factory()->create();

        $this->user = User::factory()->create();

        $this->folder1 = Folder::factory()->create([
            'tenant_id' => $this->tenant1->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);

        $this->folder2 = Folder::factory()->create([
            'tenant_id' => $this->tenant2->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);

        // ArrayStore はプロセス内で共有されるため、前のテストの集計を持ち越さない。
        Cache::store()->flush();

        $this->service = new ColumnNameSuggestionService;
    }

    private function makeDefine(
        Tenant $tenant,
        Folder $folder,
        array $columns,
        ?string $confidentialityLevel = null
    ): LedgerDefine {
        return LedgerDefine::factory()->create([
            'tenant_id' => $tenant->id,
            'folder_id' => $folder->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'confidentiality_level' => $confidentialityLevel,
            'column_define' => collect($columns)->map(fn ($c, $i) => new ColumnDefine((object) array_merge([
                'id' => $i,
                'order' => $i + 1,
            ], $c)))->values()->all(),
        ]);
    }

    #[Test]
    public function it_returns_only_columns_matching_the_requested_type()
    {
        $this->makeDefine($this->tenant1, $this->folder1, [
            ['name' => '金額', 'type' => 'text'],
        ]);
        $this->makeDefine($this->tenant1, $this->folder1, [
            ['name' => '金額', 'type' => 'number'],
        ]);

        $textResults = $this->service->suggest('text', '金');
        $numberResults = $this->service->suggest('number', '金');

        $this->assertCount(1, $textResults);
        $this->assertSame('text', $textResults[0]['type']);
        $this->assertCount(1, $numberResults);
        $this->assertSame('number', $numberResults[0]['type']);
    }

    #[Test]
    public function it_includes_column_names_from_other_tenants()
    {
        $this->makeDefine($this->tenant2, $this->folder2, [
            ['name' => '他社専用列', 'type' => 'text'],
        ]);

        $results = $this->service->suggest('text', '他社');

        $this->assertCount(1, $results);
        $this->assertSame('他社専用列', $results[0]['name']);
    }

    #[Test]
    public function it_orders_suggestions_by_usage_count_descending()
    {
        // 「代金」を1定義、「金額」を3定義で使う
        $this->makeDefine($this->tenant1, $this->folder1, [['name' => '代金', 'type' => 'text']]);
        $this->makeDefine($this->tenant1, $this->folder1, [['name' => '金額', 'type' => 'text']]);
        $this->makeDefine($this->tenant1, $this->folder1, [['name' => '金額', 'type' => 'text']]);
        $this->makeDefine($this->tenant2, $this->folder2, [['name' => '金額', 'type' => 'text']]);

        $this->assertSame([], $this->service->suggest('text', ''), 'クエリが空のときは候補を返さない');

        $results = $this->service->suggest('text', '金');
        $names = array_column($results, 'name');
        $counts = array_column($results, 'count');

        $this->assertSame('金額', $names[0]);
        $this->assertSame(3, $counts[0]);
    }

    #[Test]
    public function it_excludes_columns_of_definitions_whose_effective_level_is_not_public()
    {
        $this->makeDefine($this->tenant1, $this->folder1, [
            ['name' => '秘密列', 'type' => 'text'],
        ], confidentialityLevel: 'confidential');

        $results = $this->service->suggest('text', '秘密');

        $this->assertSame([], $results);
    }

    #[Test]
    public function it_excludes_columns_of_definitions_inheriting_a_non_public_folder_level()
    {
        $confidentialFolder = Folder::factory()->create([
            'tenant_id' => $this->tenant1->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'confidentiality_level' => 'confidential',
        ]);

        $this->makeDefine($this->tenant1, $confidentialFolder, [
            ['name' => 'フォルダ由来秘密列', 'type' => 'text'],
        ]);

        $results = $this->service->suggest('text', 'フォルダ由来');

        $this->assertSame([], $results);
    }

    #[Test]
    public function suggestion_response_contains_only_name_type_and_count()
    {
        $this->makeDefine($this->tenant1, $this->folder1, [
            ['name' => '確認列', 'type' => 'text'],
        ]);

        $results = $this->service->suggest('text', '確認');

        $this->assertCount(1, $results);
        $this->assertSame(['name', 'type', 'count'], array_keys($results[0]));
    }

    #[Test]
    public function types_used_for_reports_other_types_using_the_same_name_for_the_collision_warning()
    {
        $this->makeDefine($this->tenant1, $this->folder1, [
            ['name' => '重複名', 'type' => 'number'],
        ]);
        $this->makeDefine($this->tenant2, $this->folder2, [
            ['name' => '重複名', 'type' => 'YMD'],
        ]);

        $typesUsed = $this->service->typesUsedFor('重複名', excludeType: 'text');

        sort($typesUsed);
        $this->assertSame(['YMD', 'number'], $typesUsed);
    }

    #[Test]
    public function types_used_for_excludes_the_type_being_edited()
    {
        $this->makeDefine($this->tenant1, $this->folder1, [
            ['name' => '同型', 'type' => 'text'],
        ]);

        $typesUsed = $this->service->typesUsedFor('同型', excludeType: 'text');

        $this->assertSame([], $typesUsed);
    }
}
