<?php

namespace Tests\Feature\Helpers;

use App\Helpers\AttachedFilePathHelper;
use App\Models\AttachedFile;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class AttachedFilePathHelperTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
    }

    #[Test]
    public function get_attachment_path_generates_tenant_specific_path()
    {
        Storage::fake('public');
        $tenant = Tenant::factory()->create();
        tenancy()->initialize($tenant);

        $ledgerDefineId = 1;
        $hashedBasename = 'testfile.jpg';

        $path = AttachedFilePathHelper::getAttachmentPath($ledgerDefineId, $hashedBasename);

        $expectedPath = 'tenants/'.$tenant->id.'/Ledger/Attachments/'.$ledgerDefineId.'/'.$hashedBasename;

        $this->assertEquals($expectedPath, $path);
        Storage::disk('public')->assertExists('tenants/'.$tenant->id.'/Ledger/Attachments/'.$ledgerDefineId);
    }

    #[Test]
    public function get_original_attachment_path_generates_tenant_specific_path()
    {
        Storage::fake('public');
        $tenant = Tenant::factory()->create();
        tenancy()->initialize($tenant);

        $ledgerDefineId = 1;
        $hashedBasename = 'testfile.jpg';

        $path = AttachedFilePathHelper::getOriginalAttachmentPath($ledgerDefineId, $hashedBasename);

        $expectedPath = 'tenants/'.$tenant->id.'/Ledger/Attachments/'.$ledgerDefineId.'/Originals/'.$hashedBasename;

        $this->assertEquals($expectedPath, $path);
        Storage::disk('public')->assertExists('tenants/'.$tenant->id.'/Ledger/Attachments/'.$ledgerDefineId.'/Originals');
    }

    #[Test]
    public function get_thumbnail_storage_path_generates_tenant_specific_path()
    {
        Storage::fake('public');
        $tenant = Tenant::factory()->create();
        tenancy()->initialize($tenant);

        $hashedBasename = 'testfile.jpg';

        $path = AttachedFilePathHelper::getThumbnailStoragePath($hashedBasename);

        $expectedPath = 'tenants/'.$tenant->id.'/Ledger/thumbs/'.$hashedBasename;

        $this->assertEquals($expectedPath, $path);
        Storage::disk('public')->assertExists('tenants/'.$tenant->id.'/Ledger/thumbs');
    }

    #[Test]
    public function it_logs_error_when_tenant_is_not_initialized()
    {
        // テナントを初期化しない（setUpRefreshDatabaseWithTenant() が共有テナントを
        // 初期化済みのため、明示的に終了させる）
        tenancy()->end();

        Log::spy();

        $path = AttachedFilePathHelper::getAttachmentPath(1, 'test.jpg');

        // パスがnullまたは空であることを確認（実装による）
        $this->assertEmpty($path);

        // エラーログが記録されたことを確認
        Log::shouldHaveReceived('error')->once()->with('Tenant ID not found while generating attachment path.');
    }

    #[Test]
    public function get_vlm_image_storage_path_generates_tenant_specific_path_on_local_disk(): void
    {
        Storage::fake('local');
        $tenant = Tenant::factory()->create();
        tenancy()->initialize($tenant);

        $hashedBasename = 'abc123.jpg';

        $path = AttachedFilePathHelper::getVlmImageStoragePath($hashedBasename, '63f3.jpg');

        $expected = 'tenants/'.$tenant->id.'/Ledger/vlm-images/'.$hashedBasename.'/63f3.jpg';

        $this->assertEquals($expected, $path);
    }

    #[Test]
    public function is_valid_vlm_image_name_rejects_traversal_and_accepted_names(): void
    {
        $this->assertTrue(AttachedFilePathHelper::isValidVlmImageName('63f3.jpg'));
        $this->assertTrue(AttachedFilePathHelper::isValidVlmImageName('a_b-c.2.png'));
        // basename() に剥がれた末端名が有効なら横断は起きない。
        $this->assertTrue(AttachedFilePathHelper::isValidVlmImageName('../../etc/passwd'));

        $this->assertFalse(AttachedFilePathHelper::isValidVlmImageName('..'));
        $this->assertFalse(AttachedFilePathHelper::isValidVlmImageName('.'));
        $this->assertFalse(AttachedFilePathHelper::isValidVlmImageName('bad name.jpg'));
        $this->assertFalse(AttachedFilePathHelper::isValidVlmImageName(''));
    }

    #[Test]
    public function cleanup_orphaned_vlm_images_removes_dirs_without_attached_file(): void
    {
        Storage::fake('local');
        $tenant = Tenant::factory()->create();
        tenancy()->initialize($tenant);

        $kept = 'kept.jpg';
        $orphan = 'orphan.jpg';

        $user = User::factory()->create();
        $ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $ledger = Ledger::factory()->create([
            'tenant_id' => $tenant->id,
            'ledger_define_id' => $ledgerDefine->id,
            'creator_id' => $user->id,
        ]);
        AttachedFile::factory()->create([
            'tenant_id' => $tenant->id,
            'ledger_id' => $ledger->id,
            'hashedbasename' => $kept,
        ]);

        $baseDir = 'tenants/'.$tenant->id.'/Ledger/vlm-images';
        Storage::disk('local')->put($baseDir.'/'.$kept.'/img.jpg', 'kept');
        Storage::disk('local')->put($baseDir.'/'.$orphan.'/img.jpg', 'orphan');

        $deleted = AttachedFilePathHelper::cleanupOrphanedVlmImages($tenant->id);

        $this->assertSame(1, $deleted);
        Storage::disk('local')->assertExists($baseDir.'/'.$kept.'/img.jpg');
        Storage::disk('local')->assertMissing($baseDir.'/'.$orphan.'/img.jpg');
    }
}
