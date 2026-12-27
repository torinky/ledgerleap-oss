<?php

namespace Tests\Feature\LedgerListV2;

use App\Livewire\Ledger\IndexManager as LegacyIndexManager;
use App\Livewire\Ledger\V2\IndexManager as IndexManagerV2;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Services\RagSearchService;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\FakesUnavailableEmbeddingService;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 台帳リスト再設計 S4（#513）: 旧一覧と新一覧が、同じ条件で同じ記録を同じ順で返す。
 * 両者は記録の取得を共有サービス（LedgerListQuery、LedgerListRecords）で行うため、
 * 条件ごとに表示される記録の ID の並びを突き合わせる。
 */
class LedgerListEquivalenceTest extends TestCase
{
    use FakesUnavailableEmbeddingService;
    use RefreshDatabaseWithTenant;

    private Folder $folder;

    private LedgerDefine $define;

    /** @var array<string, Ledger> */
    private array $ledgers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeUnavailableEmbeddingService();
        $this->setUpRefreshDatabaseWithTenant();
        Livewire::withoutLazyLoading();

        $tenant = $this->getTenant();
        $user = User::factory()->create(['email' => 'eq.'.Str::random(8).'@example.com']);
        $root = Folder::factory()->create(['parent_id' => null]);
        $this->folder = Folder::factory()->create(['parent_id' => $root->id]);
        $this->define = LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'column_define' => [
                ['id' => 0, 'name' => 'テキスト', 'type' => 'text', 'order' => 1, 'display_level' => 1],
            ],
        ]);

        $this->actingAs($user);
        foreach (['view_ledger_defines', 'ledgerView', 'view_auto_links'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        $user->givePermissionTo(['view_ledger_defines', 'ledgerView', 'view_auto_links']);

        foreach (['alpha' => 'common-term alpha', 'beta' => 'common-term beta', 'gamma' => 'unrelated gamma'] as $key => $text) {
            $this->ledgers[$key] = Ledger::factory()->create([
                'ledger_define_id' => $this->define->id,
                'content' => [0 => $text],
                'tenant_id' => $tenant->id,
            ]);
        }
    }

    protected function getTablesToTruncate(): array
    {
        return ['folders', 'ledgers', 'ledger_defines', 'auto_links', 'personal_access_tokens'];
    }

    /** @return array<int, int> 画面に出た記録の ID を、出た順に並べる */
    private function shownIds(string $html): array
    {
        preg_match_all('/id="ledger-row-(\d+)"/', $html, $m);

        return array_values(array_unique(array_map('intval', $m[1])));
    }

    /** @return array<string, mixed> */
    private function params(array $extra = []): array
    {
        return $extra + ['f' => [$this->folder->id], 'l' => [$this->define->id], 'cf' => $this->folder->id];
    }

    private function legacyIds(array $params): array
    {
        $html = Livewire::withQueryParams($params)->test(LegacyIndexManager::class)->html();

        // 旧一覧の記録の表は子コンポーネント（RecordsTable）の描画に含まれる。
        return $this->shownIds($html);
    }

    private function v2Ids(array $params): array
    {
        $html = Livewire::withQueryParams($params + ['sh' => 'table'])->test(IndexManagerV2::class, ['shape' => 'table'])->html();

        return $this->shownIds($html);
    }

    #[Test]
    public function the_selected_folder_shows_the_same_records(): void
    {
        $legacy = $this->legacyIds($this->params());
        $v2 = $this->v2Ids($this->params());

        $this->assertNotEmpty($v2, '新一覧に記録が出ていない');
        $this->assertEqualsCanonicalizing($legacy, $v2);
        $this->assertCount(3, $v2);
    }

    #[Test]
    public function a_keyword_narrows_both_screens_to_the_same_records(): void
    {
        $params = $this->params(['q' => 'common-term']);
        $legacy = $this->legacyIds($params);
        $v2 = $this->v2Ids($params);

        $this->assertEqualsCanonicalizing($legacy, $v2);
        $this->assertEqualsCanonicalizing([$this->ledgers['alpha']->id, $this->ledgers['beta']->id], $v2);
    }

    #[Test]
    public function the_order_is_the_same_on_both_screens(): void
    {
        $params = $this->params(['sort' => 'updated_at', 'dir' => 'asc']);

        $legacy = $this->legacyIds($params);

        $this->assertCount(3, $legacy);
        $this->assertSame($legacy, $this->v2Ids($params));
    }

    #[Test]
    public function a_column_filter_narrows_both_screens_to_the_same_records(): void
    {
        // #519（S7）の同値テスト: 列フィルタ（URL `filter`、キーは列 ID）
        $params = $this->params(['filter' => [0 => 'common-term']]);
        $legacy = $this->legacyIds($params);
        $v2 = $this->v2Ids($params);

        $this->assertEqualsCanonicalizing($legacy, $v2);
        $this->assertEqualsCanonicalizing([$this->ledgers['alpha']->id, $this->ledgers['beta']->id], $v2);
    }

    #[Test]
    public function a_status_filter_narrows_both_screens_to_the_same_records(): void
    {
        // #519（S7）の同値テスト: ステータス（URL `status`）
        \DB::table('ledgers')->where('id', $this->ledgers['beta']->id)->update(['status' => 'approved']);

        $params = $this->params(['status' => 'approved']);
        $legacy = $this->legacyIds($params);
        $v2 = $this->v2Ids($params);

        $this->assertEqualsCanonicalizing($legacy, $v2);
        $this->assertEqualsCanonicalizing([$this->ledgers['beta']->id], $v2);
    }

    #[Test]
    public function a_semantic_search_shows_the_same_records_in_the_same_order(): void
    {
        config(['rag.enabled' => true]);
        $alpha = $this->ledgers['alpha']->id;
        $beta = $this->ledgers['beta']->id;
        $this->mock(RagSearchService::class)
            ->shouldReceive('searchLedgers')
            ->zeroOrMoreTimes()
            ->andReturn([
                ['ledger_id' => $beta, 'max_score' => 0.42],
                ['ledger_id' => $alpha, 'max_score' => 0.91],
            ]);

        $params = $this->params(['q' => '類似', 'sem' => 1, 'sort' => 'semantic_score', 'dir' => 'desc']);
        $legacy = $this->legacyIds($params);

        $this->assertEqualsCanonicalizing([$alpha, $beta], $legacy);
        $this->assertSame($legacy, $this->v2Ids($params));
    }
}
