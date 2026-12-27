<?php

namespace Tests\Feature\Services;

use App\Enums\FolderPermissionType;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ChangeContactService;
use App\Services\UserService;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 変更の問い合わせ先を 3 単位（記録、台帳の枠組み、フォルダー）で返す（#657、ADR 10）。
 *
 * 呼ぶ対象によらず同じ形で返ること、小さい順に並ぶこと、不在の人は次の単位へ進むこと、
 * 単位 3 が Policy の判定と同じ人であること、システム管理者が暗黙の管理だけでは入らないことを確かめる。
 */
class ChangeContactServiceTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    private User $recordMaker;

    private User $recordEditor;

    private User $defineMaker;

    private User $folderAdmin;

    private Role $adminRole;

    private Folder $folder;

    private LedgerDefine $define;

    private Ledger $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $names = ['view_folders', 'update_folders', 'view_ledger_defines', 'update_ledger_defines'];
        foreach ($names as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $this->adminRole = Role::findOrCreate('c657-admin', 'web')->givePermissionTo($names);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->recordMaker = User::factory()->create(['name' => 'Record Maker']);
        $this->recordEditor = User::factory()->create(['name' => 'Record Editor']);
        $this->defineMaker = User::factory()->create(['name' => 'Define Maker']);
        $this->folderAdmin = User::factory()->create(['name' => 'Folder Admin'])->assignRole($this->adminRole);

        $this->folder = tap(Folder::make(['title' => 'F657', 'tenant_id' => $this->tenant->id, 'creator_id' => $this->defineMaker->id, 'modifier_id' => $this->defineMaker->id]))->saveAsRoot();
        RoleFolderPermission::create(['role_id' => $this->adminRole->id, 'folder_id' => $this->folder->id, 'permission' => FolderPermissionType::ADMIN->value, 'modifier_id' => $this->folderAdmin->id]);

        $this->define = LedgerDefine::factory()->create(['folder_id' => $this->folder->id, 'creator_id' => $this->defineMaker->id, 'modifier_id' => $this->defineMaker->id]);
        $this->ledger = Ledger::factory()->create(['ledger_define_id' => $this->define->id, 'creator_id' => $this->recordMaker->id, 'modifier_id' => $this->recordEditor->id]);

        app(UserService::class)->flushAllUserPermissionsCache();
        app(UserService::class)->clearFolderPermissionCache();
    }

    protected function getTablesToTruncate(): array
    {
        return ['folders', 'ledger_defines'];
    }

    private function service(): ChangeContactService
    {
        return app(ChangeContactService::class);
    }

    #[Test]
    public function 記録からは小さい順に3単位が返る(): void
    {
        $units = $this->service()->units($this->ledger->fresh());

        $this->assertSame(['record', 'define', 'folder'], array_column($units, 'unit'));
        $this->assertSame($this->recordMaker->id, $units[0]['creator']->id);
        $this->assertSame($this->recordEditor->id, $units[0]['modifier']->id);
        $this->assertSame($this->defineMaker->id, $units[1]['creator']->id);
        $this->assertSame([$this->folderAdmin->id], $units[2]['holders']->pluck('user.id')->all());
    }

    #[Test]
    public function 台帳の枠組みとフォルダーから呼んでも同じ形で_大きい単位だけが並ぶ(): void
    {
        $this->assertSame(['define', 'folder'], array_column($this->service()->units($this->define->fresh()), 'unit'));
        $this->assertSame(['folder'], array_column($this->service()->units($this->folder->fresh()), 'unit'));

        foreach ($this->service()->units($this->ledger->fresh()) as $unit) {
            $this->assertSame(['unit', 'creator', 'modifier', 'createdAt', 'modifiedAt', 'holders'], array_keys($unit));
        }
    }

    #[Test]
    public function 記録の口は_for_ledgerでも読め_既存の形と同じになる(): void
    {
        $contacts = $this->service()->forLedger($this->ledger->fresh());

        $this->assertSame($this->recordMaker->id, $contacts['creator']->id);
        $this->assertSame($this->recordEditor->id, $contacts['modifier']->id);
        $this->assertSame([$this->folderAdmin->id], $contacts['holders']->pluck('user.id')->all());
        $this->assertSame(array_keys($this->service()->forFolder($this->folder)), array_keys($contacts));
    }

    #[Test]
    public function 単位3は_folder_policy_updateと同じ人になる(): void
    {
        // 管理の段はあるが機能権限が無いロールの人は、Policy が通さないので単位 3 にも入らない
        $noFeature = Role::findOrCreate('c657-no-feature', 'web')->givePermissionTo(['view_folders']);
        RoleFolderPermission::create(['role_id' => $noFeature->id, 'folder_id' => $this->folder->id, 'permission' => 'admin', 'modifier_id' => $this->folderAdmin->id]);
        User::factory()->create(['name' => 'NoFeature'])->assignRole($noFeature);
        app(UserService::class)->flushAllUserPermissionsCache();
        app(UserService::class)->clearFolderPermissionCache();

        $expected = User::query()->get()
            ->filter(fn (User $u) => Gate::forUser($u)->allows('update', $this->folder))
            ->pluck('id')->sort()->values()->all();
        // 単位 3 には書き込み（WRITE）の人も入る。FolderPolicy::update と同じなのは、管理（ADMIN）の人だけ
        $actual = collect($this->service()->units($this->ledger->fresh()))->last()['holders']
            ->filter(fn ($h) => $h->level === FolderPermissionType::ADMIN)
            ->pluck('user.id')->sort()->values()->all();

        $this->assertSame($expected, $actual);
    }

    #[Test]
    public function システム管理者は暗黙の管理だけでは単位3に入らず_明示の割り当てがあれば最後に入る(): void
    {
        $super = User::factory()->create(['name' => 'Sys Admin'])->assignRole(Role::findOrCreate(Role::SUPER_ADMIN, 'web'));
        app(UserService::class)->flushAllUserPermissionsCache();
        app(UserService::class)->clearFolderPermissionCache();

        $holders = $this->service()->units($this->folder->fresh())[0]['holders'];
        $this->assertNotContains($super->id, $holders->pluck('user.id')->all(), '暗黙の管理だけでは数えない');

        $super->assignRole($this->adminRole);
        app(UserService::class)->flushAllUserPermissionsCache();
        app(UserService::class)->clearFolderPermissionCache();

        $holders = $this->service()->units($this->folder->fresh())[0]['holders'];
        $this->assertSame($super->id, $holders->last()->user->id, '明示の割り当てがあれば、最後に添える');
        $this->assertTrue($holders->last()->super);
    }

    #[Test]
    public function 窓口は最初に人がいる単位で_不在の人は次の単位へ進む(): void
    {
        $window = $this->service()->window($this->ledger->fresh());
        $this->assertSame('record', $window['unit']);
        $this->assertSame([$this->recordMaker->id, $this->recordEditor->id], $window['people']->pluck('id')->all());

        // 記録の 2 人がいなくなると、台帳の枠組みを作った人へ進む
        $this->recordMaker->delete();
        $this->recordEditor->delete();
        $window = $this->service()->window($this->ledger->fresh());
        $this->assertSame('define', $window['unit']);
        $this->assertSame([$this->defineMaker->id], $window['people']->pluck('id')->all());

        // 枠組みの人もいなくなると、フォルダーの管理者へ進む
        $this->defineMaker->delete();
        $window = $this->service()->window($this->ledger->fresh());
        $this->assertSame('folder', $window['unit']);
        $this->assertSame([$this->folderAdmin->id], $window['people']->pluck('id')->all());
    }

    #[Test]
    public function 誰もいなければ窓口はnull(): void
    {
        $this->folderAdmin->delete();
        $this->recordMaker->delete();
        $this->recordEditor->delete();
        $this->defineMaker->delete();

        $this->assertNull($this->service()->window($this->ledger->fresh()));
    }

    #[Test]
    public function 単位3には書き込みの人も入り_個人は名前順_システム管理者は最後(): void
    {
        $writeRole = Role::findOrCreate('c668-writer', 'web')->givePermissionTo(['view_folders']);
        RoleFolderPermission::create(['role_id' => $writeRole->id, 'folder_id' => $this->folder->id, 'permission' => 'write', 'modifier_id' => $this->folderAdmin->id]);
        $writer = User::factory()->create(['name' => 'Writer Wanda'])->assignRole($writeRole);
        $super = User::factory()->create(['name' => 'super_admin'])->assignRole(Role::findOrCreate(Role::SUPER_ADMIN, 'web'))->assignRole($this->adminRole);
        app(UserService::class)->flushAllUserPermissionsCache();
        app(UserService::class)->clearFolderPermissionCache();

        $holders = collect($this->service()->units($this->ledger->fresh()))->last()['holders'];

        $this->assertSame(FolderPermissionType::WRITE, $holders->firstWhere('user.id', $writer->id)->level);
        $this->assertSame($super->id, $holders->last()->user->id, 'システム管理者は最後');
        $individuals = $holders->reject(fn ($h) => $h->super)->values();
        $this->assertSame($this->folderAdmin->id, $individuals->first()->user->id, '管理の人が書き込みの人より先');
        $this->assertSame($writer->id, $individuals->last()->user->id, '書き込みの人は管理の人の後');
        foreach ($individuals->groupBy(fn ($h) => $h->level->value) as $group) {
            $names = $group->pluck('user.name')->all();
            $sorted = $names;
            usort($sorted, fn ($a, $b) => ChangeContactService::compareNames($a, $b));
            $this->assertSame($sorted, $names, '同じ権限の中は名前の読み順');
        }
        $this->assertSame(__('ledger.owner.role_system'), ChangeContactService::displayName($super->fresh()));
        $this->assertSame('Writer Wanda', ChangeContactService::displayName($writer));
    }
}
