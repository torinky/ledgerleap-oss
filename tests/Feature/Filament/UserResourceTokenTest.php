<?php

use App\Enums\FolderPermissionType;
use App\Filament\Resources\ApiKeyResource;
use App\Filament\Resources\ApiKeyResource\Pages\ListApiKeys;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\RelationManagers\TokensRelationManager;
use App\Models\ApiKey;
use App\Models\CustomActivity;
use App\Models\Folder;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

// 管理画面の API キー（#672）。発行、停止、まとめての停止、利用者をまたぐ一覧。
beforeEach(function () {
    $this->admin = User::factory()->create(['name' => '管理一郎'])->assignRole(
        Role::findOrCreate('user-manager', 'web')->givePermissionTo(Permission::findOrCreate('manage_users', 'web')),
    );
    $role = Role::findOrCreate('editor', 'web');
    $this->user = User::factory()->create(['name' => '編集一郎'])->assignRole($role);
    RoleFolderPermission::create(['role_id' => $role->id, 'folder_id' => Folder::factory()->create()->id, 'permission' => FolderPermissionType::WRITE]);
    actingAs($this->admin);

    $this->manager = fn () => Livewire::test(TokensRelationManager::class, ['ownerRecord' => $this->user, 'pageClass' => EditUser::class]);
    $this->key = fn (string $name, array $values = [], ?User $owner = null) => tap(
        ($owner ?? $this->user)->createToken($name, ['read:*'], now()->addDays(90))->accessToken,
        fn (ApiKey $key) => $key->forceFill($values)->save(),
    );
});

it('issues a key with an ability and an expiry, keeps the issuer, and hands the value over once', function () {
    $component = ($this->manager)()->callTableAction('issue', data: ['name' => '夜間の取り込み', 'ability' => '*', 'days' => 30])->assertHasNoTableActionErrors();

    $key = $this->user->tokens()->sole();
    expect($key->abilities)->toBe(['*'])
        ->and($key->expires_at->format('Y-m-d'))->toBe(now()->addDays(30)->format('Y-m-d'))
        ->and($key->issued_by)->toBe($this->admin->id);

    $value = collect($component->effects['dispatches'])->firstWhere('name', 'll-api-key-issued')['params']['value'];
    expect(ApiKey::findToken($value)->is($key))->toBeTrue();
    expect(json_encode($component->snapshot).json_encode(session()->all()).$component->html())->not->toContain(explode('|', $value)[1]);
    $component->assertSee('管理一郎');
});

it('refuses an ability the owner cannot use and a person without a role', function () {
    $viewer = User::factory()->create()->assignRole(Role::findOrCreate('viewer', 'web'));
    foreach ([[$viewer, '*'], [User::factory()->create(), 'read:*']] as [$owner, $ability]) {
        Livewire::test(TokensRelationManager::class, ['ownerRecord' => $owner, 'pageClass' => EditUser::class])
            ->callTableAction('issue', data: ['name' => '鍵', 'ability' => $ability, 'days' => 90]);
        expect($owner->tokens()->count())->toBe(0);
    }
});

it('stops a key with a reason instead of deleting it', function () {
    $key = ($this->key)('漏れた鍵');

    ($this->manager)()->callTableAction('stop', $key, data: ['reason' => ''])->assertHasTableActionErrors(['reason' => 'required']);
    expect($key->fresh()->stopped_at)->toBeNull();

    ($this->manager)()->callTableAction('stop', $key, data: ['reason' => '漏えいの疑い'])->assertNotified(__('admin.api_key_stopped'));
    expect($key->fresh())->stopped_by->toBe($this->admin->id)->stop_reason->toBe('漏えいの疑い')->isUsable()->toBeFalse();
    expect(CustomActivity::withoutTenancy()->where('event', 'api_key_stopped_by_admin')->sole()->causer_id)->toBe($this->admin->id);
});

it('stops every usable key of one person and leaves the others', function () {
    $keys = [($this->key)('一'), ($this->key)('二')];
    $other = ($this->key)('ほかの人の鍵', [], User::factory()->create());

    ($this->manager)()->callTableAction('stopAll', data: ['reason' => '異動'])->assertNotified(__('admin.api_key_stopped_count', ['count' => 2]));
    expect($this->user->tokens()->active()->count())->toBe(0)->and($other->fresh()->stopped_at)->toBeNull();
});

it('lists the keys of everyone and narrows them down', function () {
    $other = User::factory()->create(['name' => '別の人']);
    $plain = ($this->key)('ふつう', ['last_used_at' => now()]);
    $near = ($this->key)('近い', ['expires_at' => now()->addDays(10), 'last_used_at' => now()]);
    $expired = ($this->key)('切れた', ['expires_at' => now()->subDay(), 'created_at' => now()->subDays(100)]);
    $unused = ($this->key)('放置', ['created_at' => now()->subDays(100)], $other);
    $all = [$plain, $near, $expired, $unused];

    $list = Livewire::test(ListApiKeys::class)->assertCanSeeTableRecords($all)->assertSee('別の人');
    foreach (['near' => [$near], 'expired' => [$expired], 'unused' => [$unused]] as $filter => $shown) {
        $list->filterTable($filter, true)->assertCanSeeTableRecords($shown)
            ->assertCanNotSeeTableRecords(array_filter($all, fn ($key) => ! in_array($key, $shown, true)))
            ->resetTableFilters();
    }
    $list->filterTable('owner', $other->id)->assertCanSeeTableRecords([$unused])->assertCanNotSeeTableRecords([$plain])->resetTableFilters();

    $list->callTableBulkAction('stopSelected', [$plain, $unused], data: ['reason' => '整理'])->assertNotified(__('admin.api_key_stopped_count', ['count' => 2]));
});

it('is closed to people who do not manage users, and view-only managers cannot stop', function () {
    $key = ($this->key)('鍵');
    actingAs(User::factory()->create());
    expect(ApiKeyResource::canViewAny())->toBeFalse();

    $role = Role::findOrCreate('user-viewer', 'web')->givePermissionTo(Permission::findOrCreate('view_users', 'web'));
    actingAs(User::factory()->create()->assignRole($role));
    Livewire::test(ListApiKeys::class)->assertCanSeeTableRecords([$key])->assertTableActionHidden('stop', $key)->assertTableBulkActionHidden('stopSelected');
});
