<?php

namespace Tests\Feature\Livewire;

use App\Enums\FolderPermissionType;
use App\Livewire\MyPortal;
use App\Models\AdminAnnouncement;
use App\Models\Folder;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class MyPortalTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected bool $tenancy = false;

    protected Tenant $tenant;

    private User $user;

    private Folder $rootFolder;

    private Folder $childFolder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->tenant = $this->getTenant();

        if ($this->tenant) {
            tenancy()->initialize($this->tenant);
        }

        $this->user = User::factory()->create([
            'pending_inspection_count' => 0,
            'pending_approval_count' => 0,
        ]);

        $this->tenant->run(function () {
            $this->rootFolder = Folder::factory()->create([
                'title' => 'Root',
                'parent_id' => null,
                'creator_id' => $this->user->id,
                'modifier_id' => $this->user->id,
            ]);

            $this->childFolder = Folder::factory()->create([
                'title' => 'Child',
                'parent_id' => $this->rootFolder->id,
                'creator_id' => $this->user->id,
                'modifier_id' => $this->user->id,
            ]);

            Folder::fixTree();
        });

        $this->actingAs($this->user);
    }

    #[Test]
    public function it_shows_a_clear_folder_to_ledger_list_handoff(): void
    {
        config(['ledgerleap.features.ledger_v2' => false]); // 旧の画面
        Livewire::test(MyPortal::class)
            ->assertStatus(200)
            ->assertSeeHtml('data-my-portal-notifications-card')
            ->assertSeeHtml('data-my-portal-notification-count="0"')
            ->assertSee(__('ledger.portal_folder_handoff_title'))
            ->assertSee(__('ledger.portal_folder_tree_hint'))
            ->assertSeeHtml('wire:ignore')
            ->assertDontSeeHtml('tooltip-right')
            ->assertSee(__('ledger.roles_and_affiliations_title'))
            ->assertSee(__('ledger.portal_roles_subtitle'))
            ->assertSee(__('ledger.portal_primary_organization_label'))
            ->assertSee(__('ledger.portal_primary_role_label'))
            ->assertSee(route('ledgersByFolderId', [
                'tenant' => $this->tenant->getTenantKey(),
                'folderId' => $this->childFolder->id,
            ]));
    }

    #[Test]
    public function it_shows_combined_notification_count_on_the_portal_card(): void
    {
        config(['ledgerleap.features.ledger_v2' => false]); // 旧の画面
        AdminAnnouncement::create([
            'title' => '運用通知',
            'body' => '確認が必要なお知らせです。',
            'level' => 'warning',
            'status' => 'published',
            'priority' => 10,
            'scope' => ['current_tenant'],
        ]);

        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(),
            'type' => 'App\\Notifications\\GenericNotification',
            'notifiable_type' => User::class,
            'notifiable_id' => $this->user->id,
            'data' => json_encode([
                'payload' => [
                    'event' => 'created',
                    'causer_name' => 'テスト太郎',
                    'subject_type' => 'App\\Models\\Ledger',
                    'subject_id' => 1,
                ],
            ]),
            'read_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Livewire::test(MyPortal::class)
            ->assertStatus(200)
            ->assertSet('notificationCount', 2)
            ->assertSeeHtml('data-my-portal-notifications-card')
            ->assertSeeHtml('data-my-portal-notification-count="2"')
            ->assertSee(__('ledger.portal_notifications_subtitle'));
    }

    #[Test]
    public function it_shows_administered_roles_scoped_to_manageable_folders_for_a_project_manager(): void
    {
        config(['ledgerleap.features.ledger_v2' => false]); // 旧の画面
        $role = Role::create(['name' => 'manager-role-'.Str::random(6)]);
        $this->user->assignRole($role);
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $this->childFolder->id,
            'permission' => FolderPermissionType::ADMIN,
            'modifier_id' => $this->user->id,
        ]);

        Livewire::test(MyPortal::class)
            ->assertStatus(200)
            ->assertSee(__('role.participants.administered_roles_title'))
            ->assertDontSee(__('ledger.role_participants.full_access_note'));
    }

    #[Test]
    public function it_shows_administered_roles_with_a_full_access_note_for_a_view_roles_holder(): void
    {
        config(['ledgerleap.features.ledger_v2' => false]); // 旧の画面
        $adminRole = Role::firstOrCreate(['name' => 'central-admin-'.Str::random(6), 'guard_name' => 'web']);
        $adminRole->givePermissionTo(Permission::firstOrCreate(['name' => 'view_roles', 'guard_name' => 'web']));
        $this->user->assignRole($adminRole);

        Livewire::test(MyPortal::class)
            ->assertStatus(200)
            ->assertSee(__('role.participants.administered_roles_title'))
            ->assertSee(__('ledger.role_participants.full_access_note'));
    }

    #[Test]
    public function it_shows_all_roles_with_a_full_access_note_for_a_view_users_only_holder(): void
    {
        config(['ledgerleap.features.ledger_v2' => false]); // 旧の画面
        // レビューで発覚した回帰: AdministeredRolesと同じ食い違い（canAccess相当はview_usersを
        // 許可するが、一覧の絞り込みロジックがview_roles/manage_rolesしか見ていなかった）が
        // MyPortalにも独立実装されていたため再発していた。RolePolicyへの一本化で解消したことを確認する。
        $unrelatedRole = Role::create(['name' => 'unrelated-role-for-view-users-'.Str::random(6)]);

        $supportRole = Role::firstOrCreate(['name' => 'support-agent-'.Str::random(6), 'guard_name' => 'web']);
        $supportRole->givePermissionTo(Permission::firstOrCreate(['name' => 'view_users', 'guard_name' => 'web']));
        $this->user->assignRole($supportRole);

        Livewire::test(MyPortal::class)
            ->assertStatus(200)
            ->assertSee(__('role.participants.administered_roles_title'))
            ->assertSee(__('ledger.role_participants.full_access_note'))
            ->assertSee($unrelatedRole->name);
    }

    #[Test]
    public function it_hides_administered_roles_for_a_user_with_no_relevant_access(): void
    {
        Livewire::test(MyPortal::class)
            ->assertStatus(200)
            ->assertDontSee(__('role.participants.administered_roles_title'));
    }
}
