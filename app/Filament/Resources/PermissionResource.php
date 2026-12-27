<?php

namespace App\Filament\Resources;

use App\Filament\Resources\PermissionResource\Pages;
use App\Models\Permission;
use App\Services\PermissionGrantService;
use Closure;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Validation\ValidationRule;

class PermissionResource extends Resource
{
    protected static ?string $model = Permission::class;

    public static bool $shouldRegisterNavigation = false;

    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-rectangle-stack';

    public static function getLabel(): string
    {
        return __('permission.permissions');
    }

    public static function getModelLabel(): string
    {
        return __('permission.permissions');
    }

    public static function getPluralLabel(): string
    {
        return __('permission.permissions');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('common.navigation_system_management');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-spatie-roles-permissions.sort.permission_navigation', 2);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Section::make()
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('name')
                                ->label(__('permission.title'))
                                ->required()
                                ->maxLength(255)
                                ->unique(ignoreRecord: true)
                                ->rule(fn (?Permission $record): Closure => app(PermissionGrantService::class)->permissionNameRule($record)),
                            Select::make('guard_name')
                                ->label(__('role.guard_name'))
                                ->options(config('filament-spatie-roles-permissions.guard_names'))
                                ->default(config('filament-spatie-roles-permissions.default_guard_name'))
                                ->visible(fn () => config('filament-spatie-roles-permissions.should_show_guard', true))
                                ->required(),
                            Select::make('roles')
                                ->multiple()
                                ->label(__('role.name'))
                                ->relationship('roles', 'name')
                                ->rule(fn (?Permission $record): ValidationRule => app(PermissionGrantService::class)->roleSelectionRule($record))
                                ->preload(config('filament-spatie-roles-permissions.preload_roles', true)),
                        ]),

                        TextInput::make('description') // descriptionフィールドを追加
                            ->label(__('permission.description')) // ラベルを設定
                            ->nullable() // nullableにする場合
                            ->placeholder(__('permission.description_placeholder')), // プレースホルダーを設定
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('guard_name')
                    ->label(__('role.guard_name'))
                    ->badge(),

                TextColumn::make('name')
                    ->label(__('permission.title'))
                    ->formatStateUsing(function ($record) {
                        return __('permission.name.'.$record->name);
                    })
                    ->searchable(),

                TextColumn::make('description')
                    ->label(__('permission.description'))
                    ->sortable()
                    ->searchable(),
            ])
            ->filters([
                //
            ])
            ->actions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()->authorizeIndividualRecords('delete'),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPermissions::route('/'),
            'create' => Pages\CreatePermission::route('/create'),
            'edit' => Pages\EditPermission::route('/{record}/edit'),
        ];
    }

    public static function canViewAny(): bool
    {

        return auth()->user()->can('view_permissions', Permission::class);
    }

    public static function canCreate(): bool
    {
        return auth()->user()->can('create_permissions', Permission::class);
    }

    public static function canEdit($record): bool
    {
        return auth()->user()->can('update_permissions', $record);
    }

    public static function canDelete($record): bool
    {
        return auth()->user()->can('delete_permissions', $record);
    }
}
