<?php

namespace App\Filament\Resources\OrganizationResource\Pages;

use App\Filament\Resources\OrganizationResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditOrganization extends EditRecord
{
    protected static string $resource = OrganizationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make(),
        ];
    }

    /**
     * @var array<int, int|string>|null
     */
    protected ?array $selectedRoleIds = null;

    /**
     * roles フィールドの選択値をここで捕捉する。
     * EditRecord::save() は getState() の後段で loadStateFromRelationships() を呼ぶため、
     * afterSave() 時点では $this->data['roles'] が保存前のDB状態に巻き戻ってしまう。
     * beforeSave() (その巻き戻しより前) で値を退避しておく。
     */
    protected function beforeSave(): void
    {
        $this->selectedRoleIds = $this->data['roles'] ?? [];
    }

    protected function afterSave(): void
    {
        $this->record->syncRolesWithLogging($this->selectedRoleIds ?? []);
    }
}
