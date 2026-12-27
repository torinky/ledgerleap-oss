<?php

namespace App\Models;

// use CubeAgency\FilamentTreeView\Traits\HasTreeView;
use App\Services\SuperAdminAppointmentService;
use App\Services\TenantAccessService;
use App\Services\UserService;
use App\Traits\LogsRoleAssignmentActivity;
use DomainException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Lang;
use Kalnoy\Nestedset\Collection;
use Kalnoy\Nestedset\NodeTrait;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\Permission\Traits\HasRoles;
use Studio15\FilamentTree\Concerns\InteractsWithTree;

/**
 * @property int $id
 * @property string|null $org_id 組織ID (ユーザー入力 / AD/LDAP識別子)
 * @property string $name
 * @property string|null $abbreviation
 * @property string|null $description
 * @property string|null $sort_order
 * @property string|null $ad_last_synced_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property int $_lft
 * @property int $_rgt
 * @property int|null $parent_id
 * @property-read \Illuminate\Database\Eloquent\Collection<int, CustomActivity> $activitiesAsSubject
 * @property-read int|null $activities_as_subject_count
 * @property-read Collection<int, Organization> $children
 * @property-read int|null $children_count
 * @property-read string $full_name
 * @property-read string $tree_label
 * @property-read Organization|null $parent
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Permission> $permissions
 * @property-read int|null $permissions_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Role> $roles
 * @property-read int|null $roles_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Permission> $teams
 * @property-read int|null $teams_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, User> $users
 * @property-read int|null $users_count
 *
 * @method static \Kalnoy\Nestedset\Collection<int, static> all($columns = ['*'])
 * @method static \Kalnoy\Nestedset\QueryBuilder<static>|Organization d()
 * @method static \Database\Factories\OrganizationFactory factory($count = null, $state = [])
 * @method static \Kalnoy\Nestedset\Collection<int, static> get($columns = ['*'])
 * @method static \Kalnoy\Nestedset\QueryBuilder<static>|Organization newModelQuery()
 * @method static \Kalnoy\Nestedset\QueryBuilder<static>|Organization newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Organization onlyTrashed()
 * @method static \Kalnoy\Nestedset\QueryBuilder<static>|Organization permission($permissions, bool $without = false)
 * @method static \Kalnoy\Nestedset\QueryBuilder<static>|Organization query()
 * @method static \Kalnoy\Nestedset\QueryBuilder<static>|Organization role($roles, ?string $guard = null, bool $without = false)
 * @method static \Kalnoy\Nestedset\QueryBuilder<static>|Organization team($teams, bool $without = false)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Organization whereAbbreviation($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Organization whereAdLastSyncedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Organization whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Organization whereDeletedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Organization whereDescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Organization whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Organization whereLft($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Organization whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Organization whereOrgId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Organization whereParentId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Organization whereRgt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Organization whereSortOrder($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Organization whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Organization withTrashed(bool $withTrashed = true)
 * @method static \Kalnoy\Nestedset\QueryBuilder<static>|Organization withoutPermission($permissions)
 * @method static \Kalnoy\Nestedset\QueryBuilder<static>|Organization withoutRole($roles, ?string $guard = null)
 * @method static \Kalnoy\Nestedset\QueryBuilder<static>|Organization withoutTeam($teams)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Organization withoutTrashed()
 *
 * @mixin \Eloquent
 */
class Organization extends Model
{
    //    use HasFactory, HasRoles, HasTreeView, LogsActivity, NodeTrait, SoftDeletes;
    use HasFactory;
    use HasRoles {
        assignRole as protected spatieAssignRole;
        removeRole as protected spatieRemoveRole;
    }
    use InteractsWithTree;
    use LogsActivity;
    use LogsRoleAssignmentActivity;
    use NodeTrait;
    use SoftDeletes;

    protected $fillable = ['org_id', 'name', 'abbreviation', 'description', 'parent_id'];

    public $guard_name = 'web';

    protected static function booted()
    {
        // 親を変えると親のロールを受け継ぐ。ツリーの並べ替えはフォームの検査を通らないため、ここで止める。
        // LogicException の系統にすると、ツリーの画面が文面を通知として出す
        static::saving(function (Organization $organization): void {
            // 新しい組織には所属する人がまだいないため、指名にならない（所属させるときに判定する）
            if (! $organization->exists || ! $organization->isDirty(['parent_id', 'org_id', 'name'])) {
                return;
            }

            $before = static::withTrashed()->findOrFail($organization->getKey());

            if ($organization->isDirty(['org_id', 'name'])
                && ! app(SuperAdminAppointmentService::class)->canChangeIdentity($before)) {
                throw new DomainException(__('role.super_admin_appointment_denied'));
            }

            if (! $organization->isDirty('parent_id')) {
                return;
            }

            $parent = $organization->parent_id === null ? null : static::withTrashed()->findOrFail($organization->parent_id);

            if (! app(SuperAdminAppointmentService::class)->canMove($before, $parent)) {
                throw new DomainException(__('role.super_admin_appointment_denied'));
            }
        });

        // ツリーの削除は Policy を通らない
        static::deleting(function (Organization $organization): void {
            if (! app(SuperAdminAppointmentService::class)->canDelete($organization)) {
                throw new DomainException(__('role.super_admin_appointment_denied'));
            }
        });

        static::saved(function ($organization) {
            static::clearConfidentialityScopeCache();
        });

        static::deleted(function ($organization) {
            static::clearConfidentialityScopeCache();
        });
    }

    /**
     * `ConfidentialityLevelService::allScopes()` のキャッシュをクリアする。
     *
     * Organization はテナント非依存の中央テーブル（`tenant_id` カラムを持たない）だが、
     * 組織名はどのテナントの機密区分スコープ一覧にも含まれうるため、
     * 特定の1テナント分だけでなく全テナント分のキャッシュをクリアする必要がある。
     */
    protected static function clearConfidentialityScopeCache(): void
    {
        Cache::forget('confidentiality:global:scopes');

        // each() はコールバックが false を返した時点で止まる。Cache::forget() は鍵が無ければ
        // false を返すため、each に戻り値を渡すと、まだキャッシュの無いテナントに当たった
        // 時点で残りを消さずに終わる（#447）。戻り値を捨てる foreach で回す。
        foreach (Tenant::pluck('id') as $tenantId) {
            Cache::forget("confidentiality:{$tenantId}:scopes");
        }
    }

    public static function getTreeLabelAttribute(): string
    {
        return 'name';  // 例：タイトル列が `name` の場合
    }

    /**
     * ログに記録する項目
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->useLogName('organization')
            ->setDescriptionForEvent(fn (string $eventName) => $this->getLogDescriptionForEvent($eventName));
    }

    /**
     * ログに記録する際のメッセージを取得
     */
    protected function getLogDescriptionForEvent(string $eventName): string
    {
        $key = "activitylog.default_message.organization_{$eventName}";

        // 言語ファイルにキーがあれば、言語ファイルから取得。なければ、デフォルト値を返す
        return Lang::has($key) ? trans($key) : "組織が{$eventName}されました";
    }

    /**
     * SpatieのassignRoleメソッドをオーバーライドして、
     * ロール割り当てをActivityLogへ記録する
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

        // pivot のみの変更のため UserPermissionsObserver::updated は発火しない。
        // hasPermission() が組織由来の権限を実効化した（#356）今、ロール変更を即時反映させる。
        app(UserService::class)->flushAllUserPermissionsCache();
        app(TenantAccessService::class)->clearAllCache();

        return $this;
    }

    /**
     * 組織からロールを削除し、ActivityLogへ記録する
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

        // pivot のみの変更のため UserPermissionsObserver::updated は発火しない。
        // hasPermission() が組織由来の権限を実効化した（#356）今、ロール削除を即時反映させる。
        app(UserService::class)->flushAllUserPermissionsCache();
        app(TenantAccessService::class)->clearAllCache();

        return $this;
    }

    /**
     * @return BelongsToMany
     */
    public function users()
    {
        return $this->belongsToMany(User::class, 'user_organizations')->withPivot('is_primary');
    }

    /**
     * 親組織から継承された権限を含む全ての権限を取得
     *
     * @return mixed
     */
    public function getAllPermissions()
    {
        $allPermissions = $this->permissions;

        foreach ($this->ancestors as $ancestor) {
            $allPermissions = $allPermissions->merge($ancestor->permissions);
        }

        return $allPermissions->unique('id');
    }

    /**
     * 親組織から継承された役割を含む全ての役割を取得
     *
     * @return mixed
     */
    public function getAllRoles()
    {
        $allRoles = $this->roles;

        foreach ($this->ancestors as $ancestor) {
            $allRoles = $allRoles->merge($ancestor->roles);
        }

        return $allRoles->unique('id');
    }

    public function hasPermissionWithInheritance($permission)
    {
        if ($this->hasPermissionTo($permission)) {
            return true;
        }

        foreach ($this->ancestors as $ancestor) {
            if ($ancestor->hasPermissionTo($permission)) {
                return true;
            }
        }

        return false;
    }

    public function hasRoleWithInheritance($role)
    {
        if ($this->hasRole($role)) {
            return true;
        }

        foreach ($this->ancestors as $ancestor) {
            if ($ancestor->hasRole($role)) {
                return true;
            }
        }

        return false;
    }

    public function getDirectRoles()
    {
        return $this->roles;
    }

    public function getInheritedRoles()
    {
        $inheritedRoles = collect();
        foreach ($this->ancestors as $ancestor) {
            $inheritedRoles = $inheritedRoles->merge($ancestor->roles);
        }

        return $inheritedRoles->unique('id')->diff($this->getDirectRoles());
    }

    public function getDirectPermissions()
    {
        return $this->permissions;
    }

    public function getInheritedPermissions()
    {
        $inheritedPermissions = collect();
        foreach ($this->ancestors as $ancestor) {
            $inheritedPermissions = $inheritedPermissions->merge($ancestor->getAllPermissions());
        }

        return $inheritedPermissions->unique('id')->diff($this->getDirectPermissions());
    }

    public function getAllUniquePermissions()
    {
        return $this->getAllPermissions()->unique('id');
    }

    public function getDirectPermissionsViaRoles()
    {
        return $this->getDirectRoles()->flatMap->permissions->unique('id');
    }

    public function getInheritedPermissionsViaRoles()
    {
        return $this->getInheritedRoles()->flatMap->permissions->unique('id');
    }

    public function getAllUniquePermissionsViaRoles()
    {
        return $this->getAllRoles()->flatMap->permissions->unique('id');
    }

    /**
     * 上位組織を含めたフルネームを返すアクセサ。
     *
     * 'ancestors' リレーションが Eager Loading されている場合はそれを効率的に利用し、
     * N+1問題を回避してフルパスを生成します。
     */
    public function getFullNameAttribute(): string
    {
        // 'ancestors' リレーションが Eager Loading されているかチェック
        if ($this->relationLoaded('ancestors')) {
            // 読み込み済みの祖先の名前コレクションの末尾に、自身の名前を追加する
            $path = $this->ancestors->pluck('name')->push($this->name);

            // ' > ' 区切りで文字列に変換して返す (より階層が分かりやすくなります)
            return $path->join(' > ');
        }

        // フォールバック: Eager Loading されていない場合 (個別のモデル表示などで呼ばれる)
        // 従来のDBクエリを実行する
        return $this->ancestorsAndSelf($this->id)->pluck('name')->join(' > ');
    }

    /**
     * 親組織から継承された役割を含む全てのユニークな役割を取得
     * (user-combined-roles-permissions.blade.phpとの互換性のため)
     *  For Fillament
     *
     * @return mixed
     */
    public function getAllUniqueRoles()
    {
        return $this->getAllRoles();
    }
}
