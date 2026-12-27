<?php

namespace App\Traits;

use App\Models\Role;
use Illuminate\Support\Str;

/**
 * ロールの付け外し(model_has_rolesピボットへのattach/detach)をActivityLogへ記録するための共通処理。
 * User/Organizationのassign Role()/removeRole()オーバーライドから利用する。
 */
trait LogsRoleAssignmentActivity
{
    /**
     * Filamentのrelationshipフィールド(roles)保存用。
     *
     * Spatieの syncRoles() は config('permission.events_enabled') が false の場合、
     * 内部で $this->removeRole() を経由せず生の detach() を呼ぶためログが漏れる。
     * そのため差分を自前で計算し、必ず assignRole()/removeRole() オーバーライド経由でログする。
     */
    public function syncRolesWithLogging(array $roleIds): void
    {
        $roleIds = array_values(array_unique(array_filter(
            $roleIds,
            fn ($id) => $id !== null && $id !== ''
        )));
        $currentRoleIds = $this->roles()->pluck('roles.id')->all();

        $toAdd = array_diff($roleIds, $currentRoleIds);
        $toRemove = array_diff($currentRoleIds, $roleIds);

        if (! empty($toAdd)) {
            $this->assignRole(array_values($toAdd));
        }

        if (! empty($toRemove)) {
            $this->removeRole(array_values($toRemove));
        }
    }

    protected function logRolesAttached(array $roleIds): void
    {
        $this->logRoleAssignmentActivity('attached', $roleIds);
    }

    protected function logRolesDetached(array $roleIds): void
    {
        $this->logRoleAssignmentActivity('detached', $roleIds);
    }

    private function logRoleAssignmentActivity(string $event, array $roleIds): void
    {
        if (empty($roleIds)) {
            return;
        }

        $subject = $this;
        $subjectType = static::class;

        // 主体（User/Organization）側にログを記録（操作者も記録）
        activity($this->getActivitylogOptions()->logName)
            ->performedOn($subject)
            ->causedBy(auth()->user())
            ->event($event)
            ->withProperties([
                'relation_name' => 'roles',
                'related_model_type' => Role::class,
                'related_model_ids' => array_values($roleIds),
            ])
            ->log($event);

        // ロール側からも見えるように、影響を受けた各Roleにもログを記録
        $relationName = Str::plural(Str::snake(class_basename($subjectType)));
        Role::whereIn('id', $roleIds)->each(function (Role $role) use ($event, $subject, $relationName): void {
            activity($role->getActivitylogOptions()->logName)
                ->performedOn($role)
                ->causedBy(auth()->user())
                ->event($event)
                ->withProperties([
                    'relation_name' => $relationName,
                    'related_model_type' => static::class,
                    'related_model_ids' => [$subject->id],
                ])
                ->log($event);
        });
    }
}
