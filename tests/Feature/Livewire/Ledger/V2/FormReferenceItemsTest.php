<?php

namespace Tests\Feature\Livewire\Ledger\V2;

use App\Enums\FolderPermissionType;
use App\Livewire\Ledger\V2\FormCreate;
use App\Models\ColumnDefine;
use App\Models\Folder;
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
 * 新しいフォームの参考画像（#529 F7 の S2）。referenceItems の分け方と、補助ペイン、項目名の横のサムネイル。
 */
class FormReferenceItemsTest extends TestCase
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
        $role = Role::findOrCreate('reference-editor', 'web');
        $role->givePermissionTo(['view_ledgers', 'update_ledgers', 'create_ledgers']);
        $user->assignRole($role);

        $this->folder = Folder::create(['title' => 'R', 'tenant_id' => $this->tenant->id, 'creator_id' => $user->id, 'modifier_id' => $user->id]);
        RoleFolderPermission::create(['role_id' => $role->id, 'folder_id' => $this->folder->id, 'permission' => FolderPermissionType::WRITE, 'modifier_id' => $user->id]);

        $this->actingAs($user);
    }

    /** @param  array<string, mixed>|null  $file */
    private function column(int $id, string $name, ?array $file, string $type = 'text', array $options = []): ColumnDefine
    {
        return new ColumnDefine((object) [
            'id' => $id, 'name' => $name, 'type' => $type, 'order' => $id, 'required' => false,
            'unique' => false, 'options' => $options, 'group' => '基本', 'file' => $file, 'sort_index' => null,
        ]);
    }

    /** @param  array<int, ColumnDefine>  $columns */
    private function define(array $columns): LedgerDefine
    {
        return LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'tenant_id' => $this->tenant->id,
            'column_define' => $columns,
        ]);
    }

    private function mixedDefine(): LedgerDefine
    {
        return $this->define([
            $this->column(1, '油圧', ['path' => 'ref/gauge.png', 'name' => 'gauge.png', 'title' => '油圧計の基準']),
            $this->column(2, '振動値', ['path' => 'ref/vib.pdf', 'name' => 'vib.pdf', 'pages' => 4]),
            $this->column(3, '保護具', ['path' => 'ref/ppe.pdf', 'name' => 'ppe.pdf', 'pages' => 0]),
            $this->column(4, '設備名', null),
            // 隠し列（既定の日付オフセットを持つ日付）は、画像があっても含めない
            $this->column(5, '点検日', ['path' => 'ref/hidden.png', 'name' => 'hidden.png'], 'YMD', ['default_offset' => '+0 days']),
        ]);
    }

    #[Test]
    public function reference_items_split_image_pdf_pending_pdf_and_skip_columns_without_an_image_or_hidden_ones(): void
    {
        $define = $this->mixedDefine();

        $items = collect(Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])->viewData('referenceItems'))->keyBy('columnId');

        $this->assertSame([1, 2, 3], $items->keys()->all(), '画像の無い列と見えない列は含めない');

        $this->assertSame('image', $items[1]['kind']);
        $this->assertSame('油圧計の基準', $items[1]['title'], 'file.title を題にする');
        $this->assertStringContainsString('thumbnail=1', $items[1]['thumbUrl']);
        $this->assertStringNotContainsString('thumbnail', $items[1]['fullUrl']);
        $this->assertSame([], $items[1]['pageUrls']);

        $this->assertSame('pdf', $items[2]['kind']);
        $this->assertSame('振動値', $items[2]['title'], 'title が無ければ列名');
        $this->assertCount(4, $items[2]['pageUrls']);
        $this->assertStringContainsString('page=4', $items[2]['pageUrls'][3]);

        $this->assertSame('pdf-pending', $items[3]['kind'], 'pages が 0 の PDF はページ未作成');
        $this->assertSame([], $items[3]['pageUrls']);
    }

    #[Test]
    public function the_pane_and_thumbnails_appear_only_for_columns_with_an_image(): void
    {
        $define = $this->mixedDefine();

        $html = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])->html();

        $this->assertStringContainsString('data-ll-form-reference', $html);
        $this->assertStringContainsString(__('ledger.form_v2.reference_hint'), $html);
        foreach ([1, 2, 3] as $id) {
            $this->assertStringContainsString('data-ll-ref-thumb="'.$id.'"', $html);
            $this->assertStringContainsString('data-ll-ref-item="'.$id.'"', $html);
        }
        $this->assertStringNotContainsString('data-ll-ref-thumb="4"', $html, '画像の無い項目には何も出さない');
        $this->assertStringNotContainsString('data-ll-ref-thumb="5"', $html);
        $this->assertStringContainsString('data-ll-ref-kind="pdf-pending"', $html);
        $this->assertStringContainsString(__('ledger.form_v2.reference_pending'), $html);
        $this->assertStringContainsString('ll-ref-open', $html, 'ビューアを開くイベントを投げる');
        $this->assertStringContainsString(__('ledger.form_v2.reference_kind_pdf', ['pages' => 4]), $html);
    }

    #[Test]
    public function a_definition_without_reference_images_shows_neither_pane_nor_thumbnails(): void
    {
        $define = $this->define([$this->column(1, '設備名', null), $this->column(2, '備考', ['path' => ''])]);

        $component = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id]);

        $this->assertSame([], $component->viewData('referenceItems'));
        $html = $component->html();
        $this->assertStringNotContainsString('data-ll-form-reference', $html);
        $this->assertStringNotContainsString('data-ll-ref-thumb', $html);
        $this->assertStringNotContainsString(__('ledger.form_v2.reference_hint'), $html);
    }

    #[Test]
    public function the_viewer_dialog_renders_with_focus_trap_label_and_pdf_pager_only_when_there_are_reference_images(): void
    {
        $define = $this->mixedDefine();

        $html = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])->html();

        $this->assertStringContainsString('data-ll-ref-viewer-dialog', $html);
        $this->assertStringContainsString('role="dialog"', $html);
        $this->assertStringContainsString('aria-modal="true"', $html);
        $this->assertStringContainsString('aria-label="'.__('ledger.form_v2.reference_viewer').'"', $html);
        $this->assertStringContainsString('x-trap.noscroll', $html);
        $this->assertStringContainsString('data-ll-ref-prev', $html);
        $this->assertStringContainsString('data-ll-ref-next', $html);
        $this->assertStringContainsString('aria-label="'.__('ledger.form_v2.reference_page_next').'"', $html);
        $this->assertStringContainsString(__('ledger.form_v2.reference_zoom_fit'), $html);
        $this->assertStringNotContainsString('<iframe', $html, 'PDF は iframe で出さない');
    }

    #[Test]
    public function the_viewer_is_absent_without_reference_images(): void
    {
        $define = $this->define([$this->column(1, '設備名', null)]);

        $html = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])->html();

        $this->assertStringNotContainsString('data-ll-ref-viewer', $html);
    }

    #[Test]
    public function the_narrow_split_renders_with_close_pager_and_expand_only_when_there_are_reference_images(): void
    {
        $define = $this->mixedDefine();

        $html = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])->html();

        $this->assertStringContainsString('data-ll-ref-split', $html);
        $this->assertStringContainsString('data-ll-ref-split-close', $html);
        $this->assertStringContainsString('aria-label="'.__('ledger.form_v2.reference_split_close').'"', $html);
        $this->assertStringContainsString('data-ll-ref-split-prev', $html);
        $this->assertStringContainsString('data-ll-ref-split-next', $html);
        $this->assertStringContainsString('data-ll-ref-split-expand', $html);
        $this->assertStringContainsString('refSplitActive()', $html);
        $this->assertStringContainsString('refOpen(1, $el)', $html, '狭い幅は分割、広い幅はビューア（refOpen が分ける）');
        $this->assertStringNotContainsString('<iframe', $html);
    }

    #[Test]
    public function the_narrow_split_is_absent_without_reference_images(): void
    {
        $define = $this->define([$this->column(1, '設備名', null)]);

        $html = Livewire::test(FormCreate::class, ['ledgerDefineId' => $define->id])->html();

        $this->assertStringNotContainsString('data-ll-ref-split', $html);
    }
}
