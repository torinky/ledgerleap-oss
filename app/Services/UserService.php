<?php

namespace App\Services;

use App\Enums\FolderPermissionType;
use App\Enums\WorkflowStatus;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\Organization;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Mary\Traits\Toast;
use Spatie\Permission\PermissionRegistrar;

class UserService
{
    use Toast;

    protected $writableFolderRepository;

    public function __construct(WritableFolderRepository $writableFolderRepository)
    {
        $this->writableFolderRepository = $writableFolderRepository;
    }

    /**
     * 指定されたユーザーに関連するすべての権限を取得し、組織からも権限を含めます。
     *
     * @param  User  $user  権限を取得するユーザー。
     * @return Collection 重複を取り除いた権限オブジェクトのコレクション。
     */
    public function getAllPermissionsForUser(User $user): Collection
    {
        $permissions = $user->permissions;

        foreach ($user->organizations as $organization) {
            $permissions = $permissions->merge($organization->getAllPermissions());
        }

        return $permissions->unique('id');
    }

    /**
     * ユーザーが指定された権限を持っているかどうかを判定する
     * 組織から継承した権限も考慮する
     *
     * @param  string|string[]  $permissionName
     */
    public function hasPermission(User $user, $permissionName): bool
    {
        $permissions = $this->getAllUniquePermissionsForUser($user);
        if (is_array($permissionName)) {
            //            dd($permissions->whereIn('name', $permissionName)->isNotEmpty());
            return $permissions->whereIn('name', $permissionName)->isNotEmpty();
        } else {
            return $permissions->contains('name', $permissionName);
        }
    }

    /**
     * 指定されたユーザーに関連するすべての役割を取得し、組織からも役割を含めます。
     *
     * @param  User  $user  役割を取得するユーザー。
     * @return Collection 重複を取り除いた役割オブジェクトのコレクション。
     */
    public function getAllRolesForUser(User $user): Collection
    {
        $roles = $user->roles;

        foreach ($user->organizations as $organization) {
            $roles = $roles->merge($organization->getAllRoles());
        }

        return $roles->unique('id');
    }

    /**
     * ユーザーが組織に対して特定の権限を持っているかどうかを確認します。
     * スーパー管理者であっても厳格に権限を確認します。
     *
     * @param  User  $user  権限を確認するユーザー。
     * @param  string  $permission  確認する権限。
     * @param  Organization  $organization  権限を確認する組織。
     * @return bool ユーザーが権限を持っている場合は true、そうでない場合は false。
     */
    public function hasPermissionForOrganization(User $user, string $permission, Organization $organization): bool
    {

        if ($user->hasPermissionTo($permission)) {
            return true;
        }

        $organizationWithAncestors = $organization->ancestorsAndSelf($organization->id)->pluck('id');
        $userOrganizations = $user->organizations()->whereIn('organizations.id', $organizationWithAncestors)->get();

        foreach ($userOrganizations as $org) {
            if ($org->hasPermissionTo($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * ユーザーが組織に対して特定の役割を持っているかどうかを確認します。
     * スーパー管理者、ユーザー自身の役割、ユーザーが所属する組織の役割も確認します。
     *
     * @param  User  $user  役割を確認するユーザー。
     * @param  string  $role  確認する役割。
     * @param  Organization  $organization  役割を確認する組織。
     * @return bool ユーザーが役割を持っている場合は true、そうでない場合は false。
     */
    public function hasRoleForOrganization(User $user, string $role, Organization $organization): bool
    {
        if ($user->hasRole($role)) {
            return true;
        }

        $organizationWithAncestors = $organization->ancestorsAndSelf($organization->id)->pluck('id');
        $userOrganizations = $user->organizations()->whereIn('organizations.id', $organizationWithAncestors)->get();

        foreach ($userOrganizations as $org) {
            if ($org->hasRole($role)) {
                return true;
            }
        }

        return false;
    }

    /**
     * ユーザーに関連するすべての一意の権限を取得し、組織からも権限を含めます。
     * キャッシュを利用して、パフォーマンスを向上させる
     *
     * @param  User  $user  権限を取得するユーザー。
     * @return Collection 重複を取り除いた権限オブジェクトのコレクション。
     *
     * このメソッドは、ユーザーが持つすべての権限と、ユーザーが所属する組織が持つすべての権限を
     * 取得し、重複を取り除いたコレクションを返します。組織の権限は、組織の階層構造に従って取得されます。
     */
    public function getAllUniquePermissionsForUser(User $user): Collection
    {
        // 同じ User の実体に対する、リクエスト内の記憶。Redis から権限の全体を取り出して unserialize するのが重く、
        // 一覧は台帳ごとのボタンや記録の行ごとに数十回呼ぶ（#514 §5-23 の計測で、描画の約 15%）。
        // 実体（オブジェクト）をキーにするので、別のリクエストや別の User には持ち越さない。無効化は、既存のキャッシュ破棄と同じ場所で行う。
        $memo = self::permissionsMemo();
        if (isset($memo[$user])) {
            // 呼び出し側が push や transform で、記憶の集合を書き換えないよう、浅い複製を返す。
            return $memo[$user]->collect();
        }

        $cacheKey = "user:{$user->id}:all_permissions";

        $set = Cache::tags(['user_permissions'])->remember($cacheKey, now()->addMinutes(60), function () use ($user) {
            return tenancy()->central(function () use ($user) {
                return $user->permissions->merge(
                    $user->organizations->flatMap->getAllUniquePermissions()
                )->merge(
                    $this->getAllUniqueRolesForUser($user)->flatMap->permissions
                )->unique('id');
            });
        });
        $memo[$user] = $set;

        return $set->collect();
    }

    /** @var \WeakMap<User, Collection>|null */
    private static ?\WeakMap $permissionsMemo = null;

    /** @return \WeakMap<User, Collection> */
    private static function permissionsMemo(): \WeakMap
    {
        return self::$permissionsMemo ??= new \WeakMap;
    }

    /**
     * フォルダ別の権限判定の、リクエスト内の記憶。User の実体ごとに「テナント:フォルダ:権限」の結果を持つ。
     * 判定のたびに、祖先のフォルダを引く問い合わせと Redis の読み出しが走るため、一覧が行や台帳ごとに数十回呼ぶと重い（#516）。
     *
     * @var \WeakMap<User, array<string, bool>>|null
     */
    private static ?\WeakMap $folderPermissionsMemo = null;

    /** @return \WeakMap<User, array<string, bool>> */
    private static function folderPermissionsMemo(): \WeakMap
    {
        return self::$folderPermissionsMemo ??= new \WeakMap;
    }

    /**
     * リクエスト内の記憶（権限の集合とフォルダ別の判定）を捨てる。権限のキャッシュを消す操作や、
     * 祖先が変わりうるフォルダの更新と削除と一緒に呼ぶ。
     */
    public static function forgetPermissionsMemo(): void
    {
        self::$permissionsMemo = new \WeakMap;
        self::$folderPermissionsMemo = new \WeakMap;
    }

    /**
     * ユーザーに関連する権限のキャッシュをクリアする
     */
    public function clearUserPermissionsCache(User $user): void
    {
        self::forgetPermissionsMemo();
        Cache::tags(['user_permissions'])->forget("user:{$user->id}:all_permissions");
        app()->make(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * すべてのユーザー権限キャッシュをクリアする
     */
    public function flushAllUserPermissionsCache(): void
    {
        Log::info('UserService: flushing all user permissions cache.');
        self::forgetPermissionsMemo();
        Cache::tags(['user_permissions'])->flush();
        app()->make(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * ユーザーに関連するすべての一意の役割を取得し、組織からも役割を含めます。
     * セントラルDBから情報を取得するように保証します。
     *
     * @param  User  $user  役割を取得するユーザー。
     * @return Collection 重複を取り除いた役割オブジェクトのコレクション。
     */
    public function getAllUniqueRolesForUser(User $user): Collection
    {
        return tenancy()->central(function () use ($user) {
            return $user->roles->merge(
                $user->organizations->flatMap->getAllRoles()
            )->unique('id');
        });
    }

    // isManageableFolderForUser, isWritableFolderForUser, isReadableFolderForUser は
    // 新しい hasFolderPermission を使うように修正
    public function isManageableFolderForUser(User $user, Folder $folder): bool
    {
        return $this->hasFolderPermission($user, $folder, FolderPermissionType::ADMIN);
    }

    public function isWritableFolderForUser(User $user, Folder $folder): bool
    {
        return $this->hasFolderPermission($user, $folder, FolderPermissionType::WRITE);
    }

    public function isReadableFolderForUser(User $user, Folder $folder): bool
    {
        return $this->hasFolderPermission($user, $folder, FolderPermissionType::READ);
    }

    /**
     * 記録の中身を読めるフォルダーの ID。view_ledgers が無ければ空。
     *
     * `LedgerDefinePolicy::ledgerView` と同じ 2 つの条件（機能の権限とフォルダーの READ）を、まとめて引く形にしたもの。
     * API と MCP の検索、一覧、件数、集計が、同じ範囲になるようにここを通す。
     *
     * @return array<int, int>
     */
    public function readableFolderIdsForLedgers(User $user): array
    {
        return $this->hasPermission($user, 'view_ledgers')
            ? $this->writableFolderRepository->getReadableFolderIds($user)
            : [];
    }

    public function canInspectInFolder(User $user, Folder $folder): bool
    {
        return $this->hasFolderPermission($user, $folder, FolderPermissionType::INSPECT);
    }

    public function canApproveInFolder(User $user, Folder $folder): bool
    {
        return $this->hasFolderPermission($user, $folder, FolderPermissionType::APPROVE);
    }

    //    public function isManageableFolderForUser(User $user, Folder $folder): bool
    //    {
    //        $manageableFolderIds = $this->writableFolderRepository->getManageableFolderIds($user, $folder);
    //
    //        return in_array($folder->id, $manageableFolderIds);
    //    }
    //
    //    /**
    //     * ユーザーが指定されたフォルダーに対して書き込み権限を持っているかどうかを判定する
    //     */
    //    public function isWritableFolderForUser(User $user, Folder $folder): bool
    //    {
    //        $writableFolderIds = $this->writableFolderRepository->getWritableFolderIds($user, $folder);
    //
    //        return in_array($folder->id, $writableFolderIds)
    //            || $this->isManageableFolderForUser($user, $folder);
    //    }
    //
    //    public function isReadableFolderForUser(User $user, Folder $folder): bool
    //    {
    //        $readableFolderIds = $this->writableFolderRepository->getReadableFolderIds($user, $folder);
    //
    //        return in_array($folder->id, $readableFolderIds)
    //            || $this->isWritableFolderForUser($user, $folder)
    //            || $this->isManageableFolderForUser($user, $folder);
    //    }

    public function getNotifiableRoles(string $eventType, $eventSubject): Collection
    {
        // PoC では、常に「All Users」ロールを返す
        return Role::where('name', 'All Users')->get();
    }

    /**
     * 指定されたロール ID の配列に紐づくユーザーのコレクションを取得する
     */
    public function getUsersByRoleIds(array $roleIds): Collection
    {
        return User::whereHas('roles', function ($query) use ($roleIds) {
            $query->whereIn('id', $roleIds);
        })->get();
    }

    /**
     * 組織が持つすべてのロールを取得する (上位組織から継承されたロールも含む)
     */
    public function getAllRolesForOrganization(Organization $organization): Collection
    {
        $roles = $organization->roles; // 組織に直接紐づくロールを取得

        foreach ($organization->ancestors as $ancestor) {
            $roles = $roles->merge($ancestor->roles); // 上位組織のロールをマージ
        }

        return $roles->unique('id'); // 重複を除外して返す
    }

    /**
     * ユーザーが設定画面 (Filament など) にアクセスする権限を持っているか判定する
     */
    public function canUserAccessSettings(User $user): bool
    {
        // キャッシュを利用しても良いが、権限チェックの頻度による
        // $cacheKey = "user:{$user->id}:can_access_settings";
        // return Cache::remember($cacheKey, now()->addMinutes(60), function () use ($user) {

        // ユーザーが持つ全権限名を取得 (既存メソッド利用)
        $permissions = $this->getAllUniquePermissionsForUser($user)->pluck('name');

        // 設定画面アクセスに関連すると見なすキーワードや権限名
        $keywords = ['manage', 'create_', 'update_', 'delete_', 'restore_', 'force_delete_'];
        $specificPermissions = ['view_roles', 'view_permissions', 'view_activity_logs'];
        $subjects = ['roles', 'permissions', 'users', 'organizations', 'ledger_defines']; // 管理対象

        // いずれかの条件に一致するかチェック
        foreach ($permissions as $permission) {
            // 特定の権限リストに含まれるか
            if (in_array($permission, $specificPermissions)) {
                // Log::debug("User {$user->id} has specific permission: {$permission}"); // デバッグ用
                return true;
            }
            // キーワードのいずれかが前方一致するか
            foreach ($keywords as $keyword) {
                if (str_starts_with($permission, $keyword)) {
                    // Log::debug("User {$user->id} has keyword permission: {$permission}"); // デバッグ用
                    return true;
                }
            }
            // 特定の管理対象を含むか (より緩やかな判定)
            foreach ($subjects as $subject) {
                if (str_contains($permission, $subject)) { // str_contains で部分一致
                    // Log::debug("User {$user->id} has subject permission: {$permission}"); // デバッグ用
                    return true;
                }
            }
            // preg_match を使う場合
            // if (preg_match('/(' . implode('|', $subjects) . ')/', $permission)) {
            //     return true;
            // }
        }

        // 上記のいずれにも該当しなければ false
        // Log::debug("User {$user->id} cannot access settings."); // デバッグ用
        return false;

        // }); // キャッシュを使う場合の閉じ括弧
    }

    /**
     * ユーザーが特定のフォルダに対して指定されたアクセス権限を持っているか確認する (包含関係考慮)
     *
     * @param  User  $user  対象ユーザー
     * @param  Folder  $folder  対象フォルダ
     * @param  FolderPermissionType  $requiredPermission  必要な最低権限
     */
    public function hasFolderPermission(User $user, Folder $folder, FolderPermissionType $requiredPermission): bool
    {
        $tenantId = $folder->tenant_id;
        if (! $tenantId) {
            return false;
        }

        // 同じ User の実体、同じフォルダ、同じ権限は、リクエスト内で 1 度だけ判定する（#516）。
        // 実体をキーにするので、別のリクエストや別の User には持ち越さず、破棄は既存のキャッシュ破棄と同じ場所で行う。
        $memoKey = "{$tenantId}:{$folder->id}:{$requiredPermission->value}";
        $memo = self::folderPermissionsMemo();
        if (isset($memo[$user][$memoKey])) {
            return $memo[$user][$memoKey];
        }

        $granted = $this->resolveFolderPermission($user, $folder, $requiredPermission, $tenantId);
        $entries = $memo[$user] ?? [];
        $entries[$memoKey] = $granted;
        $memo[$user] = $entries;

        return $granted;
    }

    /**
     * 渡したフォルダのうち、指定の段の権限を持つものの ID を返す（置き場所の候補用、#561）。
     *
     * 判定は hasFolderPermission と同じで、祖先に付いた権限も継承し、フォルダのテナントで絞る。
     * 候補の数だけ hasFolderPermission を呼ぶと祖先の問い合わせが並ぶので、付与の行を 1 度だけ読み、入れ子集合の範囲で継承を判定する。
     *
     * @param  Collection<int, Folder>  $folders  _lft と _rgt を持つ、同じテナントのフォルダ
     * @return array<int, int>
     */
    public function folderIdsWithPermission(User $user, Collection $folders, FolderPermissionType $requiredPermission): array
    {
        $tenantId = $folders->first()?->tenant_id;
        if (! $tenantId) {
            return [];
        }

        $roleIds = $this->getAllUniqueRolesForUser($user)->pluck('id')->toArray();
        if (empty($roleIds)) {
            return [];
        }

        $grantedFolderIds = RoleFolderPermission::query()
            ->join('folders', 'role_folder_permissions.folder_id', '=', 'folders.id')
            ->where('folders.tenant_id', $tenantId)
            ->whereIn('role_folder_permissions.role_id', $roleIds)
            ->whereIn('role_folder_permissions.permission', FolderPermissionType::accessPermissionValues())
            ->get(['role_folder_permissions.folder_id', 'role_folder_permissions.permission'])
            ->filter(fn (RoleFolderPermission $row) => $row->permission->includes($requiredPermission))
            ->pluck('folder_id')
            ->unique();

        $grantedFolders = $folders->whereIn('id', $grantedFolderIds);

        return $folders
            ->filter(fn (Folder $folder) => $grantedFolders->contains(
                fn (Folder $granted) => $granted->_lft <= $folder->_lft && $folder->_rgt <= $granted->_rgt
            ))
            ->pluck('id')
            ->values()
            ->all();
    }

    /** hasFolderPermission の本体。祖先を引き、権限を Redis のキャッシュ越しに判定する。 */
    private function resolveFolderPermission(User $user, Folder $folder, FolderPermissionType $requiredPermission, string $tenantId): bool
    {
        // Eager Loadingされたancestorsリレーションがあればそれを使用
        // なければancestorsAndSelfでクエリ実行
        if ($folder->relationLoaded('ancestors')) {
            $folderIds = $folder->ancestors->pluck('id')->push($folder->id)->toArray();
        } else {
            $folderIds = $folder->ancestorsAndSelf($folder->id)->pluck('id')->toArray();
        }

        if (! $folderIds) {
            $folderIds = [$folder->id];
        }

        $folderIdsHash = md5(implode(',', $folderIds));
        $cacheKey = "tenant:{$tenantId}:user:{$user->id}:folders:{$folderIdsHash}:perm:{$requiredPermission->value}";

        return Cache::tags(['folder_permissions'])->remember($cacheKey, now()->addMinutes(10), function () use ($user, $folderIds, $requiredPermission, $tenantId) {
            $roleIds = $this->getAllUniqueRolesForUser($user)->pluck('id')->toArray();
            if (empty($roleIds)) {
                return false;
            }

            // EloquentのJOINを使い、foldersテーブルのtenant_idで絞り込む
            $permissions = RoleFolderPermission::query()
                ->join('folders', 'role_folder_permissions.folder_id', '=', 'folders.id')
                ->where('folders.tenant_id', $tenantId)
                ->whereIn('role_folder_permissions.role_id', $roleIds)
                ->whereIn('role_folder_permissions.folder_id', $folderIds)
                ->whereIn('role_folder_permissions.permission', FolderPermissionType::accessPermissionValues())
                ->pluck('role_folder_permissions.permission');

            foreach ($permissions as $grantedPermission) {
                if ($grantedPermission->includes($requiredPermission)) {
                    return true;
                }
            }

            return false;
        });
    }

    /**
     * フォルダ権限に関連するすべてのキャッシュをクリアする
     */
    public function clearFolderPermissionCache(): void
    {
        self::forgetPermissionsMemo();
        Cache::tags(['folder_permissions'])->flush();
    }

    /**
     * 指定されたフォルダに対して特定のアクセス権限を持つユーザーのリストを取得する
     *
     * @param  string  $searchQuery  検索文字列 (オプション)
     * @param  int|null  $onlyUserId  指定すると、その 1 人だけを対象にする（資格の確認で全員を取らないため）
     * @return Collection<User>
     */
    public function getUsersWithFolderPermission(Folder $folder, FolderPermissionType $requiredPermission, string $searchQuery = '', ?int $onlyUserId = null): Collection
    {
        $folderIds = $folder->ancestorsAndSelf($folder->id)->pluck('id')->toArray();

        $roleIds = RoleFolderPermission::whereIn('folder_id', $folderIds)
            ->whereIn('permission', FolderPermissionType::accessPermissionValues())
            ->get(['role_id', 'permission'])
            ->filter(fn ($rp) => $rp->permission->includes($requiredPermission))
            ->pluck('role_id')
            ->unique()
            ->all();

        if (empty($roleIds)) {
            return collect();
        }

        // ユーザーを取得するクエリ
        $query = User::whereHas('roles', function ($q) use ($roleIds) {
            $q->whereIn('roles.id', $roleIds);
        });

        // 検索クエリがあればユーザー名でフィルタリング
        if (! empty($searchQuery)) {
            $query->where('name', 'like', "%{$searchQuery}%");
        }

        if ($onlyUserId !== null) {
            $query->whereKey($onlyUserId);
        }

        return $query->distinct()->orderBy('name')->get(); // 名前順で取得
    }

    /**
     * ユーザーが引き継ぎ可能なワークフロータスク (Ledger) のコレクションを取得する
     * (自分が担当者でも申請者でもない、権限のあるタスク)
     *
     * @param  User  $user  対象ユーザー
     * @return Collection<Ledger>
     */
    public function getClaimableTasks(User $user): Collection
    {
        $userId = $user->id;

        // 1. ユーザーが INSPECT または APPROVE 権限を持つフォルダの ID リストを取得
        $privilegedFolderIds = $this->getPrivilegedFolderIdsForClaimable($user); // ヘルパーメソッド化

        if ($privilegedFolderIds->isEmpty()) {
            return collect();
        }

        // 2. Ledger テーブルを検索
        $claimableLedgers = Ledger::whereIn('status', [
            WorkflowStatus::PENDING_INSPECTION->value,
            WorkflowStatus::PENDING_APPROVAL->value,
        ])
            // 自分が申請者ではない
            ->where('creator_id', '!=', $userId)
            // 最新の LedgerDiff を確認し、自分が担当者ではない
            ->where(function (Builder $query) use ($userId) {
                $query->whereDoesntHave('latestDiff', function (Builder $diffQuery) use ($userId) {
                    $diffQuery->where('inspector_id', $userId)
                        ->orWhere('approver_id', $userId);
                })
                    ->orWhereDoesntHave('latestDiff'); // 最新Diffがない場合も考慮 (DRAFT直後など)
            })
            // 権限のあるフォルダに紐づく LedgerDefine を持つ Ledger を対象
            ->whereHas('define', function (Builder $defineQuery) use ($privilegedFolderIds) {
                $defineQuery->whereIn('folder_id', $privilegedFolderIds);
            })
            ->withNeededRelations() // Ledgerモデルのスコープを想定
            ->orderBy('updated_at', 'desc')
            ->get();

        // さらに、取得した各 Ledger が実際に引き継ぎ可能か（権限があるか）を最終確認
        return $claimableLedgers->filter(function (Ledger $ledger) use ($user) {
            /** @var Folder|null $folder */
            $folder = $ledger->define?->folder;
            if (! $folder) {
                return false;
            } // フォルダがなければ権限判定不可
            $requiredPermission = ($ledger->status === WorkflowStatus::PENDING_INSPECTION)
                ? FolderPermissionType::INSPECT
                : FolderPermissionType::APPROVE;

            return $this->hasFolderPermission($user, $folder, $requiredPermission);
        });
    }

    /**
     * 引き継ぎ可能なタスクを検索するために、ユーザーが点検または承認権限を持つフォルダIDを取得
     */
    private function getPrivilegedFolderIdsForClaimable(User $user): Collection
    {
        $userRoles = $this->getAllUniqueRolesForUser($user);
        if ($userRoles->isEmpty()) {
            return collect();
        }

        $roleFolderPermissions = RoleFolderPermission::whereIn('role_id', $userRoles->pluck('id'))
            ->whereIn('permission', [ // INSPECT, APPROVE, ADMIN 権限を対象
                FolderPermissionType::INSPECT->value,
                FolderPermissionType::APPROVE->value,
                FolderPermissionType::ADMIN->value,
            ])
            ->distinct()
            ->pluck('folder_id');

        return Folder::whereIn('id', $roleFolderPermissions)
            ->with('descendants')
            ->get()
            ->flatMap(fn ($folder) => $folder->descendantsAndSelf($folder->id)->pluck('id'))
            ->unique()
            ->values();
    }

    /**
     * ユーザーがアクセス可能なルートフォルダのIDを取得する
     * アクセス可能なフォルダがない場合は null を返す
     */
    public function getAccessibleRootFolderIdForUser(User $user): ?int
    {

        // ユーザーがアクセス可能なフォルダを全て取得
        $accessibleFolderIds = RoleFolderPermission::whereIn('role_id', $this->getAllUniqueRolesForUser($user)->pluck('id'))
            ->whereIn('permission', FolderPermissionType::accessPermissionValues())
            ->distinct()
            ->pluck('folder_id');

        if ($accessibleFolderIds->isEmpty()) {
            return null; // アクセス可能なフォルダがない
        }

        // アクセス可能なフォルダの中から、親フォルダを持たない（ルート）フォルダを探す
        $rootFolder = Folder::whereIn('id', $accessibleFolderIds)
            ->whereNull('parent_id')
            ->first();

        if ($rootFolder) {
            return $rootFolder->id;
        }

        // ルートフォルダが見つからない場合、アクセス可能なフォルダの中で最も浅い階層のフォルダを探す
        // ただし、これは「ルート」とは限らないため、注意が必要
        $firstAccessibleFolder = Folder::whereIn('id', $accessibleFolderIds)->orderBy('id')->first();

        return $firstAccessibleFolder ? $firstAccessibleFolder->id : null;
    }
}
