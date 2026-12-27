<?php

use App\Enums\FolderPermissionType;
use App\Models\Folder;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantAccessService;
use Illuminate\Support\Facades\DB;
use Tests\Traits\GrantsTenantAccess;

use function Pest\Laravel\getJson;

// GET /api/v1/tenants は、利用者が入れるテナントだけを返す（ADR 3 決定 2、#475）。
// テナント初期化を通らないため、中央ドメインでも呼べる。

uses(GrantsTenantAccess::class);

beforeEach(function () {
    config(['tenancy.central_domains' => ['127.0.0.1']]);

    $this->salesTenant = Tenant::create(['name' => '営業部']);
    $this->salesTenant->domains()->create(['domain' => 'localhost']);
    $this->qaTenant = Tenant::create();
    $this->otherTenant = Tenant::create(['name' => '経理部']);

    $this->user = User::factory()->create();
    $this->grantTenantAccess($this->user, $this->salesTenant);
    $this->grantTenantAccess($this->user, $this->qaTenant);
    // 所属していないテナントにも、別の利用者の別のロールでフォルダ権限を置く。
    // grantTenantAccess() は共通のロールを使うため、ここでは使わない。
    $otherFolder = Folder::factory()->for($this->otherTenant)->create();
    $otherRole = Role::findOrCreate('other-department-role', 'web');
    User::factory()->create()->assignRole($otherRole);
    DB::table('role_folder_permissions')->insert([
        'role_id' => $otherRole->id,
        'folder_id' => $otherFolder->id,
        'permission' => FolderPermissionType::READ->value,
    ]);
    app(TenantAccessService::class)->clearAllCache();

    $this->token = $this->user->createToken('test-token')->plainTextToken;
});

test('tenants endpoint requires authentication', function () {
    getJson('/api/v1/tenants')->assertUnauthorized();
});

test('tenants endpoint returns only the tenants the user belongs to', function () {
    $response = $this->withToken($this->token)
        ->getJson('http://localhost/api/v1/tenants');

    $response->assertOk()->assertJsonCount(2, 'data');

    $tenants = collect($response->json('data'))->keyBy('id');
    expect($tenants->keys()->sort()->values()->all())
        ->toBe(collect([$this->salesTenant->id, $this->qaTenant->id])->sort()->values()->all());
    expect($tenants[$this->salesTenant->id]['name'])->toBe('営業部');
    // 名前の無いテナントは、画面のテナント切替と同じく ID を名前として返す。
    expect($tenants[$this->qaTenant->id]['name'])->toBe($this->qaTenant->id);
    expect($tenants->has($this->otherTenant->id))->toBeFalse();
});

test('tenants endpoint answers on the central domain without tenant identification', function () {
    // tests/TestCase.php がテナントを初期化しているので、先に終える。
    tenancy()->end();

    $response = $this->withToken($this->token)
        ->getJson('http://127.0.0.1/api/v1/tenants');

    $response->assertOk()->assertJsonCount(2, 'data');
    expect(tenancy()->initialized)->toBeFalse();
});
