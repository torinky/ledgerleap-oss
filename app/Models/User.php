<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\LoginLandingPage;
use App\Repositories\WritableFolderRepository;
use App\Services\UserService;
use App\Traits\LogsOrganizationMembershipActivity;
use App\Traits\LogsRoleAssignmentActivity;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\DatabaseNotificationCollection;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Lang;
use Kalnoy\Nestedset\Collection;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property int $id
 * @property string|null $objectguid
 * @property string $name
 * @property string $email
 * @property string|null $chat_link
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $remember_token
 * @property LoginLandingPage $login_landing_page
 * @property int $pending_inspection_count
 * @property int $pending_approval_count
 * @property Carbon|null $ad_last_synced_at
 * @property Carbon|null $ignore_ad_org_sync_until
 * @property string|null $manual_sync_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, CustomActivity> $activitiesAsSubject
 * @property-read int|null $activities_as_subject_count
 * @property-read DatabaseNotificationCollection<int, DatabaseNotification> $notifications
 * @property-read int|null $notifications_count
 * @property-read Collection<int, Organization> $organizations
 * @property-read int|null $organizations_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Permission> $permissions
 * @property-read int|null $permissions_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Role> $roles
 * @property-read int|null $roles_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Permission> $teams
 * @property-read int|null $teams_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, ApiKey> $tokens
 * @property-read int|null $tokens_count
 *
 * @method static \Database\Factories\UserFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User onlyTrashed()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User permission($permissions, bool $without = false)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User role($roles, ?string $guard = null, bool $without = false)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User team($teams, bool $without = false)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereAdLastSyncedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereChatLink($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereDeletedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereEmail($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereEmailVerifiedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereIgnoreAdOrgSyncUntil($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereLoginLandingPage($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereManualSyncReason($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereObjectguid($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User wherePassword($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User wherePendingApprovalCount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User wherePendingInspectionCount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereRememberToken($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User withTrashed(bool $withTrashed = true)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User withoutPermission($permissions)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User withoutRole($roles, ?string $guard = null)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User withoutTeam($teams)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User withoutTrashed()
 *
 * @mixin \Eloquent
 */
class User extends Authenticatable implements FilamentUser
{
    /** @use HasApiTokens<ApiKey> */
    use HasApiTokens;

    use HasFactory;
    use HasRoles {
        assignRole as protected spatieAssignRole;
        removeRole as protected spatieRemoveRole;
        givePermissionTo as protected spatieGivePermissionTo;
        revokePermissionTo as protected spatieRevokePermissionTo;
        syncPermissions as protected spatieSyncPermissions;
    }
    use LogsActivity;
    use LogsOrganizationMembershipActivity;
    use LogsRoleAssignmentActivity;
    use Notifiable;
    use SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'objectguid',
        'name',
        'email',
        'password',
        'login_landing_page',
        'ignore_ad_org_sync_until',
        'manual_sync_reason',
        'ad_last_synced_at',
        'chat_link',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'login_landing_page' => LoginLandingPage::class,
        'pending_inspection_count' => 'integer',
        'pending_approval_count' => 'integer',
        'ad_last_synced_at' => 'datetime',
        'ignore_ad_org_sync_until' => 'datetime',
        'ui_preferences' => 'array',
    ];

    protected static function boot()
    {
        parent::boot();

        // キャッシュの自動更新
        static::saved(function ($user) {
            app(WritableFolderRepository::class)->clearAllCache($user);
        });

        static::deleted(function ($user) {
            app(WritableFolderRepository::class)->refreshAllCache($user);
        });
    }

    /** AD から作られたか、AD と紐づいた利用者か。氏名、メール、パスワードは AD の側で決まる。 */
    public function isManagedByAd(): bool
    {
        return filled($this->objectguid);
    }

    protected UserService $userService;

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);
        $this->userService = app(UserService::class);
    }

    public function organizations()
    {
        return $this->belongsToMany(Organization::class, 'user_organizations')->withPivot('is_primary');
    }

    public function primaryOrganization()
    {
        return $this->belongsToMany(Organization::class, 'user_organizations')
            ->wherePivot('is_primary', true)
            ->withPivot('is_primary')
            ->first();
    }

    public function setPrimaryOrganization(Organization $organization)
    {
        $this->organizations()->update(['is_primary' => false]); // 既存のプライマリ組織を解除
        $this->organizations()->syncWithPivotValues([$organization->id], ['is_primary' => true], false);
    }

    /*    public function getAllPermissions()
        {
            return $this->userService->getAllPermissionsForUser($this);
        }

        public function getAllRoles()
        {
            return $this->userService->getAllRolesForUser($this);
        }

        public function hasPermissionForOrganization($permission, $organization)
        {
            return $this->userService->hasPermissionForOrganization($this, $permission, $organization);
        }

        public function hasRoleForOrganization($role, $organization)
        {
            return $this->userService->hasRoleForOrganization($this, $role, $organization);
        }
*/
    public function getAllUniqueRoles()
    {
        return $this->userService->getAllUniqueRolesForUser($this);
    }

    public function getAllUniquePermissions()
    {
        return $this->userService->getAllUniquePermissionsForUser($this);
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return true; // すべてのドメインからのアクセスを許可
    }

    /**
     * SpatieのassignRoleメソッドをオーバーライドして、
     * ロール割り当て後にWritableFolderRepositoryのキャッシュをクリアする
     *
     * @param  mixed  ...$roles
     * @return $this
     */
    public function assignRole(...$roles): static
    {
        $before = $this->roles()->pluck('roles.id')->all();
        $this->spatieAssignRole(...$roles);
        $this->unsetRelation('roles');
        $after = $this->roles()->pluck('roles.id')->all();
        $this->logRolesAttached(array_values(array_diff($after, $before)));

        app(WritableFolderRepository::class)->clearAllCache($this);
        app(UserService::class)->clearUserPermissionsCache($this);

        return $this;
    }

    /**
     * ユーザーからロールを削除し、関連するキャッシュをクリアする
     *
     * @param  mixed  ...$roles
     * @return $this
     */
    public function removeRole(...$role): static
    {
        $before = $this->roles()->pluck('roles.id')->all();
        $this->spatieRemoveRole(...$role);
        $this->unsetRelation('roles');
        $after = $this->roles()->pluck('roles.id')->all();
        $this->logRolesDetached(array_values(array_diff($before, $after)));

        app(WritableFolderRepository::class)->clearAllCache($this);
        app(UserService::class)->clearUserPermissionsCache($this);

        return $this;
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
        $this->spatieGivePermissionTo(...$permissions);
        $this->unsetRelation('permissions');
        $after = $this->permissions()->pluck('permissions.id')->all();
        $this->logPermissionsAttached(array_values(array_diff($after, $before)));

        app(UserService::class)->clearUserPermissionsCache($this);

        return $this;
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
        $this->spatieRevokePermissionTo(...$permissions);
        $this->unsetRelation('permissions');
        $after = $this->permissions()->pluck('permissions.id')->all();
        $this->logPermissionsDetached(array_values(array_diff($before, $after)));

        app(UserService::class)->clearUserPermissionsCache($this);

        return $this;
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
        $this->spatieSyncPermissions(...$permissions);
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

        app(UserService::class)->clearUserPermissionsCache($this);

        return $this;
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
                    'relation_name' => 'users',
                    'related_model_type' => static::class,
                    'related_model_ids' => [$this->id],
                ])
                ->log($event);
        });
    }

    /**
     * ログに記録する項目
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->useLogName('user')
            ->setDescriptionForEvent(fn (string $eventName) => $this->getLogDescriptionForEvent($eventName));
    }

    /**
     * ログに記録する際のメッセージを取得
     */
    protected function getLogDescriptionForEvent(string $eventName): string
    {
        $key = "activitylog.default_message.user_{$eventName}";

        // 言語ファイルにキーがあれば、言語ファイルから取得。なければ、デフォルト値を返す
        return Lang::has($key) ? trans($key) : "ユーザーが{$eventName}されました";
    }

    /**
     * グローバル通知をさせるためにルートフォルダーを返す
     *
     * @return Folder
     */
    /**
     * ユーザーが所属するテナントへの多対多リレーションシップを定義します。
     */

    /**
     * グローバル通知をさせるためにルートフォルダーを返す
     *
     * @return Folder
     */
    public function folder()
    {
        return Folder::root();
    }
}
