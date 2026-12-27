<?php

namespace App\Filament\Resources\OrganizationResource\Pages;

use App\Filament\Resources\OrganizationResource;
use Filament\Resources\Pages\CreateRecord;

// use CubeAgency\FilamentTreeView\Resources\Pages\CreateTreeViewRecord;

// class CreateOrganization extends CreateTreeViewRecord
class CreateOrganization extends CreateRecord
{
    protected static string $resource = OrganizationResource::class;

    /**
     * roles フィールドは dehydrated(false) のため Filament の自動 sync() は走らない。
     * ActivityLog記録のため Organization::assignRole()/removeRole() を経由する syncRoles() で明示的に保存する。
     */
    protected function afterCreate(): void
    {
        $this->record->syncRolesWithLogging($this->data['roles'] ?? []);
    }
}
