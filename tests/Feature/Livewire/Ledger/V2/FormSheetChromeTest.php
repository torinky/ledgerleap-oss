<?php

namespace Tests\Feature\Livewire\Ledger\V2;

use App\Enums\FolderPermissionType;
use App\Livewire\Ledger\V2\FormEdit;
use App\Livewire\Ledger\V2\FormSheetHost;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * サイドシートの見出しと背面（#530 F8 S4）。
 * inert の付け外しとリンクの判定そのものの証拠は tests/js/ledger-form-sheet.test.js。ここは配線を押さえる。
 * 見た目（覆いの濃さ、影、Tab の抜け）は実機で確かめる。
 */
class FormSheetChromeTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    protected Ledger $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();
        $this->allowTenantAccess($this->tenant);

        $user = User::factory()->create();
        foreach (['view_ledgers', 'update_ledgers'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $role = Role::findOrCreate('sheet-chrome-editor', 'web');
        $role->givePermissionTo(['view_ledgers', 'update_ledgers']);
        $user->assignRole($role);

        $folder = Folder::create(['title' => 'S', 'tenant_id' => $this->tenant->id, 'creator_id' => $user->id, 'modifier_id' => $user->id]);
        RoleFolderPermission::create(['role_id' => $role->id, 'folder_id' => $folder->id, 'permission' => FolderPermissionType::WRITE, 'modifier_id' => $user->id]);

        $define = LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'tenant_id' => $this->tenant->id,
            'column_define' => [new ColumnDefine((object) [
                'id' => 1, 'name' => '設備名', 'type' => 'text', 'order' => 1, 'required' => false,
                'unique' => false, 'options' => [], 'group' => '基本', 'file' => null, 'sort_index' => null,
            ])],
        ]);
        $this->ledger = Ledger::factory()->create([
            'ledger_define_id' => $define->id,
            'tenant_id' => $this->tenant->id,
            'content' => [0 => '', 1 => '受変電設備'],
        ]);

        $this->actingAs($user);
    }

    private function sheetHead(): string
    {
        $html = Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id, 'inSheet' => true])->html();
        $this->assertSame(1, preg_match('/<header[^>]*data-ll-form-sheet-head.*?<\/header>/s', $html, $m), 'シートの見出しが無い');

        return $m[0];
    }

    /** 見出しの中の、属性 $mark を持つ開きタグ。 */
    private function tag(string $head, string $mark): string
    {
        $this->assertSame(1, preg_match('/<(?:button|a)\b[^>]*'.preg_quote($mark, '/').'(?![-\w])[^>]*>/s', $head, $m), $mark.' が無い');

        return $m[0];
    }

    #[Test]
    public function the_narrow_head_has_one_close_on_the_left_and_the_wide_only_controls_are_hidden(): void
    {
        $head = $this->sheetHead();

        // 「✕」は、狭い幅（lg 未満）に左の 1 つだけ。右の「✕」と全画面で開くは、広い幅（lg 以上）だけ。
        $narrow = $this->tag($head, 'data-ll-form-close-narrow');
        $this->assertStringContainsString('lg:hidden', $narrow);
        $this->assertStringContainsString('@click="tryLeave()"', $narrow, '狭い幅の「✕」も確認を通す');

        $wide = $this->tag($head, 'data-ll-form-close');
        $this->assertStringContainsString('hidden lg:inline-flex', $wide);
        $this->assertStringContainsString('@click="tryLeave()"', $wide);

        $this->assertStringContainsString('hidden lg:inline-flex', $this->tag($head, 'data-ll-form-open-full'));

        $this->assertSame(2, substr_count($head, '<button'), '「✕」のボタンは見出しに 2 つ（狭い幅の左と広い幅の右。幅ごとに見えるのは 1 つ）');
        $this->assertSame(0, substr_count($head, 'arrow-left'), '「←」は足さない');
        $h2 = strpos($head, '<h2');
        $this->assertLessThan($h2, strpos($head, 'data-ll-form-close-narrow'), '狭い幅の「✕」は題の左');
        preg_match('/data-ll-form-close(?![-\w])/', $head, $m, PREG_OFFSET_CAPTURE);
        $this->assertGreaterThan($h2, $m[0][1], '広い幅の「✕」は題の右');
    }

    #[Test]
    public function the_sheet_shows_the_guide_but_not_the_page_head_and_has_no_prototype_badge(): void
    {
        LedgerDefine::find($this->ledger->ledger_define_id)->update(['create_description' => '記入のしかたの案内']);

        $html = Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id, 'inSheet' => true])->html();

        // 作成ガイドは、シートの上部に出す（#532 F10）。経路、版と最終更新、詳細画面へのリンクは出さない。
        $this->assertStringContainsString('data-ll-form-sheet-notes', $html);
        $this->assertStringContainsString('data-ll-form-guide-btn', $html);
        $this->assertStringContainsString('記入のしかたの案内', $html);
        $this->assertStringNotContainsString('data-ll-form-head', $html, 'ページの見出しはシートに出さない');
        $this->assertStringNotContainsString('data-ll-form-meta', $html);
        // F3 の「試作」の札は外した。
        $this->assertStringNotContainsString('試作', $html);
    }

    #[Test]
    public function the_sheet_has_no_notes_strip_when_there_is_neither_a_guide_nor_a_stamp(): void
    {
        LedgerDefine::find($this->ledger->ledger_define_id)->update(['create_description' => null]);

        $html = Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id, 'inSheet' => true])->html();

        $this->assertStringNotContainsString('data-ll-form-sheet-notes', $html);
    }

    #[Test]
    public function open_full_is_a_new_tab_link_that_saves_the_draft_and_closes_the_sheet_without_a_confirm(): void
    {
        $link = $this->tag($this->sheetHead(), 'data-ll-form-open-full');

        $this->assertStringContainsString('target="_blank"', $link);
        $this->assertStringContainsString('rel="noopener"', $link);
        $this->assertStringContainsString('href="'.route('ledger.edit', ['tenant' => $this->tenant->id, 'ledgerId' => $this->ledger->id]).'"', $link);
        // 下書きを今すぐ書き（変えていなければ書かない）、確認なしで ll-form-sheet-leave を送る。既定の動作（新しいタブ）は止めない。
        $this->assertStringContainsString('if (ldDirty()) { ldWrite() }', $link);
        $this->assertStringContainsString("\$dispatch('ll-form-sheet-leave')", $link);
        $this->assertStringNotContainsString('tryLeave', $link);
        $this->assertStringNotContainsString('.prevent', $link);
    }

    #[Test]
    public function the_host_toggles_inert_on_the_background_and_does_not_intercept_target_links(): void
    {
        $host = file_get_contents(resource_path('views/livewire/ledger/v2/form-sheet-host.blade.php'));

        $this->assertStringContainsString('f.setInert(f.backgroundTargets(this.$root), this.isOpen)', $host, '開閉で背面の inert を切り替える');
        $this->assertStringContainsString("\$watch('isOpen', (open) => { llSyncInert(); if (! open) { \$nextTick(() => llFocusBack()) } })", $host, '閉じたら背面を戻し、開いたリンクへフォーカスを戻す（#532）');
        $this->assertStringContainsString('aria-labelledby="ll-sheet-title"', $host, 'シートは名前を持つ（#532）');
        $this->assertStringContainsString('destroy() { this._inertObserver?.disconnect()', $host, '消えるときに必ず外す');
        $this->assertStringContainsString('window.llFormSheet.sheetSpec(', $host, 'リンクの判定は純関数');
        $this->assertStringContainsString("linkTarget: a.getAttribute('target')", $host);
        $this->assertStringContainsString('bg-black/40', $host, '覆いは一覧の文字が読める濃さにとどめる');
        $this->assertStringNotContainsString('bg-black/50', $host);
        $this->assertStringNotContainsString('bg-black/60', $host);
    }

    #[Test]
    public function the_host_has_a_keyboard_and_pointer_resize_edge_for_wide_screens_only_and_stores_the_width_locally(): void
    {
        $host = file_get_contents(resource_path('views/livewire/ledger/v2/form-sheet-host.blade.php'));

        $this->assertMatchesRegularExpression('/<div[^>]*hidden[^>]*lg:flex[^>]*role="separator"/s', $host, '縁は広い画面（lg 以上）だけ');
        $this->assertStringContainsString('aria-orientation="vertical"', $host);
        foreach (['aria-valuenow', 'aria-valuemin', 'aria-valuemax', 'tabindex="0"'] as $attr) {
            $this->assertStringContainsString($attr, $host);
        }
        $this->assertStringContainsString('setPointerCapture', $host, 'ドラッグ中はポインタを縁に固定する');
        $this->assertStringContainsString('@dblclick="llResetWidth()"', $host, 'ダブルクリックで既定へ');
        $this->assertStringContainsString('lg:w-[var(--ll-sheet-w,min(54rem,64%))]', $host, '既定は min(54rem, 64%)、狭い幅は w-full のまま');
        $this->assertStringContainsString('llResizable()', $host, '狭い幅では変えない');
        $this->assertStringContainsString('try { return window.localStorage; } catch', $host, '保存は例外を囲む');
        $this->assertStringNotContainsString('$wire.sheetWidth', $host, '幅はサーバへ送らない');
        $this->assertStringNotContainsString('wire:model', $host);
        $this->assertStringContainsString("__('ledger.form_v2.sheet_resize')", $host);
        // ドラッグの直後も、左右キーが効くよう、縁にフォーカスを移す（preventDefault は既定のフォーカス移動を止めるため）。
        $this->assertMatchesRegularExpression('/llDragStart\(e\) \{.*?e\.preventDefault\(\);\s*e\.currentTarget\.focus\(\);/s', $host);
        // 保存キーは、テナント、利用者、台帳定義ごと。値はサーバが描いた data 属性（#[Locked] の tenantId を含む）だけから作る。
        $this->assertStringContainsString('widthKey(this.$wire.tenantId, d.llUser, d.llDefine)', $host);
        $this->assertStringContainsString('data-ll-user="{{ auth()->id() }}"', $host);
        $this->assertStringContainsString("data-ll-define=\"{{ \$target['define_id'] ?? '' }}\"", $host);

        $label = __('ledger.form_v2.sheet_resize');
        $this->assertNotSame('ledger.form_v2.sheet_resize', $label, '文言が定義されている');
        foreach (['シート', 'ペイン', '記録'] as $banned) {
            $this->assertStringNotContainsString($banned, $label);
        }
    }

    #[Test]
    public function the_host_exposes_the_define_id_of_the_edited_ledger_for_the_width_key(): void
    {
        $this->actingAs(auth()->user());
        $html = Livewire::test(FormSheetHost::class, ['sheet' => 'edit:'.$this->ledger->id])->html();

        $this->assertStringContainsString('data-ll-define="'.$this->ledger->ledger_define_id.'"', $html);
        $this->assertStringContainsString('data-ll-user="'.auth()->id().'"', $html);
    }

    #[Test]
    public function the_host_hides_the_sheet_directly_when_the_leave_animation_does_not_finish(): void
    {
        $this->actingAs(auth()->user());
        $html = Livewire::test(FormSheetHost::class, ['sheet' => 'edit:'.$this->ledger->id])->html();

        // Safari では、全画面で開くの新しいタブが前に出ると、裏のタブで離れるアニメーションが終わらず、中身のない殻が残った。
        $this->assertStringContainsString('llHideIfClosed()', $html);
        $this->assertStringContainsString('@visibilitychange.document="llHideIfClosed()"', str_replace('x-on:', '@', $html));
        $this->assertStringContainsString('x-ref="backdrop"', $html);
    }
}
