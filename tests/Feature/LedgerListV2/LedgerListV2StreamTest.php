<?php

namespace Tests\Feature\LedgerListV2;

use App\Livewire\Ledger\V2\IndexManager as IndexManagerV2;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Services\Ledger\LedgerListPreferences;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 台帳リスト再設計 S5（#514）: モバイルの段階読み込み（実装計画 決定 10、モック v15 の loadMore と jumpTo）。
 * モバイルの配置ではページャの代わりに、先頭から読み込んだ件数だけを出し、続きを読み込む。
 */
class LedgerListV2StreamTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private Folder $folder;

    private LedgerDefine $defineA;

    private LedgerDefine $defineB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        Livewire::withoutLazyLoading();

        $user = User::factory()->create(['email' => 'st.'.Str::random(8).'@example.com']);
        $root = Folder::factory()->create(['parent_id' => null]);
        $this->folder = Folder::factory()->create(['parent_id' => $root->id]);
        $columns = [['id' => 0, 'name' => 'テキスト', 'type' => 'text', 'order' => 1, 'display_level' => 1]];
        $this->defineA = LedgerDefine::factory()->create(['folder_id' => $this->folder->id, 'column_define' => $columns]);
        $this->defineB = LedgerDefine::factory()->create(['folder_id' => $this->folder->id, 'column_define' => $columns]);

        $this->actingAs($user);
        foreach (['view_ledger_defines', 'ledgerView', 'view_auto_links'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        $user->givePermissionTo(['view_ledger_defines', 'ledgerView', 'view_auto_links']);

        // A は 15 件、B は 8 件（検索語なしなので台帳定義の順に A、B）。
        foreach ([[$this->defineA, 15], [$this->defineB, 8]] as [$define, $times]) {
            foreach (range(1, $times) as $i) {
                Ledger::factory()->create([
                    'ledger_define_id' => $define->id,
                    'content' => [0 => ($i <= 3 ? 'common-term ' : 'other ').$i],
                    'tenant_id' => $this->getTenant()->id,
                ]);
            }
        }
    }

    protected function getTablesToTruncate(): array
    {
        return ['folders', 'ledgers', 'ledger_defines', 'auto_links', 'personal_access_tokens'];
    }

    private function rows(string $html): int
    {
        preg_match_all('/id="ledger-card-(\d+)"/', $html, $m);

        return count(array_unique($m[1]));
    }

    private function mobile()
    {
        return Livewire::withQueryParams([
            'f' => [$this->folder->id], 'l' => [$this->defineA->id, $this->defineB->id], 'cf' => $this->folder->id, 'pp' => 10, 'sh' => 'card',
        ])->test(IndexManagerV2::class, ['shape' => 'card'])->call('resolveStreamMode', true);
    }

    #[Test]
    public function the_mobile_layout_loads_records_in_steps_instead_of_pages(): void
    {
        $component = $this->mobile();

        $component->assertSet('streamMode', 'load')
            ->assertSeeHtml('data-ll-sentinel')
            ->assertSee(__('ledger.stream.load_more'))
            ->assertSee(__('ledger.stream.showing', ['loaded' => 10, 'total' => 23]))
            ->assertSee(__('ledger.stream.cont_next', ['from' => 11, 'to' => 15]));
        $this->assertSame(10, $this->rows($component->html()));

        $component->call('loadMore');
        $this->assertSame(20, $this->rows($component->html()));

        $component->call('loadMore');
        $this->assertSame(23, $this->rows($component->html()));
        $component->assertSee(__('ledger.stream.all_shown', ['total' => 23]))->assertDontSee(__('ledger.stream.load_more'));
    }

    #[Test]
    public function the_later_defines_are_listed_and_jumping_loads_up_to_that_define(): void
    {
        app(LedgerListPreferences::class)->save(auth()->user(), ['columns' => [$this->defineB->id => ['folded' => true]]]);
        $component = $this->mobile();

        $component->assertSeeHtml('data-ll-later')
            ->assertSee(__('ledger.stream.later'))
            ->assertSeeHtml('wire:click="jumpToDefine('.$this->defineB->id.')"');

        // B の先頭は 16 件目。B の 1 回分（8 件）まで読み込み、たたんでいれば開き、見出しまで送る合図を出す。
        $component->call('jumpToDefine', $this->defineB->id)
            ->assertSet('loaded', 23)
            ->assertDispatched('ll-scroll-to-define', id: $this->defineB->id)
            ->assertDontSeeHtml('data-ll-later');
        $this->assertFalse(app(LedgerListPreferences::class)->forUser(auth()->user()->fresh())['columns'][$this->defineB->id]['folded'] ?? false);
        $this->assertSame(23, $this->rows($component->html()));
    }

    #[Test]
    public function changing_the_conditions_starts_loading_from_the_top_again(): void
    {
        $component = $this->mobile()->call('loadMore')->assertSet('loaded', 20);

        $component->set('search', 'common-term');

        $component->assertSet('loaded', 0)->assertSet('totalRecords', 6);
    }

    #[Test]
    public function the_desktop_layout_keeps_the_pager_and_ignores_load_more(): void
    {
        $component = $this->mobile()->call('resolveStreamMode', false);

        $component->assertSet('streamMode', 'pages')
            ->assertDontSeeHtml('data-ll-sentinel')
            ->call('loadMore')->assertSet('loaded', 0);
        $this->assertSame(10, $this->rows($component->html()));
    }

    #[Test]
    public function loading_stops_at_the_limit_and_defines_beyond_it_are_not_offered(): void
    {
        // 上限 10 件。A（15 件）の途中で止まり、B（開始は 16 件目）は「このあとの台帳」に出さず、飛んでも何も変えない。
        config(['ledgerleap.ledger_list_v2_load_max' => 10]);
        $component = $this->mobile();

        $component->assertSee(__('ledger.stream.limit', ['max' => 10]))
            ->assertDontSeeHtml('wire:click="loadMore"')
            ->assertDontSeeHtml('data-ll-later');
        $component->call('loadMore')->assertSet('loaded', 10);
        $component->call('jumpToDefine', $this->defineB->id)->assertSet('loaded', 10)->assertNotDispatched('ll-scroll-to-define');
        $this->assertSame(10, $this->rows($component->html()));
    }
}
