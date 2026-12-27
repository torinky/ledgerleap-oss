<?php

namespace App\Filament\Resources\RoleResource\RelationManagers;

use App\Models\Role;
use App\Models\User;
use App\Services\SuperAdminAppointmentService;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class UserRelationManager extends RelationManager
{
    protected static string $relationship = 'users';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('user.user');
    }

    public static function getModelLabel(): string
    {
        return __('user.user');
    }

    public static function getPluralLabel(): string
    {
        return __('user.user');
    }

    private static function canAssignOwnerRole(RelationManager $livewire): bool
    {
        $role = $livewire->getOwnerRecord();

        return $role instanceof Role && app(SuperAdminAppointmentService::class)->canAssign($role);
    }

    private static function canUnassignOwnerRole(RelationManager $livewire): bool
    {
        $role = $livewire->getOwnerRecord();

        return $role instanceof Role && app(SuperAdminAppointmentService::class)->canUnassign($role);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Forms\Components\TextInput::make('name')
                    ->label(__('user.name'))
                    ->required()
                    ->maxLength(255),
                Forms\Components\TextInput::make('email')
                    ->label(__('user.email'))
                    ->email()
                    ->required()
                    ->maxLength(255),
                // is_primary トグルはロールとの関連性では不要なため削除
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label(__('user.name')),
                Tables\Columns\TextColumn::make('email')
                    ->label(__('user.email')),
                Tables\Columns\TextColumn::make('organizations') // カラム名をリレーション名に変更
                    ->label(__('organization.title'))
                    ->badge() // 配列の各要素をバッジとして表示
                    ->getStateUsing(function ($record) {
                        // $record は User モデルのインスタンス
                        // ユーザーが所属する各組織の full_name アクセサを呼び出して取得
                        return $record->organizations->pluck('full_name');
                    }),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                // ActivityLog記録のため、標準AttachActionではなく assignRole() を呼ぶカスタムActionを使用する
                Action::make('attach')
                    ->label(__('common.attach_relation'))
                    ->icon('heroicon-o-paper-clip')
                    ->visible(fn (RelationManager $livewire): bool => self::canAssignOwnerRole($livewire))
                    ->form([
                        Forms\Components\Select::make('user_ids')
                            ->label(__('user.user'))
                            ->multiple()
                            ->searchable()
                            ->options(function (RelationManager $livewire): array {
                                $attachedIds = $livewire->getOwnerRecord()->users()->pluck('users.id')->toArray();

                                return User::query()->whereNotIn('id', $attachedIds)->pluck('name', 'id')->all();
                            })
                            ->required(),
                    ])
                    ->action(function (array $data, RelationManager $livewire): void {
                        $role = $livewire->getOwnerRecord();
                        User::query()->whereIn('id', $data['user_ids'])->get()->each(
                            fn (User $user) => $user->assignRole($role)
                        );
                    }),
            ])
            ->actions([
                EditAction::make(),
                Action::make('detach')
                    ->visible(fn (RelationManager $livewire): bool => self::canUnassignOwnerRole($livewire))
                    ->label(__('common.detach'))
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(function (User $record, RelationManager $livewire): void {
                        $record->removeRole($livewire->getOwnerRecord());
                    }),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    BulkAction::make('detach')
                        ->visible(fn (RelationManager $livewire): bool => self::canUnassignOwnerRole($livewire))
                        ->label(__('common.detach'))
                        ->icon('heroicon-o-x-mark')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->action(function (Collection $records, RelationManager $livewire): void {
                            $role = $livewire->getOwnerRecord();
                            $records->each(fn (User $user) => $user->removeRole($role));
                        }),
                ]),
            ]);
    }

    protected function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('organizations.ancestors');
    }
}
