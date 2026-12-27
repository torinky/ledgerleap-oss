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
 * 台帳リスト再設計 S5（#514）: 列の表示パネルと列の並べ替え（画面の表示順だけ）。
 */
class LedgerListV2ColumnOrderTest extends TestCase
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
            ['id' => 2, 'name' => '備考欄', 'type' => 'text', 'order' => 3, 'display_level' => 1],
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

    private function pref(?User $user = null): array
    {
        return app(LedgerListPreferences::class)->forUser($user ?? auth()->user())['columns'][$this->define->id] ?? [];
    }

    #[Test]
    public function normalize_keeps_a_clean_order_and_drops_default_settings(): void
    {
        $prefs = app(LedgerListPreferences::class);
        $normalized = $prefs->normalize(['columns' => [5 => ['order' => ['2', 0, 2, 'x', 1]]]]);
        $this->assertSame([2, 0, 1], $normalized['columns'][5]['order']);

        $this->assertArrayNotHasKey(5, $prefs->normalize(['columns' => [5 => ['order' => []]]]));
    }

    #[Test]
    public function set_column_order_saves_for_this_user_only_and_drops_unknown_ids(): void
    {
        $other = User::factory()->create();
        $this->renderPage()->call('setColumnOrder', $this->define->id, [2, 99, 0, 1])->assertOk();

        $this->assertSame([2, 0, 1], $this->pref()['order']);
        $this->assertSame([], $this->pref($other));
    }

    #[Test]
    public function headers_follow_the_saved_order_and_new_columns_come_last(): void
    {
        // 列 1 が order に無い（後から足された列）。定義の order 順で後ろに付く。
        app(LedgerListPreferences::class)->save(auth()->user(), ['columns' => [$this->define->id => ['order' => [2, 0]]]]);
        $html = $this->renderPage()->html();
        $header = substr($html, strpos($html, '<table'));

        $pos = fn (string $name) => strpos($header, $name);
        $this->assertLessThan($pos('テキスト'), $pos('備考欄'));
        $this->assertLessThan($pos('数量'), $pos('テキスト'));
    }

    #[Test]
    public function move_column_reorders_through_the_sort_handler_and_reset_clears_it(): void
    {
        $component = $this->renderPage();
        $component->call('moveColumn', $this->define->id.':2', 0);
        $this->assertSame([2, 0, 1], $this->pref()['order']);
        // wire:sort:item は評価されずに文字列のまま届く。引用符が混じっても読める
        $component->call('moveColumn', "'".$this->define->id.":1'", 0);
        $this->assertSame([1, 2, 0], $this->pref()['order']);

        $component->call('resetColumns', $this->define->id);
        $this->assertSame([], $this->pref());
    }

    #[Test]
    public function the_search_band_has_the_columns_panel(): void
    {
        $html = $this->renderPage()->html();

        $this->assertStringContainsString('data-ll-columns-button', $html);
        $this->assertStringContainsString('data-ll-columns-panel', $html);
        $this->assertStringContainsString(__('ledger.column_prefs.reset_default'), $html);
        $this->assertStringContainsString(__('ledger.column_prefs.note'), $html);
        $this->assertStringContainsString('wire:sort="moveColumn"', $html);
        // 値は式として評価されないので、引用符を付けずに「定義ID:列ID」を書く
        $this->assertStringContainsString('wire:sort:item="'.$this->define->id.':0"', $html);
        $this->assertStringContainsString('Lv1', $html);
    }

    #[Test]
    public function normalize_drops_negative_ids_and_caps_the_count(): void
    {
        $prefs = app(LedgerListPreferences::class);
        $this->assertSame([1, 2], $prefs->normalize(['columns' => [5 => ['order' => [-1, 1, 2]]]])['columns'][5]['order']);

        $order = $prefs->normalize(['columns' => [5 => ['order' => range(0, 500)]]])['columns'][5]['order'];
        $this->assertCount(LedgerListPreferences::ORDER_MAX, $order);
    }

    #[Test]
    public function without_view_permission_or_for_an_unknown_define_nothing_is_saved(): void
    {
        $component = $this->renderPage();
        $component->call('setColumnOrder', 999999, [2, 0, 1]);
        $component->call('moveColumn', '999999:2', 0);
        $this->assertSame([], app(LedgerListPreferences::class)->forUser(auth()->user())['columns']);

        auth()->user()->revokePermissionTo('ledgerView');
        auth()->user()->forgetCachedPermissions();
        $component->call('setColumnOrder', $this->define->id, [2, 0, 1]);
        $component->call('moveColumn', $this->define->id.':2', 0);
        $this->assertSame([], $this->pref());
    }

    #[Test]
    public function move_column_keeps_the_seats_of_columns_hidden_by_the_display_level(): void
    {
        $define = LedgerDefine::factory()->create(['folder_id' => $this->folder->id, 'column_define' => [
            ['id' => 0, 'name' => 'A列', 'type' => 'text', 'order' => 1, 'display_level' => 1],
            ['id' => 1, 'name' => 'B列', 'type' => 'text', 'order' => 2, 'display_level' => 3],
            ['id' => 2, 'name' => 'C列', 'type' => 'text', 'order' => 3, 'display_level' => 1],
        ]]);

        Livewire::withQueryParams(['f' => [$this->folder->id], 'l' => [$define->id], 'cf' => $this->folder->id, 'sh' => 'table'])
            ->test(IndexManagerV2::class, ['shape' => 'table'])
            ->set('displayLevel', 1)
            ->call('moveColumn', $define->id.':2', 0);

        // Lv1 の列だけ入れ替わり、Lv3 の列 1 は真ん中の席のまま。
        $order = app(LedgerListPreferences::class)->forUser(auth()->user())['columns'][$define->id]['order'];
        $this->assertSame([2, 1, 0], $order);
    }

    #[Test]
    public function the_pin_follows_the_reordered_first_column(): void
    {
        app(LedgerListPreferences::class)->save(auth()->user(), ['columns' => [$this->define->id => ['pin' => 1, 'order' => [2, 0, 1]]]]);
        $html = $this->renderPage()->html();
        $table = substr($html, strpos($html, '<table'));

        $pin = strpos($table, 'fa-thumbtack text-xs text-primary');
        $this->assertNotFalse($pin);
        // 固定の印は並べ替え後の先頭列（備考欄）の見出しにあり、元の先頭列（テキスト）より前。
        $this->assertGreaterThan(strpos($table, '備考欄'), $pin);
        $this->assertLessThan(strpos($table, 'テキスト'), $pin);
    }
}
