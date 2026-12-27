<?php

namespace Tests\Feature\LedgerListV2;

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
 * 台帳リスト再設計 S5 item3（#514）: レコード先頭のスコアの帯。
 * 意味検索オンなら意味的類似度（semantic）、そうでなければ総合スコア（composite）を、
 * 左縁の帯の濃さで示す。色相はモードのクラス（ll-band--semantic / ll-band--composite）が決める。
 * スコアが無ければ帯を出さない。行とセルのホバーは CSS のみで、ここでは検証しない（ブラウザ確認）。
 */
class LedgerListV2ScoreBandTest extends TestCase
{
    use FakesUnavailableEmbeddingService;
    use RefreshDatabaseWithTenant;

    private Folder $folder;

    private LedgerDefine $define;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeUnavailableEmbeddingService();
        $this->setUpRefreshDatabaseWithTenant();
        Livewire::withoutLazyLoading();

        $tenant = $this->getTenant();
        $user = User::factory()->create(['email' => 'band.'.Str::random(8).'@example.com']);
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
    }

    protected function getTablesToTruncate(): array
    {
        return ['folders', 'ledgers', 'ledger_defines', 'auto_links', 'personal_access_tokens'];
    }

    private function makeRecord(array $attrs = []): Ledger
    {
        return Ledger::factory()->create($attrs + [
            'ledger_define_id' => $this->define->id,
            'content' => [0 => 'some content'],
            'tenant_id' => $this->getTenant()->id,
        ]);
    }

    private function v2(array $extra = [], string $shape = 'table')
    {
        $params = $extra + ['f' => [$this->folder->id], 'l' => [$this->define->id], 'cf' => $this->folder->id, 'pp' => 10, 'sh' => $shape];

        return Livewire::withQueryParams($params)->test(IndexManagerV2::class, ['shape' => $shape]);
    }

    #[Test]
    public function a_positive_composite_score_draws_the_composite_band_on_the_leading_cell(): void
    {
        $this->makeRecord(['composite_score' => 60]);

        $this->v2()
            ->assertSeeHtml('ll-band--composite')
            ->assertSeeHtml('--ll-band-strength: 66%');
    }

    #[Test]
    public function the_card_shape_draws_the_same_band_on_its_left_edge(): void
    {
        $this->makeRecord(['composite_score' => 60]);

        $this->v2([], 'card')
            ->assertSeeHtml('ll-band--composite')
            ->assertSeeHtml('--ll-band-strength: 66%');
    }

    #[Test]
    public function the_band_is_absent_when_there_is_no_score(): void
    {
        $this->makeRecord(); // composite_score は既定の 0

        $this->v2()->assertDontSeeHtml('ll-band');
    }

    #[Test]
    public function semantic_search_draws_the_semantic_band_instead(): void
    {
        config(['rag.enabled' => true]);
        $record = $this->makeRecord();
        $this->mock(RagSearchService::class)
            ->shouldReceive('searchLedgers')
            ->zeroOrMoreTimes()
            ->andReturn([
                ['ledger_id' => $record->id, 'max_score' => 0.9],
            ]);

        $this->v2()
            ->set('useSemanticSearch', true)
            ->set('search', '類似')
            ->assertSeeHtml('ll-band--semantic')
            ->assertSeeHtml('--ll-band-strength: 92%')
            ->assertDontSeeHtml('ll-band--composite');
    }
}
