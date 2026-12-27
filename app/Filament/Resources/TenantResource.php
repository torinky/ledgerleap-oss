<?php

namespace App\Filament\Resources;

use App\Filament\Resources\TenantResource\Pages;
use App\Models\Tenant;
use App\Rules\AvailableTenantId;
use App\Services\SuperAdminAppointmentService;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rules\Exists;

class TenantResource extends Resource
{
    protected static ?string $model = Tenant::class;

    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-building-office';

    public static bool $shouldRegisterNavigation = false;

    public static function getNavigationGroup(): ?string
    {
        return __('common.navigation_system_management');
    }

    public static function getNavigationLabel(): string
    {
        return __('tenant.tenant');
    }

    public static function getModelLabel(): string
    {
        return __('tenant.tenant');
    }

    public static function getPluralModelLabel(): string
    {
        return __('tenant.tenant');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Forms\Components\TextInput::make('name')
                    ->label(__('tenant.name'))
                    ->required(),
                Forms\Components\TextInput::make('id')
                    ->label(__('tenant.id'))
                    ->required()
                    ->unique(ignoreRecord: true)
                    ->rule(new AvailableTenantId, fn (string $operation): bool => $operation === 'create')
                    ->disabledOn('edit'),
                Forms\Components\Textarea::make('description')
                    ->label(__('common.description'))
                    ->columnSpanFull(),
                Forms\Components\TextInput::make('admin_email')
                    ->label(__('tenant.admin_email'))
                    ->email()
                    ->required()
                    ->exists('users', 'email', modifyRuleUsing: fn (Exists $rule): Exists => $rule->withoutTrashed())
                    ->helperText(fn (): ?string => app(SuperAdminAppointmentService::class)->canAppoint() ? null : __('tenant.admin_email_existing_only'))
                    ->rule(fn (): ValidationRule => app(SuperAdminAppointmentService::class)->tenantAdminRule())
                    ->visibleOn('create'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label(__('tenant.name'))
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('description')
                    ->label(__('common.description'))
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: false),
                Tables\Columns\TextColumn::make('id')
                    ->label(__('tenant.id'))
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->label(__('common.created_at'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->actions([
                EditAction::make(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTenants::route('/'),
            'create' => Pages\CreateTenant::route('/create'),
            'edit' => Pages\EditTenant::route('/{record}/edit'),
        ];
    }

    public static function canViewAny(): bool
    {
        return auth()->user()->can('viewAny', Tenant::class);
    }

    public static function canCreate(): bool
    {
        return auth()->user()->can('create', Tenant::class);
    }

    public static function canEdit($record): bool
    {
        return auth()->user()->can('update', $record);
    }

    public static function canDelete($record): bool
    {
        return auth()->user()->can('delete', $record);
    }

    public static function canDeleteAny(): bool
    {
        return auth()->user()->can('delete', Tenant::class);
    }
}
