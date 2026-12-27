<?php

namespace Tests\Feature\LedgerDefine;

use App\Enums\FolderPermissionType;
use App\Helpers\ActivityLogFormatter;
use App\Livewire\Folder\V2\FolderFormV2 as FolderForm;
use App\Livewire\LedgerDefine\Create;
use App\Livewire\LedgerDefine\Edit;
use App\Livewire\LedgerDefine\V2\DefineEdit;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ConfidentialityLevelService;
use App\Services\ConfidentialityLoweringService;
use App\Services\UserService;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 定義とフォルダのフォームが、継承中の秘密区分を黙って下げない（#562）。
 *
 * 書き込みの段の人も区分を下げてよい。ただし実効の区分が下がる保存は確認のダイアログを経てだけ通り、
 * 活動履歴に confidentiality_lowered（severity: warning）が残る（personas-and-scenarios.md §11、Q9）。
 *
 * 木: Root ─┬─ Secret（極秘） ── SecretChild（継承）
 *           └─ Open（全体開示）
 */
class ConfidentialityLoweringTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    private User $user;

    private Folder $root;

    private Folder $secret;

    private Folder $secretChild;

    private Folder $open;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $permissions = ['view_folders', 'create_folders', 'update_folders', 'create_ledger_defines', 'update_ledger_defines'];
        foreach ($permissions as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $role = Role::findOrCreate('lowering-manager', 'web')->givePermissionTo($permissions);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->user = User::factory()->create()->assignRole($role);

        $this->root = $this->folder('Root', null, null);
        $this->secret = $this->folder('Secret', $this->root, 'secret');
        $this->secretChild = $this->folder('SecretChild', $this->secret, null);
        $this->open = $this->folder('Open', $this->root, 'public');

        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $this->root->id,
            'permission' => FolderPermissionType::ADMIN->value,
            'modifier_id' => $this->user->id,
        ]);
        $userService = app(UserService::class);
        $userService->flushAllUserPermissionsCache();
        $userService->clearFolderPermissionCache();

        $this->actingAs($this->user);

        config(['tenancy.central_domains' => ['127.0.0.1']]);
        if (! $this->tenant->domains()->where('domain', 'localhost')->exists()) {
            $this->tenant->domains()->create(['domain' => 'localhost']);
        }
    }

    private function folder(string $title, ?Folder $parent, ?string $level): Folder
    {
        $folder = Folder::make([
            'title' => $title,
            'tenant_id' => $this->tenant->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'confidentiality_level' => $level,
        ]);
        $parent ? $folder->appendToNode($parent)->save() : $folder->saveAsRoot();

        return $folder;
    }

    private function inheritingDefine(Folder $folder): LedgerDefine
    {
        return LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'folder_id' => $folder->id,
            'title' => 'Inheriting',
            'confidentiality_level' => null,
        ]);
    }

    private function loweredRows()
    {
        return Activity::query()->where('event', ConfidentialityLoweringService::EVENT)->get();
    }

    // ================================================================
    // 継承中の区分を黙って上書きしない
    // ================================================================

    #[Test]
    public function saving_an_inheriting_define_without_touching_the_level_keeps_it_inherited(): void
    {
        $define = $this->inheritingDefine($this->secretChild);

        Livewire::test(Edit::class, ['ledgerDefineId' => $define->id])
            ->assertSet('confidentialityLevel', '')
            ->set('title', 'Renamed')
            ->call('store')
            ->assertHasNoErrors()
            ->assertSet('confirmingConfidentialityLowering', false);

        $fresh = $define->fresh();
        $this->assertSame('Renamed', $fresh->title);
        $this->assertNull($fresh->confidentiality_level);
        $this->assertSame('secret', ConfidentialityLevelService::getEffectiveLevel($fresh)['level']);
        $this->assertCount(0, $this->loweredRows());
    }

    #[Test]
    public function saving_an_inheriting_folder_without_touching_the_level_keeps_it_inherited(): void
    {
        Livewire::test(FolderForm::class, ['folderId' => $this->secretChild->id, 'tenantId' => $this->tenant->id])
            ->assertSet('confidentialityLevel', '')
            ->set('title', 'SecretChild Renamed')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('confirmingConfidentialityLowering', false);

        $fresh = $this->secretChild->fresh();
        $this->assertSame('SecretChild Renamed', $fresh->title);
        $this->assertNull($fresh->confidentiality_level);
        $this->assertSame('secret', ConfidentialityLevelService::getEffectiveLevel($fresh)['level']);
        $this->assertCount(0, $this->loweredRows());
    }

    #[Test]
    public function a_define_created_in_a_secret_folder_inherits_secret_by_default(): void
    {
        $component = Livewire::withQueryParams(['folder_id' => $this->secretChild->id])->test(Create::class)
            ->assertSet('confidentialityLevel', '');

        try {
            $component->set('title', 'Born Secret')->call('store');
        } catch (\Exception $e) {
            // route() のテナントの束縛の問題は無視（CreateTest と同じ）
        }

        $define = LedgerDefine::where('title', 'Born Secret')->firstOrFail();
        $this->assertNull($define->confidentiality_level);
        $this->assertSame('secret', ConfidentialityLevelService::getEffectiveLevel($define)['level']);
        $this->assertCount(0, $this->loweredRows());
    }

    // ================================================================
    // 下げる保存は確認を経てだけ通り、注意の行が残る
    // ================================================================

    #[Test]
    public function lowering_a_define_waits_for_confirmation_and_then_records_a_warning(): void
    {
        $define = $this->inheritingDefine($this->secretChild);

        $component = Livewire::test(Edit::class, ['ledgerDefineId' => $define->id])
            ->set('confidentialityLevel', 'public')
            ->call('store')
            ->assertSet('confirmingConfidentialityLowering', true);

        $this->assertNull($define->fresh()->confidentiality_level, '確認の前は保存しない');
        $this->assertCount(0, $this->loweredRows());

        $component->call('confirmConfidentialityLowering')
            ->assertSet('confirmingConfidentialityLowering', false);

        $this->assertSame('public', $define->fresh()->confidentiality_level);
        $row = $this->loweredRows()->sole();
        $this->assertSame('warning', $row->properties['severity']);
        $this->assertSame('secret', $row->properties['before']['level']);
        $this->assertSame('folder', $row->properties['before']['source']['type']);
        $this->assertSame('public', $row->properties['after']['level']);
        $this->assertSame($this->user->id, $row->causer_id);
        $this->assertSame($define->id, $row->subject_id);
    }

    #[Test]
    public function moving_an_inheriting_define_out_of_a_secret_folder_is_lowering(): void
    {
        $define = $this->inheritingDefine($this->secretChild);

        Livewire::test(Edit::class, ['ledgerDefineId' => $define->id])
            ->set('parentFolderId', $this->open->id)
            ->call('store')
            ->assertSet('confirmingConfidentialityLowering', true)
            ->call('confirmConfidentialityLowering');

        $this->assertSame($this->open->id, $define->fresh()->folder_id);
        $this->assertSame('public', $this->loweredRows()->sole()->properties['after']['level']);
    }

    #[Test]
    public function creating_a_public_define_in_a_secret_folder_is_lowering(): void
    {
        $component = Livewire::withQueryParams(['folder_id' => $this->secret->id])->test(Create::class)
            ->set('title', 'Opened Up')
            ->set('confidentialityLevel', 'public')
            ->call('store')
            ->assertSet('confirmingConfidentialityLowering', true);
        $this->assertDatabaseMissing('ledger_defines', ['title' => 'Opened Up']);

        try {
            $component->call('confirmConfidentialityLowering');
        } catch (\Exception $e) {
            // route() のテナントの束縛の問題は無視
        }

        $this->assertDatabaseHas('ledger_defines', ['title' => 'Opened Up', 'confidentiality_level' => 'public']);
        $this->assertCount(1, $this->loweredRows());
    }

    #[Test]
    public function lowering_a_folder_waits_for_confirmation_and_then_records_a_warning(): void
    {
        $component = Livewire::test(FolderForm::class, ['folderId' => $this->secret->id, 'tenantId' => $this->tenant->id])
            ->assertSet('confidentialityLevel', 'secret')
            ->set('confidentialityLevel', 'internal')
            ->call('save')
            ->assertSet('confirmingConfidentialityLowering', true);
        $this->assertSame('secret', $this->secret->fresh()->confidentiality_level);

        $component->call('confirmConfidentialityLowering');

        $this->assertSame('internal', $this->secret->fresh()->confidentiality_level);
        $row = $this->loweredRows()->sole();
        $this->assertSame('folder', $row->log_name);
        $this->assertSame('internal', $row->properties['after']['level']);
    }

    #[Test]
    public function moving_an_inheriting_folder_out_of_a_secret_parent_is_lowering(): void
    {
        Livewire::test(FolderForm::class, ['folderId' => $this->secretChild->id, 'tenantId' => $this->tenant->id])
            ->set('parentId', $this->open->id)
            ->call('save')
            ->assertSet('confirmingConfidentialityLowering', true)
            ->assertSet('confidentialityLoweringSummary.cascades', true);
        $this->assertSame($this->secret->id, $this->secretChild->fresh()->parent_id, '確認の前は移さない');

        Livewire::test(FolderForm::class, ['folderId' => $this->secretChild->id, 'tenantId' => $this->tenant->id])
            ->set('parentId', $this->open->id)
            ->call('save')
            ->call('confirmConfidentialityLowering');

        $this->assertSame($this->open->id, $this->secretChild->fresh()->parent_id);
        $row = $this->loweredRows()->sole();
        $this->assertSame('secret', $row->properties['before']['level']);
        $this->assertSame('public', $row->properties['after']['level']);
    }

    #[Test]
    public function moving_an_inheriting_folder_between_secret_parents_is_not_lowering(): void
    {
        // 移す先の親の区分で判定していることを見る。親を見ずに既定（全体開示）とすると、ここで確認が出てしまう
        $otherSecret = $this->folder('OtherSecret', $this->root, 'secret');

        Livewire::test(FolderForm::class, ['folderId' => $this->secretChild->id, 'tenantId' => $this->tenant->id])
            ->set('parentId', $otherSecret->id)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('confirmingConfidentialityLowering', false);

        $this->assertSame($otherSecret->id, $this->secretChild->fresh()->parent_id);
        $this->assertCount(0, $this->loweredRows());
    }

    #[Test]
    public function the_activity_description_names_both_levels(): void
    {
        $define = $this->inheritingDefine($this->secretChild);

        Livewire::test(Edit::class, ['ledgerDefineId' => $define->id])
            ->set('confidentialityLevel', 'internal')
            ->call('store')
            ->call('confirmConfidentialityLowering');

        $description = ActivityLogFormatter::getOperationDescription($this->loweredRows()->sole());
        $this->assertSame(__('ledger.activity.event.confidentiality_lowered', [
            'before' => __('ledger.confidentiality.level.secret'),
            'after' => __('ledger.confidentiality.level.internal'),
        ]), $description);
        $this->assertStringNotContainsString(':before', $description);
    }

    #[Test]
    public function raising_the_level_does_not_ask_and_records_no_warning(): void
    {
        $define = $this->inheritingDefine($this->open);

        Livewire::test(Edit::class, ['ledgerDefineId' => $define->id])
            ->set('confidentialityLevel', 'secret')
            ->call('store')
            ->assertSet('confirmingConfidentialityLowering', false);

        $this->assertSame('secret', $define->fresh()->confidentiality_level);
        $this->assertCount(0, $this->loweredRows());
    }

    #[Test]
    public function calling_the_save_twice_without_the_dialog_still_does_not_lower_silently(): void
    {
        // 確認はガードレール。保存の操作を何度呼んでも、確認の操作を経ない限り書かない
        $define = $this->inheritingDefine($this->secretChild);

        Livewire::test(Edit::class, ['ledgerDefineId' => $define->id])
            ->set('confidentialityLevel', 'public')
            ->call('store')
            ->call('store');

        $this->assertNull($define->fresh()->confidentiality_level);
    }

    // ================================================================
    // 定義の編集 v2（X7、#571）。旧の Edit と同じ約束を、新しい画面（DefineEdit::save）で守る
    // ================================================================

    #[Test]
    public function v2_saving_an_inheriting_define_without_touching_the_level_keeps_it_inherited(): void
    {
        $define = $this->inheritingDefine($this->secretChild);

        Livewire::test(DefineEdit::class, ['ledgerDefineId' => $define->id])
            ->assertSet('confidentialityLevel', '')
            ->set('title', 'Renamed')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('confirmingConfidentialityLowering', false);

        $fresh = $define->fresh();
        $this->assertSame('Renamed', $fresh->title);
        $this->assertNull($fresh->confidentiality_level);
        $this->assertCount(0, $this->loweredRows());
    }

    #[Test]
    public function v2_lowering_waits_for_confirmation_and_then_records_a_warning(): void
    {
        $define = $this->inheritingDefine($this->secretChild);

        $component = Livewire::test(DefineEdit::class, ['ledgerDefineId' => $define->id])
            ->set('confidentialityLevel', 'public');

        // 保存前の確認は、下げることを画面に返す（画面が確認より先に警告を出す）
        $summary = $component->instance()->confirmSummary();
        $this->assertSame(['before' => __('ledger.confidentiality.level.secret'), 'after' => __('ledger.confidentiality.level.public')], $summary['lowering']);
        $this->assertContains('level', array_column(array_filter($summary['items'], fn ($i) => $i['kind'] === 'setting'), 'field'));

        $component->call('save')->assertSet('confirmingConfidentialityLowering', true);
        $this->assertNull($define->fresh()->confidentiality_level, '確認の前は保存しない');
        $this->assertCount(0, $this->loweredRows());

        $component->call('confirmConfidentialityLowering')->assertSet('confirmingConfidentialityLowering', false);

        $this->assertSame('public', $define->fresh()->confidentiality_level);
        $row = $this->loweredRows()->sole();
        $this->assertSame('warning', $row->properties['severity']);
        $this->assertSame('secret', $row->properties['before']['level']);
        $this->assertSame('public', $row->properties['after']['level']);
        $this->assertSame($this->user->id, $row->causer_id);
        $this->assertSame($define->id, $row->subject_id);
    }

    #[Test]
    public function v2_moving_out_of_a_secret_folder_is_lowering(): void
    {
        $define = $this->inheritingDefine($this->secretChild);

        Livewire::test(DefineEdit::class, ['ledgerDefineId' => $define->id])
            ->set('parentFolderId', $this->open->id)
            ->call('save')
            ->assertSet('confirmingConfidentialityLowering', true)
            ->call('confirmConfidentialityLowering');

        $this->assertSame($this->open->id, $define->fresh()->folder_id);
        $this->assertSame('public', $this->loweredRows()->sole()->properties['after']['level']);
    }

    #[Test]
    public function v2_raising_the_level_does_not_ask_and_records_no_warning(): void
    {
        $define = $this->inheritingDefine($this->open);

        $component = Livewire::test(DefineEdit::class, ['ledgerDefineId' => $define->id])
            ->set('confidentialityLevel', 'secret');
        $this->assertNull($component->instance()->confirmSummary()['lowering']);
        $component->call('save')->assertSet('confirmingConfidentialityLowering', false);

        $this->assertSame('secret', $define->fresh()->confidentiality_level);
        $this->assertCount(0, $this->loweredRows());
    }

    #[Test]
    public function v2_a_second_save_call_without_the_dialog_does_not_lower_silently(): void
    {
        $define = $this->inheritingDefine($this->secretChild);

        Livewire::test(DefineEdit::class, ['ledgerDefineId' => $define->id])
            ->set('confidentialityLevel', 'public')
            ->call('save')
            ->call('save');

        $this->assertNull($define->fresh()->confidentiality_level);
    }
}
