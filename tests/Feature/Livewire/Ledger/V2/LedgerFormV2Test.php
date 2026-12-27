<?php

namespace Tests\Feature\Livewire\Ledger\V2;

use App\Enums\FolderPermissionType;
use App\Enums\LedgerImportMode;
use App\Enums\LedgerImportStatus;
use App\Livewire\Ledger\CreateColumn;
use App\Livewire\Ledger\ModifyColumn;
use App\Livewire\Ledger\V2\FormCreate;
use App\Livewire\Ledger\V2\FormEdit;
use App\Livewire\Ledger\V2\FormSheetHost;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\LedgerImportRun;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Ledger\LedgerListPreferences;
use App\Services\TenantAccessService;
use Illuminate\Support\Env;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 台帳フォーム再設計 F4（#525）の土台。
 * フラグで URL は同じまま出し分けること、シートから直接 mount されても権限を見ること、
 * 同じ入力に対して旧（CreateColumn / ModifyColumn）と新（FormCreate / FormEdit）が同じ記録を作ることを確かめる。
 */
class LedgerFormV2Test extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    protected Ledger $ledger;

    protected Role $role;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();
        $this->allowTenantAccess($this->tenant);

        $owner = User::factory()->create();
        Permission::findOrCreate('view_ledgers', 'web');
        Permission::findOrCreate('update_ledgers', 'web');
        Permission::findOrCreate('create_ledgers', 'web');
        $this->role = Role::findOrCreate('f3-prototype-editor', 'web');
        $this->role->givePermissionTo(['view_ledgers', 'update_ledgers', 'create_ledgers']);
        $owner->assignRole($this->role);

        $folder = Folder::create(['title' => 'F3', 'tenant_id' => $this->tenant->id, 'creator_id' => $owner->id, 'modifier_id' => $owner->id]);
        RoleFolderPermission::create([
            'role_id' => $this->role->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::WRITE,
            'modifier_id' => $owner->id,
        ]);

        $define = LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'tenant_id' => $this->tenant->id,
            'workflow_enabled' => false,
            'column_define' => [new ColumnDefine((object) [
                'id' => 1, 'name' => '設備名', 'type' => 'text', 'order' => 1, 'required' => true,
                'unique' => false, 'options' => [], 'group' => '対象設備', 'file' => null, 'sort_index' => null,
            ])],
        ]);
        $this->ledger = Ledger::factory()->create([
            'ledger_define_id' => $define->id,
            'tenant_id' => $this->tenant->id,
            'content' => [0 => '', 1 => '受変電設備'],
        ]);

        $this->actingAs($owner);
    }

    #[Test]
    public function flag_off_shows_the_old_screens_at_the_same_urls(): void
    {
        config(['ledgerleap.features.ledger_v2' => false]);

        $this->get(route('ledger.edit', ['tenant' => $this->tenant->id, 'ledgerId' => $this->ledger->id]))
            ->assertOk()->assertDontSeeHtml('data-ll-form="edit"');
        $this->get(route('ledger.create', ['tenant' => $this->tenant->id, 'ledgerDefineId' => $this->ledger->ledger_define_id]))
            ->assertOk()->assertDontSeeHtml('data-ll-form="create"');
    }

    #[Test]
    public function flag_on_shows_the_new_form_at_the_same_urls(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);

        $this->get(route('ledger.edit', ['tenant' => $this->tenant->id, 'ledgerId' => $this->ledger->id]))
            ->assertOk()->assertSeeHtml('data-ll-form="edit"')->assertSeeHtml('data-in-sheet="0"');
        $this->get(route('ledger.create', ['tenant' => $this->tenant->id, 'ledgerDefineId' => $this->ledger->ledger_define_id]))
            ->assertOk()->assertSeeHtml('data-ll-form="create"');
        $this->get(route('ledger.duplicate', ['tenant' => $this->tenant->id, 'ledgerId' => $this->ledger->id]))
            ->assertOk()->assertSeeHtml('data-ll-form="create"');
    }

    #[Test]
    public function the_flag_defaults_to_on(): void
    {
        $this->assertTrue((bool) config('ledgerleap.features.ledger_v2'));
    }

    #[Test]
    public function the_single_flag_reads_only_the_current_env_name(): void
    {
        $read = function (array $env): bool {
            $repo = Env::getRepository();
            $names = ['LEDGER_V2_ENABLED', 'LEDGER_LIST_V2_ENABLED', 'LEDGER_FORM_V2_ENABLED'];
            $before = array_map(fn ($n) => $repo->get($n), array_combine($names, $names));
            foreach ($names as $n) {
                $repo->clear($n);
            }
            foreach ($env as $n => $v) {
                $repo->set($n, $v);
            }
            try {
                return (bool) (require config_path('ledgerleap.php'))['features']['ledger_v2'];
            } finally {
                foreach ($names as $n) {
                    $repo->clear($n);
                    if ($before[$n] !== null) {
                        $repo->set($n, $before[$n]);
                    }
                }
            }
        };

        $this->assertTrue($read(['LEDGER_V2_ENABLED' => 'true']));
        $this->assertFalse($read(['LEDGER_V2_ENABLED' => 'false']), 'false で旧の画面へ戻せる');
        $this->assertTrue($read(['LEDGER_LIST_V2_ENABLED' => 'false', 'LEDGER_FORM_V2_ENABLED' => 'false']), '廃止した名前は読まない');
        $this->assertTrue($read([]));
    }

    #[Test]
    public function editor_sees_the_form_and_values_are_sent_on_blur(): void
    {
        Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id])
            ->assertSeeHtml('data-ll-form="edit"')
            ->assertSeeHtml('wire:model.live.blur="content.1"');
    }

    #[Test]
    public function the_standalone_header_shows_path_title_version_and_show_link_for_edit(): void
    {
        Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id])
            ->assertSeeHtml('data-ll-form-head')
            ->assertSeeHtml('data-ll-form-meta')
            ->assertSeeHtml('data-ll-form-show')
            ->assertSee(__('ledger.form_v2.edit'))
            ->assertSee(__('ledger.form_v2.version_short'))
            ->assertSeeHtml('<b class="font-mono">'.($this->ledger->fresh()->version + 1).'</b>');

        Livewire::test(FormCreate::class, ['ledgerDefineId' => $this->ledger->ledger_define_id])
            ->assertSeeHtml('data-ll-form-head')
            ->assertDontSeeHtml('data-ll-form-meta')
            ->assertSee(__('ledger.form_v2.create'));
    }

    #[Test]
    public function the_sheet_has_no_standalone_header(): void
    {
        Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id, 'inSheet' => true])
            ->assertDontSeeHtml('data-ll-form-head')
            ->assertSeeHtml('data-ll-form-sheet-head');
    }

    #[Test]
    public function a_required_field_shows_the_badge_and_a_bar_whose_state_follows_the_error(): void
    {
        $component = Livewire::test(FormCreate::class, ['ledgerDefineId' => $this->ledger->ledger_define_id])
            ->assertSeeHtml('data-ll-field-label')
            ->assertSeeHtml('data-ll-required')
            ->assertSee(__('ledger.form_v2.required'))
            // 未入力は橙の破線（Alpine が filled を見て todo か done を決める）。ラベル行に記号と「エラー」の語は無い
            ->assertSeeHtml("(filled(1) ? 'done' : 'todo')")
            ->assertDontSeeHtml('data-ll-mark')
            ->assertDontSeeHtml('data-ll-chip="error"');

        $component->set('content', [1 => ''])->call('store')
            ->assertSeeHtml('id="err-1"')
            ->assertSeeHtml("\$wire.validationErrors?.['content.1']");
    }

    #[Test]
    public function only_required_fields_have_the_bar_and_every_field_keeps_the_same_left_padding(): void
    {
        $define = LedgerDefine::factory()->create([
            'folder_id' => $this->ledger->define->folder_id,
            'tenant_id' => $this->tenant->id,
            'workflow_enabled' => false,
            'column_define' => [
                new ColumnDefine((object) ['id' => 1, 'name' => '必須', 'type' => 'text', 'order' => 1, 'required' => true, 'unique' => false, 'options' => [], 'group' => 'G', 'file' => null, 'sort_index' => null]),
                new ColumnDefine((object) ['id' => 2, 'name' => '任意', 'type' => 'text', 'order' => 2, 'required' => false, 'unique' => false, 'options' => [], 'group' => 'G', 'file' => null, 'sort_index' => null]),
            ],
        ]);

        $html = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])->html();

        $this->assertSame(1, substr_count($html, 'data-ll-req-bar'));
        // 棒の有無と太さで、項目名と入力欄の開始位置がずれないよう、どの項目も左の余白（pl-5）は同じ
        $this->assertSame(2, preg_match_all('/data-ll-field="\d+"[^>]*class="[^"]*\bpl-5\b/s', $html));
    }

    #[Test]
    public function the_user_menu_density_and_text_size_are_saved_and_applied_to_the_form(): void
    {
        Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id])
            ->set('density', 'glove')
            ->assertSeeHtml('data-density="glove"')
            ->set('textSize', 'large')
            ->assertSeeHtml('data-text="large"')
            // 不正な値は標準に戻す
            ->set('density', 'bogus')
            ->assertSet('density', 'standard');

        $prefs = app(LedgerListPreferences::class)->forUser(auth()->user()->fresh());
        $this->assertSame('large', $prefs['text_size']);
    }

    #[Test]
    public function a_prefilled_field_shows_the_prefilled_word_only_on_create(): void
    {
        Livewire::test(FormCreate::class, ['ledgerDefineId' => $this->ledger->ledger_define_id, 'prefillParams' => [1 => '事前']])
            ->assertSeeHtml('data-ll-chip="prefilled"');
        Livewire::test(FormCreate::class, ['ledgerDefineId' => $this->ledger->ledger_define_id])
            ->assertDontSeeHtml('data-ll-chip="prefilled"');
    }

    #[Test]
    public function the_prefill_link_dialog_keeps_the_old_fallbacks_in_the_compact_layout(): void
    {
        Livewire::test(FormCreate::class, ['ledgerDefineId' => $this->ledger->ledger_define_id])
            ->set('content', [1 => '事前入力の値'])
            ->call('generatePrefillLink')
            ->assertSet('showPrefillModal', true)
            ->assertSeeHtml('data-ll-form-prefill')
            ->assertSeeHtml('shared-url-textarea')
            ->assertSee(__('ledger.prefill.modal_title'))
            ->assertSee('prefill%5B1%5D=', false);
    }

    #[Test]
    public function choices_switch_their_look_by_the_longest_label_and_the_count(): void
    {
        $col = fn (int $id, string $type, array $options, bool $required = false) => new ColumnDefine((object) [
            'id' => $id, 'name' => '列'.$id, 'type' => $type, 'order' => $id, 'required' => $required,
            'unique' => false, 'options' => $options, 'group' => '選択', 'file' => null, 'sort_index' => null,
        ]);
        $long = fn (int $n, int $len) => array_map(fn ($i) => str_repeat('あ', $len - strlen((string) $i)).$i, range(1, $n));
        $define = LedgerDefine::factory()->create([
            'folder_id' => $this->ledger->define->folder_id,
            'tenant_id' => $this->tenant->id,
            'workflow_enabled' => false,
            'column_define' => [
                $col(1, 'select', $long(4, 5)),          // 短い、4 件: ボタン
                $col(2, 'select', $long(10, 8)),         // 短い、10 件: ボタン（折り返し）
                $col(3, 'select', $long(24, 8)),         // 短い、24 件: 検索つき
                $col(4, 'select', $long(4, 20)),         // 中くらい、4 件: カード 1 列
                $col(5, 'chk', $long(8, 20)),            // 中くらい、8 件: カード 2 列
                $col(6, 'chk', $long(24, 20)),           // 中くらい、24 件: 検索つき
                $col(7, 'select', $long(5, 30)),         // 長い、5 件: カード 1 列
                $col(8, 'select', $long(7, 30)),         // 長い、7 件: 検索つき
                $col(9, 'select', $long(3, 4), true),    // 必須の単一: 「選択を外す」を置かない
            ],
        ]);

        $html = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])->html();

        preg_match_all('/data-ll-choice="(\w+)" data-ll-choice-longest="(\d+)" data-ll-choice-count="(\d+)"/', $html, $m, PREG_SET_ORDER);
        $modes = array_map(fn ($x) => $x[1], $m);
        $this->assertSame(['buttons', 'buttons', 'search', 'cards1', 'cards2', 'search', 'cards1', 'search', 'buttons'], $modes);
        // 任意の単一選択（ボタンと、カード）にだけ「選択を外す」を置く。必須と複数と検索つきには置かない
        $this->assertSame(4, substr_count($html, 'data-ll-choice-unset'));
    }

    #[Test]
    public function create_and_edit_save_the_same_record_as_the_old_screens(): void
    {
        $input = [1 => '同値テストの設備'];

        // 作成（ワークフロー無効の直接保存）
        $defineId = $this->ledger->ledger_define_id;
        Livewire::test(CreateColumn::class, ['ledgerDefineId' => $defineId])->set('content', $input)->call('store')->assertHasNoErrors();
        $old = $this->snapshotOfLatest($defineId);
        Livewire::test(FormCreate::class, ['ledgerDefineId' => $defineId])->set('content', $input)->call('store')->assertHasNoErrors();
        $new = $this->snapshotOfLatest($defineId);
        $this->assertSame($old, $new);

        // 編集（別々の記録に同じ変更を加える）
        $other = Ledger::factory()->create([
            'ledger_define_id' => $defineId, 'tenant_id' => $this->tenant->id, 'content' => [0 => '', 1 => '受変電設備'],
        ]);
        Livewire::test(ModifyColumn::class, ['ledgerId' => $this->ledger->id])->set('content.1', '更新後')->call('store')->assertHasNoErrors();
        Livewire::test(FormEdit::class, ['ledgerId' => $other->id])->set('content.1', '更新後')->call('store')->assertHasNoErrors();
        $this->assertSame($this->snapshotOf($this->ledger->id), $this->snapshotOf($other->id));
    }

    #[Test]
    public function the_error_summary_opens_after_a_save_attempt_and_splits_required_and_format_errors(): void
    {
        $define = LedgerDefine::factory()->create([
            'folder_id' => $this->ledger->define->folder_id,
            'tenant_id' => $this->tenant->id,
            'workflow_enabled' => false,
            'column_define' => [
                new ColumnDefine((object) [
                    'id' => 1, 'name' => '設備名', 'type' => 'text', 'order' => 1, 'required' => true,
                    'unique' => false, 'options' => [], 'group' => '点検', 'file' => null, 'sort_index' => null,
                ]),
                new ColumnDefine((object) [
                    'id' => 2, 'name' => '区分', 'type' => 'select', 'order' => 2, 'required' => false,
                    'unique' => false, 'options' => ['A', 'B'], 'group' => '点検', 'file' => null, 'sort_index' => null,
                ]),
            ],
        ]);

        $html = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])
            ->set('content', [1 => '', 2 => 'C'])
            ->call('store')
            ->assertHasErrors(['content.1', 'content.2'])
            ->html();

        // 保存を試みたときだけ、上部の一覧が出る（入れ物は submitted で絞る）
        $this->assertStringContainsString('data-ll-form-summary', $html);
        $this->assertStringContainsString('x-show="submitted"', $html);
        $this->assertStringContainsString('data-ll-form-error-summary', $html);
        // 見出しは件数を伴う（GOV.UK の error summary の型）
        $this->assertStringContainsString('入力を確認してください', $html);
        // 必須の不足と形式の誤りを分けて並べる（旧の x-validation-error-summary が優れる点）
        $this->assertStringContainsString('data-ll-summary-required', $html);
        $this->assertStringContainsString('data-ll-summary-format', $html);
        $this->assertStringContainsString('設備名は必須項目です。', $html);
        $this->assertStringContainsString('選択された区分は、有効ではありません。', $html);
        // 押すとその項目へ移る（閉じた区切りを開けるのは ledgerEdit.js の scrollToField が行う）
        $this->assertStringContainsString("field: 'content.1'", $html);
        $this->assertStringContainsString("field: 'content.2'", $html);
        // 前後へたどる（Ctrl+E での開閉は旧のまま残す）
        $this->assertStringContainsString("direction: 'prev'", $html);
        $this->assertStringContainsString("direction: 'next'", $html);
        $this->assertStringContainsString('ctrl.e', $html);
        // 出たときはキーボードのフォーカスを一覧へ移す（GOV.UK と NHS のガイダンス）
        $this->assertStringContainsString('tabindex="-1"', $html);
    }

    #[Test]
    public function the_error_summary_stays_closed_until_a_save_attempt(): void
    {
        $html = Livewire::test(FormCreate::class, ['ledgerDefineId' => $this->ledger->ledger_define_id])->html();

        $this->assertStringContainsString('x-show="submitted"', $html);
        $this->assertStringNotContainsString('data-ll-summary-required', $html);
        $this->assertStringNotContainsString('data-ll-summary-format', $html);
    }

    #[Test]
    public function the_summary_walks_between_errors_by_counting_the_fields_with_errors(): void
    {
        $define = LedgerDefine::factory()->create([
            'folder_id' => $this->ledger->define->folder_id,
            'tenant_id' => $this->tenant->id,
            'workflow_enabled' => false,
            'column_define' => [
                new ColumnDefine((object) [
                    'id' => 1, 'name' => '設備名', 'type' => 'text', 'order' => 1, 'required' => true,
                    'unique' => false, 'options' => [], 'group' => '点検', 'file' => null, 'sort_index' => null,
                ]),
                new ColumnDefine((object) [
                    'id' => 2, 'name' => '数量', 'type' => 'text', 'order' => 2, 'required' => true,
                    'unique' => false, 'options' => [], 'group' => '点検', 'file' => null, 'sort_index' => null,
                ]),
            ],
        ]);

        $html = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])
            ->set('content', [1 => '', 2 => ''])
            ->call('store')
            ->assertHasErrors(['content.1', 'content.2'])
            ->html();

        // 前後への移動は validationErrorNavigator が受ける。旧は .validation-error-highlight を探すが v2 には無いので、
        // エラーのある項目を $wire.validationErrors から数える（#526 F5）
        $this->assertStringContainsString('updateErrorList()', $html);
        $this->assertStringContainsString('validationErrors', $html);
    }

    #[Test]
    public function a_missing_required_value_fails_the_same_way_as_the_old_screen(): void
    {
        $defineId = $this->ledger->ledger_define_id;
        $before = Ledger::where('ledger_define_id', $defineId)->count();

        $old = Livewire::test(CreateColumn::class, ['ledgerDefineId' => $defineId])->set('content', [1 => ''])->call('store');
        $new = Livewire::test(FormCreate::class, ['ledgerDefineId' => $defineId])->set('content', [1 => ''])->call('store');

        $old->assertHasErrors(['content.1']);
        $new->assertHasErrors(['content.1']);
        $this->assertSame(array_keys($old->errors()->toArray()), array_keys($new->errors()->toArray()));
        $this->assertSame($before, Ledger::where('ledger_define_id', $defineId)->count());
    }

    #[Test]
    public function the_import_running_notice_shows_above_the_form(): void
    {
        $run = LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'user_id' => User::factory()->create()->id,
            'mode' => LedgerImportMode::OVERWRITE,
            'original_filename' => 'x.csv',
            'stored_path' => 'imports/csv/x.csv',
            'status' => LedgerImportStatus::RUNNING,
            'started_at' => now(),
        ]);

        $html = Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id])->html();

        // 旧の modify-column.blade.php と同じ部品の目印と同じ文を使う（SC5。取り込みの最中であることが先に示される）
        $this->assertStringContainsString('data-testid="import-edit-banner"', $html);
        $this->assertStringContainsString('role="alert"', $html);
        // 帯の下の余白は、CSS が `data-ll-banner` の最後の 1 つに足す（フォームの枠に近すぎない）
        $this->assertStringContainsString('data-ll-banner', $html);
        $this->assertStringContainsString('CSV 取り込み #'.$run->id.' の実行中です', $html);
    }

    #[Test]
    public function the_savebar_carries_the_changed_count_in_both_widths(): void
    {
        $html = Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id])->html();

        // 件数は Alpine が $wire.content から数える（往復なし）。広い幅は文、狭い幅は保存ボタンの角のバッジ（PM-G11）。
        $this->assertStringContainsString('data-ll-bar-changed', $html);
        $this->assertStringContainsString('data-ll-bar-changed-m', $html);
        $this->assertStringContainsString('changedTotal()', $html);
    }

    #[Test]
    public function ctrl_enter_presses_the_primary_save_and_the_hint_sits_in_the_button(): void
    {
        $html = Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id])->html();

        // 主ボタンの印と、Ctrl+Enter の受け口（PM-L06）。合図は名前と別の付属枠（design-detail §12）
        $this->assertStringContainsString('data-ll-save-primary', $html);
        $this->assertStringContainsString('shortcutSave($event)', $html);
        $this->assertStringContainsString('shortcutLabel()', $html);
        // 押しっぱなしの繰り返しは無視する（確認を読まずに確定へ進ませない）
        $this->assertStringContainsString('e.repeat', $html);
    }

    #[Test]
    public function the_restore_and_import_alerts_put_the_icon_on_the_left_in_every_width(): void
    {
        $html = Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id])->html();

        // 縦置き（アイコンが上）にすると、他のアラートと表現が分かれる
        $this->assertStringNotContainsString('alert-vertical', $html);
    }

    #[Test]
    public function the_import_running_notice_is_absent_without_a_run(): void
    {
        $html = Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id])->html();

        $this->assertStringNotContainsString('data-testid="import-edit-banner"', $html);
    }

    #[Test]
    public function closing_confirms_before_discarding_unsaved_changes(): void
    {
        $html = Livewire::test(FormCreate::class, ['ledgerDefineId' => $this->ledger->ledger_define_id])->html();

        // 閉じる前の確認。未保存の変更があるときだけ出る（tryLeave）。 z は目次のシート 90 より上（95）。
        $this->assertStringContainsString('data-ll-form-close-btn', $html);
        $this->assertStringContainsString('tryLeave()', $html);
        $this->assertStringContainsString('data-ll-form-leave', $html);
        $this->assertStringContainsString('role="alertdialog"', $html);
        $this->assertStringContainsString('aria-modal="true"', $html);
        $this->assertStringContainsString(__('ledger.form_v2.leave_title'), $html);
        $this->assertStringContainsString(__('ledger.form_v2.leave_body'), $html);
        $this->assertStringContainsString(__('ledger.form_v2.leave_stay'), $html);
        $this->assertStringContainsString(__('ledger.form_v2.leave_discard'), $html);
    }

    #[Test]
    public function a_choice_keeps_the_markup_the_selected_look_depends_on(): void
    {
        $col = fn (int $id, string $type, array $options) => new ColumnDefine((object) [
            'id' => $id, 'name' => '列'.$id, 'type' => $type, 'order' => $id, 'required' => false,
            'unique' => false, 'options' => $options, 'group' => '選択', 'file' => null, 'sort_index' => null,
        ]);
        $define = LedgerDefine::factory()->create([
            'folder_id' => $this->ledger->define->folder_id,
            'tenant_id' => $this->tenant->id,
            'workflow_enabled' => false,
            'column_define' => [$col(1, 'select', ['A', 'B']), $col(2, 'chk', ['C', 'D'])],
        ]);

        $html = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])->html();

        // 選ばれた状態は Livewire の JS が input に checked を付ける（livewire.esm.js の el.checked = value.some(...)）。
        // サーバの HTML には載らないので、見た目（淡い塗り、主の色の枠、やや太い字）が受ける形を確かめる。
        // 形は ledger-form-v2.css の label:has(input:checked) なので、input が label の中に在ることと、選択肢の値が input に載ること。
        $this->assertMatchesRegularExpression('/<label[^>]*>\s*<input[^>]+value="A"/', $html);
        $this->assertMatchesRegularExpression('/<label[^>]*>\s*<input[^>]+value="D"/', $html);
        $this->assertStringContainsString('radio radio-sm radio-primary', $html);
        $this->assertStringContainsString('checkbox checkbox-sm checkbox-primary', $html);

        $css = file_get_contents(base_path('resources/css/ledger-form-v2.css'));
        $this->assertNotFalse($css);
        $this->assertStringContainsString('label:has(input:checked)', $css);
    }

    #[Test]
    public function the_workflow_draft_is_the_same_as_the_old_screen(): void
    {
        $workflowDefine = LedgerDefine::factory()->create([
            'folder_id' => $this->ledger->define->folder_id,
            'tenant_id' => $this->tenant->id,
            'workflow_enabled' => true,
            'column_define' => $this->ledger->define->column_define,
        ]);
        $input = [1 => '下書きの設備'];

        Livewire::test(CreateColumn::class, ['ledgerDefineId' => $workflowDefine->id])->set('content', $input)->call('saveDraft')->assertHasNoErrors();
        $old = $this->snapshotOfLatest($workflowDefine->id);
        Livewire::test(FormCreate::class, ['ledgerDefineId' => $workflowDefine->id])->set('content', $input)->call('saveDraft')->assertHasNoErrors();
        $new = $this->snapshotOfLatest($workflowDefine->id);

        $this->assertSame('draft', $old['status']);
        $this->assertSame($old, $new);
    }

    /** @return array<string, mixed> */
    private function snapshotOfLatest(int $defineId): array
    {
        return $this->snapshotOf(Ledger::where('ledger_define_id', $defineId)->latest('id')->firstOrFail()->id);
    }

    /**
     * 比べる値だけを取り出す。ID、時刻、採番は記録ごとに違うので含めない。
     *
     * @return array<string, mixed>
     */
    private function snapshotOf(int $ledgerId): array
    {
        $ledger = Ledger::findOrFail($ledgerId);
        $diff = LedgerDiff::where('ledger_id', $ledgerId)->latest('id')->first();

        return [
            'content' => $ledger->content,
            'content_attached' => $ledger->content_attached,
            'status' => $ledger->status->value,
            'diff_content' => $diff?->content,
            'diff_status' => $diff?->status?->value,
            'diff_count' => LedgerDiff::where('ledger_id', $ledgerId)->count(),
        ];
    }

    #[Test]
    public function viewer_without_update_permission_is_forbidden_even_when_mounted_from_the_sheet(): void
    {
        $viewer = User::factory()->create();
        $viewRole = Role::findOrCreate('f3-prototype-viewer', 'web');
        $viewRole->givePermissionTo(['view_ledgers']);
        $viewer->assignRole($viewRole);
        RoleFolderPermission::create([
            'role_id' => $viewRole->id,
            'folder_id' => $this->ledger->define->folder_id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $viewer->id,
        ]);
        $this->actingAs($viewer);

        Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id, 'inSheet' => true])
            ->assertForbidden();
    }

    #[Test]
    public function user_outside_the_tenant_is_forbidden_when_the_sheet_mounts_without_tenancy(): void
    {
        // シートの部品は /livewire/update から mount され、テナントの中間処理を通らない。その状態を再現する
        tenancy()->end();
        $this->mock(TenantAccessService::class, fn ($mock) => $mock->shouldReceive('getAccessibleTenants')->andReturn(collect()));

        Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id, 'inSheet' => true])
            ->assertForbidden();
        Livewire::test(FormCreate::class, ['ledgerDefineId' => $this->ledger->ledger_define_id, 'inSheet' => true])
            ->assertForbidden();
    }

    #[Test]
    public function sheet_does_not_open_a_record_of_another_tenant(): void
    {
        Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id, 'inSheet' => true, 'expectedTenantId' => 'another-tenant'])
            ->assertNotFound();
    }

    #[Test]
    public function user_without_create_permission_is_forbidden_on_the_create_form(): void
    {
        $this->actingAs(User::factory()->create());
        $this->mock(TenantAccessService::class, fn ($mock) => $mock->shouldReceive('getAccessibleTenants')->andReturn(collect([$this->tenant])));

        Livewire::test(FormCreate::class, ['ledgerDefineId' => $this->ledger->ledger_define_id, 'inSheet' => true])
            ->assertForbidden();
    }

    #[Test]
    public function sheet_host_opens_only_records_the_user_can_edit_in_this_tenant(): void
    {
        Livewire::test(FormSheetHost::class)
            ->assertSet('sheet', null)
            ->assertSet('tenantId', $this->tenant->id)
            ->call('openSheet', 'delete:1')
            ->assertSet('sheet', null)
            ->call('openSheet', 'edit:999999')
            ->assertSet('sheet', null)
            ->call('openSheet', 'edit:'.$this->ledger->id)
            ->assertSet('sheet', 'edit:'.$this->ledger->id)
            ->assertSeeHtml('data-ll-form="edit"')
            ->call('closeSheet')
            ->assertSet('sheet', null);
    }

    #[Test]
    public function a_bad_sheet_value_in_the_url_leaves_the_list_open_without_the_sheet(): void
    {
        Livewire::withQueryParams(['sheet' => 'edit:999999'])
            ->test(FormSheetHost::class)
            ->assertOk()
            ->assertSet('sheet', null)
            ->assertDontSeeHtml('data-ll-form="edit"');
    }
}
