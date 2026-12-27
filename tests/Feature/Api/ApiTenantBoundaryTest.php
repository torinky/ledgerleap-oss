<?php

use App\Enums\FolderPermissionType;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Stancl\Tenancy\Facades\Tenancy;

// REST の中身の口は、パス形式（/{tenant}/api/v1/*）でもドメイン形式でも、
// 利用者が所属するテナントでしか答えない（ADR 3 決定 3、#476）。
//
// ホストは絶対 URL で渡す。相対パスに withServerVariables(['HTTP_HOST' => ...]) を
// 添えても、テストは APP_URL のホスト（localhost）で要求を作り、HTTP_HOST を上書きする。

/**
 * 利用者へロールを付け、各テナントの先頭フォルダに READ を与える。
 *
 * @param  array<int, Tenant>  $tenants
 */
function grantReadIn(User $user, string $roleName, array $tenants): void
{
    $role = Role::findOrCreate($roleName, 'web');
    $user->assignRole($role);
    foreach ($tenants as $tenant) {
        $folder = Folder::withoutGlobalScopes()->where('tenant_id', $tenant->id)->orderBy('id')->first()
            ?? Folder::factory()->for($tenant)->create();
        DB::table('role_folder_permissions')->insertOrIgnore([
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ->value,
            'modifier_id' => $user->id,
        ]);
    }
    app(UserService::class)->flushAllUserPermissionsCache();
    app(TenantAccessService::class)->clearAllCache();
    app(WritableFolderRepository::class)->clearAllCache($user);
}

beforeEach(function () {
    Queue::fake();
    config(['tenancy.central_domains' => ['127.0.0.1']]);
    tenancy()->end();

    $this->tenantA = Tenant::create(['name' => '営業部']);
    $this->tenantA->domains()->create(['domain' => 'localhost']);
    $this->tenantB = Tenant::create(['name' => '経理部']);

    // 営業部だけに所属する利用者
    $this->member = User::factory()->create();
    grantReadIn($this->member, 'boundary-member-role', [$this->tenantA]);
    $this->memberToken = $this->member->createToken('member')->plainTextToken;

    // どちらにも所属する利用者
    $this->both = User::factory()->create();
    grantReadIn($this->both, 'boundary-both-role', [$this->tenantA, $this->tenantB]);
    $this->bothToken = $this->both->createToken('both')->plainTextToken;
});

test('path form answers for a tenant the user belongs to', function () {
    $this->withToken($this->memberToken)
        ->getJson("http://127.0.0.1/{$this->tenantA->id}/api/v1/ledger-defines")
        ->assertOk();
});

test('path form refuses a tenant the user does not belong to', function () {
    $this->withToken($this->memberToken)
        ->getJson("http://127.0.0.1/{$this->tenantB->id}/api/v1/ledger-defines")
        ->assertForbidden();
});

test('path form answers JSON 404 for an unknown tenant', function () {
    $this->withToken($this->memberToken)
        ->getJson('http://127.0.0.1/no-such-tenant/api/v1/ledger-defines')
        ->assertNotFound()
        ->assertJsonStructure(['message']);
});

test('domain form refuses a user who does not belong to the tenant of the domain', function () {
    $outsider = User::factory()->create();
    grantReadIn($outsider, 'boundary-outsider-role', [$this->tenantB]);

    $this->withToken($outsider->createToken('outsider')->plainTextToken)
        ->getJson('http://localhost/api/v1/ledger-defines')
        ->assertForbidden();
});

test('domain form answers JSON 404 instead of 500 on the central domain', function () {
    $this->withToken($this->memberToken)
        ->getJson('http://127.0.0.1/api/v1/ledger-defines')
        ->assertNotFound()
        ->assertJsonStructure(['message']);
});

test('path form does not bind a ledger of another tenant', function () {
    Tenancy::initialize($this->tenantB);
    $folderB = Folder::query()->orderBy('id')->first();
    $defineB = LedgerDefine::factory()->create(['folder_id' => $folderB->id]);
    $ledgerB = Ledger::factory()->create(['ledger_define_id' => $defineB->id]);
    tenancy()->end();

    $this->withToken($this->bothToken)
        ->getJson("http://127.0.0.1/{$this->tenantA->id}/api/v1/ledgers/{$ledgerB->id}")
        ->assertNotFound();
});

test('central endpoints stay reachable on the central domain', function () {
    $this->withToken($this->memberToken)
        ->getJson('http://127.0.0.1/api/v1/tenants')
        ->assertOk();
});
