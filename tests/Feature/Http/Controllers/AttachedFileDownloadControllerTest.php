<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\AttachedFileStatus;
use App\Helpers\AttachedFilePathHelper;
use App\Jobs\Ledger\GenerateThumbnail;
use App\Models\AttachedFile;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AttachedFile\VlmImageResolver;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

class AttachedFileDownloadControllerTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    protected bool $fakeQueue = false;

    protected Tenant $tenant;

    protected User $user;

    protected LedgerDefine $ledgerDefine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->tenant = $this->getTenant();
        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        tenancy()->initialize($this->tenant);

        $folder = Folder::factory()->create([
            'tenant_id' => $this->tenant->id,
            'creator_id' => $this->user->id,
        ]);

        // ADD-16 (#352): テナントルートのアクセス判定を通すために配属を表現する。
        $this->grantTenantAccess($this->user, $this->tenant);

        $this->ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'folder_id' => $folder->id,
        ]);
    }

    #[Test]
    public function it_queues_thumbnail_generation_only_once_when_thumbnail_is_missing(): void
    {
        Storage::fake('public');
        Queue::fake();

        Gate::before(function () {
            return true;
        });

        $originalPath = 'attachments/originals/fallback-image.jpg';
        Storage::disk('public')->put($originalPath, UploadedFile::fake()->image('fallback-image.jpg')->get());

        $ledger = Ledger::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
        ]);

        $file = AttachedFile::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'column_id' => 0,
            'filename' => 'fallback-image.pdf',
            'hashedbasename' => 'fallback-image.jpg',
            'path' => 'attachments/fallback-image.pdf',
            'original_file_path' => $originalPath,
            'mime' => 'application/pdf',
            'original_mime_type' => 'image/jpeg',
            'status' => AttachedFileStatus::COMPLETED->value,
        ]);

        $response = $this->get(tenant_route_url('file.download', [
            'attachedFile' => $file->id,
            'thumbnail' => true,
        ]));

        $secondResponse = $this->get(tenant_route_url('file.download', [
            'attachedFile' => $file->id,
            'thumbnail' => true,
        ]));

        $response->assertOk();
        $secondResponse->assertOk();
        $response->assertHeader('Content-Type', 'image/svg+xml');
        $secondResponse->assertHeader('Content-Type', 'image/svg+xml');
        $this->assertStringContainsString('Processing', $response->getContent());
        $this->assertSame(AttachedFileStatus::OPTIMIZING->value, $file->fresh()->status->value);

        Queue::assertPushed(GenerateThumbnail::class, 1);
    }

    #[Test]
    public function download_with_correct_hash_succeeds(): void
    {
        Storage::fake('public');
        Gate::before(fn () => true);

        $filePath = AttachedFilePathHelper::getAttachmentPath($this->ledgerDefine->id, 'correct_hash.pdf');
        Storage::disk('public')->put($filePath, 'test content');

        $ledger = Ledger::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
        ]);

        $file = AttachedFile::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'column_id' => 0,
            'filename' => 'correct.pdf',
            'hashedbasename' => 'correct_hash.pdf',
            'path' => $filePath,
            'mime' => 'application/pdf',
            'status' => AttachedFileStatus::COMPLETED->value,
        ]);

        $response = $this->get(tenant_route_url('file.download', [
            'attachedFile' => $file->id,
            'hash' => 'correct_hash.pdf',
        ]));

        $response->assertOk();
    }

    #[Test]
    public function download_with_incorrect_hash_returns_404(): void
    {
        Storage::fake('public');
        Gate::before(fn () => true);

        $filePath = AttachedFilePathHelper::getAttachmentPath($this->ledgerDefine->id, 'real_hash.pdf');
        Storage::disk('public')->put($filePath, 'test content');

        $ledger = Ledger::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
        ]);

        $file = AttachedFile::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'column_id' => 0,
            'filename' => 'real.pdf',
            'hashedbasename' => 'real_hash.pdf',
            'path' => $filePath,
            'mime' => 'application/pdf',
            'status' => AttachedFileStatus::COMPLETED->value,
        ]);

        $response = $this->get(tenant_route_url('file.download', [
            'attachedFile' => $file->id,
            'hash' => 'wrong_hash.pdf',
        ]));

        $response->assertNotFound();
    }

    #[Test]
    public function download_without_hash_still_works(): void
    {
        Storage::fake('public');
        Gate::before(fn () => true);

        $filePath = AttachedFilePathHelper::getAttachmentPath($this->ledgerDefine->id, 'no_hash_check.pdf');
        Storage::disk('public')->put($filePath, 'test content');

        $ledger = Ledger::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
        ]);

        $file = AttachedFile::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'column_id' => 0,
            'filename' => 'nohash.pdf',
            'hashedbasename' => 'no_hash_check.pdf',
            'path' => $filePath,
            'mime' => 'application/pdf',
            'status' => AttachedFileStatus::COMPLETED->value,
        ]);

        $response = $this->get(tenant_route_url('file.download', [
            'attachedFile' => $file->id,
        ]));

        $response->assertOk();
    }

    #[Test]
    public function vlm_image_returns_saved_image_with_permission(): void
    {
        Storage::fake('local');
        Gate::before(fn () => true);

        $ledger = Ledger::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
        ]);

        $file = AttachedFile::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'column_id' => 0,
            'filename' => 'sample.pdf',
            'hashedbasename' => 'sample_hash.pdf',
            'path' => 'attachments/sample.pdf',
            'mime' => 'application/pdf',
            'status' => AttachedFileStatus::COMPLETED->value,
        ]);

        $path = AttachedFilePathHelper::getVlmImageStoragePath(
            $file->hashedbasename,
            '63f3.jpg',
            $this->tenant->id,
        );
        Storage::disk('local')->put($path, 'fake-jpeg-bytes');

        $response = $this->get(tenant_route_url('file.vlm-image', [
            'attachedFile' => $file->id,
            'name' => '63f3.jpg',
        ]));

        $response->assertOk();
        $this->assertSame('fake-jpeg-bytes', $response->streamedContent());
    }

    #[Test]
    public function vlm_image_returns_forbidden_without_permission(): void
    {
        Storage::fake('local');

        $ledger = Ledger::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
        ]);

        $file = AttachedFile::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'column_id' => 0,
            'filename' => 'sample.pdf',
            'hashedbasename' => 'sample_hash.pdf',
            'path' => 'attachments/sample.pdf',
            'mime' => 'application/pdf',
            'status' => AttachedFileStatus::COMPLETED->value,
        ]);

        $response = $this->get(tenant_route_url('file.vlm-image', [
            'attachedFile' => $file->id,
            'name' => '63f3.jpg',
        ]));

        $response->assertForbidden();
    }

    #[Test]
    public function vlm_image_returns_not_found_for_missing_image(): void
    {
        Storage::fake('local');
        Gate::before(fn () => true);

        $ledger = Ledger::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
        ]);

        $file = AttachedFile::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'column_id' => 0,
            'filename' => 'sample.pdf',
            'hashedbasename' => 'sample_hash.pdf',
            'path' => 'attachments/sample.pdf',
            'mime' => 'application/pdf',
            'status' => AttachedFileStatus::COMPLETED->value,
        ]);

        $response = $this->get(tenant_route_url('file.vlm-image', [
            'attachedFile' => $file->id,
            'name' => 'missing.jpg',
        ]));

        $response->assertNotFound();
    }

    #[Test]
    public function vlm_image_rejects_names_that_do_not_match_the_route_where(): void
    {
        Storage::fake('local');
        Gate::before(fn () => true);

        // 「..」を含む名前はルートの where(name) に一致しないため404として返る。
        $ledger = Ledger::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
        ]);

        $file = AttachedFile::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'column_id' => 0,
            'filename' => 'sample.pdf',
            'hashedbasename' => 'sample_hash.pdf',
            'path' => 'attachments/sample.pdf',
            'mime' => 'application/pdf',
            'status' => AttachedFileStatus::COMPLETED->value,
        ]);

        $response = $this->get(tenant_route_url('file.vlm-image', [
            'attachedFile' => $file->id,
            'name' => '../evil.jpg',
        ]));

        $response->assertNotFound();
    }

    #[Test]
    public function resolver_が生成した_ur_l_から画像が配信される(): void
    {
        // F2 (#423 review): VlmImageResolver が生成する URL を、実際にルーターへ与えて
        // 200 + バイトが返ることを検証する。resolver とコントローラの URL 形状の
        // 乖離（ルートから外れる場合など）を、サブ文字列一致でなく実経路で検出する。
        Storage::fake('local');
        Gate::before(fn () => true);

        $ledger = Ledger::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
        ]);

        $file = AttachedFile::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'column_id' => 0,
            'filename' => 'sample.pdf',
            'hashedbasename' => 'sample_hash.pdf',
            'path' => 'attachments/sample.pdf',
            'mime' => 'application/pdf',
            'status' => AttachedFileStatus::COMPLETED->value,
        ]);

        $path = AttachedFilePathHelper::getVlmImageStoragePath(
            $file->hashedbasename,
            'e2e.jpg',
            $this->tenant->id,
        );
        Storage::disk('local')->put($path, 'e2e-jpeg-bytes');

        $resolved = app(VlmImageResolver::class)->resolve(
            '![](images/e2e.jpg)',
            $file,
            $this->tenant->id,
        );

        // resolver はマークダウン `![alt](url)` を返すため、URL 部分を切り出す。
        preg_match('#!\[[^\]]*\]\(([^)]+)\)#', $resolved, $m);
        $imageUrl = $m[1] ?? null;
        $this->assertNotNull($imageUrl, 'resolver output must contain a markdown URL: '.$resolved);

        $response = $this->get($imageUrl);
        $response->assertOk();
        $this->assertSame('e2e-jpeg-bytes', $response->streamedContent());
    }
}
