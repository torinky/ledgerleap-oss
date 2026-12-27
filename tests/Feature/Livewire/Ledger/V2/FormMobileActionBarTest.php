<?php

namespace Tests\Feature\Livewire\Ledger\V2;

use App\Enums\FolderPermissionType;
use App\Enums\WorkflowStatus;
use App\Livewire\Ledger\V2\FormCreate;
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
 * 台帳フォーム v2 の狭い幅（600px 未満）の下部バー（#526、モバイル案 A）。
 * 1 行の薄いバーに、主ボタンを 1 つだけ出し、副操作（下書き保存など）は「⋯」のシートへ回す。
 * 主ボタンの選び方は、ワークフローの有無と記録の状態で決まる。
 */
class FormMobileActionBarTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    protected Folder $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();
        $this->allowTenantAccess($this->tenant);

        $user = User::factory()->create();
        foreach (['view_ledgers', 'update_ledgers', 'create_ledgers'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $role = Role::findOrCreate('mobile-bar-editor', 'web');
        $role->givePermissionTo(['view_ledgers', 'update_ledgers', 'create_ledgers']);
        $user->assignRole($role);

        $this->folder = Folder::create(['title' => 'M', 'tenant_id' => $this->tenant->id, 'creator_id' => $user->id, 'modifier_id' => $user->id]);
        RoleFolderPermission::create(['role_id' => $role->id, 'folder_id' => $this->folder->id, 'permission' => FolderPermissionType::WRITE, 'modifier_id' => $user->id]);

        $this->actingAs($user);
    }

    private function define(bool $workflow): LedgerDefine
    {
        return LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'tenant_id' => $this->tenant->id,
            'workflow_enabled' => $workflow,
            'column_define' => [new ColumnDefine((object) [
                'id' => 1, 'name' => '設備名', 'type' => 'text', 'order' => 1, 'required' => false,
                'unique' => false, 'options' => [], 'group' => '基本', 'file' => null, 'sort_index' => null,
            ])],
        ]);
    }

    private function ledger(LedgerDefine $define, WorkflowStatus $status): Ledger
    {
        return Ledger::factory()->create([
            'ledger_define_id' => $define->id,
            'tenant_id' => $this->tenant->id,
            'content' => [0 => '', 1 => '受変電設備'],
            'status' => $status,
        ]);
    }

    /** 狭い幅の下部バーと「⋯」のシートの HTML だけを取り出す。 */
    private function narrowParts(string $html): array
    {
        preg_match('/<footer[^>]*data-ll-form-savebar-narrow.*?<\/footer>/s', $html, $bar);
        preg_match('/<div[^>]*data-ll-form-moresheet.*?\n    <\/div>\n/s', $html, $sheet);

        // 字下げが変わって取り出せなくなると、「含まない」の検査が素通りで通る。先に取り出せたことを押さえる。
        $this->assertNotSame('', $bar[0] ?? '', '狭い幅の下部バーを取り出せない');
        $this->assertNotSame('', $sheet[0] ?? '', '「⋯」のシートを取り出せない');

        return [$bar[0], $sheet[0]];
    }

    #[Test]
    public function without_a_workflow_the_primary_button_saves_and_the_sheet_has_no_draft_item(): void
    {
        $html = Livewire::test(FormCreate::class, ['ledgerDefineId' => $this->define(false)->id])->html();
        [$bar, $sheet] = $this->narrowParts($html);

        $this->assertStringContainsString('wire:click.prevent="openSaveConfirm(&#039;save&#039;)"', $bar);
        $this->assertStringNotContainsString('data-ll-form-draft-m', $sheet);
        $this->assertStringContainsString('data-ll-form-close-m', $sheet, '閉じるはシートにも残る');
        $this->assertStringContainsString('generatePrefillLink', $sheet);
    }

    #[Test]
    public function a_new_workflow_record_requests_inspection_and_keeps_the_draft_save_in_the_sheet(): void
    {
        $html = Livewire::test(FormCreate::class, ['ledgerDefineId' => $this->define(true)->id])->html();
        [$bar, $sheet] = $this->narrowParts($html);

        $this->assertStringContainsString('wire:click.prevent="openSaveConfirm(&#039;request&#039;)"', $bar);
        $this->assertStringContainsString('wire:click.prevent="openSaveConfirm(&#039;draft&#039;)"', $sheet);
    }

    #[Test]
    public function an_edited_draft_requests_inspection_and_saves_changes_from_the_sheet(): void
    {
        $ledger = $this->ledger($this->define(true), WorkflowStatus::DRAFT);

        [$bar, $sheet] = $this->narrowParts(Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])->html());

        $this->assertStringContainsString('wire:click.prevent="openSaveConfirm(&#039;request&#039;)"', $bar);
        $this->assertStringContainsString('wire:click.prevent="openSaveConfirm"', $sheet);
    }

    #[Test]
    public function a_record_in_review_saves_changes_as_the_only_main_action(): void
    {
        $ledger = $this->ledger($this->define(true), WorkflowStatus::PENDING_INSPECTION);

        [$bar, $sheet] = $this->narrowParts(Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])->html());

        // 点検待ちでは、保存前の確認（#527 の N1）を先に開く。openSaveConfirm が saveChanges を呼ぶ。
        $this->assertStringContainsString('wire:click.prevent="openSaveConfirm"', $bar);
        $this->assertStringNotContainsString('requestInspection', $bar);
        $this->assertStringNotContainsString('data-ll-form-draft-m', $sheet);
    }

    #[Test]
    public function the_narrow_bar_is_one_row_with_tap_sized_actions_and_a_close_button_moves_to_the_header(): void
    {
        $html = Livewire::test(FormCreate::class, ['ledgerDefineId' => $this->define(false)->id])->html();
        [$bar] = $this->narrowParts($html);

        $this->assertStringContainsString('data-ll-form-toc-open-m', $bar);
        $this->assertStringContainsString('data-ll-form-progress-m', $bar);
        $this->assertStringContainsString('data-ll-form-more-open', $bar);
        $this->assertStringContainsString('ll-tap-primary', $bar, '主ボタンは押す対象の寸法の規則に従う');
        $this->assertStringContainsString('data-ll-form-close-top', $html, '閉じるは、狭い幅では見出しの左へ');
        $this->assertStringNotContainsString('data-ll-form-close-btn', $bar, '下部バーに閉じるを置かない');
    }

    #[Test]
    public function an_approved_record_locks_the_main_button_and_the_draft_item(): void
    {
        $ledger = $this->ledger($this->define(true), WorkflowStatus::APPROVED);

        [$bar, $sheet] = $this->narrowParts(Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])->html());

        $this->assertStringContainsString('uploadingTotal() > 0 || true', $bar, '承認済みは、主ボタンが無効になる');
        $this->assertStringNotContainsString('data-ll-form-draft-m', $sheet);
    }

    #[Test]
    public function the_main_button_shows_sending_and_is_locked_while_an_upload_is_in_progress(): void
    {
        [$bar] = $this->narrowParts(Livewire::test(FormCreate::class, ['ledgerDefineId' => $this->define(true)->id])->html());

        $this->assertStringContainsString('x-bind:disabled="uploadingTotal() > 0', $bar);
        $this->assertStringContainsString('data-ll-upload-block-m', $bar, '送信中は主ボタンの中で「送信中 n」と出す');
        $this->assertStringContainsString('role="status"', $bar);
    }

    #[Test]
    public function every_save_button_of_a_workflow_form_is_locked_while_an_upload_is_in_progress(): void
    {
        $html = Livewire::test(FormCreate::class, ['ledgerDefineId' => $this->define(true)->id])->html();

        // 属性の値の中の「>」（uploadingTotal() > 0）で、タグを途中で切らない。
        preg_match_all('/<button\b(?:"[^"]*"|\'[^\']*\'|[^>"\'])*data-ll-save-action(?:"[^"]*"|\'[^\']*\'|[^>"\'])*>/s', $html, $buttons);

        // 広い幅の続けて作成、下書き保存、点検依頼（3）、狭い幅の主ボタン（1）、「⋯」のシートの下書き保存と続けて作成（2）。
        $this->assertCount(6, $buttons[0], '保存系のボタンの数が変わった。新しいボタンにも、アップロード中の無効を付ける');
        foreach ($buttons[0] as $tag) {
            $this->assertStringContainsString('uploadingTotal() > 0', $tag, 'アップロード中でも無効にならない: '.$tag);
        }
    }

    #[Test]
    public function the_primary_button_words_follow_the_final_savebar_design(): void
    {
        $create = Livewire::test(FormCreate::class, ['ledgerDefineId' => $this->define(true)->id])->html();
        $this->assertStringContainsString('点検を依頼', $create);
        $this->assertStringNotContainsString('作成完了（点検依頼）', $create);
        $this->assertStringNotContainsString('必須がそろいました', $create);

        $pending = $this->ledger($this->define(true), WorkflowStatus::PENDING_APPROVAL);
        $html = Livewire::test(FormEdit::class, ['ledgerId' => $pending->id])->html();
        $this->assertStringContainsString('保存（作成中に戻す）', $html);
    }

    #[Test]
    public function the_wide_bar_has_close_first_and_the_primary_last_and_the_sheet_carries_the_moved_items(): void
    {
        $html = Livewire::test(FormCreate::class, ['ledgerDefineId' => $this->define(true)->id])->html();
        preg_match('/<footer[^>]*ll-savebar-wide.*?<\/footer>/s', $html, $wide);

        $bar = $wide[0] ?? '';
        $this->assertNotSame('', $bar);
        $this->assertLessThan(strpos($bar, 'data-ll-form-progress'), strpos($bar, 'data-ll-form-close-btn'), '閉じるは左端、インジケータは中央');
        $this->assertLessThan(strpos($bar, 'data-ll-form-primary'), strpos($bar, 'data-ll-form-more-open'), '「⋯」は主ボタンの左');
        $this->assertStringContainsString('data-fit-item="cont"', $bar);
        $this->assertStringContainsString('data-ll-form-continue-m', $html, '続けて作成は「⋯」のシートにも出る');
    }

    #[Test]
    public function the_primary_button_carries_the_shortcut_in_title_and_keyshortcuts_and_shows_a_spinner_while_sending(): void
    {
        $html = Livewire::test(FormCreate::class, ['ledgerDefineId' => $this->define(true)->id])->html();

        $this->assertStringNotContainsString('ll-kbd-hint', $html, 'ショートカットの kbd は主ボタンに置かない');
        $this->assertSame(2, substr_count($html, ':aria-keyshortcuts="shortcutKeys()"'), '広い幅と狭い幅の主ボタンに付く');
        $this->assertStringContainsString('shortcutLabel() +', $html, 'title に合図を入れる');
        $this->assertStringContainsString('x-show="uploadingTotal() > 0" x-cloak></span>', $html, '送信中は主ボタンのアイコンがスピナーになる');
    }
}
