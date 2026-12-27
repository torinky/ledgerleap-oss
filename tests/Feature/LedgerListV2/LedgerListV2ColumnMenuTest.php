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
 * 台帳リスト再設計 S5（#514）: 新一覧の列見出しの ⋮ メニュー（モック v15 の thmenu）。
 * 絞り込み、昇順、降順、左に固定、非表示を出す。並びの向きはメニューから直接指定でき、
 * 先頭固定は既存の数値モデル（LedgerListPreferences::pin）のまま扱う。
 */
class LedgerListV2ColumnMenuTest extends TestCase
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
    public function the_column_menu_offers_filter_sort_pin_and_hide(): void
    {
        $html = $this->renderPage()->html();

        $this->assertStringContainsString(__('ledger.v2_grid.column_menu.filter'), $html);
        $this->assertStringContainsString(__('ledger.v2_grid.column_menu.asc'), $html);
        $this->assertStringContainsString(__('ledger.v2_grid.column_menu.desc'), $html);
        $this->assertStringContainsString(__('ledger.v2_grid.column_menu.pin'), $html);
        $this->assertStringContainsString(__('ledger.v2_grid.column_menu.hide'), $html);
        // メニューの操作は共有の Livewire メソッドへ届く。
        $this->assertStringContainsString("wire:click=\"sortColumn('content->0', 'asc'", $html);
        $this->assertStringContainsString("wire:click=\"sortColumn('content->0', 'desc'", $html);
        $this->assertStringContainsString('wire:click="toggleColumn('.$this->define->id.', 0)"', $html);
        // 未固定の列では「この列まで左に固定」（先頭固定の数は 1）。
        $this->assertStringContainsString('wire:click="setColumnPin('.$this->define->id.', 1)"', $html);
    }

    #[Test]
    public function the_direction_is_set_explicitly_and_an_unknown_direction_is_ignored(): void
    {
        $component = $this->renderPage();

        $component->call('sortColumn', 'content->0', 'desc', 'テキスト')
            ->assertSet('orderBy', 'content->0')
            ->assertSet('orderAsc', false);

        // 同じ列で昇順に切り替える。メニューは向きをトグルせず、指定した向きをそのまま使う。
        $component->call('sortColumn', 'content->0', 'asc', 'テキスト')
            ->assertSet('orderBy', 'content->0')
            ->assertSet('orderAsc', true);

        // 知らない向きは何も変えない。
        $component->call('sortColumn', 'content->0', 'sideways')
            ->assertSet('orderBy', 'content->0')
            ->assertSet('orderAsc', true);
    }

    #[Test]
    public function a_pinned_column_shows_the_pin_and_offers_to_release_it(): void
    {
        app(LedgerListPreferences::class)->save(auth()->user(), ['columns' => [$this->define->id => ['pin' => 1]]]);

        $component = $this->renderPage();
        $html = $component->html();

        $this->assertStringContainsString(__('ledger.v2_grid.column_menu.pinned'), $html);
        $this->assertStringContainsString(__('ledger.v2_grid.column_menu.unpin'), $html);
        // 固定済みの列を外すと、手前（0 列）まで戻る。
        $this->assertStringContainsString('wire:click="setColumnPin('.$this->define->id.', 0)"', $html);

        // 列マネージャの固定の数も同じ設定を読む。
        $component->assertSee(__('ledger.column_prefs.title'));
    }

    #[Test]
    public function the_pin_action_disappears_after_the_pin_limit(): void
    {
        // 固定できるのは先頭から PIN_MAX 列まで。4 列目以降はメニューに「左に固定」を出さない。
        $fourColumns = collect(range(1, LedgerListPreferences::PIN_MAX + 1))
            ->map(fn ($i) => ['id' => $i, 'name' => '列'.$i, 'type' => 'text', 'order' => $i, 'display_level' => 1])
            ->all();
        $this->define->update(['column_define' => $fourColumns]);

        $html = $this->renderPage()->html();

        // 先頭の 3 列はこの列まで固定（1、2、3）を出す。
        $this->assertStringContainsString('wire:click="setColumnPin('.$this->define->id.', 1)"', $html);
        $this->assertStringContainsString('wire:click="setColumnPin('.$this->define->id.', 2)"', $html);
        $this->assertStringContainsString('wire:click="setColumnPin('.$this->define->id.', 3)"', $html);
        // 4 列目（index 3 == PIN_MAX）は出さない。
        $this->assertStringNotContainsString('wire:click="setColumnPin('.$this->define->id.', 4)"', $html);
    }
}
