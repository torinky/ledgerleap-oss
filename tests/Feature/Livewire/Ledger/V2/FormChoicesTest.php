<?php

namespace Tests\Feature\Livewire\Ledger\V2;

use App\Enums\FolderPermissionType;
use App\Livewire\Ledger\V2\FormEdit;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * フォーム v2 の選択肢（#566 段階 2）。説明を出し、廃止した選択肢は新しく選ばせず、記録が持つ値だけ残して印を付ける。
 */
class FormChoicesTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    protected User $user;

    protected LedgerDefine $define;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();
        $this->allowTenantAccess($this->tenant);

        foreach (['view_ledgers', 'update_ledgers'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $role = Role::findOrCreate('form-choices', 'web');
        $role->givePermissionTo(['view_ledgers', 'update_ledgers']);
        $this->user = User::factory()->create();
        $this->user->assignRole($role);
        $this->actingAs($this->user);

        $folder = Folder::create(['title' => 'P3b', 'tenant_id' => $this->tenant->id, 'creator_id' => $this->user->id, 'modifier_id' => $this->user->id]);
        RoleFolderPermission::create(['role_id' => $role->id, 'folder_id' => $folder->id, 'permission' => FolderPermissionType::WRITE, 'modifier_id' => $this->user->id]);

        $this->define = LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'tenant_id' => $this->tenant->id,
            'column_define' => [
                ['id' => 0, 'name' => '区分', 'type' => 'select', 'order' => 1, 'options' => [], 'choices' => [
                    ['id' => 'c1', 'label' => '日常', 'description' => '毎朝の始業前', 'retired' => false],
                    ['id' => 'c2', 'label' => '週次', 'description' => '', 'retired' => false],
                    ['id' => 'c3', 'label' => '旧区分', 'description' => '', 'retired' => true],
                    ['id' => 'c4', 'label' => '別の旧区分', 'description' => '', 'retired' => true],
                ]],
            ],
        ]);
        DB::table('ledger_defines')->where('id', $this->define->id)->update(['workflow_enabled' => 0]);
    }

    private function ledgerWith(string $value): Ledger
    {
        return Ledger::factory()->create(['ledger_define_id' => $this->define->id, 'tenant_id' => $this->tenant->id, 'content' => [$value], 'creator_id' => $this->user->id, 'modifier_id' => $this->user->id]);
    }

    #[Test]
    public function the_description_is_shown_and_retired_choices_nobody_holds_are_not_offered(): void
    {
        $html = Livewire::test(FormEdit::class, ['ledgerId' => $this->ledgerWith('日常')->id])->html();

        $this->assertStringContainsString('毎朝の始業前', $html);
        $this->assertStringContainsString('週次', $html);
        $this->assertStringNotContainsString('旧区分', $html);
    }

    #[Test]
    public function a_retired_choice_the_record_holds_is_shown_with_a_mark_and_the_others_stay_hidden(): void
    {
        $html = Livewire::test(FormEdit::class, ['ledgerId' => $this->ledgerWith('旧区分')->id])->html();

        $this->assertStringContainsString('旧区分', $html);
        $this->assertStringContainsString('廃止', $html);
        $this->assertStringNotContainsString('別の旧区分', $html);
    }

    #[Test]
    public function saving_a_record_that_keeps_its_retired_choice_passes_and_picking_a_new_retired_one_does_not(): void
    {
        $ledger = $this->ledgerWith('旧区分');

        Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->call('saveDirectly')
            ->assertHasNoErrors();

        Livewire::test(FormEdit::class, ['ledgerId' => $ledger->id])
            ->set('content.0', '別の旧区分')
            ->call('saveDirectly')
            ->assertHasErrors(['content.0']);
    }
}
