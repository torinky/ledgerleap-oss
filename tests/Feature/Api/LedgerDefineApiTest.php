<?php

use App\Enums\FolderPermissionType;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Spatie\Permission\Models\Role;
use Stancl\Tenancy\Facades\Tenancy;
use Tests\Traits\GrantsTenantAccess;

use function Pest\Laravel\getJson;

uses(GrantsTenantAccess::class);

beforeEach(function () {
    config(['tenancy.central_domains' => ['127.0.0.1']]);
    $this->tenant = Tenant::create();
    $this->tenant->domains()->create(['domain' => 'localhost']);
    Tenancy::initialize($this->tenant);
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->user = User::factory()->create();
    $this->user->assignRole('Super Admin');
    $this->token = $this->user->createToken('test-token')->plainTextToken;

    // Super Admin は role_folder_permissions を経由しない（UserService::hasFolderPermission は
    // Super Admin を特別扱いしない）ため、この fixture のままでは修正後に読み取り可能フォルダが
    // 0 件になり endpoint は空を返す。実読み取り権限を 1 フォルダにだけ与える。
    $this->readableFolder = $this->grantTenantAccess($this->user, $this->tenant);
});

test('ledger defines endpoint requires authentication', function () {
    getJson('/api/v1/ledger-defines')->assertUnauthorized();
});

test('ledger defines endpoint returns correct structure and data', function () {
    // テストデータ作成
    LedgerDefine::factory()->create([
        'title' => 'Test Define 1',
        'folder_id' => $this->readableFolder->id,
    ]);

    $response = $this->withToken($this->token)->getJson('/api/v1/ledger-defines');

    $response->assertOk()
        ->assertJsonStructure([
            'data' => [
                '*' => [
                    'id',
                    'name',
                    'description',
                    'columns' => [
                        '*' => [
                            'id',
                            'name',
                            'type',
                            'options',
                        ],
                    ],
                ],
            ],
        ])
        ->assertJsonFragment([
            'name' => 'Test Define 1',
        ]);
});

test('ledger defines endpoint excludes definitions in unreadable folders', function () {
    LedgerDefine::factory()->create([
        'title' => 'Readable Define',
        'folder_id' => $this->readableFolder->id,
    ]);

    // 同じテナント内だが権限の無いフォルダ。読み取り権限を与えない。
    $unreadableFolder = Folder::factory()->for($this->tenant)->create([
        'creator_id' => $this->user->id,
        'modifier_id' => $this->user->id,
    ]);
    LedgerDefine::factory()->create([
        'title' => 'Secret Define',
        'folder_id' => $unreadableFolder->id,
    ]);

    $response = $this->withToken($this->token)->getJson('/api/v1/ledger-defines');

    $response->assertOk()
        ->assertJsonFragment(['name' => 'Readable Define'])
        ->assertJsonMissing(['name' => 'Secret Define']);
});

test('ledger defines endpoint excludes definitions in other tenants', function () {
    LedgerDefine::factory()->create([
        'title' => 'Readable Define',
        'folder_id' => $this->readableFolder->id,
    ]);

    $userId = $this->user->id;

    // 別テナントのフォルダと定義。このユーザーには権限が無い。
    $otherTenant = Tenant::create();
    $otherFolder = $otherTenant->run(function () use ($userId) {
        return Folder::factory()->create([
            'creator_id' => $userId,
            'modifier_id' => $userId,
        ]);
    });
    $otherTenant->run(function () use ($otherFolder) {
        LedgerDefine::factory()->create([
            'title' => 'Other Tenant Define',
            'folder_id' => $otherFolder->id,
        ]);
    });

    $response = $this->withToken($this->token)->getJson('/api/v1/ledger-defines');

    $response->assertOk()
        ->assertJsonFragment(['name' => 'Readable Define'])
        ->assertJsonMissing(['name' => 'Other Tenant Define']);
});

test('ledger defines endpoint excludes definitions in other accessible tenants', function () {
    LedgerDefine::factory()->create([
        'title' => 'Current Tenant Define',
        'folder_id' => $this->readableFolder->id,
    ]);

    // 別テナントにも読み取り権限を持つ利用者。要求元は localhost（$this->tenant）のため、
    // 別テナントの定義は store で使えない（Issue #467）。一覧にも出してはならない（Issue #468）。
    $otherTenant = Tenant::create();
    $otherFolder = $this->grantTenantAccess($this->user, $otherTenant);
    $otherTenant->run(function () use ($otherFolder) {
        LedgerDefine::factory()->create([
            'title' => 'Other Accessible Tenant Define',
            'folder_id' => $otherFolder->id,
        ]);
    });

    $response = $this->withToken($this->token)->getJson('/api/v1/ledger-defines');

    $response->assertOk()
        ->assertJsonFragment(['name' => 'Current Tenant Define'])
        ->assertJsonMissing(['name' => 'Other Accessible Tenant Define']);
});

/** 読めるだけのフォルダと書けるフォルダに、定義を 1 つずつ作る。 */
function readOnlyAndWritableDefines(User $user, Folder $readable): array
{
    $writable = Folder::factory()->create([
        'creator_id' => $user->id,
        'modifier_id' => $user->id,
    ]);
    $role = Role::create(['name' => 'define-writer', 'guard_name' => 'web']);
    $user->assignRole($role);
    RoleFolderPermission::create([
        'role_id' => $role->id, 'folder_id' => $writable->id, 'permission' => 'write', 'modifier_id' => $user->id,
    ]);
    app(UserService::class)->flushAllUserPermissionsCache();
    app(TenantAccessService::class)->clearAllCache();

    return [
        LedgerDefine::factory()->create(['title' => 'Read Only', 'folder_id' => $readable->id, 'column_define' => [['id' => 0, 'name' => '件名', 'type' => 'text', 'order' => 1]]]),
        LedgerDefine::factory()->create(['title' => 'Writable', 'folder_id' => $writable->id, 'column_define' => [['id' => 0, 'name' => '件名', 'type' => 'text', 'order' => 1]]]),
    ];
}

test('permission=write returns exactly the definitions store accepts', function () {
    [$readOnly, $writable] = readOnlyAndWritableDefines($this->user, $this->readableFolder);

    $ids = $this->withToken($this->token)->getJson('/api/v1/ledger-defines?permission=write')
        ->assertOk()->json('data.*.id');
    expect($ids)->toBe([$writable->id]);

    foreach ([[$writable, 201], [$readOnly, 403]] as [$define, $status]) {
        $this->withToken($this->token)->postJson('/api/v1/ledgers', [
            'ledger_define_id' => $define->id,
            'folder_id' => $writable->folder_id,
            'content' => ['0' => 'x'],
        ])->assertStatus($status);
    }
});

test('permission=read and no permission return the same readable definitions', function () {
    [$readOnly, $writable] = readOnlyAndWritableDefines($this->user, $this->readableFolder);

    $default = $this->withToken($this->token)->getJson('/api/v1/ledger-defines')->assertOk()->json();
    $read = $this->withToken($this->token)->getJson('/api/v1/ledger-defines?permission=read')->assertOk()->json();

    expect($read)->toBe($default)
        ->and(collect($default['data'])->pluck('id')->sort()->values()->all())->toBe([$readOnly->id, $writable->id]);
});

test('an unknown permission is rejected', function (string $query) {
    $this->withToken($this->token)->getJson("/api/v1/ledger-defines?{$query}")
        ->assertUnprocessable()->assertJsonValidationErrors('permission');
})->with(['permission=admin', 'permission[]=write']);

test('permission=write excludes definitions writable in another tenant', function () {
    [, $writable] = readOnlyAndWritableDefines($this->user, $this->readableFolder);
    $otherTenant = Tenant::create();
    $otherFolder = $this->grantTenantAccess($this->user, $otherTenant, FolderPermissionType::WRITE);
    $otherTenant->run(fn () => LedgerDefine::factory()->create(['folder_id' => $otherFolder->id]));

    $ids = $this->withToken($this->token)->getJson('/api/v1/ledger-defines?permission=write')->assertOk()->json('data.*.id');
    expect($ids)->toBe([$writable->id]);
});

test('the write list and store agree on create_ledgers and folder write', function (bool $canCreate, bool $canWrite) {
    $this->user->removeRole('Super Admin');
    [$readOnly, $writable] = readOnlyAndWritableDefines($this->user, $this->readableFolder);
    if ($canCreate) {
        $this->user->givePermissionTo('create_ledgers');
    }
    app(UserService::class)->flushAllUserPermissionsCache();
    $define = $canWrite ? $writable : $readOnly;
    $allowed = $canCreate && $canWrite;

    $listed = $this->withToken($this->token)->getJson('/api/v1/ledger-defines?permission=write')->assertOk()->json('data.*.id');
    expect(in_array($define->id, $listed, true))->toBe($allowed)
        ->and($listed)->toBe($canCreate ? [$writable->id] : []);

    // folder_id には書けるフォルダを渡し、定義のフォルダの判定まで届かせる。
    $this->withToken($this->token)->postJson('/api/v1/ledgers', [
        'ledger_define_id' => $define->id, 'folder_id' => $writable->folder_id, 'content' => ['0' => 'x'],
    ])->assertStatus($allowed ? 201 : 403);
})->with([
    'both' => [true, true],
    'no create_ledgers' => [false, true],
    'no folder write' => [true, false],
    'neither' => [false, false],
]);
