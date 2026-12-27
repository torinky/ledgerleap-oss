<?php

namespace App\Models;

use App\Enums\FolderPermissionType;
use App\Repositories\WritableFolderRepository;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\DatabaseNotificationCollection;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Kalnoy\Nestedset\Collection;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\Permission\Models\Role as SpatieRole;
use Spatie\Permission\PermissionRegistrar;

/**
 * @property int $id
 * @property string $name
 * @property string $guard_name
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property string|null $description
 * @property string|null $abbreviation
 * @property-read \Illuminate\Database\Eloquent\Collection<int, CustomActivity> $activitiesAsSubject
 * @property-read int|null $activities_as_subject_count
 * @property-read RoleTag|RoleFolderPermission|null $pivot
 * @property-read Collection<int, Folder> $folderPermissions
 * @property-read int|null $folder_permissions_count
 * @property-read Collection<int, Folder> $folders
 * @property-read int|null $folders_count
 * @property-read Collection<int, Folder> $notificationSettings
 * @property-read int|null $notification_settings_count
 * @property-read NotificationType|null $notificationType
 * @property-read DatabaseNotificationCollection<int, DatabaseNotification> $notifications
 * @property-read int|null $notifications_count
 * @property-read Collection<int, Organization> $organizations
 * @property-read int|null $organizations_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Permission> $permissions
 * @property-read int|null $permissions_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, RoleFolderPermission> $roleFolderPermissions
 * @property-read int|null $role_folder_permissions_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Tag> $tags
 * @property-read int|null $tags_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, User> $users
 * @property-read int|null $users_count
 *
 * @method static \Database\Factories\RoleFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Role newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Role newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Role permission($permissions, bool $without = false)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Role query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Role whereAbbreviation($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Role whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Role whereDescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Role whereGuardName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Role whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Role whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Role whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Role withoutPermission($permissions)
 *
 * @mixin \Eloquent
 */
class Role extends SpatieRole
{
    use HasFactory;
    use LogsActivity;
    use Notifiable;

    public const string SUPER_ADMIN = 'Super Admin';

    protected $fillable = [
        'name', 'guard_name',
        'description',
        'abbreviation',
    ];

    protected static function booted()
    {
        static::saved(function ($role) {
            Log::info('App\\Models\\Role::booted saved closure fired for Role ID: '.$role->id);
            // ユーザーに関連するキャッシュをクリア
            $role->users()->each(function ($user) {
                app(WritableFolderRepository::class)->clearAllCache($user);
            });
            // 秘密区分関連キャッシュをクリア
            Cache::tags(['confidentiality'])->flush();
        });

        static::deleted(function ($role) {
            Log::info('App\\Models\\Role::booted deleted closure fired for Role ID: '.$role->id);
            // ユーザーに関連するキャッシュをクリア
            $role->users()->each(function ($user) {
                app(WritableFolderRepository::class)->clearAllCache($user);
            });
            // 秘密区分関連キャッシュをクリア
            Cache::tags(['confidentiality'])->flush();
        });
    }

    /**
     * ログに記録する項目
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->useLogName('role')
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $eventName) => $this->getLogDescriptionForEvent($eventName));
    }

    /**
     * ログに記録する際のメッセージを取得
     */
    protected function getLogDescriptionForEvent(string $eventName): string
    {
        $key = "activitylog.default_message.role_{$eventName}";

        // 言語ファイルにキーがあれば、言語ファイルから取得。なければ、デフォルト値を返す
        return Lang::has($key) ? trans($key) : "ロールが{$eventName}されました";
    }

    public function tags()
    {
        return $this->belongsToMany(Tag::class, 'role_tag')
            ->using(RoleTag::class);
    }

    public function organizations()
    {
        return $this->morphedByMany(
            Organization::class,
            'model',
            config('permission.table_names.model_has_roles'),
            app(PermissionRegistrar::class)->pivotRole,
            config('permission.column_names.model_morph_key')
        );
    }

    public function folders()
    {
        return $this->morphedByMany(
            Folder::class,
            'model',
            config('permission.table_names.model_has_roles'),
            app(PermissionRegistrar::class)->pivotRole,
            config('permission.column_names.model_morph_key')
        );
    }

    public function readableFolders()
    {
        return $this->accessibleFolders(FolderPermissionType::READ);
    }

    public function writableFolders()
    {
        return $this->accessibleFolders(FolderPermissionType::WRITE);
    }

    public function manageableFolders()
    {
        return $this->accessibleFolders(FolderPermissionType::ADMIN);
    }

    public function accessibleFolders($permission = null)
    {
        if (empty($permission)) {
            return $this->belongsToMany(Folder::class, RoleFolderPermission::class, 'role_id', 'folder_id')
                ->using(RoleFolderPermission::class)
                ->withPivot('permission')
                ->whereNotIn('permission', [FolderPermissionType::NOTIFY_ON, FolderPermissionType::NOTIFY_OFF])
                ->select('folders.*')
                ->withTimestamps();
        }

        return $this->belongsToMany(Folder::class, RoleFolderPermission::class, 'role_id', 'folder_id')
            ->using(RoleFolderPermission::class)
            ->withPivot('permission')
            ->wherePivot('permission', '>=', $permission->value)
            ->whereNotIn('permission', [FolderPermissionType::NOTIFY_ON, FolderPermissionType::NOTIFY_OFF])
            ->select('folders.*')
            ->withTimestamps();
    }

    /**
     * ロールに関連するフォルダー権限を取得する
     *
     * このメソッドは、現在のロールに関連付けられたフォルダーとその権限のコレクションを取得します。
     * RoleFolderPermissionピボットテーブルを介して多対多のリレーションシップを使用しています。
     *
     * @return BelongsToMany リレーションシップのクエリビルダーインスタンス
     */
    public function folderPermissions()
    {
        return $this->belongsToMany(Folder::class, RoleFolderPermission::class, 'role_id', 'folder_id')
            ->withPivot('permission')
            ->withTimestamps();
    }

    /**
     * The folders that belong to the role and have notification settings.
     */
    public function notificationSettings(): BelongsToMany
    {
        return $this->belongsToMany(
            Folder::class,
            'role_folder_permissions', // 中間テーブル名
            'role_id', // 現在のモデル (Role) の外部キー
            'folder_id' // 関連モデル (Folder) の外部キー
        )
            ->withPivot('notification_type_id') // 中間テーブルのカラム
            ->withTimestamps(); // 中間テーブルのタイムスタンプを更新
    }

    public function roleFolderPermissions(): HasMany
    {
        return $this->hasMany(RoleFolderPermission::class);
    }

    /**
     * Belongs to relationship for notification type.
     *  RoleFolderPermission と NotificationType を経由して紐付いているが、ここで宣言しなければならない理由は不明
     */
    public function notificationType(): BelongsTo
    {
        return $this->belongsTo(NotificationType::class);
    }

    /**
     * Spatie の givePermissionTo をオーバーライドし、
     * 許可割り当てを ActivityLog に記録する
     *
     * @param  mixed  ...$permissions
     * @return $this
     */
    public function givePermissionTo(...$permissions): static
    {
        $before = $this->permissions()->pluck('permissions.id')->all();
        $result = parent::givePermissionTo(...$permissions);
        $this->unsetRelation('permissions');
        $after = $this->permissions()->pluck('permissions.id')->all();
        $this->logPermissionsAttached(array_values(array_diff($after, $before)));

        return $result;
    }

    /**
     * Spatie の revokePermissionTo をオーバーライドし、
     * 許可解除を ActivityLog に記録する
     *
     * @param  mixed  ...$permissions
     * @return $this
     */
    public function revokePermissionTo(...$permissions): static
    {
        $before = $this->permissions()->pluck('permissions.id')->all();
        $result = parent::revokePermissionTo(...$permissions);
        $this->unsetRelation('permissions');
        $after = $this->permissions()->pluck('permissions.id')->all();
        $this->logPermissionsDetached(array_values(array_diff($before, $after)));

        return $result;
    }

    /**
     * Spatie の syncPermissions をオーバーライドし、
     * 許可同期（追加・削除の両方）を ActivityLog に記録する
     *
     * @param  mixed  ...$permissions
     * @return $this
     */
    public function syncPermissions(...$permissions): static
    {
        $before = $this->permissions()->pluck('permissions.id')->all();
        $result = parent::syncPermissions(...$permissions);
        $this->unsetRelation('permissions');
        $after = $this->permissions()->pluck('permissions.id')->all();

        $attached = array_values(array_diff($after, $before));
        $detached = array_values(array_diff($before, $after));

        if (! empty($attached)) {
            $this->logPermissionsAttached($attached);
        }
        if (! empty($detached)) {
            $this->logPermissionsDetached($detached);
        }

        return $result;
    }

    protected function logPermissionsAttached(array $permissionIds): void
    {
        $this->logPermissionActivity('attached', $permissionIds);
    }

    protected function logPermissionsDetached(array $permissionIds): void
    {
        $this->logPermissionActivity('detached', $permissionIds);
    }

    private function logPermissionActivity(string $event, array $permissionIds): void
    {
        if (empty($permissionIds)) {
            return;
        }

        activity($this->getActivitylogOptions()->logName)
            ->performedOn($this)
            ->causedBy(auth()->user())
            ->event($event)
            ->withProperties([
                'relation_name' => 'permissions',
                'related_model_type' => Permission::class,
                'related_model_ids' => array_values($permissionIds),
            ])
            ->log($event);

        Permission::whereIn('id', $permissionIds)->each(function (Permission $permission) use ($event): void {
            activity($permission->getActivitylogOptions()->logName)
                ->performedOn($permission)
                ->causedBy(auth()->user())
                ->event($event)
                ->withProperties([
                    'relation_name' => 'roles',
                    'related_model_type' => static::class,
                    'related_model_ids' => [$this->id],
                ])
                ->log($event);
        });
    }
}
