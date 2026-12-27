<?php

namespace App\Services;

use App\Enums\FolderPermissionType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * ユーザーが実際にどの権限を、どの経路（直接割当／組織経由）で保持しているかを
 * 根拠つきで再構成する読み取り専用サービス。
 *
 * UserService / WritableFolderRepository / TenantAccessService は判定結果のみを返すため、
 * このサービスは同じ元データ（ロール、RoleFolderPermission、組織ツリー）を経路情報つきで
 * 独立に再計算する。キャッシュは経由せず常にライブ計算する。
 */
class EffectivePermissionService
{
    public function __construct(
        private readonly TenantAccessService $tenantAccessService,
    ) {}

    /**
     * @return array{
     *     roleSources: Collection<int, array{role: Role, sources: array}>,
     *     folderPermissions: Collection,
     *     functionalPermissions: Collection,
     *     accessibleTenants: Collection,
     * }
     */
    public function getEffectivePermissionView(User $user): array
    {
        $roleSources = $this->resolveRoleSources($user);

        return [
            'roleSources' => collect($roleSources)->values(),
            'folderPermissions' => $this->resolveFolderPermissions($roleSources),
            'functionalPermissions' => $this->resolveFunctionalPermissions($user, $roleSources),
            'accessibleTenants' => $this->tenantAccessService->getAccessibleTenants($user),
        ];
    }

    /**
     * ユーザーが実効的に持つロールを、経路（直接割当／組織経由、祖先組織含む）つきで洗い出す。
     *
     * @return array<int, array{role: Role, sources: array}>
     */
    private function resolveRoleSources(User $user): array
    {
        $sources = [];

        foreach ($user->roles as $role) {
            $this->addRoleSource($sources, $role, ['type' => 'direct']);
        }

        foreach ($user->organizations as $organization) {
            foreach ($organization->roles as $role) {
                $this->addRoleSource($sources, $role, [
                    'type' => 'organization',
                    'organization' => $organization,
                    'via_ancestor' => false,
                    'ancestor' => null,
                ]);
            }

            foreach ($organization->ancestors as $ancestor) {
                foreach ($ancestor->roles as $role) {
                    $this->addRoleSource($sources, $role, [
                        'type' => 'organization',
                        'organization' => $organization,
                        'via_ancestor' => true,
                        'ancestor' => $ancestor,
                    ]);
                }
            }
        }

        return $sources;
    }

    /**
     * @param  array<int, array{role: Role, sources: array}>  $sources
     */
    private function addRoleSource(array &$sources, Role $role, array $source): void
    {
        if (! isset($sources[$role->id])) {
            $sources[$role->id] = ['role' => $role, 'sources' => []];
        }

        $sources[$role->id]['sources'][] = $source;
    }

    /**
     * ロールごとの RoleFolderPermission を子孫フォルダへ展開し、フォルダ単位で実効レベル（最大値）へ集約する。
     * 集約後も、どのロール・どの経路・どの付与元フォルダが寄与したかを contributions に保持する。
     *
     * @param  array<int, array{role: Role, sources: array}>  $roleSources
     */
    private function resolveFolderPermissions(array $roleSources): Collection
    {
        $aggregated = [];

        foreach ($roleSources as $entry) {
            $role = $entry['role'];

            foreach ($role->folderPermissions()->get() as $grantingFolder) {
                $level = $grantingFolder->pivot->permission;

                if (! $level instanceof FolderPermissionType || ! $level->isAccessType()) {
                    continue;
                }

                foreach ($grantingFolder->descendantsAndSelf($grantingFolder->id) as $folder) {
                    $aggregated[$folder->id] ??= [
                        'folder' => $folder,
                        'level' => $level,
                        'contributions' => [],
                    ];

                    if ($level->getOrder() > $aggregated[$folder->id]['level']->getOrder()) {
                        $aggregated[$folder->id]['level'] = $level;
                    }

                    $aggregated[$folder->id]['contributions'][] = [
                        'role' => $role,
                        'level' => $level,
                        'granting_folder' => $grantingFolder,
                        'sources' => $entry['sources'],
                    ];
                }
            }
        }

        return collect($aggregated)->values();
    }

    /**
     * ユーザー直接付与とロール経由の機能権限（Spatie Permission）を経路つきで集約する。
     *
     * @param  array<int, array{role: Role, sources: array}>  $roleSources
     */
    private function resolveFunctionalPermissions(User $user, array $roleSources): Collection
    {
        $aggregated = [];

        foreach ($user->permissions as $permission) {
            $aggregated[$permission->id] ??= ['permission' => $permission, 'contributions' => []];
            $aggregated[$permission->id]['contributions'][] = ['type' => 'direct_to_user'];
        }

        foreach ($roleSources as $entry) {
            $role = $entry['role'];

            foreach ($role->permissions as $permission) {
                $aggregated[$permission->id] ??= ['permission' => $permission, 'contributions' => []];
                $aggregated[$permission->id]['contributions'][] = [
                    'type' => 'role',
                    'role' => $role,
                    'sources' => $entry['sources'],
                ];
            }
        }

        return collect($aggregated)->values();
    }
}
