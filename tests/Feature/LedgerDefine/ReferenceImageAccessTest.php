<?php

namespace Tests\Feature\LedgerDefine;

use App\Enums\FolderPermissionType;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\LedgerDefine\ReferencePdfPages;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * Issue #529 S1: 参考資料の画像は、定義の更新権限ではなく、定義のフォルダを読めるかで配る。
 *
 * Gate::before で全許可にせず、実際のロールとフォルダ権限で見る。
 * 旧フォーム（HandlesFormInitialization::initBackgroundImages）も同じ経路でこの URL を引くため、
 * 旧フォームの背景画像もこの判定の影響を受ける。
 */
class ReferenceImageAccessTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private Tenant $refTenant;

    private Folder $definitionFolder;

    private Folder $otherFolder;

    private LedgerDefine $ledgerDefine;

    private string $path = 'ledger-define-reference/sample.pdf';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->refTenant = $this->getTenant();
        $owner = User::factory()->create();

        $this->otherFolder = Folder::factory()->create(['tenant_id' => $this->refTenant->id, 'creator_id' => $owner->id]);
        $this->definitionFolder = Folder::factory()->create(['tenant_id' => $this->refTenant->id, 'creator_id' => $owner->id]);

        $this->ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->refTenant->id,
            'folder_id' => $this->definitionFolder->id,
            'column_define' => [
                new ColumnDefine((object) [
                    'id' => 0, 'name' => 'Column 1', 'type' => 'files', 'order' => 1,
                    'file' => (object) ['path' => $this->path, 'name' => 'sample.pdf', 'pages' => 1],
                ]),
            ],
        ]);

        Storage::fake('public');
        Storage::disk('public')->put($this->path, 'original');
        Storage::disk('public')->put('thumbnails/'.$this->path, 'thumb');
        Storage::disk('public')->put(ReferencePdfPages::pagePath($this->path, 1), 'page');
    }

    /** 実際のロールとフォルダ権限を与えたユーザー。$spatie は Spatie の権限名。 */
    private function userWith(Folder $folder, FolderPermissionType $permission, array $spatie = []): User
    {
        $user = User::factory()->create();
        $role = Role::create(['name' => 'ref-role-'.uniqid(), 'guard_name' => 'web']);
        foreach ($spatie as $name) {
            $role->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $user->assignRole($role);

        DB::table('role_folder_permissions')->insert([
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => $permission->value,
            'modifier_id' => $user->id,
        ]);

        app(UserService::class)->flushAllUserPermissionsCache();
        app(TenantAccessService::class)->clearAllCache();
        app(WritableFolderRepository::class)->clearAllCache($user);

        return $user;
    }

    private function url(array $query = [], ?int $ledgerDefineId = null): string
    {
        return route('ledgerDefine.background-image', [
            'tenant' => $this->refTenant->id,
            'ledgerDefineId' => $ledgerDefineId ?? $this->ledgerDefine->id,
            'columnId' => 0,
        ] + $query);
    }

    #[Test]
    public function a_folder_reader_without_update_permission_gets_original_thumbnail_and_page(): void
    {
        $reader = $this->userWith($this->definitionFolder, FolderPermissionType::READ);
        $this->actingAs($reader);

        $this->assertFalse($reader->can('update', $this->ledgerDefine));

        $this->get($this->url())->assertOk();
        $this->get($this->url(['thumbnail' => 1]))->assertOk();
        if (extension_loaded('imagick')) {
            $this->get($this->url(['page' => 1]))->assertOk()->assertHeader('Content-Type', 'image/webp');
        }
    }

    #[Test]
    public function a_user_who_cannot_read_the_folder_gets_403(): void
    {
        // 別フォルダを読めるのでテナントには入れるが、定義のフォルダは読めない
        $user = $this->userWith($this->otherFolder, FolderPermissionType::READ);
        $this->actingAs($user);

        $this->get($this->url())->assertForbidden();
        $this->get($this->url(['thumbnail' => 1]))->assertForbidden();
        $this->get($this->url(['page' => 1]))->assertForbidden();
    }

    #[Test]
    public function update_permission_without_folder_read_is_still_403(): void
    {
        $user = $this->userWith($this->otherFolder, FolderPermissionType::READ, ['update_ledger_defines', 'manage_ledger_defines']);
        $this->actingAs($user);

        $this->get($this->url())->assertForbidden();
    }

    #[Test]
    public function a_definition_of_another_tenant_is_404(): void
    {
        $reader = $this->userWith($this->definitionFolder, FolderPermissionType::READ);
        $this->actingAs($reader);

        $other = LedgerDefine::withoutTenancy()->create(
            LedgerDefine::factory()->make([
                'tenant_id' => 'other-tenant-'.uniqid(),
                'folder_id' => $this->definitionFolder->id,
            ])->getAttributes()
        );

        $this->get($this->url([], $other->id))->assertNotFound();
    }
}
