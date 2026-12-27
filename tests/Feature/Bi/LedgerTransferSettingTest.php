<?php

use App\Enums\TagSource;
use App\Livewire\LedgerDefine\Tags;
use App\Models\CustomActivity;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\Tag;
use App\Models\User;
use App\Services\Bi\LedgerTransferRecordBuilder;
use App\Services\Bi\LedgerTransferSettingService;
use App\Services\UserService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

// IMP-06c（#440）手順 1、2、9: 転送の対象と分類の切り替え。
// 解決は confidentiality_level と同じ形（定義 → フォルダの祖先 → 既定は転送しない）。
// 切り替えは専用の権限（manage_ledger_transfer）で守り、実行者を添えて活動記録に残す。

beforeEach(function () {
    Queue::fake();
    $this->settings = app(LedgerTransferSettingService::class);

    $this->manager = User::factory()->create();
    $role = Role::findOrCreate('transfer-setting-manager', 'web');
    $role->givePermissionTo('manage_ledger_transfer');
    $this->manager->assignRole($role);

    $this->outsider = User::factory()->create();
    app(UserService::class)->flushAllUserPermissionsCache();

    $this->root = Folder::factory()->create(['title' => '本社']);
    $this->child = Folder::factory()->create(['title' => '工場', 'parent_id' => $this->root->id]);
    $this->define = LedgerDefine::factory()->create(['folder_id' => $this->child->id]);
});

test('defaults to not transferring when nothing is set', function () {
    expect($this->settings->enabledDefineIds()->all())->not->toContain($this->define->id);
});

test('inherits from the nearest ancestor folder and lets the definition override it', function () {
    $this->settings->setFolderTransfer($this->manager, $this->root, true);
    expect($this->settings->enabledDefineIds()->all())->toContain($this->define->id);

    $this->settings->setFolderTransfer($this->manager, $this->child, false);
    expect($this->settings->enabledDefineIds()->all())->not->toContain($this->define->id);

    $this->settings->setDefineTransfer($this->manager, $this->define, true);
    expect($this->settings->enabledDefineIds()->all())->toContain($this->define->id);

    $this->settings->setDefineTransfer($this->manager, $this->define->fresh(), null);
    expect($this->settings->enabledDefineIds()->all())->not->toContain($this->define->id);
});

test('refuses a user without the dedicated permission and leaves no trace', function () {
    expect(fn () => $this->settings->setFolderTransfer($this->outsider, $this->root, true))
        ->toThrow(AuthorizationException::class);
    expect(fn () => $this->settings->setPattern($this->outsider, $this->define, '点検型'))
        ->toThrow(AuthorizationException::class);

    expect($this->root->fresh()->bi_transfer_enabled)->toBeNull()
        ->and($this->settings->patternOf($this->define))->toBeNull()
        ->and(CustomActivity::query()->where('log_name', 'bi_transfer')->count())->toBe(0);
});

test('records who switched the transfer and from what to what', function () {
    $this->settings->setDefineTransfer($this->manager, $this->define, true);

    $activity = CustomActivity::query()->where('log_name', 'bi_transfer')->latest('id')->first();
    expect($activity)->not->toBeNull()
        ->and((int) $activity->causer_id)->toBe($this->manager->id)
        ->and((int) $activity->subject_id)->toBe($this->define->id)
        ->and($activity->properties['attribute'])->toBe('bi_transfer_enabled')
        ->and($activity->properties['old'])->toBeNull()
        ->and($activity->properties['new'])->toBeTrue();
});

test('keeps a single system classification per definition', function () {
    $this->settings->setPattern($this->manager, $this->define, '点検型');
    $this->settings->setPattern($this->manager, $this->define, '取引型');

    $system = Tag::query()->systemSourced()->where('ledger_define_id', $this->define->id)->get();
    expect($system)->toHaveCount(1)
        ->and($system->first()->name)->toBe('取引型')
        ->and($system->first()->source)->toBe(TagSource::System);

    $this->settings->setPattern($this->manager, $this->define, null);
    expect($this->settings->patternOf($this->define))->toBeNull();
});

test('user tag editing neither shows nor deletes the system classification', function () {
    $this->settings->setPattern($this->manager, $this->define, '点検型');
    $system = Tag::query()->systemSourced()->where('ledger_define_id', $this->define->id)->firstOrFail();
    $userTag = Tag::create([
        'folder_id' => $this->child->id,
        'ledger_define_id' => $this->define->id,
        'name' => '設備',
        'creator_id' => $this->manager->id,
        'modifier_id' => $this->manager->id,
    ]);

    $this->actingAs($this->manager);
    $component = Livewire::test(Tags::class, ['ledgerDefineId' => $this->define->id]);
    expect($component->get('tags')->pluck('name')->all())->toBe(['設備']);

    $component->call('removeTag', $system->id);
    expect(Tag::query()->find($system->id))->not->toBeNull();

    $component->call('removeTag', $userTag->id);
    expect(Tag::query()->find($userTag->id))->toBeNull();

    expect($this->manager->can('delete', $system))->toBeFalse()
        ->and($this->manager->can('update', $system))->toBeFalse();
});

test('the command requires an actor and applies the switch as that actor', function () {
    $tenantId = tenant()->getTenantKey();

    $exit = Artisan::call('bi:ledger-transfer', ['tenant' => $tenantId, '--define' => $this->define->id, '--state' => 'on']);
    expect($exit)->toBe(1)
        ->and($this->define->fresh()->bi_transfer_enabled)->toBeNull();

    $exit = Artisan::call('bi:ledger-transfer', ['tenant' => $tenantId, '--as' => $this->outsider->email, '--define' => $this->define->id, '--state' => 'on']);
    expect($exit)->toBe(1)
        ->and($this->define->fresh()->bi_transfer_enabled)->toBeNull();

    $exit = Artisan::call('bi:ledger-transfer', [
        'tenant' => $tenantId,
        '--as' => $this->manager->email,
        '--define' => $this->define->id,
        '--state' => 'on',
        '--pattern' => '点検型',
    ]);
    expect($exit)->toBe(0)
        ->and($this->define->fresh()->bi_transfer_enabled)->toBeTrue()
        ->and($this->settings->patternOf($this->define))->toBe('点検型');

    Artisan::call('bi:ledger-transfer', ['tenant' => $tenantId, '--list' => true]);
    expect(Artisan::output())->toContain('転送の対象: 1 本');
});

test('switching the transfer does not bump the definition version', function () {
    $version = (int) $this->define->fresh()->version;

    $this->settings->setDefineTransfer($this->manager, $this->define, true);

    expect((int) $this->define->fresh()->version)->toBe($version)
        ->and($this->define->fresh()->bi_transfer_enabled)->toBeTrue();
});

test('keeps both values when two columns of a definition share a name', function () {
    $define = LedgerDefine::factory()->create([
        'folder_id' => $this->child->id,
        'column_define' => [
            ['id' => 0, 'name' => '備考', 'type' => 'text', 'order' => 1],
            ['id' => 1, 'name' => '備考', 'type' => 'text', 'order' => 2],
        ],
    ]);
    $ledger = Ledger::factory()->create(['ledger_define_id' => $define->id, 'content' => ['一つ目', '二つ目']]);

    $record = app(LedgerTransferRecordBuilder::class)->buildMany(Ledger::query()->whereKey($ledger->id)->with('define')->get())[0];

    expect($record['content'])->toBe(['備考' => '一つ目', '備考#1' => '二つ目'])
        ->and($record['column_names'])->toBe(['備考', '備考#1']);
});
