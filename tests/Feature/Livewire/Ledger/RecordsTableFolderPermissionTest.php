<?php

namespace Tests\Feature\Livewire\Ledger;

use App\Enums\FolderPermissionType;
use App\Livewire\Ledger\RecordsTable;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Role as AppRole;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * 読み取り権限の無いフォルダの台帳一覧を開いたときに何が見えるかを固定する。
 *
 * フォルダツリーはスペース内の全フォルダを出し、行はどれも押せるリンクである
 * （Issue #352 / ADD-19）。ルートにも `IndexManager` にも権限の判定は無いため、
 * 権限の無いフォルダの台帳一覧は**開ける**。止めているのは行の描画で、
 * `records-table.blade.php` が `can('ledgerView', $ledgerDefine)` を計算し、
 * `components/ledger/table-row.blade.php` がカラムのループの中で
 * `@if (!$canView)` によりセルの中身を「閲覧権限がありません」へ置き換える。
 *
 * つまり境界は「レコードが在ることは分かるが、中身は読めない」ところに引かれている。
 * ADD-11b の 2 層可視性（構造はメタデータ層、中身は内容層）と同じ線である。
 *
 * **この挙動には従来テストが無かった**（2026-08-09 に利用者向け文書を直す過程で判明）。
 * 文書へ書く以上、書いた内容が壊れたら落ちる場所が要る。
 */
class RecordsTableFolderPermissionTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected Folder $folder;

    protected LedgerDefine $define;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create([
            'id' => 'perm-'.uniqid('', true),
            'name' => 'Permission Tenant',
        ]);

        $this->tenant->run(function () {
            $owner = User::factory()->create(['email' => 'owner-'.uniqid('', true).'@example.com']);

            $this->folder = Folder::factory()->create([
                'title' => '経理部',
                'parent_id' => null,
                'creator_id' => $owner->id,
                'modifier_id' => $owner->id,
            ]);
            Folder::fixTree();

            $this->define = LedgerDefine::factory()->create([
                'title' => '請求書台帳',
                'folder_id' => $this->folder->id,
                'creator_id' => $owner->id,
                'modifier_id' => $owner->id,
            ]);
        });

        tenancy()->initialize($this->tenant);
    }

    #[Test]
    public function it_masks_record_cells_for_a_folder_without_read_permission(): void
    {
        $ledger = $this->ledgerWithContent('秘密の請求内容');

        $this->actingAs($this->userWithViewLedgers());

        // `RecordsTable` は lazy なので、そのままだとプレースホルダしか返らない。
        Livewire::withoutLazyLoading();

        $html = Livewire::test(RecordsTable::class, [
            'selectedLedgerDefineIds' => [$this->define->id],
            'currentFolderId' => $this->folder->id,
            'tenantId' => $this->tenant->id,
        ])->html();

        // 中身は出ない。
        $this->assertStringNotContainsString('秘密の請求内容', $html);

        // 「読めない」ことは出る。存在まで隠すわけではない（2 層可視性）。
        $this->assertStringContainsString(__('ledger.not_allow_view'), $html);

        $this->assertNotNull($ledger->id);
    }

    #[Test]
    public function it_shows_record_content_when_the_folder_is_readable(): void
    {
        // 対照。これが無いと、上のテストは「そもそも何も描画されない」でも通ってしまう。
        $this->ledgerWithContent('秘密の請求内容');

        $reader = $this->userWithViewLedgers();
        $this->grantRead($reader, $this->folder);

        Livewire::withoutLazyLoading();

        $html = Livewire::actingAs($reader)->test(RecordsTable::class, [
            'selectedLedgerDefineIds' => [$this->define->id],
            'currentFolderId' => $this->folder->id,
            'tenantId' => $this->tenant->id,
        ])->html();

        $this->assertStringContainsString('秘密の請求内容', $html);
        $this->assertStringNotContainsString(__('ledger.not_allow_view'), $html);
    }

    private function ledgerWithContent(string $value): Ledger
    {
        return Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [$value],
        ]);
    }

    /** システム権限 `view_ledgers` は持つが、フォルダ権限は持たない利用者。 */
    private function userWithViewLedgers(): User
    {
        $user = User::factory()->create([
            'email' => 'viewer-'.uniqid('', true).'@example.com',
            'password' => bcrypt('password'),
        ]);

        $permission = Permission::firstOrCreate(['name' => 'view_ledgers', 'guard_name' => 'web']);
        $role = Role::firstOrCreate(['name' => 'viewer-'.uniqid('', true), 'guard_name' => 'web']);
        $role->givePermissionTo($permission);
        $user->assignRole($role);

        return $user;
    }

    private function grantRead(User $user, Folder $folder): void
    {
        $role = AppRole::create(['name' => 'folder-reader-'.uniqid('', true)]);
        $user->assignRole($role);

        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $user->id,
        ]);
    }
}
