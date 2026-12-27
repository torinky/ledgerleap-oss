<?php

namespace Tests\Feature\Livewire\Ledger\V2;

use App\Enums\FolderPermissionType;
use App\Livewire\Ledger\V2\FormEdit;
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
 * サイドシートの閉じ方を 1 本にする（#530 F8 S1、不具合 B4）。
 * 見出しの「✕」、Esc、背景の押下は、直接閉じず、フォームの tryLeave() を通る。
 * 分岐そのものの証拠は tests/js/ledger-form-leave.test.js。ここは配線を押さえる。
 * 見た目と最初のフォーカスは実機で確かめる（内部の設計メモ）。
 */
class FormSheetCloseGuardTest extends TestCase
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
        foreach (['view_ledgers', 'update_ledgers', 'delete_ledgers'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $role = Role::findOrCreate('sheet-close-editor', 'web');
        $role->givePermissionTo(['view_ledgers', 'update_ledgers', 'delete_ledgers']);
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

    private function sheetHtml(): string
    {
        return Livewire::test(FormEdit::class, ['ledgerId' => $this->ledger->id, 'inSheet' => true])->html();
    }

    private function hostSource(): string
    {
        return file_get_contents(resource_path('views/livewire/ledger/v2/form-sheet-host.blade.php'));
    }

    #[Test]
    public function the_header_close_and_the_close_event_both_go_through_try_leave(): void
    {
        $html = $this->sheetHtml();

        preg_match('/<button[^>]*data-ll-form-close(?![-\w]).*?>/s', $html, $m);
        $this->assertNotEmpty($m, '見出しの「✕」が無い');
        $this->assertStringContainsString('@click="tryLeave()"', $m[0], '「✕」は直接閉じず tryLeave を通す');
        $this->assertStringNotContainsString('$dispatch(', $m[0]);
        $this->assertMatchesRegularExpression('/@ll-form-sheet-close\.window="tryLeave\(\)"/', $html, 'll-form-sheet-close はフォームの tryLeave へ結ぶ');
    }

    #[Test]
    public function the_host_sends_esc_and_backdrop_through_the_form_and_closes_only_on_leave(): void
    {
        $host = $this->hostSource();

        $this->assertStringContainsString('@click="requestClose()" data-ll-form-sheet-backdrop', $host, '背景は確認を通す');
        $this->assertStringContainsString("\$store.layers.sync('form-sheet', isOpen, () => { if (escapable()) { requestClose() } })", $host, 'Esc は層の一番上でだけ確認を通す');
        $this->assertStringContainsString('@ll-form-sheet-leave.window="closeSheet()"', $host, '閉じるのは、確認を抜けた ll-form-sheet-leave だけ');
        $this->assertStringNotContainsString('@ll-form-sheet-close.window="closeSheet()"', $host);
        $this->assertStringContainsString('[role=alertdialog]:not([data-ll-form-leave])', $host, '削除などの確認が開いている間の Esc は、その確認に任せる');
    }

    #[Test]
    public function the_leave_decision_counts_uploads_and_the_confirm_starts_on_the_safe_button(): void
    {
        $html = $this->sheetHtml();

        // 判定は ledgerFormLeave.js の純関数。ここは、アップロード中の件数を渡していることを押さえる。
        $this->assertStringContainsString('uploading: this.uploadingTotal()', $html);
        $this->assertStringContainsString('confirmOpen: this.leaveOpen', $html);

        // 確認は x-mary-modal（native の dialog。#575 K3）。破棄を含むので persistent、最初のフォーカスは「編集を続ける」（壊さない側）。
        // Esc は dialog 自身が閉じる。ホストの Esc は dialog[open] を見て譲るので、シートごとは閉じない。
        $this->assertMatchesRegularExpression('/<dialog(?=[^>]*id="ll-form-leave")(?=[^>]*data-ll-form-leave)[^>]*>/s', $html);
        $this->assertStringContainsString('showModal()', $html);
        $this->assertMatchesRegularExpression('/<button[^>]*data-ll-leave-stay autofocus>/', $html);
        $this->assertMatchesRegularExpression('/<button[^>]*leaveOpen = false"[^>]*data-ll-leave-stay(?: autofocus)?>.*?'.preg_quote(__('ledger.form_v2.leave_stay'), '/').'<\/button>/s', $html);
        $this->assertStringContainsString('window.llLeaveAction', $html);

        // 見出しと 3 つのボタンはアイコンを持つ（ui-writing-ja の既定。判断を迫るボタンは主と副の両方に。
        // モック 内部の設計メモ の #leave-modal と同じ）。2026-10-18、離脱の確認だけアイコンが無かった。
        // 見出しは枠（x-mary-modal の title）が持つので、アイコンは 3 つのボタンだけに付く。
        foreach (['stay', 'keep', 'discard'] as $action) {
            preg_match('/<button[^>]*data-ll-leave-'.$action.'(?: autofocus)?>.*?<\/button>/s', $html, $button);
            $this->assertNotEmpty($button, "離脱の確認の $action ボタンが無い");
            $this->assertStringContainsString('<svg', $button[0], "離脱の確認の $action ボタンにアイコンが無い");
        }

        // 机は flex-row（DOM の順が左→右）。主（入力に戻る）を最右に、捨てるを中ほどに置く（利用者の決定、2026-10-18）。
        // 携帯は flex-col-reverse で反転するので、この順は DOM の順で押さえる。
        $keepAt = strpos($html, 'data-ll-leave-keep>');
        $discardAt = strpos($html, 'data-ll-leave-discard>');
        $stayAt = strpos($html, 'data-ll-leave-stay ');
        $this->assertTrue(
            $keepAt !== false && $discardAt !== false && $stayAt !== false && $keepAt < $discardAt && $discardAt < $stayAt,
            '離脱の確認の並びは 端末に残して閉じる → 捨てて閉じる → 入力に戻る（主が最右）',
        );
    }

    #[Test]
    public function the_delete_confirm_carries_an_icon_on_the_heading_and_both_buttons(): void
    {
        $html = $this->sheetHtml();

        // 削除の確認も、見出しと主副のボタンにアイコンを持つ（ui-writing-ja の辞書。やめるは o-x-mark、捨てる/削除は o-trash）。
        foreach (['data-ll-form-delete-cancel', 'data-ll-form-delete-submit'] as $marker) {
            preg_match('/<button[^>]*'.$marker.'(?: autofocus)?>.*?<\/button>/s', $html, $button);
            $this->assertNotEmpty($button, "削除の確認の $marker ボタンが無い");
            $this->assertStringContainsString('<svg', $button[0], "削除の確認の $marker ボタンにアイコンが無い");
        }
    }

    #[Test]
    public function the_sheet_leave_sends_a_separate_event_so_it_does_not_loop_back_into_the_guard(): void
    {
        $this->assertStringContainsString("this.\$dispatch('ll-form-sheet-leave')", $this->sheetHtml());
    }
}
