<?php

use App\Enums\FolderPermissionType;
use App\Enums\LoginLandingPage;
use App\Models\Folder;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use Spatie\Permission\Models\Role;

test('login screen can be rendered', function () {
    $response = $this->get('/login');

    $response->assertStatus(200);
});

test('users can authenticate using the login screen', function () {
    config(['ledgerleap.features.ledger_v2' => false]); // 旧の画面
    // このテストはLDAP無効時（ローカルDB認証のみ）の挙動を検証する
    config()->set('ldap.enabled', false);

    $tenant = Tenant::create();
    tenancy()->initialize($tenant);

    // シナリオ1: login_landing_page がデフォルト (my-portal) の場合
    $userMyPortal = User::factory()->create();
    $roleMyPortal = Role::create(['name' => 'test-role-portal']);
    $userMyPortal->assignRole($roleMyPortal);
    $tenant->run(function () use ($roleMyPortal, $userMyPortal) {
        $folder = Folder::create(['title' => '/', 'creator_id' => $userMyPortal->id, 'modifier_id' => $userMyPortal->id]);
        RoleFolderPermission::create([
            'role_id' => $roleMyPortal->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ,
            'creator_id' => $userMyPortal->id,
            'modifier_id' => $userMyPortal->id,
        ]);
    });

    $responseMyPortal = $this->post('/login', [
        'email' => $userMyPortal->email,
        'password' => 'password',
    ]);

    $this->assertAuthenticated();
    $responseMyPortal->assertRedirect('/'.$tenant->getTenantKey().'/my-portal');
    $this->post('/logout'); // ログアウトして次のシナリオに備える

    // シナリオ2: login_landing_page が Ledgers の場合
    $userLedgers = User::factory()->create(['login_landing_page' => LoginLandingPage::Ledgers]);
    $roleLedgers = Role::create(['name' => 'test-role-ledgers']);
    $userLedgers->assignRole($roleLedgers);
    $tenant->run(function () use ($roleLedgers, $userLedgers) {
        $folder = Folder::where('title', '/')->first() ?? Folder::create(['title' => '/', 'creator_id' => $userLedgers->id, 'modifier_id' => $userLedgers->id]);
        RoleFolderPermission::create([
            'role_id' => $roleLedgers->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ,
            'creator_id' => $userLedgers->id,
            'modifier_id' => $userLedgers->id,
        ]);
    });

    $responseLedgers = $this->post('/login', [
        'email' => $userLedgers->email,
        'password' => 'password',
    ]);

    $this->assertAuthenticated();
    $responseLedgers->assertRedirect('/'.$tenant->getTenantKey().'/ledger');
});

test('a user who lands on the ledgers opens the v2 list when ledger_v2 is on', function () {
    // ログイン後の行き先「台帳の一覧」は、ON なら v2 の一覧（G3-b の Q2、#648）。OFF は上の試験のとおり旧の ledger.index。
    config()->set('ldap.enabled', false);
    config()->set('ledgerleap.features.ledger_v2', true);

    $tenant = Tenant::create();
    tenancy()->initialize($tenant);

    $user = User::factory()->create(['login_landing_page' => LoginLandingPage::Ledgers]);
    $role = Role::create(['name' => 'test-role-ledgers-v2']);
    $user->assignRole($role);
    $tenant->run(function () use ($role, $user) {
        $folder = Folder::create(['title' => '/', 'creator_id' => $user->id, 'modifier_id' => $user->id]);
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ,
            'creator_id' => $user->id,
            'modifier_id' => $user->id,
        ]);
    });

    $response = $this->post('/login', ['email' => $user->email, 'password' => 'password']);

    $this->assertAuthenticated();
    $response->assertRedirect('/'.$tenant->getTenantKey().'/ledger-v2');
});

test('users can not authenticate with invalid password', function () {
    $tenant = Tenant::create();
    tenancy()->initialize($tenant);
    $user = User::factory()->create();

    $this->post('/login', [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $this->assertGuest();
});

test('users can logout', function () {
    $tenant = Tenant::create();
    tenancy()->initialize($tenant);
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post('/logout');

    $this->assertGuest();
    $response->assertRedirect('/');
});
