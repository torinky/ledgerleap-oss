<?php

namespace Tests\Feature\LedgerDiff;

use App\Enums\FolderPermissionType;
use App\Livewire\Ledger\ShowDiff;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 差分の画面の閲覧認可（#631）。ledger.show と同じく、フォルダーを読めない利用者には出さない。
 */
class ShowAuthorizationTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private Ledger $ledger;

    private User $reader;

    private User $outsider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();

        Permission::findOrCreate('view_ledgers', 'web');
        $readerRole = Role::findOrCreate('diff-reader', 'web');
        $readerRole->givePermissionTo('view_ledgers');
        $outsiderRole = Role::findOrCreate('diff-outsider', 'web');
        $outsiderRole->givePermissionTo('view_ledgers');

        $this->reader = User::factory()->create()->assignRole($readerRole);
        $this->outsider = User::factory()->create()->assignRole($outsiderRole);

        $this->tenant->run(function () use ($readerRole, $outsiderRole) {
            $folder = Folder::factory()->create();
            // 部外者はテナントへの入口（別フォルダの READ）だけを持ち、記録のフォルダは読めない
            $otherFolder = Folder::factory()->create();
            RoleFolderPermission::create([
                'role_id' => $outsiderRole->id,
                'folder_id' => $otherFolder->id,
                'permission' => FolderPermissionType::READ,
                'modifier_id' => $this->outsider->id,
            ]);
            $define = LedgerDefine::factory()->create([
                'folder_id' => $folder->id,
                'column_define' => [
                    ['id' => 0, 'name' => 'DocID', 'type' => 'auto_number', 'order' => 1, 'options' => []],
                    ['id' => 1, 'name' => 'Title', 'type' => 'text', 'order' => 2, 'options' => []],
                ],
            ]);
            $this->ledger = Ledger::factory()->create(['ledger_define_id' => $define->id, 'content' => ['ABC-1', 'Title']]);
            LedgerDiff::factory()->create([
                'ledger_id' => $this->ledger->id,
                'creator_id' => $this->reader->id,
                'modifier_id' => $this->reader->id,
                'content' => ['ABC-1', 'Title'],
                'column_define' => $define->column_define,
            ]);

            RoleFolderPermission::create([
                'role_id' => $readerRole->id,
                'folder_id' => $folder->id,
                'permission' => FolderPermissionType::READ,
                'modifier_id' => $this->reader->id,
            ]);
        });

        app(UserService::class)->flushAllUserPermissionsCache();
        app(TenantAccessService::class)->clearAllCache();
    }

    private function url(): string
    {
        return route('ledgerDiff.show', ['tenant' => $this->tenant, 'ledgerId' => $this->ledger->id]);
    }

    #[Test]
    public function folder_reader_can_open_diff_screen(): void
    {
        config(['ledgerleap.features.ledger_v2' => false]); // 旧の画面
        $this->actingAs($this->reader)->get($this->url())->assertOk();
    }

    #[Test]
    public function user_without_folder_read_gets_403_on_diff_screen(): void
    {
        $this->actingAs($this->outsider)->get($this->url())->assertForbidden();
    }

    #[Test]
    public function show_diff_component_mount_denies_user_without_folder_read(): void
    {
        $this->tenant->run(function () {
            Livewire::actingAs($this->outsider)
                ->test(ShowDiff::class, ['ledgerId' => $this->ledger->id])
                ->assertForbidden();
        });
    }
}
