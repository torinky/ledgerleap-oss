<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use Filament\Resources\Pages\CreateRecord;

class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    /**
     * roles フィールドは dehydrated(false) のため Filament の自動 sync() は走らない。
     * ActivityLog記録のため User::assignRole()/removeRole() を経由する syncRoles() で明示的に保存する。
     */
    protected function afterCreate(): void
    {
        $this->record->syncRolesWithLogging($this->data['roles'] ?? []);
    }
}
