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
 * 台帳リスト再設計 S4（#513）: 利用者設定（表示 5 段、文字の大きさ、一覧の形、列の表示と幅と固定）。
 * 値は許す範囲へ丸めて users.ui_preferences に保存し、次の表示で読み込む。
 */
class LedgerListPreferencesTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private User $user;

    private Folder $folder;

    private LedgerDefine $define;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        Livewire::withoutLazyLoading();

        $this->user = User::factory()->create(['email' => 'pf.'.Str::random(8).'@example.com']);
        $root = Folder::factory()->create(['parent_id' => null]);
        $this->folder = Folder::factory()->create(['parent_id' => $root->id]);
        $this->define = LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'workflow_enabled' => false,
            'column_define' => [
                ['id' => 0, 'name' => '列ゼロ', 'type' => 'text', 'order' => 1, 'display_level' => 1],
                ['id' => 1, 'name' => '列イチ', 'type' => 'text', 'order' => 2, 'display_level' => 1],
            ],
        ]);
        Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => 'ゼロの値', 1 => 'イチの値'],
            'tenant_id' => $this->getTenant()->id,
        ]);

        $this->actingAs($this->user);
        foreach (['view_ledger_defines', 'ledgerView', 'view_auto_links'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        $this->user->givePermissionTo(['view_ledger_defines', 'ledgerView', 'view_auto_links']);
    }

    protected function getTablesToTruncate(): array
    {
        return ['folders', 'ledgers', 'ledger_defines', 'auto_links', 'personal_access_tokens'];
    }

    private function v2(array $query = [])
    {
        return Livewire::withQueryParams($query + ['f' => [$this->folder->id], 'l' => [$this->define->id], 'cf' => $this->folder->id])
            ->test(IndexManagerV2::class, ['shape' => 'table']);
    }

    #[Test]
    public function values_are_rounded_to_the_allowed_range(): void
    {
        $service = app(LedgerListPreferences::class);

        $n = $service->normalize([
            'density' => 'giant',
            'text_size' => 'huge',
            'shape' => 'cube',
            'file_mode' => 'poster',
            'columns' => [
                $this->define->id => ['hidden' => ['3', 'x', 3], 'widths' => [0 => 5, 1 => 99999, 'x' => 100], 'pin' => 99],
                'bad' => ['hidden' => [1]],
            ],
        ]);

        $this->assertSame('standard', $n['density']);
        $this->assertSame('standard', $n['text_size']);
        $this->assertSame('auto', $n['shape']);
        $this->assertSame(LedgerListPreferences::FILE_MODE_DEFAULT, $n['file_mode']);
        $this->assertSame([3], $n['columns'][$this->define->id]['hidden']);
        $this->assertSame([0 => LedgerListPreferences::WIDTH_MIN, 1 => LedgerListPreferences::WIDTH_MAX], $n['columns'][$this->define->id]['widths']);
        $this->assertSame(LedgerListPreferences::PIN_MAX, $n['columns'][$this->define->id]['pin']);
        $this->assertArrayNotHasKey('bad', $n['columns']);
    }

    #[Test]
    public function the_view_options_are_saved_and_loaded_on_the_next_visit(): void
    {
        $this->v2()->set('density', 'glove')->set('textSize', 'large')->set('shape', 'card')->set('fileMode', 'full');

        $saved = $this->user->fresh()->ui_preferences;
        $this->assertSame('glove', $saved['density']);
        $this->assertSame('large', $saved['text_size']);
        $this->assertSame('card', $saved['shape']);
        $this->assertSame('full', $saved['file_mode']);

        $this->v2()->assertSet('density', 'glove')->assertSet('textSize', 'large')->assertSet('fileMode', 'full');
        Livewire::withQueryParams([])->test(IndexManagerV2::class)->assertSet('shape', 'card');
    }

    #[Test]
    public function the_per_page_is_a_user_preference_with_a_url_override(): void
    {
        $this->v2()->set('perPage', 25);
        $this->assertSame(25, $this->user->fresh()->ui_preferences['per_page']);

        // 次の訪問では保存した件数。URL の ?pp= があればそちらを使う。
        $this->v2()->assertSet('perPage', 25);
        $this->v2(['pp' => 50])->assertSet('perPage', 50);

        // 選択肢以外は既定の 100 に戻る。
        $this->assertSame(100, app(LedgerListPreferences::class)->normalize(['per_page' => 7])['per_page']);
    }

    #[Test]
    public function the_view_selects_live_in_the_user_menu_of_v2_only(): void
    {
        $title = __('ledger.view_options.menu_title');

        $v2 = $this->v2()->assertSeeHtml('data-nav-exclusive-peer  wire:ignore.self');
        foreach (['density', 'textSize', 'shape', 'fileMode', 'perPage'] as $prop) {
            $v2->assertSeeHtml('wire:model.live="'.$prop.'"');
        }
        $v2->assertSee($title);
    }

    #[Test]
    public function a_value_written_by_the_client_outside_the_range_falls_back_to_the_default(): void
    {
        $this->v2()->set('density', 'giant')->assertSet('density', 'standard');
        $this->assertSame('standard', $this->user->fresh()->ui_preferences['density']);
    }

    #[Test]
    public function toggling_a_column_hides_it_and_toggling_again_shows_it(): void
    {
        $this->v2()
            ->assertSeeHtml('data-ll-col="0"')->assertSeeHtml('data-ll-col="1"')
            ->call('toggleColumn', $this->define->id, 0)
            ->assertDontSeeHtml('data-ll-col="0"')->assertSeeHtml('data-ll-col="1"')
            ->call('toggleColumn', $this->define->id, 0)
            ->assertSeeHtml('data-ll-col="0"');

        $this->v2()->call('toggleColumn', $this->define->id, 1);
        $this->v2()->assertDontSeeHtml('data-ll-col="1"')->assertSeeHtml('data-ll-col="0"');
    }

    #[Test]
    public function widths_pin_and_reset_are_saved_per_define(): void
    {
        $component = $this->v2()
            ->call('setColumnWidth', $this->define->id, 0, 5)
            ->call('setColumnPin', $this->define->id, 2);

        $setting = $this->user->fresh()->ui_preferences['columns'][$this->define->id];
        $this->assertSame(LedgerListPreferences::WIDTH_MIN, $setting['widths'][0]);
        $this->assertSame(2, $setting['pin']);
        $component->assertSeeHtml('table-layout: fixed')->assertSeeHtml('data-pin="2"');

        $component->call('resetColumns', $this->define->id)->assertDontSeeHtml('table-layout: fixed')->assertSeeHtml('data-pin="0"');
    }

    #[Test]
    public function resizing_saves_every_data_column_width(): void
    {
        // 1 列だけ保存すると、固定レイアウトで未設定の列が既定幅に揃う。全データ列をまとめて保存する。
        $this->v2()->call('setColumnWidths', $this->define->id, [0 => 240, 1 => 320]);

        $widths = $this->user->fresh()->ui_preferences['columns'][$this->define->id]['widths'];
        $this->assertSame(240, $widths[0]);
        $this->assertSame(320, $widths[1]);
    }

    #[Test]
    public function a_define_without_workflow_has_no_status_column(): void
    {
        $this->v2()
            ->assertSeeHtml('data-has-status="0"')
            ->assertDontSeeHtml('data-ll-cell="status"');
    }

    #[Test]
    public function the_define_header_has_an_info_panel_and_rows_can_expand(): void
    {
        $this->v2()
            ->assertSeeHtml('data-ll-define-info')
            ->assertSeeHtml('data-ll-define-desc')
            ->assertSeeHtml('ll-data-row')
            ->assertSeeHtml('data-ll-detail-row');
    }

    #[Test]
    public function saving_view_options_preserves_other_settings_without_accepting_them_from_the_client(): void
    {
        $other = ['guide' => ['step' => 2]];
        $this->user->forceFill(['ui_preferences' => $other])->save();
        $service = app(LedgerListPreferences::class);

        $saved = $service->save($this->user, [
            'density' => 'tight',
            'guide' => ['step' => 5],
            'unknown' => true,
        ]);

        $this->assertSame('tight', $saved['density']);
        $this->assertArrayNotHasKey('guide', $saved);
        $this->assertArrayNotHasKey('unknown', $saved);
        $this->assertSame($other['guide'], $this->user->ui_preferences['guide'] ?? null);
        $stored = $this->user->fresh()->ui_preferences;
        $this->assertSame($other['guide'], $stored['guide'] ?? null);
        $this->assertArrayNotHasKey('unknown', $stored);
    }

    #[Test]
    public function saving_preferences_does_not_fire_the_user_saved_event(): void
    {
        // User の saved イベントは権限のキャッシュを破棄する。表示の設定で消してはならない。
        $fired = false;
        User::saved(function () use (&$fired) {
            $fired = true;
        });

        app(LedgerListPreferences::class)->save($this->user, ['density' => 'tight']);

        $this->assertFalse($fired);
        $this->assertSame('tight', $this->user->fresh()->ui_preferences['density']);
    }

    #[Test]
    public function folding_hides_the_rows_but_keeps_the_count_and_is_kept_on_the_next_visit(): void
    {
        $component = $this->v2();
        $component->assertSeeHtml('x-data="{ folded: false, descOpen: false, allOpen: false, tagsOpen: false }"')->assertSet('totalRecords', 1);

        // 表示の切り替えは Alpine が行う。サーバは保存だけをして描画しない。
        $component->call('setFold', $this->define->id, true)->assertSet('totalRecords', 1);
        $this->assertTrue(app(LedgerListPreferences::class)->forUser($this->user->fresh())['columns'][$this->define->id]['folded']);

        // 次に開いたときは、初めの描画からたたんだ状態で出す（行は隠し、注記を出す）。
        $next = $this->v2();
        $next->assertSeeHtml('x-data="{ folded: true, descOpen: false, allOpen: false, tagsOpen: false }"')
            ->assertSeeHtml('data-ll-define-body')
            ->assertSee(__('ledger.fold.note', ['count' => 1]));
        $this->assertMatchesRegularExpression('/id="ll-define-body-\d+" x-show="! folded"(?:\s+x-collapse\.duration\.200ms)?\s+style="display: none"/', $next->html());

        // 列の設定を初期に戻してもたたみは保つ。開くと既定に戻り、設定の項目は残らない。
        $next->call('resetColumns', $this->define->id)->assertSeeHtml('x-data="{ folded: true, descOpen: false, allOpen: false, tagsOpen: false }"');
        $next->call('setFold', $this->define->id, false);
        $this->assertArrayNotHasKey($this->define->id, app(LedgerListPreferences::class)->forUser($this->user->fresh())['columns']);
    }

    #[Test]
    public function the_fold_flag_is_read_as_a_boolean(): void
    {
        $service = app(LedgerListPreferences::class);

        $this->assertArrayNotHasKey(5, $service->normalize(['columns' => [5 => ['folded' => 'false']]])['columns']);
        $this->assertTrue($service->normalize(['columns' => [5 => ['folded' => 'true']]])['columns'][5]['folded']);
    }
}
