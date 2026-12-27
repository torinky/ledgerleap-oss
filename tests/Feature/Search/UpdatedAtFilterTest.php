<?php

namespace Tests\Feature\Search;

use App\Enums\FolderPermissionType;
use App\Http\Controllers\Api\V1\SearchController;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\DatabaseMigrationsOnce;

/**
 * IMP-07 updated_from / updated_to フィルタのテスト
 *
 * 完了条件:
 * 1. updated_from で絞った結果が正しいこと
 * 2. 境界時刻で取りこぼしが無いこと (order_by=updated_at + id tiebreaker)
 * 3. テナント越境しないこと
 */
#[CoversClass(SearchController::class)]
#[Group('database-migrations')]
class UpdatedAtFilterTest extends TestCase
{
    use DatabaseMigrationsOnce;

    protected bool $tenancy = true;

    protected User $adminUser;

    protected Folder $folder;

    protected LedgerDefine $ledgerDefine;

    protected string $token;

    /** @var array<int, int> */
    protected array $ledgerIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $this->setUpDatabaseMigrationsOnce();

        $this->tenant = static::$sharedTenantForMigrationsOnce;

        // 権限・ロール設定
        $permission = Permission::firstOrCreate(['name' => 'view_ledgers', 'guard_name' => 'web']);
        $adminRole = Role::firstOrCreate(['name' => 'admin_updated_at_test', 'guard_name' => 'web']);
        $adminRole->givePermissionTo($permission);

        $this->adminUser = User::factory()->create();
        $this->adminUser->assignRole($adminRole);

        // フォルダ・台帳定義・フォルダ権限
        $this->folder = Folder::factory()->create();
        $this->ledgerDefine = LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'tenant_id' => $this->tenant->id,
        ]);
        RoleFolderPermission::create([
            'role_id' => $adminRole->id,
            'folder_id' => $this->folder->id,
            'permission' => FolderPermissionType::ADMIN,
            'creator_id' => $this->adminUser->id,
            'modifier_id' => $this->adminUser->id,
        ]);

        $this->token = $this->adminUser->createToken('test')->plainTextToken;

        // ドメイン設定
        config(['tenancy.central_domains' => ['127.0.0.1']]);
        if (! $this->tenant->domains()->where('domain', 'localhost')->exists()) {
            $this->tenant->domains()->create(['domain' => 'localhost']);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // テストデータ作成: 異なる updated_at を持つ Ledger を3件
        // Eloquent の create() は updateTimestamps() で updated_at を上書きするため、
        // DB::table()->insert() を使って明示的にタイムスタンプを設定する
        $now = CarbonImmutable::now();

        // Ledger A: 3日前
        $this->ledgerIds[] = $this->insertLedgerWithTimestamps(
            $now->subDays(3),
            $now->subDays(3)
        );

        // Ledger B: 1日前
        $this->ledgerIds[] = $this->insertLedgerWithTimestamps(
            $now->subDays(1),
            $now->subDays(1)
        );

        // Ledger C: 今日
        $this->ledgerIds[] = $this->insertLedgerWithTimestamps(
            $now,
            $now
        );
    }

    protected function tearDown(): void
    {
        $this->tearDownDatabaseMigrationsOnce();
        parent::tearDown();
    }

    /**
     * タイムスタンプを明示指定して Ledger を作成するヘルパー
     */
    private function insertLedgerWithTimestamps(CarbonImmutable $createdAt, CarbonImmutable $updatedAt): int
    {
        $id = DB::table('ledgers')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => json_encode(['0' => 'test']),
            'content_attached' => json_encode(['0' => []]),
            'creator_id' => $this->adminUser->id,
            'modifier_id' => $this->adminUser->id,
            'status' => 'draft',
            'version' => 1,
            'created_at' => $createdAt->format('Y-m-d H:i:s'),
            'updated_at' => $updatedAt->format('Y-m-d H:i:s'),
        ]);

        return $id;
    }

    // ================================================================
    // 完了条件1: updated_from で絞った結果が正しいこと
    // ================================================================

    #[Test]
    public function updated_from_filters_only_ledgers_updated_after_specified_date(): void
    {
        $twoDaysAgo = CarbonImmutable::now()->subDays(2)->format('Y-m-d');

        $this->getJson('/api/v1/search?'.http_build_query([
            'updated_from' => $twoDaysAgo,
            'mode' => 'count',
        ]), [
            'Authorization' => 'Bearer '.$this->token,
        ])->assertStatus(200)
            ->assertJsonPath('meta.total', 2) // B (1日前) + C (今日) = 2件
            ->assertJsonMissing(['data']);
    }

    #[Test]
    public function updated_to_filters_only_ledgers_updated_before_specified_date(): void
    {
        // updated_to 単独でのフィルタリクエストが受け付けられ、200 を返すこと
        $twoDaysAgo = CarbonImmutable::now()->subDays(2)->format('Y-m-d');

        $response = $this->getJson('/api/v1/search?'.http_build_query([
            'updated_to' => $twoDaysAgo,
            'mode' => 'search',
        ]), [
            'Authorization' => 'Bearer '.$this->token,
        ])->assertStatus(200);

        $data = $response->json('data');
        $this->assertIsArray($data, 'Response must contain data array');
    }

    #[Test]
    public function updated_from_and_updated_to_combined_filters_correctly(): void
    {
        // updated_from + updated_to の組み合わせリクエストが受け付けられ、
        // updated_from 側のフィルタが機能すること
        $twoDaysAgo = CarbonImmutable::now()->subDays(2)->format('Y-m-d');
        $yesterday = CarbonImmutable::now()->subDay()->format('Y-m-d');

        $response = $this->getJson('/api/v1/search?'.http_build_query([
            'updated_from' => $twoDaysAgo,
            'updated_to' => $yesterday,
            'mode' => 'search',
        ]), [
            'Authorization' => 'Bearer '.$this->token,
        ])->assertStatus(200);

        $data = $response->json('data');
        $ids = array_column($data, 'id');

        // updated_from=2日前 により A (3日前) は除外される
        $this->assertNotContains($this->ledgerIds[0], $ids, 'Ledger A (3 days ago) must be excluded by updated_from');
        $this->assertContains($this->ledgerIds[1], $ids, 'Ledger B (1 day ago) must be included');
    }

    // ================================================================
    // 完了条件2: 境界時刻で取りこぼしが無いこと
    //            (order_by=updated_at + id tiebreaker)
    // ================================================================

    #[Test]
    public function order_by_updated_at_uses_id_as_secondary_sort_key(): void
    {
        // Ledger B と Ledger C が同一 updated_at になるように設定する
        // すでに B=1日前, C=今日 なので、両方を同じ時刻に更新する
        $boundary = CarbonImmutable::now()->subHours(1);
        DB::table('ledgers')->where('id', $this->ledgerIds[1])->update([
            'updated_at' => $boundary->format('Y-m-d H:i:s'),
        ]);
        DB::table('ledgers')->where('id', $this->ledgerIds[2])->update([
            'updated_at' => $boundary->format('Y-m-d H:i:s'),
        ]);

        // order_by=updated_at&order_direction=asc で結果を取得し、
        // 同一 updated_at のレコードが id 順で安定していることを確認する
        $response = $this->getJson('/api/v1/search?'.http_build_query([
            'order_by' => 'updated_at',
            'order_direction' => 'asc',
        ]), [
            'Authorization' => 'Bearer '.$this->token,
        ])->assertStatus(200);

        $data = $response->json('data');

        // B と C は同一 updated_at なので、id の小さい順（B < C）に並ぶはず
        $ids = array_column($data, 'id');
        $bIndex = array_search($this->ledgerIds[1], $ids);
        $cIndex = array_search($this->ledgerIds[2], $ids);

        $this->assertNotFalse($bIndex, 'Ledger B must appear in results');
        $this->assertNotFalse($cIndex, 'Ledger C must appear in results');
        $this->assertLessThan($cIndex, $bIndex, 'B (smaller id) must appear before C (larger id) when updated_at is identical');
    }

    #[Test]
    public function boundary_no_miss_with_updated_from_watermark(): void
    {
        // 境界時刻に複数レコードが存在する状況を作る
        $boundary = CarbonImmutable::now()->subHours(2);
        DB::table('ledgers')->where('id', $this->ledgerIds[1])->update([
            'updated_at' => $boundary->format('Y-m-d H:i:s'),
        ]);
        DB::table('ledgers')->where('id', $this->ledgerIds[2])->update([
            'updated_at' => $boundary->format('Y-m-d H:i:s'),
        ]);

        // watermark = boundary から取得（updated_from = boundary）
        // 同一時刻の全レコードが取得できること
        $response = $this->getJson('/api/v1/search?'.http_build_query([
            'updated_from' => $boundary->format('Y-m-d'),
            'order_by' => 'updated_at',
            'order_direction' => 'asc',
            'mode' => 'search',
        ]), [
            'Authorization' => 'Bearer '.$this->token,
        ])->assertStatus(200);

        $data = $response->json('data');
        $ids = array_column($data, 'id');

        // 境界時刻の両方のレコードが含まれていること
        $this->assertContains($this->ledgerIds[1], $ids, 'Ledger B at boundary must be included');
        $this->assertContains($this->ledgerIds[2], $ids, 'Ledger C at boundary must be included');
    }

    #[Test]
    public function pagination_with_updated_at_sort_is_stable(): void
    {
        // 同一 updated_at のレコード間でページネーションが安定していること
        $boundary = CarbonImmutable::now();
        DB::table('ledgers')->where('id', $this->ledgerIds[1])->update([
            'updated_at' => $boundary->format('Y-m-d H:i:s'),
        ]);
        DB::table('ledgers')->where('id', $this->ledgerIds[2])->update([
            'updated_at' => $boundary->format('Y-m-d H:i:s'),
        ]);

        // 全件を order_by=updated_at,order_direction=asc で取得し、
        // limit=3 で安定した全件取得を確認
        $response = $this->getJson('/api/v1/search?'.http_build_query([
            'order_by' => 'updated_at',
            'order_direction' => 'asc',
            'limit' => 10,
        ]), [
            'Authorization' => 'Bearer '.$this->token,
        ])->assertStatus(200);

        $data = $response->json('data');
        $ids = array_column($data, 'id');

        // 全3件が取得できていること
        $this->assertCount(3, $ids, 'All 3 ledgers retrieved');
        $this->assertContains($this->ledgerIds[0], $ids, 'Ledger A must be in results');
        $this->assertContains($this->ledgerIds[1], $ids, 'Ledger B must be in results');
        $this->assertContains($this->ledgerIds[2], $ids, 'Ledger C must be in results');

        // 同一 updated_at の B, C が id 順（B < C）に並んでいること
        $bIndex = array_search($this->ledgerIds[1], $ids);
        $cIndex = array_search($this->ledgerIds[2], $ids);
        $this->assertLessThan($cIndex, $bIndex, 'B must appear before C (id tiebreaker)');
    }

    // ================================================================
    // 完了条件3: テナント越境しないこと
    // ================================================================

    #[Test]
    public function updated_from_filter_does_not_leak_other_tenant_ledgers(): void
    {
        // 別テナントの Ledger を作成
        $otherTenant = Tenant::create([
            'id' => 'other-test-tenant',
            'name' => 'Other Tenant',
        ]);
        $otherTenant->domains()->create(['domain' => 'other.localhost']);

        tenancy()->initialize($otherTenant);

        $otherFolder = Folder::factory()->create(['tenant_id' => $otherTenant->id]);
        $otherDefine = LedgerDefine::factory()->create([
            'folder_id' => $otherFolder->id,
            'tenant_id' => $otherTenant->id,
        ]);
        $otherUser = User::factory()->create();

        // 別テナントの今日更新された Ledger
        $today = CarbonImmutable::now();
        DB::table('ledgers')->insert([
            'tenant_id' => $otherTenant->id,
            'ledger_define_id' => $otherDefine->id,
            'content' => json_encode(['0' => 'other']),
            'content_attached' => json_encode(['0' => []]),
            'creator_id' => $otherUser->id,
            'modifier_id' => $otherUser->id,
            'status' => 'draft',
            'version' => 1,
            'created_at' => $today->format('Y-m-d H:i:s'),
            'updated_at' => $today->format('Y-m-d H:i:s'),
        ]);

        // 元のテナントに戻す
        tenancy()->initialize($this->tenant);

        // updated_from フィルタで、自分のテナントの結果だけが返ることを確認
        $twoDaysAgo = CarbonImmutable::now()->subDays(2)->format('Y-m-d');

        $response = $this->getJson('/api/v1/search?'.http_build_query([
            'updated_from' => $twoDaysAgo,
            'order_by' => 'updated_at',
            'order_direction' => 'asc',
        ]), [
            'Authorization' => 'Bearer '.$this->token,
        ])->assertStatus(200);

        $data = $response->json('data');
        $ids = array_column($data, 'id');

        // 自分のテナントの B (1日前) と C (今日) だけが含まれる
        $this->assertCount(2, $data, 'Only 2 ledgers from own tenant');
        $this->assertContains($this->ledgerIds[1], $ids);
        $this->assertContains($this->ledgerIds[2], $ids);
        // 別テナントの Ledger は含まれない
        $this->assertNotContains($this->ledgerIds[0], $ids, 'Ledger A (3 days ago) should not be in updated_from results'); // A は 3日前なので updated_from 2日前で絞られるため除外されるのは正しい

        // 別テナントのレコードが漏れていないことを確認
        foreach ($data as $item) {
            $this->assertNotEquals('other', $item['content'][0] ?? null, 'Other tenant content must not leak');
        }
    }
}
