<?php

namespace Tests\Feature\LedgerListV2;

use App\Livewire\Ledger\V2\IndexManager as IndexManagerV2;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Services\Ledger\LedgerListPreferences;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 台帳リスト再設計 S5（#514）: 検索バンド 1 段目の列フィルタ、調整済みバッジ、表示設定へのまとめ。
 */
class LedgerListV2SearchBandToolsTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private Folder $folder;

    private LedgerDefine $define;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        Livewire::withoutLazyLoading();

        $tenant = $this->getTenant();
        $user = User::factory()->create();
        $root = Folder::factory()->create(['parent_id' => null]);
        $this->folder = Folder::factory()->create(['parent_id' => $root->id]);
        $columns = [
            ['id' => 0, 'name' => 'テキスト', 'type' => 'text', 'order' => 1, 'display_level' => 1],
            ['id' => 1, 'name' => '数量', 'type' => 'number', 'order' => 2, 'display_level' => 1],
        ];
        $this->define = LedgerDefine::factory()->create(['folder_id' => $this->folder->id, 'column_define' => $columns]);

        $this->actingAs($user);
        foreach (['view_ledger_defines', 'ledgerView', 'view_auto_links'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        $user->givePermissionTo(['view_ledger_defines', 'ledgerView', 'view_auto_links']);

        Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => 'あいうえお', 1 => 12],
            'tenant_id' => $tenant->id,
        ]);
    }

    protected function getTablesToTruncate(): array
    {
        return ['folders', 'ledgers', 'ledger_defines', 'auto_links', 'personal_access_tokens'];
    }

    private function renderPage(): Testable
    {
        return Livewire::withQueryParams([
            'f' => [$this->folder->id], 'l' => [$this->define->id], 'cf' => $this->folder->id, 'sh' => 'table',
        ])->test(IndexManagerV2::class, ['shape' => 'table']);
    }

    #[Test]
    public function normalize_column_filter_defaults_to_true_and_reads_booleans(): void
    {
        $prefs = app(LedgerListPreferences::class);
        $this->assertTrue($prefs->normalize([])['column_filter']);
        $this->assertTrue($prefs->normalize(['column_filter' => 'x'])['column_filter']);
        $this->assertFalse($prefs->normalize(['column_filter' => false])['column_filter']);
        $this->assertFalse($prefs->normalize(['column_filter' => '0'])['column_filter']);
    }

    #[Test]
    public function toggle_saves_and_next_visit_restores_it(): void
    {
        $this->renderPage()->assertSet('columnFilter', true)->call('toggleColumnFilter')->assertSet('columnFilter', false);
        $this->assertFalse(app(LedgerListPreferences::class)->forUser(auth()->user())['column_filter']);

        $this->renderPage()->assertSet('columnFilter', false)->call('toggleColumnFilter')->assertSet('columnFilter', true);
        $this->assertTrue(app(LedgerListPreferences::class)->forUser(auth()->user())['column_filter']);
    }

    #[Test]
    public function shell_data_attribute_and_button_state_follow_the_setting(): void
    {
        $component = $this->renderPage();
        $component->assertSeeHtml('data-colfilter="1"')->assertSeeHtml('aria-pressed="true"');
        $component->assertSeeHtml('title="'.__('ledger.column_prefs.column_filter_title').'"');

        $component->call('toggleColumnFilter')->assertSeeHtml('data-colfilter="0"');
        $this->assertStringContainsString('data-ll-colfilter-button', $component->html());
    }

    #[Test]
    public function filled_column_filter_is_marked_so_css_keeps_it_visible(): void
    {
        $component = $this->renderPage()->call('toggleColumnFilter');
        $this->assertStringNotContainsString('data-ll-colfilter-on', $component->html());

        $component->call('updateFilterFromChild', '0', 'あい', $this->define->id);
        $this->assertStringContainsString('data-ll-colfilter-on', $component->html());
    }

    #[Test]
    public function adjusted_badge_shows_only_when_hidden_or_order_is_set(): void
    {
        $this->assertStringNotContainsString('data-ll-level-adjusted', $this->renderPage()->html());

        $prefs = app(LedgerListPreferences::class);
        $prefs->save(auth()->user(), ['columns' => [$this->define->id => ['hidden' => [1]]]]);
        $this->renderPage()->assertSeeHtml('data-ll-level-adjusted')->assertSeeHtml('data-ll-tools-adjusted')->assertSee(__('ledger.column_prefs.level_adjusted'));

        $prefs->save(auth()->user(), ['columns' => [$this->define->id => ['hidden' => [], 'order' => [1, 0]]]]);
        $this->renderPage()->assertSeeHtml('data-ll-level-adjusted');

        // 幅だけの変更は列の構成を変えていないので出さない
        $prefs->save(auth()->user(), ['columns' => [$this->define->id => ['hidden' => [], 'order' => [], 'widths' => [0 => 200]]]]);
        $this->assertStringNotContainsString('data-ll-level-adjusted', $this->renderPage()->html());
    }

    #[Test]
    public function tools_button_bundles_the_four_items(): void
    {
        $html = $this->renderPage()->html();
        $this->assertStringContainsString('data-ll-tools-button', $html);
        $this->assertStringContainsString('toolsOpen', $html);
        $this->assertStringContainsString(__('ledger.column_prefs.tools'), $html);
        // 表示 Lv、列の表示、保存の 3 つが束ね対象（列フィルタは利用者メニューへ移した、#514 §5-17）
        $this->assertSame(3, substr_count($html, 'll-tool-item'));
        $this->assertStringContainsString(__('ledger.column_prefs.level_title'), $html);
    }
}
