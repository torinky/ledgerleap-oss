<?php

namespace App\Services\Bi;

use App\Enums\FolderPermissionType;
use App\Models\Folder;
use App\Models\Organization;
use App\Models\RoleFolderPermission;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * IMP-06c 手順 6: 利用者ごとに、現在のテナントで読めるフォルダ ID の一覧を組み立てる。
 *
 * 転送先の文書単位セキュリティは、台帳レコードの folder_id をこの対応表で引いて絞る
 * （設計書 §5.3）。閲覧の可否をレコードへ焼かないため、権限が変わっても送り直すのは
 * この対応表だけで済む。
 *
 * 結果はアプリの閲覧判定（LedgerDefinePolicy::ledgerView）と同じ規則で導く。
 * view_ledgers の権限を持ち、かつフォルダの READ を持つ利用者だけを載せる。
 * - フォルダの READ は WritableFolderRepository と同じく配下のフォルダへ及ぶ。
 * - ロールは直接の付与と、所属組織とその祖先の組織から継ぐもの（UserService::getAllUniqueRolesForUser）。
 * - view_ledgers は直接の付与、所属組織とその祖先の組織への直接の付与、上のロールが持つもの
 *   （UserService::getAllUniquePermissionsForUser）。
 *
 * キャッシュは通さない。WritableFolderRepository の 60 秒、TenantAccessService の
 * 24 時間を通すと、権限の変更が次回の取得に届かない（ADR 3「結果」、#440 完了条件）。
 * 計算は 1 回の呼び出しにつき固定本数のクエリで済ませ、利用者の数に比例させない。
 *
 * 対応表の 1 件を利用者にすることは 2026-09-25 のユーザー判断による（設計書 §5.3、§8.8）。
 */
class ReadableFolderMapService
{
    public const VIEW_PERMISSION = 'view_ledgers';

    /**
     * @return array{data: array<int, array{user_id: int, name: string, email: string, readable_folder_ids: array<int, int>}>, meta: array<string, mixed>}
     */
    public function build(): array
    {
        if (! tenancy()->initialized) {
            throw new LogicException('ReadableFolderMapService はテナントの初期化後に呼んでください。');
        }

        $tenantId = (string) tenant()->getTenantKey();

        // 生きているフォルダの入れ子の範囲。配下の展開に使う。
        $folders = Folder::query()->get(['id', '_lft', '_rgt']);

        $permissionRows = RoleFolderPermission::query()
            ->join('folders', 'role_folder_permissions.folder_id', '=', 'folders.id')
            ->where('folders.tenant_id', $tenantId)
            ->whereNull('folders.deleted_at')
            ->get(['role_folder_permissions.role_id', 'role_folder_permissions.folder_id', 'role_folder_permissions.permission']);

        $roleFolderIds = $this->readableFoldersByRole($permissionRows, $folders);
        $userRoleIds = tenancy()->central(fn () => $this->holdersByUser('model_has_roles', 'role_id', array_keys($roleFolderIds)));
        $viewers = tenancy()->central(fn () => $this->usersWithPermission(self::VIEW_PERMISSION));
        $userRoleIds = array_intersect_key($userRoleIds, array_flip($viewers));

        $users = tenancy()->central(fn () => User::query()
            ->whereIn('id', array_keys($userRoleIds))
            ->orderBy('id')
            ->get(['id', 'name', 'email']));

        $data = $users->map(function (User $user) use ($userRoleIds, $roleFolderIds) {
            $folderIds = collect($userRoleIds[$user->id] ?? [])
                ->flatMap(fn (int $roleId) => $roleFolderIds[$roleId] ?? [])
                ->unique()
                ->sort()
                ->values()
                ->all();

            return [
                'user_id' => (int) $user->id,
                'name' => (string) $user->name,
                'email' => (string) $user->email,
                'readable_folder_ids' => $folderIds,
            ];
        })->filter(fn (array $row) => $row['readable_folder_ids'] !== [])->values()->all();

        $permissionsUpdatedAt = RoleFolderPermission::query()
            ->join('folders', 'role_folder_permissions.folder_id', '=', 'folders.id')
            ->where('folders.tenant_id', $tenantId)
            ->max('role_folder_permissions.updated_at');

        return [
            'data' => $data,
            'meta' => [
                'tenant_id' => $tenantId,
                'count' => count($data),
                'generated_at' => now()->toIso8601String(),
                // 権限の行の最終更新。行の削除とメンバーの変更はここに現れないため、
                // 作り直しの要否は mapping_hash の変化で判断する。
                'permissions_updated_at' => $permissionsUpdatedAt ? Carbon::parse($permissionsUpdatedAt)->toIso8601String() : null,
                'mapping_hash' => hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE)),
            ],
        ];
    }

    /**
     * READ を含む権限を、配下のフォルダまで広げてロールごとに束ねる。
     *
     * @param  Collection<int, RoleFolderPermission>  $permissionRows
     * @param  Collection<int, Folder>  $folders
     * @return array<int, array<int, int>>
     */
    private function readableFoldersByRole(Collection $permissionRows, Collection $folders): array
    {
        $byId = $folders->keyBy('id');
        $result = [];

        foreach ($permissionRows as $row) {
            if (! $row->permission instanceof FolderPermissionType || ! $row->permission->includes(FolderPermissionType::READ)) {
                continue;
            }
            $root = $byId->get($row->folder_id);
            if (! $root) {
                continue;
            }
            $descendants = $folders
                ->filter(fn (Folder $f) => $f->_lft >= $root->_lft && $f->_rgt <= $root->_rgt)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $result[(int) $row->role_id] = array_values(array_unique(array_merge($result[(int) $row->role_id] ?? [], $descendants)));
        }

        return $result;
    }

    /**
     * 権限を持つ利用者の ID。直接の付与、組織（配下の組織のメンバーへ及ぶ）への付与、
     * 権限を持つロール（直接と組織経由）のいずれか。中央の文脈で呼ぶ。
     *
     * @return array<int, int>
     */
    private function usersWithPermission(string $name): array
    {
        $permissionId = DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->value('id');
        if ($permissionId === null) {
            return [];
        }

        $roleIds = DB::table('role_has_permissions')->where('permission_id', $permissionId)->pluck('role_id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_unique(array_merge(
            array_keys($this->holdersByUser('model_has_permissions', 'permission_id', [(int) $permissionId])),
            array_keys($this->holdersByUser('model_has_roles', 'role_id', $roleIds)),
        )));
    }

    /**
     * model_has_roles か model_has_permissions の割り当てを、利用者ごとに展開する。
     *
     * 利用者への直接の割り当てに加え、組織への割り当てはその組織と配下の組織のメンバーへ及ぶ
     * （Organization::getAllRoles() と getAllPermissions() が祖先の割り当てを合わせるのと同じ向き）。
     * 中央の文脈で呼ぶ。
     *
     * @param  array<int, int>  $ids  role_id か permission_id
     * @return array<int, array<int, int>> user_id => 与えた ID のうち持っているもの
     */
    private function holdersByUser(string $table, string $key, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $byUser = [];

        $direct = DB::table($table)
            ->whereIn($key, $ids)
            ->where('model_type', (new User)->getMorphClass())
            ->get(['model_id', $key]);
        foreach ($direct as $row) {
            $byUser[(int) $row->model_id][] = (int) $row->{$key};
        }

        $orgRows = DB::table($table)
            ->whereIn($key, $ids)
            ->where('model_type', (new Organization)->getMorphClass())
            ->get(['model_id', $key]);

        if ($orgRows->isNotEmpty()) {
            $orgs = Organization::query()->get(['id', '_lft', '_rgt'])->keyBy('id');

            // 割り当てを持つ組織 → その割り当てが及ぶ組織（自身と配下）
            $byOrg = [];
            foreach ($orgRows as $row) {
                $holder = $orgs->get((int) $row->model_id);
                if (! $holder) {
                    continue;
                }
                foreach ($orgs as $org) {
                    if ($org->_lft >= $holder->_lft && $org->_rgt <= $holder->_rgt) {
                        $byOrg[(int) $org->id][] = (int) $row->{$key};
                    }
                }
            }

            $members = DB::table('user_organizations')
                ->whereIn('organization_id', array_keys($byOrg))
                ->get(['user_id', 'organization_id']);
            foreach ($members as $member) {
                foreach ($byOrg[(int) $member->organization_id] ?? [] as $id) {
                    $byUser[(int) $member->user_id][] = $id;
                }
            }
        }

        return array_map(fn (array $held) => array_values(array_unique($held)), $byUser);
    }
}
