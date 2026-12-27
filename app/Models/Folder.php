<?php

namespace App\Models;

use App\Enums\FolderPermissionType;
use App\Services\ColumnNameSuggestionService;
use App\Services\UserService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Lang;
use Kalnoy\Nestedset\NodeTrait;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\Permission\PermissionRegistrar;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;
use Studio15\FilamentTree\Concerns\InteractsWithTree;

// use CubeAgency\FilamentTreeView\Traits\HasTreeView;

/**
 * @property int|null $parent_id
 * @property int $id
 * @property string|null $tenant_id
 * @property string $title
 * @property string|null $confidentiality_level
 * @property array<array-key, mixed>|null $confidentiality_scopes
 * @property int $creator_id
 * @property int $modifier_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property int $_lft
 * @property int $_rgt
 * @property-read Collection<int, CustomActivity> $activitiesAsSubject
 * @property-read int|null $activities_as_subject_count
 * @property-read Collection<int, AutoLink> $autoLinks
 * @property-read int|null $auto_links_count
 * @property-read \Kalnoy\Nestedset\Collection<int, Folder> $children
 * @property-read int|null $children_count
 * @property-read User|null $creator
 * @property-read \Kalnoy\Nestedset\Collection<int, Folder> $folders
 * @property-read int|null $folders_count
 * @property-read string $display_name
 * @property-read string $display_title
 * @property-read string $name
 * @property-read string $tree_label
 * @property-read Collection<int, LedgerDefine> $ledgerDefines
 * @property-read int|null $ledger_defines_count
 * @property-read User|null $modifier
 * @property-read RoleFolderPermission|null $pivot
 * @property-read Collection<int, Role> $notificationSettings
 * @property-read int|null $notification_settings_count
 * @property-read Folder|null $parent
 * @property-read Collection<int, Role> $requiredApproverRoles
 * @property-read int|null $required_approver_roles_count
 * @property-read Collection<int, Role> $requiredInspectorRoles
 * @property-read int|null $required_inspector_roles_count
 * @property-read Collection<int, RoleFolderPermission> $roleFolderPermissions
 * @property-read int|null $role_folder_permissions_count
 * @property-read Collection<int, Role> $roles
 * @property-read int|null $roles_count
 * @property-read Collection<int, Tag> $tag
 * @property-read int|null $tag_count
 * @property-read Tenant|null $tenant
 *
 * @method static \Kalnoy\Nestedset\Collection<int, static> all($columns = ['*'])
 * @method static \Kalnoy\Nestedset\Collection<int, static> descendantsAndSelf(int|string $id, array $columns = ['*'])
 * @method static static|null root(array $columns = ['*'])
 * @method static \Illuminate\Database\Eloquent\Builder<static> whereIsRoot()
 * @method static \Kalnoy\Nestedset\QueryBuilder<static>|Folder d()
 * @method static \Database\Factories\FolderFactory factory($count = null, $state = [])
 * @method static \Kalnoy\Nestedset\Collection<int, static> get($columns = ['*'])
 * @method static \Kalnoy\Nestedset\QueryBuilder<static>|Folder newModelQuery()
 * @method static \Kalnoy\Nestedset\QueryBuilder<static>|Folder newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Folder onlyTrashed()
 * @method static \Kalnoy\Nestedset\QueryBuilder<static>|Folder query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Folder whereConfidentialityLevel($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Folder whereConfidentialityScopes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Folder whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Folder whereCreatorId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Folder whereDeletedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Folder whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Folder whereLft($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Folder whereModifierId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Folder whereParentId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Folder whereRgt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Folder whereTenantId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Folder whereTitle($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Folder whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Folder withTrashed(bool $withTrashed = true)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Folder withoutTrashed()
 *
 * @mixin \Eloquent
 */
class Folder extends Model
{
    use BelongsToTenant;
    use HasFactory;
    use InteractsWithTree;
    use LogsActivity;
    use NodeTrait;
    use SoftDeletes;

    protected $fillable = [
        'title', 'modifier_id', 'creator_id', 'parent_id', 'tenant_id',
        'confidentiality_level',
        'confidentiality_scopes',
    ];

    protected $casts = [
        'confidentiality_scopes' => 'array',
        // IMP-06c: NULL は親（定義ならフォルダ、フォルダなら祖先）に従う。fillable に入れず、
        // LedgerTransferSettingService だけが切り替えて活動記録に残す。
        'bi_transfer_enabled' => 'boolean',
    ];

    /**
     * Get the folder's name (alias for title).
     */
    public function getNameAttribute(): string
    {
        return $this->title;
    }

    public function getDisplayTitleAttribute(): string
    {
        if ($this->tenant) {
            $tenantIdentifier = $this->tenant->name ?? $this->tenant->id;

            return $this->title.' ('.$tenantIdentifier.')';
        }

        return $this->title;
    }

    public function getDisplayNameAttribute(): string
    {
        if ($this->parent_id === null && $this->tenant) {
            // dataカラムからnameを取得
            $tenantName = $this->tenant->name ?? $this->tenant->id;

            return '【'.$tenantName.'】 '.$this->title;
        }

        return $this->title;
    }

    protected $guard_name = ['web', 'api'];

    /**
     * ツリー表示で使用するラベルのカラム名を返します。
     */
    public static function getTreeLabelAttribute(): string
    {
        return 'title';
    }

    /**
     * このフォルダに関連するロールフォルダ権限（通知設定を含む）を取得します。
     */
    public function roleFolderPermissions(): HasMany
    {
        return $this->hasMany(RoleFolderPermission::class);
    }

    protected static function booted()
    {
        static::created(function ($folder) {
            Cache::forget('folder_tree_list_');
        });

        static::updated(function ($folder) {
            // 祖先が変わりうるので、フォルダ別の権限判定のリクエスト内の記憶を捨てる（#516）。
            UserService::forgetPermissionsMemo();
            Cache::forget('folder_tree_list_');
            Cache::forget("confidentiality:{$folder->tenant_id}:scopes");
            foreach (Role::all() as $role) {
                Cache::forget('folder_permissions_'.$folder->id.'_'.$role->id);
                Cache::forget('role_writable_folders_'.$role->id);
            }

            // ADD-21: 列名候補の集計は実効秘密区分をフォルダから継承するため、
            // 秘密区分または親子関係（継承元）が変わったときだけ、バックグラウンドでの
            // 作り直しをキューへ積む（stale-while-revalidate。ここでは消さない）。
            if ($folder->wasChanged(['confidentiality_level', 'parent_id'])) {
                ColumnNameSuggestionService::queueCacheRefresh();
            }
        });

        static::deleted(function ($folder) {
            UserService::forgetPermissionsMemo();
            Cache::forget('folder_tree_list_');
            Cache::forget("confidentiality:{$folder->tenant_id}:scopes");
            foreach (Role::all() as $role) {
                Cache::forget('folder_permissions_'.$folder->id.'_'.$role->id);
                Cache::forget('role_writable_folders_'.$role->id);
            }

            ColumnNameSuggestionService::queueCacheRefresh();
        });
    }

    public function ledgerDefines()
    {
        return $this->hasMany(LedgerDefine::class);
    }

    /**
     * 削除を止める理由の文言（止めないときは null）
     *
     * 子フォルダーや台帳定義が残るフォルダーは、台帳の置き場を失わせるので削除しない。
     * 旧のフォーム、v2 のシート、Filament の削除が同じ検査を通る（#581）。
     */
    public function deleteBlockMessage(): ?string
    {
        if ($this->children()->exists()) {
            return __('ledger.folder.form.message.delete_has_children');
        }
        if ($this->ledgerDefines()->exists()) {
            return __('ledger.folder.form.message.delete_has_defines');
        }

        return null;
    }

    public function folders()
    {
        return $this->hasMany(Folder::class, 'parent_id');
    }

    public function tag()
    {
        return $this->hasMany(Tag::class, 'ledger_define_id');
    }

    public function descendantLedgerDefinesCount()
    {
        // ループ内での ledgerDefines()->count() を避け、一括で集計
        return LedgerDefine::whereIn('folder_id', $this->descendantsAndSelf($this->id)->pluck('id'))->count();
    }

    public function descendantCount()
    {
        // NestedSet の _lft, _rgt プロパティを使用して高速に計算します
        // NodeTraitが提供するメソッドを使用して正しいカラム名でアクセス
        $lft = $this->{$this->getLftName()};
        $rgt = $this->{$this->getRgtName()};

        return ($rgt - $lft - 1) / 2;
    }

    /**
     * User モデルへの creator リレーションを定義します。
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    /**
     * User モデルへの modifier リレーションを定義します。
     */
    public function modifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'modifier_id');
    }

    /**
     * 渡したフォルダの中で、指定の ID のフォルダの祖先にあたるものの ID を返す（#561）。
     *
     * 置き場所の候補で、選べるフォルダへ至る道筋を選べない行として残すために使う。
     * parent_id をたどるので、手間は指定の数と木の深さの積で済む。
     *
     * @param  \Illuminate\Support\Collection<int, Folder>  $folders  同じ木のフォルダ
     * @param  array<int, int>  $ids
     * @return array<int, int>
     */
    public static function ancestorIdsWithin(\Illuminate\Support\Collection $folders, array $ids): array
    {
        $parentIds = $folders->pluck('parent_id', 'id');
        $ancestorIds = [];
        foreach ($ids as $id) {
            $parentId = $parentIds[$id] ?? null;
            while ($parentId !== null && ! isset($ancestorIds[$parentId])) {
                $ancestorIds[$parentId] = true;
                $parentId = $parentIds[$parentId] ?? null;
            }
        }

        return array_keys($ancestorIds);
    }

    /**
     * 与えられたノードからツリー形式のオプション配列を生成します。
     * 各ノードのタイトルは、階層を表すプレフィックスが付いたものがオプションのキーとなります。
     *
     * @param  Collection  $nodes  ルートノードのコレクション
     * @return array 階層化されたオプション配列
     */
    public static function treeList($nodes)
    {
        $cacheKey = 'folder_tree_list_';

        return Cache::remember($cacheKey, now()->addMinutes(60), function () use ($nodes) {
            $options = [];
            $traverse = function ($categories, $prefix = '-') use (&$traverse, &$options) {
                foreach ($categories as $category) {
                    $options[$category->id] = $prefix.' '.$category->title;

                    $traverse($category->children, $prefix.'-');
                }
            };

            $traverse($nodes);

            return $options;
        });
    }

    /**
     * 自身と祖先のすべての組織に役割を継承しているかどうかを確認します。
     *
     * @return Collection 継承された役割のコレクション
     */
    public function getAllRoles()
    {
        $allRoles = $this->roles;

        foreach ($this->ancestors as $ancestor) {
            $allRoles = $allRoles->merge($ancestor->roles);
        }

        return $allRoles->unique('id');
    }

    public function roles()
    {
        return $this->morphedByMany(
            Role::class,
            'model',
            config('permission.table_names.model_has_roles'),
            app(PermissionRegistrar::class)->pivotRole,
            config('permission.column_names.model_morph_key')
        );
    }

    /**
     *  指定されたロールがこのフォルダに対して特定の権限を持っているか、親フォルダから権限を継承しているかをチェックします。
     *
     * @param  Role  $role  チェックするロール
     * @param  string  $permission  チェックする権限
     */
    public function hasPermissionWithInheritance(Role $role, string $permission): bool
    {
        $allPermissions = $this->getAllPermissionsWithInheritance($role);

        return in_array($permission, $allPermissions);
    }

    /**
     *  指定されたロールが直接このフォルダに対して特定の権限を持っているかをチェックします。
     *
     * @param  Role  $role  チェックするロール
     * @param  string  $permission  チェックする権限
     */
    public function hasDirectPermission(Role $role, string $permission): bool
    {
        return $role->folderPermissions()
            ->where('folder_id', $this->id)
            ->wherePivot('permission', $permission)
            ->exists();
    }

    /**
     * 指定されたロールが直接このフォルダに対して持っているすべての権限を返します。
     *
     * @param  Role  $role  チェックするロール
     */
    public function getDirectPermissions(Role $role): array
    {
        return $role->folderPermissions()
            ->where('folder_id', $this->id)
            ->pluck('permission')
            ->toArray();
    }

    /**
     * 指定されたロールが持つ、このフォルダとその祖先フォルダのすべての権限を返します。
     *
     * @param  Role  $role  チェックするロール
     */
    public function getAllPermissionsWithInheritance(Role $role): array
    {
        $cacheKey = 'folder_permissions_'.$this->id.'_'.$role->id; // キャッシュキーを生成

        return Cache::remember($cacheKey, now()->addMinutes(60), function () use ($role) {
            $permissions = $this->getDirectPermissions($role);
            if ($this->parent) {
                $permissions = array_merge($permissions, $this->parent->getAllPermissionsWithInheritance($role));
            }

            return array_unique($permissions);
        });
    }

    /**
     * 指定された権限を持つロールに紐づくフォルダを取得する
     *
     * @param  FolderPermissionType  $permission  'write', 'read', 'manageable' など
     * @return BelongsToMany
     */
    public function accessibleRoles(?FolderPermissionType $permission = null)
    {
        if (empty($permission)) {
            return $this->belongsToMany(Role::class, RoleFolderPermission::class, 'folder_id', 'role_id')
                ->withPivot('permission')
                ->wherePivotNotIn('permission', [FolderPermissionType::NOTIFY_ON, FolderPermissionType::NOTIFY_OFF]);
        }

        return $this->belongsToMany(Role::class, RoleFolderPermission::class, 'folder_id', 'role_id')
            ->withPivot('permission')
            ->wherePivot('permission', $permission->value)
            ->wherePivotNotIn('permission', [FolderPermissionType::NOTIFY_ON, FolderPermissionType::NOTIFY_OFF]);
    }

    public function notificationSettings()
    {
        return $this->belongsToMany(Role::class, 'role_folder_permissions', 'folder_id', 'role_id')
            ->withPivot('notification_type_id', 'permission')
            ->withTimestamps()
            ->using(RoleFolderPermission::class);
        //            ->as('setting')
    }

    /**
     * ログに記録する項目
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->useLogName('folder')
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $eventName) => $this->getLogDescriptionForEvent($eventName));
    }

    /**
     * ログに記録する際のメッセージを取得
     */
    protected function getLogDescriptionForEvent(string $eventName): string
    {
        $key = "activitylog.default_message.folder_{$eventName}";

        // 言語ファイルにキーがあれば、言語ファイルから取得。なければ、デフォルト値を返す
        return Lang::has($key) ? trans($key) : "フォルダーが{$eventName}されました";
    }

    public function folder()
    {
        return $this;
    }

    /**
     * このフォルダに設定された必須点検ロールを取得するリレーション
     */
    public function requiredInspectorRoles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'folder_required_roles', 'folder_id', 'role_id')
            ->wherePivot('type', 'inspector')
            ->withTimestamps();
    }

    /**
     * このフォルダに設定された必須承認ロールを取得するリレーション
     */
    public function requiredApproverRoles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'folder_required_roles', 'folder_id', 'role_id')
            ->wherePivot('type', 'approver')
            ->withTimestamps();
    }

    public function autoLinks()
    {
        return $this->morphToMany(AutoLink::class, 'scopeable', 'auto_link_scopes');
    }
}
