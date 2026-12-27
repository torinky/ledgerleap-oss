<?php

namespace Tests\Feature\LedgerListV2;

use App\Livewire\Ledger\V2\IndexManager as IndexManagerV2;
use App\Models\Folder;
use App\Models\User;
use App\Services\Ledger\LedgerListPreferences;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 台帳リスト再設計 S5（#514）: フォルダドロワーの幅の変更と利用者ごとの保存。
 * 幅は users.ui_preferences の drawer_width（利用者ごと、全体で 1 つ）に持ち、範囲は丸める。
 */
class LedgerListV2DrawerWidthTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        Livewire::withoutLazyLoading();

        $user = User::factory()->create();
        $root = Folder::factory()->create(['parent_id' => null]);
        Folder::factory()->create(['parent_id' => $root->id]);
        $this->actingAs($user);
    }

    protected function getTablesToTruncate(): array
    {
        return ['folders', 'ledgers', 'ledger_defines', 'auto_access_tokens', 'personal_access_tokens'];
    }

    #[Test]
    public function the_default_width_is_used_when_nothing_is_saved(): void
    {
        $this->assertSame(
            LedgerListPreferences::DRAWER_WIDTH_DEFAULT,
            app(LedgerListPreferences::class)->forUser(auth()->user())['drawer_width']
        );
    }

    #[Test]
    public function the_width_is_clamped_to_the_allowed_range(): void
    {
        $prefs = app(LedgerListPreferences::class);

        $this->assertSame(LedgerListPreferences::DRAWER_WIDTH_MIN, $prefs->normalize(['drawer_width' => 10])['drawer_width']);
        $this->assertSame(LedgerListPreferences::DRAWER_WIDTH_MAX, $prefs->normalize(['drawer_width' => 5000])['drawer_width']);
        $this->assertSame(LedgerListPreferences::DRAWER_WIDTH_DEFAULT, $prefs->normalize(['drawer_width' => 'wide'])['drawer_width']);
    }

    #[Test]
    public function the_component_saves_the_width_and_keeps_the_other_preferences(): void
    {
        $user = auth()->user();
        app(LedgerListPreferences::class)->save($user, ['density' => 'glove']);

        Livewire::test(IndexManagerV2::class)
            ->assertSet('drawerWidth', LedgerListPreferences::DRAWER_WIDTH_DEFAULT)
            ->call('setDrawerWidth', 420)
            ->assertSet('drawerWidth', 420);

        $saved = app(LedgerListPreferences::class)->forUser($user);
        $this->assertSame(420, $saved['drawer_width']);
        // 幅の保存で他の設定を落とさない。
        $this->assertSame('glove', $saved['density']);
    }

    #[Test]
    public function a_write_outside_the_range_is_clamped_on_save(): void
    {
        $component = Livewire::test(IndexManagerV2::class);

        $component->call('setDrawerWidth', 99999)->assertSet('drawerWidth', LedgerListPreferences::DRAWER_WIDTH_MAX);
        $component->call('setDrawerWidth', 1)->assertSet('drawerWidth', LedgerListPreferences::DRAWER_WIDTH_MIN);
    }

    #[Test]
    public function the_drawer_does_not_carry_an_inline_width_so_the_mobile_rule_can_win(): void
    {
        // 幅は CSS（.ll-m-drawer の desktop 規則とモバイルの 100%）で決める。
        // インライン style で width を書くと、モバイルの全幅シートを上書きしてしまう。
        $html = Livewire::test(IndexManagerV2::class)->html();

        $this->assertStringContainsString('data-ll-drawer', $html);
        $this->assertStringNotContainsString('style="width: var(--ll-drawer-w)"', $html);
        // 保存した幅を :root の初期値として出す。
        $this->assertStringContainsString('--ll-drawer-w: '.LedgerListPreferences::DRAWER_WIDTH_DEFAULT.'px', $html);
    }

    #[Test]
    public function the_read_pane_width_is_saved_the_same_way_and_both_handles_share_one_part(): void
    {
        $user = auth()->user();
        $component = Livewire::test(IndexManagerV2::class)
            ->assertSet('readWidth', LedgerListPreferences::READ_WIDTH_DEFAULT)
            ->call('setReadWidth', 700)
            ->assertSet('readWidth', 700);
        $this->assertSame(700, app(LedgerListPreferences::class)->forUser($user)['read_width']);
        // 範囲外は丸める。保存は他の設定を落とさず、ドロワーの幅とも別。
        $component->call('setReadWidth', 99999)->assertSet('readWidth', LedgerListPreferences::READ_WIDTH_MAX);
        $component->call('setReadWidth', 1)->assertSet('readWidth', LedgerListPreferences::READ_WIDTH_MIN);
        $this->assertSame(LedgerListPreferences::DRAWER_WIDTH_DEFAULT, app(LedgerListPreferences::class)->forUser($user)['drawer_width']);

        // つまみは同じ部品（data-ll-resize）で、読むパネルは左の縁、ドロワーは右の縁。
        $html = $component->html();
        $this->assertSame(2, substr_count($html, 'data-ll-resize '));
        $this->assertStringContainsString('data-ll-resize-edge="left"', $html);
        $this->assertStringContainsString('data-ll-resize-edge="right"', $html);
        $this->assertStringContainsString('--ll-rp-w: ', $html);
    }
}
