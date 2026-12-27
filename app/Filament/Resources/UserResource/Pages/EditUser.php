<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Pages\ViewEffectivePermissions;
use App\Filament\Resources\UserResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Gate;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('viewEffectivePermissions')
                ->label(__('permission.effective.view_action'))
                ->icon('heroicon-o-shield-check')
                ->color('gray')
                ->visible(fn (): bool => Gate::allows('viewEffectivePermissions', $this->record))
                ->url(fn (): string => ViewEffectivePermissions::getUrl(['user' => $this->record->id])),
            Actions\DeleteAction::make(),
            Actions\ForceDeleteAction::make(),
            Actions\RestoreAction::make(),
        ];
    }

    /**
     * roles フィールドは dehydrated(false) のため Filament の自動 sync() は走らない。
     * ActivityLog記録のため User::assignRole()/removeRole() を経由する syncRoles() で明示的に保存する。
     */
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
