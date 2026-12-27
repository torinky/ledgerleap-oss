<?php

namespace App\Services;

use App\Enums\FolderPermissionType;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * 変更の問い合わせ先（#576 X12、DF-H09、Q24）。
 *
 * 並びは、作成者、直近の変更者、変更の権限を持つ人の順。意図を聞く相手と、変えるかを判断する相手を分けて出す。
 * 「変更の権限を持つ人」は、その操作を通す Policy と同じ判定で数える（一覧と母集団は同じデータ）。
 * - フォルダ: FolderPolicy::update = 機能権限 update_folders かつ、対象のフォルダに管理（ADMIN）
 * - 台帳の枠組み: LedgerDefinePolicy::update = 機能権限 manage_ledger_defines か update_ledger_defines かつ、置かれたフォルダに書き込み（WRITE）
 * Policy を利用者の数だけ呼ぶと、組織単位の付与で数十人になったときに重い。付与の行を 1 度だけ読み、
 * 権限の元になるロールを持つ人だけを候補にしてから、機能権限を UserService で確かめる。
 * 一覧に出した人は変更できる、が Policy との同値の試験（ChangeContactServiceTest）で押さえてある。
 */
class ChangeContactService
{
    /** これを超えたら部分一致の絞り込みを出す（Q24）。 */
    public const FILTER_THRESHOLD = 6;

    public function __construct(private readonly UserService $userService) {}

    /**
     * @return array{creator: ?User, modifier: ?User, createdAt: mixed, modifiedAt: mixed, holders: Collection<int, object{user: User, level: FolderPermissionType, via: string, super: bool}>}
     */
    public function forFolder(Folder $folder): array
    {
        return $this->build($folder->creator, $folder->modifier, $folder->created_at, $folder->updated_at,
            $this->holders($folder, FolderPermissionType::ADMIN, ['update_folders']));
    }

    /**
     * @return array{creator: ?User, modifier: ?User, createdAt: mixed, modifiedAt: mixed, holders: Collection<int, object{user: User, level: FolderPermissionType, via: string, super: bool}>}
     */
    public function forLedgerDefine(LedgerDefine $define): array
    {
        $holders = $define->folder
            ? $this->holders($define->folder, FolderPermissionType::WRITE, ['manage_ledger_defines', 'update_ledger_defines'])
            : collect();

        return $this->build($define->creator, $define->modifier, $define->created_at, $define->updated_at, $holders);
    }

    /**
     * 記録の問い合わせ先（ADR 10 の単位 1）。作成者と直近の変更者の 2 人。
     * 権限を持つ人の段は、記録を置く台帳の枠組みが入ったフォルダーのもの（単位 3）を同じ形で添える。
     *
     * @return array{creator: ?User, modifier: ?User, createdAt: mixed, modifiedAt: mixed, holders: Collection<int, object{user: User, level: FolderPermissionType, via: string, super: bool}>}
     */
    public function forLedger(Ledger $ledger): array
    {
        $folder = $ledger->define?->folder;

        return $this->build($ledger->creator, $ledger->modifier, $ledger->created_at, $ledger->updated_at,
            $folder ? $this->holders($folder, FolderPermissionType::ADMIN, ['update_folders']) : collect());
    }

    /**
     * 情報オーナーの 3 単位を、小さい順（記録、台帳の枠組み、フォルダー）で返す（ADR 10、#657）。
     * 呼び出す対象によらず同じ形で、対象より大きい単位だけが並ぶ。記録なら 3 つ、台帳の枠組みなら 2 つ、フォルダーなら 1 つ。
     * 単位 3 は、フォルダーの管理（ADMIN）か書き込み（WRITE）をロールか組織で明示して割り当てた人に限る（管理と書き込みは `level` で区別する）。
     * 並びは、名前で決めた個人を名前の読み順に先に置き、システム管理者（役割）を最後に置く。
     * システム管理者は暗黙の管理だけでは入らず、明示の割り当てがあるときだけ、最後に添える。
     *
     * @return list<array{unit: 'record'|'define'|'folder', creator: ?User, modifier: ?User, createdAt: mixed, modifiedAt: mixed, holders: Collection<int, object{user: User, level: FolderPermissionType, via: string, super: bool}>}>
     */
    public function units(Ledger|LedgerDefine|Folder $subject): array
    {
        $units = [];
        $folder = null;

        if ($subject instanceof Ledger) {
            $units[] = ['unit' => 'record'] + $this->bare($subject->creator, $subject->modifier, $subject->created_at, $subject->updated_at);
            $subject = $subject->define;
        }

        if ($subject instanceof LedgerDefine) {
            $units[] = ['unit' => 'define'] + $this->bare($subject->creator, $subject->modifier, $subject->created_at, $subject->updated_at);
            $folder = $subject->folder;
            $folderOwners = ['creator' => null, 'modifier' => null, 'createdAt' => null, 'modifiedAt' => null];
        } elseif ($subject instanceof Folder) {
            $folder = $subject;
            $folderOwners = $this->bare($subject->creator, $subject->modifier, $subject->created_at, $subject->updated_at);
        } else {
            // 台帳の枠組みが消えた記録。単位 3 は引けない
            return $units;
        }

        if ($folder) {
            // `+` は左を優先するので、holders は差し替えて入れる
            $units[] = ['unit' => 'folder', ...$folderOwners, 'holders' => $this->holders($folder, FolderPermissionType::WRITE, ['update_folders'], FolderPermissionType::ADMIN)];
        }

        return $units;
    }

    /**
     * フォルダーごとの、管理する人。`units()` のフォルダーの単位で、管理（ADMIN）の段の人と同じ人を返す（#662）。
     * フォルダーの数だけ `units()` を呼ばないよう、付与の行と利用者を 1 度ずつ読んで割り振る。並びはシステム管理者を最後に、名前の読み順。
     *
     * @param  Collection<int, Folder>  $folders  同じテナントのフォルダー。`_lft` と `_rgt` を持つこと
     * @return array<int, Collection<int, User>> フォルダー ID => 人
     */
    public function managers(Collection $folders): array
    {
        $result = $folders->mapWithKeys(fn (Folder $folder) => [$folder->id => collect()])->all();
        $grants = RoleFolderPermission::query()
            ->join('folders', 'role_folder_permissions.folder_id', '=', 'folders.id')
            ->where('folders.tenant_id', $folders->first()?->tenant_id)
            ->where('role_folder_permissions.permission', FolderPermissionType::ADMIN->value)
            ->toBase()
            ->get(['role_folder_permissions.role_id', 'folders._lft', 'folders._rgt']);
        if ($folders->isEmpty() || $grants->isEmpty()) {
            return $result;
        }

        $users = $this->usersWithRoles($grants->pluck('role_id')->unique()->all())
            ->filter(fn (User $user) => $this->userService->hasPermission($user, ['update_folders']))
            ->sortBy([
                fn ($a, $b) => $a->roles->contains('name', Role::SUPER_ADMIN) <=> $b->roles->contains('name', Role::SUPER_ADMIN),
                fn ($a, $b) => self::compareNames((string) $a->name, (string) $b->name),
            ])->values();
        $roleIdsOf = [];
        foreach ($users as $user) {
            $roleIdsOf[$user->id] = $user->roles->pluck('id')->all();
            foreach ($user->organizations as $org) {
                array_push($roleIdsOf[$user->id], ...$org->getAllRoles()->pluck('id')->all());
            }
        }

        foreach ($folders as $folder) {
            $roleIds = $grants->filter(fn ($g) => $g->_lft <= $folder->_lft && $folder->_rgt <= $g->_rgt)->pluck('role_id')->all();
            $result[$folder->id] = $users->filter(fn (User $user) => array_intersect($roleIds, $roleIdsOf[$user->id]) !== [])->values();
        }

        return $result;
    }

    /**
     * 窓口: 3 単位を小さい順にたどり、最初に人がいる単位とその人たちを返す。
     * 不在（削除済み）の人は belongsTo が外すので、人のいない単位は次へ進む。
     * 窓口の初期値（フォルダーの問い合わせ先）に使う。誰もいなければ null。
     *
     * @return ?array{unit: string, people: Collection<int, User>}
     */
    public function window(Ledger|LedgerDefine|Folder $subject): ?array
    {
        foreach ($this->units($subject) as $unit) {
            $people = collect([$unit['creator'], $unit['modifier']])
                ->merge($unit['holders']->pluck('user'))
                ->filter()
                ->unique('id')
                ->values();

            if ($people->isNotEmpty()) {
                return ['unit' => $unit['unit'], 'people' => $people];
            }
        }

        return null;
    }

    /** @return array{creator: ?User, modifier: ?User, createdAt: mixed, modifiedAt: mixed, holders: Collection<int, never>} */
    private function bare(?User $creator, ?User $modifier, mixed $createdAt, mixed $modifiedAt): array
    {
        return ['creator' => $creator, 'modifier' => $modifier, 'createdAt' => $createdAt, 'modifiedAt' => $modifiedAt, 'holders' => collect()];
    }

    /** 作成者と直近の変更者は先に出す。権限の段には重ねない。削除済みの利用者は belongsTo が外す。 */
    private function build(?User $creator, ?User $modifier, mixed $createdAt, mixed $modifiedAt, Collection $holders): array
    {
        $seen = array_filter([$creator?->id, $modifier?->id]);

        return [
            'creator' => $creator,
            'modifier' => $modifier,
            'createdAt' => $createdAt,
            'modifiedAt' => $modifiedAt,
            'holders' => $holders->reject(fn ($h) => in_array($h->user->id, $seen, true))->values(),
        ];
    }

    /**
     * 対象のフォルダ（祖先を含む）に $level 以上を持つロールを、直接か所属組織（祖先の組織を含む）で持つ人。
     * 並びは、段の高い順、Super Admin は最後、同じ段は名前順。
     *
     * @param  array<int, string>  $featurePermissions  どれか 1 つを持てばよい機能権限
     * @param  ?FolderPermissionType  $featureFrom  機能権限を確かめる段の下限。null なら全員に確かめる。ADMIN なら、管理の人にだけ確かめ、書き込みの人には確かめない
     * @return Collection<int, object{user: User, level: FolderPermissionType, via: string, super: bool}>
     */
    private function holders(Folder $folder, FolderPermissionType $level, array $featurePermissions, ?FolderPermissionType $featureFrom = null): Collection
    {
        // 祖先は Nestedset のリレーションから引く（ancestorsAndSelf() はモデルに宣言が無く、静的解析が追えない）
        $folderIds = $folder->ancestors->pluck('id')->push($folder->id)->unique()->values()->all();

        // role_id => その役割がこのフォルダで持つ最高の段
        $roleLevels = [];
        $permissions = RoleFolderPermission::query()
            ->join('folders', 'role_folder_permissions.folder_id', '=', 'folders.id')
            ->where('folders.tenant_id', $folder->tenant_id)
            ->whereIn('role_folder_permissions.folder_id', $folderIds)
            ->whereIn('role_folder_permissions.permission', FolderPermissionType::accessPermissionValues())
            ->get(['role_folder_permissions.role_id', 'role_folder_permissions.permission']);

        foreach ($permissions as $row) {
            if (! $row->permission->includes($level)) {
                continue;
            }

            $roleId = $row->role_id;
            if (! isset($roleLevels[$roleId]) || $row->permission->getOrder() > $roleLevels[$roleId]->getOrder()) {
                $roleLevels[$roleId] = $row->permission;
            }
        }

        if ($roleLevels === []) {
            return collect();
        }

        $users = $this->usersWithRoles(array_keys($roleLevels));

        // 一覧と母集団は同じデータ。機能権限は UserService で確かめてから並べる。
        // 返すコレクションは要素の型を決め打ちにせず、契約は @return の object 形で示す（既存の権限一覧と同じ形）
        $contacts = collect();
        foreach ($users as $user) {
            $granted = [];
            foreach ($user->roles as $role) {
                if (isset($roleLevels[$role->id])) {
                    $granted[] = (object) ['role' => $role, 'org' => null, 'level' => $roleLevels[$role->id]];
                }
            }
            foreach ($user->organizations as $org) {
                // 組織の祖先を含む役割。`getAllRoles()` の戻りは型が付いていないので、役割だけを受ける
                foreach ($org->getAllRoles() as $role) {
                    if (! $role instanceof Role || ! isset($roleLevels[$role->id])) {
                        continue;
                    }

                    $granted[] = (object) ['role' => $role, 'org' => $org, 'level' => $roleLevels[$role->id]];
                }
            }
            // 直接の付与を先にし、同じ段なら先に見つけたものを「付与の元」とする
            $top = collect($granted)->sortByDesc(fn ($g) => $g->level->getOrder())->first();

            $needsFeature = $featurePermissions !== [] && ($featureFrom === null || $top->level->includes($featureFrom));
            if ($needsFeature && ! $this->userService->hasPermission($user, $featurePermissions)) {
                continue;
            }

            $via = $top->org
                ? __('ledger.change_contacts.via_org', ['role' => $top->role->name, 'org' => $top->org->name])
                : $top->role->name;

            $contacts->push((object) [
                'user' => $user,
                'level' => $top->level,
                // 訳が引けなかったときは役割の名前を出す（`__()` は配列を返しうる）
                'via' => is_string($via) ? $via : $top->role->name,
                'super' => $user->roles->contains('name', Role::SUPER_ADMIN),
            ]);
        }

        // 個人を先に、役割（システム管理者）は最後。
        // 個人の中は管理を先、書き込みを後にし、同じ権限の中は名前の読み順。
        // 枠は「アクセスの変更を頼むときは、ここから聞いて」と案内するので、変更できる人を先頭に置く
        return $contacts
            ->sortBy([
                fn ($a, $b) => $a->super <=> $b->super,
                fn ($a, $b) => $b->level->getOrder() <=> $a->level->getOrder(),
                fn ($a, $b) => self::compareNames((string) $a->user->name, (string) $b->user->name),
            ])
            ->values();
    }

    /**
     * ロールのどれかを、直接持つ、所属組織が持つ、所属組織の祖先が持つ人。ロールと組織を読み込んで返す。
     * orWhereHas はリレーションの型を引けずに静的解析が落ちるため、条件ごとに ID を寄せてから引き直す。
     *
     * @param  array<int, int>  $roleIds
     * @return Collection<int, User>
     */
    private function usersWithRoles(array $roleIds): Collection
    {
        $hasRole = fn ($q) => $q->whereIn('roles.id', $roleIds);
        $userIds = User::query()->whereHas('roles', $hasRole)->pluck('id')
            ->merge(User::query()->whereHas('organizations.roles', $hasRole)->pluck('id'))
            ->merge(User::query()->whereHas('organizations.ancestors.roles', $hasRole)->pluck('id'))
            ->unique();

        return User::query()
            ->with(['roles', 'organizations.roles', 'organizations.ancestors.roles'])
            ->whereIn('id', $userIds)
            ->get();
    }

    /** 名前の読み順。日本語の照合順序が使えなければ、バイト順に落とす。 */
    public static function compareNames(string $a, string $b): int
    {
        static $collator = false;
        if ($collator === false) {
            $collator = class_exists(\Collator::class) ? (new \Collator('ja_JP')) : null;
        }

        return $collator ? (int) $collator->compare($a, $b) : strcmp($a, $b);
    }

    /**
     * 人の名前として出す語。システム管理者の役割の人で、名前が内部名（super_admin など）のままなら、日本語の役割名にする。
     * それ以外は名前をそのまま返す。
     */
    public static function displayName(User $user): string
    {
        $name = (string) $user->name;

        if (preg_match('/^[a-z][a-z0-9_]*$/', $name) === 1 && $user->roles->contains('name', Role::SUPER_ADMIN)) {
            $label = __('ledger.owner.role_system');

            return is_string($label) ? $label : $name;
        }

        return $name;
    }
}
