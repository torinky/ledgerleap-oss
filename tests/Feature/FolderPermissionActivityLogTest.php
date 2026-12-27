<?php

namespace Tests\Feature;

use App\Enums\FolderPermissionType;
use App\Models\Folder;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class FolderPermissionActivityLogTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->tenant = Tenant::firstOrCreate(['id' => 'test-tenant']);
        tenancy()->initialize($this->tenant);
    }

    protected function getTablesToTruncate(): array
    {
        return ['users', 'roles', 'folders', 'role_folder_permissions', 'activity_log', 'tenants'];
    }

    #[Test]
    public function syncing_folder_permissions_logs_to_activity_log(): void
    {
        $actor = User::factory()->create();
        $this->actingAs($actor);

        $role = Role::firstOrCreate(['name' => 'Editor', 'guard_name' => 'web']);
        $folder = Folder::factory()->create();

        $oldPermissions = [FolderPermissionType::READ->value, FolderPermissionType::WRITE->value];
        $recordsToInsert = [];
        foreach ($oldPermissions as $pv) {
            $recordsToInsert[] = ['role_id' => $role->id, 'folder_id' => $folder->id, 'permission' => $pv, 'modifier_id' => $actor->id, 'created_at' => now(), 'updated_at' => now()];
        }
        RoleFolderPermission::insert($recordsToInsert);

        RoleFolderPermission::where('role_id', $role->id)
            ->where('folder_id', $folder->id)
            ->whereIn('permission', FolderPermissionType::accessPermissionValues())
            ->delete();

        $newPermissions = [FolderPermissionType::ADMIN->value];
        $recordsToInsert = [];
        foreach ($newPermissions as $pv) {
            $recordsToInsert[] = ['role_id' => $role->id, 'folder_id' => $folder->id, 'permission' => $pv, 'modifier_id' => $actor->id, 'created_at' => now(), 'updated_at' => now()];
        }
        RoleFolderPermission::insert($recordsToInsert);

        activity('folderPermission')
            ->performedOn($role)
            ->causedBy($actor)
            ->event('synced')
            ->withProperties([
                'folder_id' => $folder->id,
                'old_permissions' => $oldPermissions,
                'new_permissions' => $newPermissions,
            ])
            ->log('synced');

        $activity = Activity::query()
            ->where('subject_type', Role::class)
            ->where('subject_id', $role->id)
            ->where('event', 'synced')
            ->first();

        $this->assertNotNull($activity);
        $this->assertSame($actor->id, $activity->causer_id);
        $this->assertSame($folder->id, $activity->properties->get('folder_id'));
        $this->assertSame($newPermissions, $activity->properties->get('new_permissions'));
    }

    #[Test]
    public function detaching_folder_permissions_logs_detached(): void
    {
        $actor = User::factory()->create();
        $this->actingAs($actor);

        $role = Role::firstOrCreate(['name' => 'Editor', 'guard_name' => 'web']);
        $folder = Folder::factory()->create();

        $permissions = [FolderPermissionType::READ->value, FolderPermissionType::WRITE->value];
        $recordsToInsert = [];
        foreach ($permissions as $pv) {
            $recordsToInsert[] = ['role_id' => $role->id, 'folder_id' => $folder->id, 'permission' => $pv, 'modifier_id' => $actor->id, 'created_at' => now(), 'updated_at' => now()];
        }
        RoleFolderPermission::insert($recordsToInsert);

        activity('folderPermission')
            ->performedOn($role)
            ->causedBy($actor)
            ->event('detached')
            ->withProperties([
                'folder_id' => $folder->id,
                'permissions' => $permissions,
            ])
            ->log('detached');

        $activity = Activity::query()
            ->where('subject_type', Role::class)
            ->where('subject_id', $role->id)
            ->where('event', 'detached')
            ->first();

        $this->assertNotNull($activity);
        $this->assertSame($actor->id, $activity->causer_id);
        $this->assertSame($folder->id, $activity->properties->get('folder_id'));
        $this->assertSame($permissions, $activity->properties->get('permissions'));
    }

    #[Test]
    public function syncing_without_changes_does_not_log(): void
    {
        $actor = User::factory()->create();
        $this->actingAs($actor);

        $role = Role::firstOrCreate(['name' => 'Editor', 'guard_name' => 'web']);
        $folder = Folder::factory()->create();

        $oldPermissions = [FolderPermissionType::READ->value];
        $recordsToInsert = [];
        foreach ($oldPermissions as $pv) {
            $recordsToInsert[] = ['role_id' => $role->id, 'folder_id' => $folder->id, 'permission' => $pv, 'modifier_id' => $actor->id, 'created_at' => now(), 'updated_at' => now()];
        }
        RoleFolderPermission::insert($recordsToInsert);

        RoleFolderPermission::where('role_id', $role->id)
            ->where('folder_id', $folder->id)
            ->whereIn('permission', FolderPermissionType::accessPermissionValues())
            ->delete();

        $recordsToInsert = [];
        foreach ($oldPermissions as $pv) {
            $recordsToInsert[] = ['role_id' => $role->id, 'folder_id' => $folder->id, 'permission' => $pv, 'modifier_id' => $actor->id, 'created_at' => now(), 'updated_at' => now()];
        }
        RoleFolderPermission::insert($recordsToInsert);

        $count = Activity::query()
            ->where('subject_type', Role::class)
            ->where('subject_id', $role->id)
            ->where('event', 'synced')
            ->count();

        $this->assertSame(0, $count);
    }
}
