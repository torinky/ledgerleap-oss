<?php

namespace App\Traits;

use App\Models\Organization;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

trait LogsOrganizationMembershipActivity
{
    public function assignOrganization($organization, array $attributes = []): static
    {
        $orgId = $organization instanceof Model ? $organization->id : $organization;
        $orgId = (int) $orgId;

        $isPrimary = filter_var($attributes['is_primary'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($isPrimary) {
            DB::table('user_organizations')
                ->where('user_id', $this->id)
                ->where('organization_id', '!=', $orgId)
                ->update(['is_primary' => false]);
        }

        if ($this->organizations()->where('organization_id', $orgId)->exists()) {
            if ($isPrimary) {
                DB::table('user_organizations')
                    ->where('user_id', $this->id)
                    ->where('organization_id', $orgId)
                    ->update(['is_primary' => true]);
            }

            return $this;
        }

        $this->organizations()->attach($organization, $attributes);
        $this->unsetRelation('organizations');

        $this->logOrganizationsAttached([$orgId]);

        // pivot のみの変更のため UserPermissionsObserver::updated は発火しない。
        // hasPermission() が組織由来の権限を実効化した（#356）今、メンバーシップ変更を即時反映させる。
        app(WritableFolderRepository::class)->clearAllCache($this);
        app(UserService::class)->clearUserPermissionsCache($this);
        app(TenantAccessService::class)->clearUserCache($this);

        return $this;
    }

    public function removeOrganization($organization): static
    {
        $orgId = $organization instanceof Model ? $organization->id : $organization;

        $this->organizations()->detach($organization);
        $this->unsetRelation('organizations');

        $this->logOrganizationsDetached([(int) $orgId]);

        // pivot のみの変更のため UserPermissionsObserver::updated は発火しない。
        // hasPermission() が組織由来の権限を実効化した（#356）今、メンバーシップ変更を即時反映させる。
        app(WritableFolderRepository::class)->clearAllCache($this);
        app(UserService::class)->clearUserPermissionsCache($this);
        app(TenantAccessService::class)->clearUserCache($this);

        return $this;
    }

    protected function logOrganizationsAttached(array $orgIds): void
    {
        $this->logOrganizationMembership('attached', $orgIds);
    }

    protected function logOrganizationsDetached(array $orgIds): void
    {
        $this->logOrganizationMembership('detached', $orgIds);
    }

    private function logOrganizationMembership(string $event, array $orgIds): void
    {
        if (empty($orgIds)) {
            return;
        }

        activity($this->getActivitylogOptions()->logName)
            ->performedOn($this)
            ->causedBy(auth()->user())
            ->event($event)
            ->withProperties([
                'relation_name' => 'organizations',
                'related_model_type' => Organization::class,
                'related_model_ids' => array_values($orgIds),
            ])
            ->log($event);

        Organization::whereIn('id', $orgIds)->each(function (Organization $org) use ($event): void {
            activity($org->getActivitylogOptions()->logName)
                ->performedOn($org)
                ->causedBy(auth()->user())
                ->event($event)
                ->withProperties([
                    'relation_name' => 'users',
                    'related_model_type' => User::class,
                    'related_model_ids' => [$this->id],
                ])
                ->log($event);
        });
    }
}
