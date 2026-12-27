<?php

namespace Tests\Feature\Livewire\AttachedFile;

use App\Enums\AttachedFileStatus;
use App\Helpers\AttachedFilePathHelper;
use App\Jobs\Ledger\GenerateThumbnail;
use App\Jobs\Ledger\ProcessAttachedFile;
use App\Jobs\Ledger\RetryVlmProcessingJob;
use App\Livewire\AttachedFile\FileInspector;
use App\Models\AttachedFile;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class FileInspectorTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected bool $fakeQueue = false;

    protected Tenant $tenant;

    protected User $user;

    protected Ledger $ledger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRefreshDatabaseWithTenant();
        // テナント初期化（RefreshDatabaseWithTenant が作成した共有テナントを使用）
        $this->tenant = $this->getTenant();
        tenancy()->initialize($this->tenant);

        // テストユーザー作成とログイン
        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $define = LedgerDefine::factory()->create();
        $this->ledger = Ledger::factory()->create([
            'ledger_define_id' => $define->id,
            'creator_id' => $this->user->id,
            'tenant_id' => $this->tenant->id,
        ]);
    }

    #[Test]
    public function it_opens_inspector_and_loads_mock_data()
    {
        config(['mock.attachment.enabled' => true]);

        Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => 10001])
            ->assertSet('drawerOpen', true)
            ->assertSet('isLoading', false)
            ->assertSet('fileId', 10001)
            ->assertSee('領収書_2025-12-01.jpg');
    }

    #[Test]
    public function it_opens_inspector_and_loads_real_data()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'filename' => 'real_data_test.pdf',
            'mime' => 'application/pdf',
            'status' => AttachedFileStatus::COMPLETED->value,
            'finalized_source' => 'tika',
            'processing_finalized_at' => now(),
            'tenant_id' => $this->tenant->id,
        ]);

        // Gate::before で一括許可（Policyをバイパス）
        Gate::before(function ($user, $ability) {
            return true;
        });

        Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->assertSet('fileId', $file->id)
            ->assertSet('drawerOpen', true)
            ->assertSet('isLoading', false)
            ->assertSee('real_data_test.pdf');
    }

    #[Test]
    public function it_auto_opens_when_the_selected_file_is_present_in_the_query_string(): void
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'filename' => 'query_file.pdf',
            'mime' => 'application/pdf',
            'status' => AttachedFileStatus::COMPLETED->value,
            'tenant_id' => $this->tenant->id,
        ]);

        Gate::before(function ($user, $ability) {
            return true;
        });

        Livewire::withQueryParams(['file' => $file->id])
            ->test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->assertSet('fileId', $file->id)
            ->assertSet('drawerOpen', true)
            ->assertSet('isLoading', false)
            ->assertSee('query_file.pdf');
    }

    #[Test]
    public function it_prefills_search_keyword_from_the_query_string_when_payload_is_missing(): void
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'filename' => 'highlighted_file.pdf',
            'mime' => 'application/pdf',
            'status' => AttachedFileStatus::COMPLETED->value,
            'tenant_id' => $this->tenant->id,
        ]);

        Gate::before(function ($user, $ability) {
            return true;
        });

        Livewire::withQueryParams(['file' => $file->id, 'highlight' => 'detail-keyword'])
            ->test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->assertSet('fileId', $file->id)
            ->assertSet('searchKeyword', 'detail-keyword')
            ->assertSet('drawerOpen', true)
            ->assertSee('highlighted_file.pdf');
    }

    #[Test]
    public function it_keeps_search_keyword_when_reopening_the_inspector_with_the_same_payload(): void
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'filename' => 'reopen_search_file.pdf',
            'mime' => 'application/pdf',
            'status' => AttachedFileStatus::COMPLETED->value,
            'tenant_id' => $this->tenant->id,
        ]);

        Gate::before(function ($user, $ability) {
            return true;
        });

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id, 'search' => 'reopen-keyword'])
            ->assertSet('searchKeyword', 'reopen-keyword')
            ->assertSet('drawerOpen', true)
            ->call('close')
            ->assertSet('drawerOpen', false)
            ->call('openInspector', ['id' => $file->id, 'search' => 'reopen-keyword'])
            ->assertSet('searchKeyword', 'reopen-keyword')
            ->assertSet('drawerOpen', true)
            ->assertSee('reopen_search_file.pdf');

        $this->assertSame($file->id, $component->get('fileId'));
    }

    #[Test]
    public function it_dispatches_selection_sync_events_when_opening_and_closing(): void
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'column_id' => 0,
            'filename' => 'sync_target.pdf',
            'mime' => 'application/pdf',
            'status' => AttachedFileStatus::COMPLETED->value,
            'tenant_id' => $this->tenant->id,
        ]);

        Gate::before(function ($user, $ability) {
            return true;
        });

        Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', [
                'id' => $file->id,
                'column_id' => $file->column_id,
                'search' => 'sync',
            ])
            ->assertDispatched(
                'file-inspector-selection-changed',
                selectedFileId: $file->id,
                selectedColumnId: $file->column_id,
                isOpen: true,
            )
            ->call('close')
            ->assertDispatched(
                'file-inspector-selection-changed',
                selectedFileId: null,
                selectedColumnId: null,
                isOpen: false,
            );
    }

    #[Test]
    public function it_constrains_drawer_and_tab_widths_to_prevent_horizontal_scroll()
    {
        config(['mock.attachment.enabled' => true]);

        Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => 10001])
            ->assertSet('drawerOpen', true)
            ->assertSeeHtml('fixed inset-y-0 right-0 w-full md:w-[600px]')
            ->assertSeeHtml('flex flex-col flex-1 h-full min-w-0 overflow-x-hidden')
            ->assertSeeHtml('file-inspector-selection-changed.window')
            ->assertSeeHtml('bg-base-100 border-b border-base-300 p-3 flex gap-2 flex-none relative z-50 isolate min-w-0 overflow-x-hidden')
            ->assertSeeHtml('tooltip-left')
            ->assertSeeHtml('flex-1 min-h-0 overflow-y-auto overflow-x-hidden relative min-w-0')
            ->assertSeeHtml('tabs tabs-border flex-nowrap overflow-x-auto')
            ->assertSeeHtml('tab-content bg-base-100 border-base-300');
    }

    #[Test]
    public function it_shows_error_when_file_not_found()
    {
        config(['mock.attachment.enabled' => false]);

        Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => 99999])
            ->assertSet('drawerOpen', false)
            ->assertSet('isLoading', false)
            ->assertDispatched('mary-toast');
    }

    #[Test]
    public function it_handles_permission_restriction()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
        ]);

        // Gate::before で一括拒否
        Gate::before(function ($user, $ability) {
            return false;
        });

        Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->assertSet('drawerOpen', false)
            ->assertSet('file', null);
    }

    #[Test]
    public function it_generates_preview_url_for_image_file()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'filename' => 'test_image.jpg',
            'mime' => 'image/jpeg',
            'original_mime_type' => 'image/jpeg',
            'path' => 'attachments/test_image.jpg',
            'status' => AttachedFileStatus::COMPLETED->value,
            'tenant_id' => $this->tenant->id,
        ]);

        Gate::before(function ($user, $ability) {
            return true;
        });

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->assertSet('drawerOpen', true);

        // computed properties をテスト
        $this->assertTrue($component->get('isImage'));
        $this->assertFalse($component->get('isPdf'));
        $this->assertTrue($component->get('showPreview'));
        $expectedPreviewUrl = route('file.download', ['tenant' => $this->tenant->id, 'attachedFile' => $file->id, 'hash' => $file->hashedbasename]);
        $expectedDownloadUrl = route('file.download', ['tenant' => $this->tenant->id, 'attachedFile' => $file->id, 'hash' => $file->hashedbasename, 'original' => true]);

        $this->assertEquals($expectedPreviewUrl, $component->get('previewUrl'));
        $this->assertEquals($expectedPreviewUrl, $component->get('originalUrl'));
        $this->assertEquals($expectedDownloadUrl, $component->get('downloadUrl'));
    }

    #[Test]
    public function it_generates_preview_url_for_pdf_file()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'filename' => 'test_document.pdf',
            'mime' => 'application/pdf',
            'original_mime_type' => 'application/pdf',
            'path' => 'attachments/test_document.pdf',
            'status' => AttachedFileStatus::COMPLETED->value,
            'tenant_id' => $this->tenant->id,
        ]);

        Gate::before(function ($user, $ability) {
            return true;
        });

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->assertSet('drawerOpen', true);

        // computed properties をテスト
        $this->assertFalse($component->get('isImage'));
        $this->assertTrue($component->get('isPdf'));
        $this->assertTrue($component->get('showPreview'));
        $expectedPreviewUrl = route('file.download', ['tenant' => $this->tenant->id, 'attachedFile' => $file->id, 'hash' => $file->hashedbasename]);
        $expectedDownloadUrl = route('file.download', ['tenant' => $this->tenant->id, 'attachedFile' => $file->id, 'hash' => $file->hashedbasename, 'original' => true]);

        $this->assertEquals($expectedPreviewUrl, $component->get('previewUrl'));
        $this->assertEquals($expectedPreviewUrl, $component->get('originalUrl'));
        $this->assertEquals($expectedDownloadUrl, $component->get('downloadUrl'));
    }

    #[Test]
    public function it_exposes_available_formats_for_vlm_pdf_files()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'filename' => 'available_formats.pdf',
            'mime' => 'application/pdf',
            'original_mime_type' => 'application/pdf',
            'status' => AttachedFileStatus::COMPLETED->value,
            'vlm_markdown' => '# VLM result',
            'vlm_structured_data' => [
                'pages' => [
                    ['page_index' => 1],
                ],
            ],
            'finalized_source' => 'vlm',
            'processing_finalized_at' => now(),
            'tenant_id' => $this->tenant->id,
        ]);

        Gate::before(function ($user, $ability) {
            return true;
        });

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->assertSet('drawerOpen', true);

        $this->assertSame(['text', 'markdown', 'structured', 'json', 'visual'], $component->get('availableFormats'));
    }

    #[Test]
    public function it_falls_back_to_the_file_tenant_when_livewire_tenant_context_is_missing()
    {
        config(['mock.attachment.enabled' => false]);
        Gate::before(fn () => true);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'filename' => 'fallback_tenant.pdf',
            'mime' => 'application/pdf',
            'original_mime_type' => 'application/pdf',
            'path' => 'attachments/fallback_tenant.pdf',
            'status' => AttachedFileStatus::COMPLETED->value,
            'ocr_processed_at' => now(),
            'tenant_id' => $this->tenant->id,
        ]);

        tenancy()->end();

        $expectedOcrPdfUrl = route('file.download-ocr-pdf', [
            'tenant' => $this->tenant->id,
            'attachedFile' => $file->id,
        ]);
        $expectedPermissionsTabUrl = route('ledger.show', [
            'tenant' => $this->tenant->id,
            'ledgerId' => $this->ledger->id,
            'tab' => 'permissions',
        ]);

        $component = Livewire::test(FileInspector::class, ['tenantId' => null])
            ->call('openInspector', ['id' => $file->id])
            ->set('selectedTab', 'details');

        $component->assertSee($expectedOcrPdfUrl);
        $this->assertSame($expectedPermissionsTabUrl, $component->get('permissionsTabUrl'));
    }

    #[Test]
    public function it_renders_pdf_iframe_for_low_id_real_files()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'id' => 5,
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'filename' => 'low_id_report.pdf',
            'mime' => 'application/pdf',
            'original_mime_type' => 'application/pdf',
            'path' => 'attachments/low_id_report.pdf',
            'size' => 4096,
            'status' => AttachedFileStatus::COMPLETED->value,
            'tenant_id' => $this->tenant->id,
        ]);

        Gate::before(function ($user, $ability) {
            return true;
        });

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->assertSet('drawerOpen', true);

        $this->assertTrue($component->get('isPdf'));
        $this->assertTrue($component->get('showPreview'));
        $component->assertSeeHtml('title="PDF Preview"');
    }

    #[Test]
    public function it_renders_real_download_urls_for_low_id_real_files()
    {
        // リグレッション: quick-actions.blade.php の $isMockFile チェックが
        // ID 1-12 を誤ってモックファイルと見なし #download-... アンカーを生成していたバグ
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'id' => 3,
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'filename' => 'low_id_real_download.pdf',
            'mime' => 'application/pdf',
            'original_mime_type' => 'application/pdf',
            'path' => 'attachments/low_id_real_download.pdf',
            'size' => 4096,
            'status' => AttachedFileStatus::COMPLETED->value,
            'tenant_id' => $this->tenant->id,
        ]);

        Gate::before(fn ($user, $ability) => true);

        $expectedDownloadUrl = route('file.download', [
            'tenant' => $this->tenant->id,
            'attachedFile' => $file->id,
            'original' => true,
        ]);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->assertSet('drawerOpen', true);

        // quick-actions にリアルなルートURLが出力されること
        $component->assertSeeHtml('href="'.$expectedDownloadUrl.'"');
        // モック用アンカー（#download-original-3）が出力されないこと
        $component->assertDontSeeHtml('href="#download-original-'.$file->id.'"');
    }

    #[Test]
    public function it_renders_mock_download_anchors_for_mock_files()
    {
        // リグレッション: モックファイルは実ルートURLでなく #download-... アンカーになること
        config(['mock.attachment.enabled' => true]);

        Gate::before(fn ($user, $ability) => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => 10001])
            ->assertSet('drawerOpen', true);

        // モックファイルは #download-original-10001 のアンカーになること
        $component->assertSeeHtml('href="#download-original-10001"');
        // リアルなルートURLが download href に使われていないこと
        $component->assertDontSeeHtml('href="'.route('file.download', [
            'tenant' => $this->tenant->id,
            'attachedFile' => 10001,
            'original' => true,
        ]).'"');
    }

    #[Test]
    public function it_treats_pdf_extension_as_previewable_when_mime_is_generic()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'id' => 6,
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'filename' => 'mime_generic.pdf',
            'mime' => 'application/octet-stream',
            'original_mime_type' => 'application/octet-stream',
            'path' => 'attachments/mime_generic.pdf',
            'size' => 4096,
            'status' => AttachedFileStatus::COMPLETED->value,
            'tenant_id' => $this->tenant->id,
        ]);

        Gate::before(function ($user, $ability) {
            return true;
        });

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->assertSet('drawerOpen', true);

        $this->assertTrue($component->get('isPdf'));
        $this->assertTrue($component->get('showPreview'));
        $this->assertEquals(route('file.download', ['tenant' => $this->tenant->id, 'attachedFile' => $file->id, 'hash' => $file->hashedbasename]), $component->get('previewUrl'));
    }

    #[Test]
    public function it_uses_thumbnail_route_for_large_image_files_when_thumbnail_exists()
    {
        config(['mock.attachment.enabled' => false]);
        Storage::fake('public');

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'filename' => 'large_image.jpg',
            'mime' => 'image/jpeg',
            'original_mime_type' => 'image/jpeg',
            'hashedbasename' => 'large_image.jpg',
            'path' => 'attachments/large_image.jpg',
            'size' => 2 * 1024 * 1024,
            'status' => AttachedFileStatus::COMPLETED->value,
            'tenant_id' => $this->tenant->id,
        ]);

        $thumbnailPath = AttachedFilePathHelper::getThumbnailStoragePath($file->hashedbasename, $this->tenant->id);
        Storage::disk('public')->put($thumbnailPath, 'thumbnail-bytes');

        Gate::before(function ($user, $ability) {
            return true;
        });

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->assertSet('drawerOpen', true);

        $expectedThumbnailUrl = route('file.download', ['tenant' => $this->tenant->id, 'attachedFile' => $file->id, 'hash' => $file->hashedbasename, 'thumbnail' => true]);

        $this->assertEquals($expectedThumbnailUrl, $component->get('thumbnailUrl'));
        $this->assertEquals($expectedThumbnailUrl, $component->get('previewUrl'));
    }

    #[Test]
    public function it_queues_thumbnail_generation_only_once_when_thumbnail_is_missing()
    {
        config(['mock.attachment.enabled' => false]);
        Storage::fake('public');
        Queue::fake();

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'filename' => 'missing_thumbnail.jpg',
            'mime' => 'image/jpeg',
            'original_mime_type' => 'image/jpeg',
            'hashedbasename' => 'missing_thumbnail.jpg',
            'path' => 'attachments/missing_thumbnail.jpg',
            'status' => AttachedFileStatus::COMPLETED->value,
            'tenant_id' => $this->tenant->id,
        ]);

        Gate::before(function ($user, $ability) {
            return true;
        });

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->call('openInspector', ['id' => $file->id])
            ->assertSet('drawerOpen', true);

        $this->assertSame(AttachedFileStatus::OPTIMIZING->value, $file->fresh()->status->value);
        Queue::assertPushed(GenerateThumbnail::class, 1);
        $this->assertTrue($component->get('showPreview'));
    }

    #[Test]
    public function it_does_not_show_preview_for_non_previewable_files()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'filename' => 'test_document.docx',
            'mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'path' => 'attachments/test_document.docx',
            'status' => AttachedFileStatus::COMPLETED->value,
            'tenant_id' => $this->tenant->id,
        ]);

        Gate::before(function ($user, $ability) {
            return true;
        });

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->assertSet('drawerOpen', true);

        // computed properties をテスト
        $this->assertFalse($component->get('isImage'));
        $this->assertFalse($component->get('isPdf'));
        $this->assertFalse($component->get('showPreview'));
    }

    #[Test]
    public function it_calculates_user_permissions_correctly()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
        ]);

        Gate::before(fn ($user, $ability) => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id]);

        $permissions = $component->get('userPermissions');
        $this->assertTrue($permissions['read']);
        $this->assertTrue($permissions['write']);
        $this->assertTrue($permissions['download']);
        $this->assertTrue($permissions['is_admin']);
    }

    #[Test]
    public function it_shows_permissions_tab_content()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
        ]);

        Gate::before(fn ($user, $ability) => true);

        Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->set('selectedTab', 'permissions')
            ->assertSee(__('ledger.file_inspector.access.your_permissions'))
            ->assertSee(__('ledger.file_inspector.actions.title'))
            ->assertSee($this->user->name);
    }

    #[Test]
    public function it_tracks_loaded_tabs_and_resets_them_on_close()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
        ]);

        Gate::before(fn ($user, $ability) => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id]);

        $this->assertSame(['content'], $component->get('loadedTabs'));

        $component->set('selectedTab', 'details');
        $component->set('selectedTab', 'history');

        $loadedTabs = $component->get('loadedTabs');
        $this->assertContains('content', $loadedTabs);
        $this->assertContains('details', $loadedTabs);
        $this->assertContains('history', $loadedTabs);

        $component->call('close');
        $this->assertSame([], $component->get('loadedTabs'));

        $component->call('openInspector', ['id' => $file->id]);
        $this->assertSame(['content'], $component->get('loadedTabs'));
    }

    #[Test]
    public function it_dispatches_process_attached_file_on_retry_processing()
    {
        config(['mock.attachment.enabled' => false]);
        Bus::fake();

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'vlm_failed_at' => now(), // Both VLM and OCR failed
            'ocr_failed_at' => now(),
            'contain_content' => false,
            'retry_count' => 0,
        ]);

        Gate::before(fn ($user, $ability) => true);

        Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->call('retryProcessing')
            ->assertDispatched('mary-toast');

        Bus::assertDispatched(ProcessAttachedFile::class, function ($job) use ($file) {
            return $job->attachedFile->id === $file->id;
        });

        // Issue #283 第 3 版: 手動再試行も retry_count を 1 増やし last_retried_at を入れる。
        // 監視から見て進捗があるため、直後の巡回で同じレコードが再検出されない。
        $file->refresh();
        $this->assertSame(1, (int) $file->retry_count);
        $this->assertNotNull($file->last_retried_at);
    }

    #[Test]
    public function it_dispatches_retry_vlm_processing_job_on_retry_vlm_processing()
    {
        config(['mock.attachment.enabled' => false]);
        Bus::fake();

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'finalized_source' => 'vlm',
            'vlm_confidence' => 0.5, // Low confidence to allow admin retry
        ]);

        Gate::before(fn ($user, $ability) => true);

        Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->set('selectedTab', 'permissions')
            ->call('retryVlmProcessing')
            ->assertDispatched('mary-toast');

        Bus::assertDispatched(RetryVlmProcessingJob::class, function ($job) use ($file) {
            return $job->attachedFile->id === $file->id;
        });
    }

    #[Test]
    public function it_blocks_retry_actions_for_unauthorized_users()
    {
        config(['mock.attachment.enabled' => false]);
        Bus::fake();

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'vlm_failed_at' => now(),
            'ocr_failed_at' => now(),
            'contain_content' => false,
        ]);

        // Clear Gate::before and set specific rules
        Gate::before(fn () => null);
        Gate::define('view', fn ($user, $ledger) => true);
        Gate::define('update', fn ($user, $ledger) => false);
        Gate::define('manage_attachments', fn ($user) => false);

        Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->call('retryProcessing')
            ->assertDispatched('mary-toast', function ($name, $data) {
                return $data['type'] === 'error';
            });

        Bus::assertNotDispatched(ProcessAttachedFile::class);
    }

    #[Test]
    public function it_navigates_to_permissions_tab()
    {
        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
        ]);

        Gate::before(fn () => true);

        // 台帳詳細画面内からの場合（タブ切り替え）
        Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id, 'isInLedgerDetailPage' => true])
            ->call('openInspector', ['id' => $file->id])
            ->call('navigateToPermissionsTab')
            ->assertDispatched('navigate-to-ledger-tab', function ($name, $data) {
                return $data['tab'] === 'permissions';
            })
            ->assertSet('drawerOpen', false);

        // その他の画面からの場合（別タブで開く）
        $expectedUrl = route('ledger.show', [
            'tenant' => $this->tenant->id,
            'ledgerId' => $this->ledger->id,
            'tab' => 'permissions',
        ]);

        Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id, 'isInLedgerDetailPage' => false])
            ->call('openInspector', ['id' => $file->id])
            ->call('navigateToPermissionsTab')
            ->assertDispatched('open-in-new-tab', function ($name, $data) use ($expectedUrl) {
                return str_contains($data['url'], $expectedUrl);
            })
            ->assertSet('drawerOpen', false);
    }

    // ========================================
    // WBS 5.1.1: 未最終化ファイル表示テスト
    // ========================================

    #[Test]
    public function it_shows_not_finalized_badge_for_unfinalized_files()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'processing_finalized_at' => null, // 未最終化
            'tika_processed_at' => now(),
            'ocr_processed_at' => now(),
        ]);

        Gate::before(fn () => true);

        Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->set('selectedTab', 'details')
            ->assertSee('最終化前')
            ->assertSee('最終化されていません');
    }

    #[Test]
    public function it_shows_finalization_waiting_in_history_tab()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'processing_finalized_at' => null, // 未最終化
            'vlm_processed_at' => now(),
            'ocr_processed_at' => now(),
            'tika_processed_at' => now(),
        ]);

        Gate::before(fn () => true);

        Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->set('selectedTab', 'history')
            ->assertSee('最終化待ち')
            ->assertSee('最終化処理を待っています');
    }

    #[Test]
    public function it_does_not_show_not_finalized_badge_for_finalized_files()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'processing_finalized_at' => now(), // 最終化済み
            'tika_processed_at' => now(),
        ]);

        Gate::before(fn () => true);

        Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->set('selectedTab', 'details')
            ->assertDontSee('最終化前');
    }

    // ========================================
    // WBS 5.1.2: 全処理失敗ケーステスト
    // ========================================

    #[Test]
    public function it_shows_all_failed_error_message()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'processing_finalized_at' => now(),
            'vlm_processed_at' => now(),
            'ocr_processed_at' => now(),
            'tika_processed_at' => now(),
            // 全てのテキストがnullまたは空 = 失敗
            'vlm_markdown' => null,
            'finalized_source' => null,
        ]);

        Gate::before(fn () => true);

        Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->set('selectedTab', 'content')
            ->assertSee('テキスト抽出に失敗しました')
            ->assertSee('サポートに連絡');
    }

    #[Test]
    public function it_shows_retry_button_for_failed_files_with_permission()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'processing_finalized_at' => now(),
            'vlm_processed_at' => now(),
            'ocr_processed_at' => now(),
            'tika_processed_at' => now(),
            'vlm_markdown' => null,
            'finalized_source' => null,
            'contain_content' => false,
        ]);

        Gate::before(fn () => true);

        Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->set('selectedTab', 'content')
            ->assertSee('全ての抽出処理を再実行'); // retry_allの翻訳
    }

    #[Test]
    public function it_detects_all_processing_failed_correctly()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'processing_finalized_at' => now(),
            'vlm_processed_at' => now(),
            'ocr_processed_at' => now(),
            'tika_processed_at' => now(),
            'vlm_markdown' => null,
            'finalized_source' => null,
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id]);

        $this->assertTrue($component->instance()->isAllProcessingFailed());
    }

    // ========================================
    // WBS 5.1.3: 処理タイムアウト表示テスト
    // ========================================

    #[Test]
    public function it_shows_timeout_warning_for_long_running_files()
    {
        config(['mock.attachment.enabled' => false]);
        config(['ledgerleap.processing_timeout_hours' => 24]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'processing_finalized_at' => null, // 未最終化
            'created_at' => now()->subHours(25), // 24時間以上経過
        ]);

        Gate::before(fn () => true);

        Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->set('selectedTab', 'content')
            ->assertSee('タイムアウト')
            ->assertSee('処理時間が制限を超えました');
    }

    #[Test]
    public function it_detects_timeout_correctly()
    {
        config(['mock.attachment.enabled' => false]);
        config(['ledgerleap.processing_timeout_hours' => 24]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'processing_finalized_at' => null,
            'created_at' => now()->subHours(25),
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id]);

        $this->assertTrue($component->instance()->isProcessingTimedOut());
    }

    #[Test]
    public function it_does_not_show_timeout_for_finalized_files()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'processing_finalized_at' => now(), // 最終化済み
            'created_at' => now()->subHours(25),
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id]);

        $this->assertFalse($component->instance()->isProcessingTimedOut());
    }

    #[Test]
    public function it_shows_retry_button_on_timeout_with_permission()
    {
        config(['mock.attachment.enabled' => false]);
        config(['ledgerleap.processing_timeout_hours' => 24]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'processing_finalized_at' => null,
            'created_at' => now()->subHours(25),
        ]);

        // Gate::before で全権限を付与（retry = true）
        Gate::before(fn () => true);

        Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->set('selectedTab', 'content')
            ->assertSee('タイムアウト')
            ->assertSee('全ての抽出処理を再実行'); // retry_all キー
    }

    #[Test]
    public function it_hides_retry_button_on_timeout_without_permission()
    {
        config(['mock.attachment.enabled' => false]);
        config(['ledgerleap.processing_timeout_hours' => 24]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'processing_finalized_at' => null,
            'created_at' => now()->subHours(25),
        ]);

        // view は許可、update/manage_attachments は deny → retry = false
        Gate::before(fn ($user, $ability) => $ability === 'view' ? true : false);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id]);

        // コンポーネントの権限状態を直接検証（全タブが DOM に存在するため assertDontSee は使えない）
        $this->assertFalse($component->instance()->canPerformAction('retry'));
    }

    // ========================================
    // WBS 5.1.4: Tika単独失敗テスト
    // ========================================

    #[Test]
    public function it_shows_tika_only_failed_info()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'processing_finalized_at' => now(),
            'vlm_markdown' => 'VLM解析結果があります',
            'vlm_processed_at' => now(),
            'ocr_processed_at' => now(),
            'tika_processed_at' => now(),
            'finalized_source' => 'vlm',
        ]);

        Gate::before(fn () => true);

        Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->set('selectedTab', 'content')
            ->assertSee('代替のテキストが利用可能');
    }

    #[Test]
    public function it_detects_tika_only_failed_correctly()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'processing_finalized_at' => now(),
            'vlm_markdown' => 'VLM解析結果',
            'vlm_processed_at' => now(),
            'tika_processed_at' => now(),
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id]);

        $this->assertTrue($component->instance()->isTikaOnlyFailed());
    }

    // ========================================
    // WBS 5.1.5: MIMEタイプ不明テスト
    // ========================================

    #[Test]
    public function it_shows_unsupported_format_warning_for_zip_files()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'mime' => 'application/zip',
            'original_mime_type' => 'application/zip',
            'processing_finalized_at' => now(),
        ]);

        Gate::before(fn () => true);

        Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->set('selectedTab', 'content')
            ->assertSee('非対応のファイル形式')
            ->assertSee('テキスト抽出に対応していません');
    }

    #[Test]
    public function it_detects_unknown_mime_type_correctly()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'mime' => 'application/zip',
            'original_mime_type' => 'application/zip',
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id]);

        $this->assertTrue($component->instance()->isUnknownMimeType());
    }

    #[Test]
    public function it_detects_video_files_as_unknown()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'mime' => 'video/mp4',
            'original_mime_type' => 'video/mp4',
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id]);

        $this->assertTrue($component->instance()->isUnknownMimeType());
    }

    // ========================================
    // WBS 5.2.1: キャッシング機能テスト
    // ========================================

    #[Test]
    public function it_caches_preview_text_for_performance()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'processing_finalized_at' => now(),
            'vlm_markdown' => 'VLM解析結果のテキスト',
            'vlm_processed_at' => now(),
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->set('searchKeyword', 'テスト');

        // 1回目の呼び出し（キャッシュなし）
        $firstResult = $component->instance()->hasKeywordHit;

        // 2回目の呼び出し（キャッシュあり）- 同じ結果が返ることを確認
        $secondResult = $component->instance()->hasKeywordHit;

        $this->assertEquals($firstResult, $secondResult);
    }

    #[Test]
    public function it_clears_cache_when_search_keyword_changes()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'processing_finalized_at' => now(),
            'vlm_markdown' => 'VLM解析結果のテキスト',
            'vlm_processed_at' => now(),
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->set('searchKeyword', 'VLM')
            ->assertSet('searchKeyword', 'VLM');

        $firstResult = $component->instance()->hasKeywordHit;
        $this->assertTrue($firstResult); // 'VLM'は含まれる

        // キーワード変更時にキャッシュがクリアされることを確認
        $component->set('searchKeyword', '存在しないキーワード');
        $secondResult = $component->instance()->hasKeywordHit;

        $this->assertFalse($secondResult); // 新しいキーワードでは一致しない
    }

    #[Test]
    public function it_clears_cache_when_active_source_changes()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'processing_finalized_at' => now(),
            'vlm_markdown' => 'VLM解析結果',
            'vlm_processed_at' => now(),
            'ocr_processed_at' => now(),
        ]);

        // OCRテキストを設定
        $this->ledger->content_attached = [
            1 => [
                $file->hashedbasename => [
                    'meta' => [
                        'content' => 'OCR解析結果',
                    ],
                ],
            ],
        ];
        $this->ledger->save();

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->set('activeSource', 'vlm')
            ->set('searchKeyword', 'VLM');

        $firstResult = $component->instance()->hasKeywordHit;
        $this->assertTrue($firstResult); // VLMソースに'VLM'が含まれる

        // ソース変更時にキャッシュがクリアされることを確認
        $component->set('activeSource', 'ocr');
        $secondResult = $component->instance()->hasKeywordHit;

        $this->assertFalse($secondResult); // OCRソースには'VLM'が含まれない
    }

    // ========================================
    // Phase B: ソース切替パフォーマンス改善の回帰テスト
    // ========================================

    #[Test]
    public function it_shows_vlm_rendered_markdown_on_content_tab(): void
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'processing_finalized_at' => now(),
            'vlm_markdown' => '# VLM解析の見出し',
            'vlm_processed_at' => now(),
            'finalized_source' => 'vlm',
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->set('selectedTab', 'content');

        $this->assertSame('vlm', $component->get('activeSource'));

        // VLM rendered で Markdown の内容が表示されること
        $component->assertSee('VLM解析の見出し');
    }

    #[Test]
    public function it_switches_source_from_vlm_to_tika_and_shows_different_content(): void
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'processing_finalized_at' => now(),
            'vlm_markdown' => '# VLMの内容',
            'vlm_processed_at' => now(),
            'tika_processed_at' => now(),
            'finalized_source' => 'vlm',
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->set('selectedTab', 'content');

        // デフォルトは VLM が activeSource
        $this->assertSame('vlm', $component->get('activeSource'));
        $component->assertSee('VLMの内容');

        // Tika に切り替え
        $component->set('activeSource', 'tika');
        $this->assertSame('tika', $component->get('activeSource'));
    }

    #[Test]
    public function it_switches_source_between_vlm_and_structured(): void
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'processing_finalized_at' => now(),
            'vlm_markdown' => '# VLMのマークダウン',
            'vlm_structured_data' => ['key' => 'value'],
            'vlm_processed_at' => now(),
            'finalized_source' => 'vlm',
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->set('selectedTab', 'content');

        // VLM から JSON に切り替え
        $component->set('activeSource', 'structured');
        $this->assertSame('structured', $component->get('activeSource'));

        // JSON から VLM に戻す
        $component->set('activeSource', 'vlm');
        $this->assertSame('vlm', $component->get('activeSource'));
    }

    #[Test]
    public function it_dispatches_preview_text_ready_event_when_requesting_raw_text(): void
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'processing_finalized_at' => now(),
            'vlm_markdown' => '# Raw markdown content',
            'vlm_processed_at' => now(),
            'finalized_source' => 'vlm',
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->set('selectedTab', 'content')
            ->call('requestPreviewText', 'raw')
            ->assertDispatched('preview-text-ready');
    }

    #[Test]
    public function it_switches_source_back_to_original_without_breaking_state(): void
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'processing_finalized_at' => now(),
            'vlm_markdown' => '# VLMの内容',
            'vlm_processed_at' => now(),
            'tika_processed_at' => now(),
            'finalized_source' => 'vlm',
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->set('selectedTab', 'content');

        $this->assertSame('vlm', $component->get('activeSource'));

        // VLM → Tika → VLM の往復
        $component->set('activeSource', 'tika');
        $this->assertSame('tika', $component->get('activeSource'));

        $component->set('activeSource', 'vlm');
        $this->assertSame('vlm', $component->get('activeSource'));

        // VLM の内容が再表示されること
        $component->assertSee('VLMの内容');
    }

    // ========================================
    // Issue③ 回帰テスト: 全ソース事前描画 + 展開ボタン
    // ========================================

    #[Test]
    public function it_returns_full_text_from_get_text_for_source_for_vlm()
    {
        config(['mock.attachment.enabled' => false]);

        $longText = str_repeat("VLM解析結果のテキストです。\n", 650); // 16*650=10400 > 10000
        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'processing_finalized_at' => now(),
            'vlm_markdown' => $longText,
            'vlm_processed_at' => now(),
            'finalized_source' => 'vlm',
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id]);

        $text = $component->instance()->getTextForSource('vlm');
        $this->assertNotNull($text);
        $this->assertGreaterThan(10000, mb_strlen(strip_tags($text)));
    }

    #[Test]
    public function it_shows_expand_button_when_content_is_long()
    {
        config(['mock.attachment.enabled' => false]);

        $longText = str_repeat("VLM解析結果のテキストです。\n", 650); // 16*650=10400 > 10000
        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'processing_finalized_at' => now(),
            'vlm_markdown' => $longText,
            'vlm_processed_at' => now(),
            'finalized_source' => 'vlm',
        ]);

        Gate::before(fn () => true);

        Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->set('selectedTab', 'content')
            ->assertSee(__('ledger.file_inspector.actions.show_all'))
            ->assertSeeHtml('max-h-[40vh]');
    }

    #[Test]
    public function it_always_shows_expand_button_regardless_of_content_length()
    {
        config(['mock.attachment.enabled' => false]);

        $shortText = '短いテキストです';
        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'processing_finalized_at' => now(),
            'vlm_markdown' => $shortText,
            'vlm_processed_at' => now(),
            'finalized_source' => 'vlm',
        ]);

        Gate::before(fn () => true);

        Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->set('selectedTab', 'content')
            ->assertSee($shortText, false)
            ->assertSeeHtml('overflowDetected')
            ->assertSeeHtml('max-h-[40vh]');
    }

    // ========================================
    // Test D: VLM画像参照 → OCRテキスト表示の回帰テスト
    // ========================================

    #[Test]
    public function it_shows_ocr_text_when_vlm_has_only_image_references(): void
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'column_id' => 1,
            'hashedbasename' => 'image_only.jpg',
            'processing_finalized_at' => now(),
            'finalized_source' => 'vlm',
            'vlm_markdown' => '![](images/abc.jpg)',
            'vlm_processed_at' => now(),
        ]);

        $this->ledger->content_attached = [
            0 => [],
            1 => [
                'image_only.jpg' => [
                    'meta' => ['content' => 'OCR抽出テキストが表示される'],
                ],
            ],
        ];
        $this->ledger->save();

        Gate::before(fn () => true);

        Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->set('selectedTab', 'content')
            ->assertSee('OCR抽出テキストが表示される');
    }

    // ========================================
    // IMP-02d (#416): 自動リカバリ状態の可視化テスト
    // ========================================

    #[Test]
    public function it_detects_auto_recovery_in_progress_when_retry_count_is_between_one_and_max()
    {
        config(['mock.attachment.enabled' => false]);
        config(['ledgerleap.hang_monitor.max_retry' => 3]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'retry_count' => 1,
            'last_retried_at' => now(),
            'processing_finalized_at' => null,
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id]);

        $this->assertTrue($component->instance()->isAutoRecoveryInProgress());
        $this->assertFalse($component->instance()->isAutoRecoveryExhausted());
    }

    #[Test]
    public function it_detects_auto_recovery_exhausted_when_retry_count_reaches_max()
    {
        config(['mock.attachment.enabled' => false]);
        config(['ledgerleap.hang_monitor.max_retry' => 3]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'retry_count' => 3,
            'processing_finalized_at' => null,
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id]);

        $this->assertTrue($component->instance()->isAutoRecoveryExhausted());
        $this->assertFalse($component->instance()->isAutoRecoveryInProgress());

        // 上限到達ファイルは手動再試行を許可する状態として扱う（hasExtractionError() = true）
        $this->assertTrue($file->fresh()->hasExtractionError());
    }

    #[Test]
    public function it_does_not_treat_zero_retry_count_as_auto_recovery()
    {
        config(['mock.attachment.enabled' => false]);
        config(['ledgerleap.hang_monitor.max_retry' => 3]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'retry_count' => 0,
            'processing_finalized_at' => null,
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id]);

        $this->assertFalse($component->instance()->isAutoRecoveryInProgress());
        $this->assertFalse($component->instance()->isAutoRecoveryExhausted());
    }

    #[Test]
    public function it_shows_auto_recovery_in_progress_banner()
    {
        config(['mock.attachment.enabled' => false]);
        config(['ledgerleap.hang_monitor.max_retry' => 3]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'retry_count' => 1,
            'processing_finalized_at' => null,
        ]);

        Gate::before(fn () => true);

        Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->set('selectedTab', 'content')
            ->assertSee(__('ledger.file_inspector.status.auto_recovery_in_progress'));
    }

    #[Test]
    public function it_shows_auto_recovery_exhausted_banner_with_manual_retry()
    {
        config(['mock.attachment.enabled' => false]);
        config(['ledgerleap.hang_monitor.max_retry' => 3]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'retry_count' => 3,
            'processing_finalized_at' => null,
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->set('selectedTab', 'content');

        $component->assertSee(__('ledger.file_inspector.status.auto_recovery_exhausted'));

        // 上限到達ファイルは hasExtractionError() が true になり、権限があれば
        // canPerformAction('retry') が true で手動再試行ボタンが出る。
        // （全タブが DOM に存在するため assertSee の文言だけでは検証できない）
        $this->assertTrue($component->instance()->canPerformAction('retry'));
        $this->assertTrue($file->fresh()->hasExtractionError());
    }

    #[Test]
    public function it_treats_retry_count_at_max_minus_one_as_in_progress()
    {
        config(['mock.attachment.enabled' => false]);
        config(['ledgerleap.hang_monitor.max_retry' => 3]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'retry_count' => 2,
            'processing_finalized_at' => null,
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id]);

        $this->assertTrue($component->instance()->isAutoRecoveryInProgress());
        $this->assertFalse($component->instance()->isAutoRecoveryExhausted());

        // 上限未満は hasExtractionError() が false のまま。再試行ボタンを
        // 誤表示しない（上限到達でのみ canPerformAction('retry') が true）。
        $this->assertFalse($file->fresh()->hasExtractionError());
    }

    #[Test]
    public function it_does_not_treat_upper_limit_retry_as_exhausted_while_last_retry_is_in_flight()
    {
        config(['mock.attachment.enabled' => false]);
        config(['ledgerleap.hang_monitor.max_retry' => 3]);
        config(['ledgerleap.hang_monitor.threshold_minutes' => 70]);

        // 上限到達（retry_count = 3）だが、最後の再投入が 70 分以内 → 処理中扱い
        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'retry_count' => 3,
            'last_retried_at' => now()->subMinutes(5),
            'processing_finalized_at' => null,
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id]);

        // 再投入が進行中なら「復旧失敗」とは表示しない
        $this->assertFalse($component->instance()->isAutoRecoveryExhausted());
        $this->assertFalse($component->instance()->isAutoRecoveryInProgress());
    }

    #[Test]
    public function it_treats_upper_limit_retry_as_exhausted_after_last_retry_aged_past_threshold()
    {
        config(['mock.attachment.enabled' => false]);
        config(['ledgerleap.hang_monitor.max_retry' => 3]);
        config(['ledgerleap.hang_monitor.threshold_minutes' => 70]);

        // 上限到達 かつ 最後の再投入から 70 分超 → 復旧失敗
        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'retry_count' => 3,
            'last_retried_at' => now()->subMinutes(75),
            'processing_finalized_at' => null,
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id]);

        $this->assertTrue($component->instance()->isAutoRecoveryExhausted());
        $this->assertFalse($component->instance()->isAutoRecoveryInProgress());
    }

    #[Test]
    public function it_does_not_enable_admin_vlm_retry_for_upper_limit_retry()
    {
        config(['mock.attachment.enabled' => false]);
        config(['ledgerleap.hang_monitor.max_retry' => 3]);

        // 上限到達のハングファイル（VLM 起因でない）には VLM 単体再処理を有効化しない
        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'retry_count' => 3,
            'processing_finalized_at' => null,
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id]);

        $this->assertFalse($component->instance()->canPerformAction('admin_retry'));
    }

    // ========================================
    // Issue #433: 処理中アラートの進捗表示
    // ========================================

    #[Test]
    public function it_reports_vlm_source_as_processing_when_failure_recorded_before_finalization()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'mime' => 'image/png',
            'status' => AttachedFileStatus::PARALLEL_PROCESSING,
            'vlm_failed_at' => now(),
            'processing_finalized_at' => null,
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id]);

        // Issue #433: 最終化前は個別失敗を「処理中」とする。一覧/カード側の
        // AttachedFile::getDisplayStatus() と同じルール。VLM 無効環境で即座に
        // vlm_failed_at が記録されても、最終化までは「処理中」表示になる（W7 の意図も維持）。
        $this->assertSame('processing', $component->instance()->getSourceStatus('vlm'));
    }

    #[Test]
    public function it_reports_vlm_source_as_error_after_finalization_when_failure_recorded()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'mime' => 'image/png',
            'status' => AttachedFileStatus::VLM_FAILED,
            'vlm_failed_at' => now(),
            'processing_finalized_at' => now(),
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id]);

        // 最終化後は個別失敗がそのまま「失敗」として表面化する。
        $this->assertSame('error', $component->instance()->getSourceStatus('vlm'));
    }

    #[Test]
    public function it_reports_tika_source_as_processing_when_failure_recorded_before_finalization()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'mime' => 'image/png',
            'status' => AttachedFileStatus::TIKA_FAILED,
            'processing_finalized_at' => null,
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id]);

        // Issue #433: 最終化前は個別失敗を「処理中」とする（VLM/OCR 対象ファイル）。
        $this->assertSame('processing', $component->instance()->getSourceStatus('tika'));
    }

    #[Test]
    public function it_reports_ocr_source_as_processing_when_failure_recorded_before_finalization()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'mime' => 'image/png',
            'status' => AttachedFileStatus::OCR_FAILED,
            'ocr_failed_at' => now(),
            'processing_finalized_at' => null,
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id]);

        // Issue #433: OCR 失敗も最終化前は「処理中」とする（getOcrStatus は ocr_failed_at を見る）。
        $this->assertSame('processing', $component->instance()->getSourceStatus('ocr'));
    }

    #[Test]
    public function it_reports_ocr_source_as_error_after_finalization_when_failure_recorded()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'mime' => 'image/png',
            'status' => AttachedFileStatus::OCR_FAILED,
            'ocr_failed_at' => now(),
            'processing_finalized_at' => now(),
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id]);

        // 最終化後は OCR 失敗が「失敗」として表面化する。
        $this->assertSame('error', $component->instance()->getSourceStatus('ocr'));
    }

    #[Test]
    public function it_returns_chip_states_only_for_applicable_sources()
    {
        config(['mock.attachment.enabled' => false]);
        config(['vlm.enabled' => true]);

        // Office 文書は Tika のみ実行されるため、チップも Tika だけになる
        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'status' => AttachedFileStatus::INITIAL_PROCESSING,
            'tika_processed_at' => null,
            'processing_finalized_at' => null,
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id]);

        $this->assertSame(
            [['source' => 'tika', 'state' => 'processing']],
            $component->instance()->extractionChipStates()
        );
    }

    #[Test]
    public function it_marks_ocr_chip_not_applicable_when_ocr_ran_without_text_output()
    {
        config(['mock.attachment.enabled' => false]);
        config(['vlm.enabled' => true]);

        // テキスト付き PDF は OCR が最適化のみで終わり、抽出テキストを持たない。
        // ocr_processed_at は記録されるため、旧ロジックでは「結果なし」扱いだった（W8）
        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'mime' => 'application/pdf',
            'status' => AttachedFileStatus::PARALLEL_PROCESSING,
            'ocr_processed_at' => now(),
            'processing_finalized_at' => null,
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id]);

        $chips = collect($component->instance()->extractionChipStates())->pluck('state', 'source');

        $this->assertSame('not_applicable', $chips['ocr']);
        $this->assertSame('processing', $chips['vlm']);
    }

    #[Test]
    public function it_builds_processing_alert_message_from_applicable_sources_only()
    {
        config(['mock.attachment.enabled' => false]);
        config(['vlm.enabled' => true]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'status' => AttachedFileStatus::INITIAL_PROCESSING,
            'tika_processed_at' => null,
            'processing_finalized_at' => null,
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id]);

        $message = $component->instance()->processingAlertMessage();

        // Office 文書では Tika のみなので、OCR や VLM を名指さない（W1/W4）
        $this->assertStringContainsString(__('ledger.file_inspector.source.tika'), $message);
        $this->assertStringNotContainsString(__('ledger.file_inspector.source.ocr'), $message);
        $this->assertStringNotContainsString(__('ledger.file_inspector.source.vlm'), $message);
    }

    #[Test]
    public function it_detects_any_source_processing_for_unfinished_file()
    {
        config(['mock.attachment.enabled' => false]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'status' => AttachedFileStatus::INITIAL_PROCESSING,
            'tika_processed_at' => null,
            'processing_finalized_at' => null,
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id]);

        $this->assertTrue($component->instance()->isAnySourceProcessing());

        // 完了後は false になる（wire:poll の停止条件）
        $file->update([
            'tika_processed_at' => now(),
            'status' => AttachedFileStatus::COMPLETED,
            'processing_finalized_at' => now(),
        ]);

        $component->call('openInspector', ['id' => $file->id]);

        $this->assertFalse($component->instance()->isAnySourceProcessing());
    }

    #[Test]
    public function it_stops_processing_alert_when_only_applicable_source_completes()
    {
        config(['mock.attachment.enabled' => false]);

        // Office 文書: VLM/OCR ジョブ自体が投入されない。Tika 完了後、finalize 書き込みを
        // 待つ窓でも getSourceStatus() の推測上の「processing」に引っ張られずアラートを止める
        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'tenant_id' => $this->tenant->id,
            'mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'status' => AttachedFileStatus::PARALLEL_PROCESSING,
            'tika_processed_at' => now(),
            'processing_finalized_at' => null,
        ]);

        Gate::before(fn () => true);

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id]);

        $this->assertFalse($component->instance()->isAnySourceProcessing());
    }

    /**
     * Issue #433: 抽出中に開いたインスペクターが、そのときの中途半端なソースへ
     * 固定されないことを担保する。
     */
    private function makeProcessingFileWithTikaText(): AttachedFile
    {
        // 本番同様に VLM を有効にする。無効だと applicableExtractionSources() が
        // vlm を含めず、抽出中でも「処理中」にならないため poll も張られない。
        config(['vlm.enabled' => true]);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledger->ledger_define_id,
            'column_id' => 1,
            'filename' => 'follow_source.pdf',
            'hashedbasename' => 'follow_source.pdf',
            'mime' => 'application/pdf',
            'status' => AttachedFileStatus::PARALLEL_PROCESSING->value,
            'tika_processed_at' => now(),
            'ocr_processed_at' => now(),
            'vlm_markdown' => null,
            'processing_finalized_at' => null,
            'finalized_source' => null,
            'tenant_id' => $this->tenant->id,
        ]);

        // content_attached は数値添字が column ID。AsColumnArrayJson が詰め直すため、
        // 手前の列を空配列で埋めて column_id の位置に置く
        $this->ledger->content_attached = [
            0 => [],
            1 => ['follow_source.pdf' => ['meta' => ['content' => 'tika-extracted-text']]],
        ];
        $this->ledger->saveQuietly();

        return $file;
    }

    #[Test]
    public function it_never_selects_ocr_as_the_active_source(): void
    {
        config(['mock.attachment.enabled' => false]);
        Gate::before(fn () => true);

        $file = $this->makeProcessingFileWithTikaText();

        // OCR も Tika も同じキーからテキストを読むため、両方 completed になる。
        // 内容タブに OCR のペインが無いので、選ばれてはならない（Issue #433）。
        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->assertSet('activeSource', 'tika');

        // poll 後も ledger リレーションが読め、tika が completed のままであること
        $component->call('followBestAvailableSource')->assertSet('activeSource', 'tika');

        $this->assertSame('completed', $component->instance()->getSourceStatus('tika'));
    }

    #[Test]
    public function it_follows_vlm_once_it_completes_while_the_inspector_stays_open(): void
    {
        config(['mock.attachment.enabled' => false]);
        Gate::before(fn () => true);

        $file = $this->makeProcessingFileWithTikaText();

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->assertSet('activeSource', 'tika')
            // 追従は poll が明示的に呼ぶ。render() から呼ぶと public プロパティへの
            // 代入になり再描画ループを招く（livewire.instructions.md、Evidence: #243）
            ->assertSeeHtml('wire:poll.10s="followBestAvailableSource"');

        // wire:poll の最中に VLM が完了する
        $file->forceFill(['vlm_markdown' => '# vlm-extracted-text'])->saveQuietly();

        $component->call('followBestAvailableSource')->assertSet('activeSource', 'vlm');
    }

    #[Test]
    public function it_stops_following_after_the_user_picks_a_source(): void
    {
        config(['mock.attachment.enabled' => false]);
        Gate::before(fn () => true);

        $file = $this->makeProcessingFileWithTikaText();

        $component = Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->call('switchSource', 'tika')
            ->assertSet('sourcePinnedByUser', true);

        $file->forceFill(['vlm_markdown' => '# vlm-extracted-text'])->saveQuietly();

        // 利用者が選んだ後は、読んでいる本文を勝手に入れ替えない
        $component->call('followBestAvailableSource')->assertSet('activeSource', 'tika');
    }

    #[Test]
    public function it_rejects_an_unknown_active_source_from_the_client(): void
    {
        config(['mock.attachment.enabled' => false]);
        Gate::before(fn () => true);

        $file = $this->makeProcessingFileWithTikaText();

        // 未知の値はどのペインにも一致せず本文が空のまま固定されるため、
        // 受け付けずピン留めもしない（Issue #433）
        Livewire::test(FileInspector::class, ['tenantId' => $this->tenant->id])
            ->call('openInspector', ['id' => $file->id])
            ->set('activeSource', 'not-a-source')
            ->assertSet('activeSource', 'tika')
            ->assertSet('sourcePinnedByUser', false);
    }
}
