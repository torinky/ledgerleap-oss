<?php

namespace App\Filament\Resources;

use App\Filament\Pages\ViewEffectivePermissions;
use App\Filament\Resources\UserResource\Pages;
use App\Filament\Resources\UserResource\RelationManagers;
use App\Filament\Traits\HasPermissionMetadata;
use App\Models\Role;
use App\Models\User;
use App\Services\PermissionGrantService;
use App\Services\SuperAdminAppointmentService;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;

/**
 * Filament resource for managing user accounts.
 *
 * Provides CRUD for users, role assignment, organization membership,
 * direct permission grants, and token management for API/MCP access.
 */
class UserResource extends Resource
{
    use HasPermissionMetadata;

    public static bool $shouldRegisterNavigation = false;

    public static function getNavigationGroup(): ?string
    {
        return __('common.navigation_system_management');
    }

    protected static ?string $recordTitleAttribute = 'name';

    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'email'];
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return [
            'Email' => $record->email,
        ];
    }

    protected static ?string $model = User::class;

    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-user';

    public static function getTitle($ownerRecord, string $pageClass): string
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

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Section::make(__('user.user_details')) // セクション追加
                    ->schema([
                        Forms\Components\TextInput::make('name')
                            ->label(__('user.name'))
                            ->required()
                            ->maxLength(255),
                        Forms\Components\TextInput::make('email')
                            ->label(__('user.email'))
                            ->email()
                            ->required()
                            ->unique(ignoreRecord: true) // ユニーク制約を追加 (編集時も考慮)
                            ->maxLength(255),
                        Forms\Components\DateTimePicker::make('email_verified_at')
                            ->label(__('user.email_verified_at')),
                    ])->columns(2), // 2カラムレイアウト

                Section::make(__('user.password_settings')) // セクション追加
                    ->schema([
                        Forms\Components\TextInput::make('password')
                            ->label(__('user.password'))
                            ->password()
                            ->required(fn (string $context): bool => $context === 'create')
                            ->minLength(8)
                            ->same('passwordConfirmation')
                            ->dehydrated(fn ($state) => filled($state))
                            ->dehydrateStateUsing(fn ($state) => Hash::make($state)),
                        Forms\Components\TextInput::make('passwordConfirmation')
                            ->label(__('user.password_confirmation'))
                            ->password()
                            ->required(fn (string $context): bool => $context === 'create')
                            ->minLength(8)
                            ->dehydrated(false),
                    ])->columns(2), // 2カラムレイアウト

                Section::make(__('user.roles_and_permissions')) // セクション追加
                    ->schema([
                        Forms\Components\Select::make('roles')
                            ->label(__('role.roles')) // ラベルを翻訳キーに
                            ->multiple()
                            ->relationship('roles', 'name')
                            ->preload() // preload を追加
                            ->getOptionLabelFromRecordUsing(fn ($record) => $record->name.' ('.$record->guard_name.')') // ラベル表示調整
                            // ActivityLog記録のため assignRole()/removeRole() 経由で保存する。
                            // relationship()の自動 saveRelationships() を無効化し、
                            // CreateUser/EditUser の afterCreate/afterSave で明示的に同期する。
                            // (dehydrated(false)だけではFilamentの自動リレーション保存は止まらない)
                            ->saveRelationshipsUsing(null)
                            ->rule(fn (?User $record): ValidationRule => app(SuperAdminAppointmentService::class)->roleSelectionRule($record)),

                        // --- ここから Direct Permissions Select を追加 ---
                        Forms\Components\Select::make('permissions')
                            ->label(__('permission.direct_permissions')) // ラベルを設定
                            ->multiple()
                            ->relationship('permissions', 'name') // リレーションシップ名を指定
                            ->rule(fn (?User $record): Closure => app(PermissionGrantService::class)->permissionSelectionRule($record))
                            ->helperText(__('permission.direct_permissions_help')) // ヘルパーテキストを追加
                            ->preload()
                            // --- グループ化と翻訳のためのカスタマイズ ---
                            ->options(fn () => self::getPermissionOptions()),
                        // --- ここまで Direct Permissions Select ---
                    ])->columns(1), // 1カラムレイアウト (Selectを縦に並べる)
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label(__('user.name'))
                    ->searchable(),
                Tables\Columns\TextColumn::make('email')
                    ->label(__('user.email'))
                    ->searchable(),
                // 組織名でのグローバル検索を有効にするための非表示カラム
                Tables\Columns\TextColumn::make('organizations.name')
                    ->label(__('organization.name')) // ラベルは必須だが表示はされない
                    ->searchable()
                    ->hidden(),
                Tables\Columns\TextColumn::make('email_verified_at')
                    ->label(__('user.email_verified_at'))
                    ->dateTime()
                    ->sortable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->label(__('common.created_at'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('updated_at')
                    ->label(__('common.updated_at'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('deleted_at')
                    ->label(__('common.deleted_at'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('ad_last_synced_at')
                    ->label(__('common.ad_last_synced_at'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('ignore_ad_org_sync_until')
                    ->label(__('user.ignore_ad_org_sync_until'))
                    ->date()
                    ->sortable()
                    ->color(fn ($state) => $state && Carbon::parse($state)->isPast() ? 'danger' : 'success')
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('manual_sync_reason')
                    ->label(__('user.manual_sync_reason'))
                    ->limit(30)
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\ViewColumn::make('combined_roles_permissions')
                    ->label(__('role.combined_roles_and_permissions')) // ラベルを翻訳キーに変更
                    ->view('filament.tables.columns.user-combined-roles-permissions'),
                Tables\Columns\TextColumn::make('primary_organization')
                    ->label(__('organization.primary'))
                    ->badge()
                    ->getStateUsing(function ($record) {
                        $primaryOrganization = $record->PrimaryOrganization();
                        if ($primaryOrganization) {
                            // .name を .full_name に変更してフルパスを取得
                            return $primaryOrganization->full_name;
                        }

                        // 主所属がない場合のテキスト
                        return __('organization.no_primary');
                    })
                    ->color(fn ($state) => $state === __('organization.no_primary') ? 'gray' : 'primary'),

                Tables\Columns\TextColumn::make('organizations')
                    ->label(__('organization.section_title'))
                    ->badge()
                    // ->organizations->pluck('full_name') で全所属組織のフルパスを取得
                    ->getStateUsing(fn ($record) => $record->organizations->pluck('full_name'))
                    ->color('info')
                    ->separator(' ') // バッジ間の区切り文字
                    ->wrap(), // 折り返しを有効に
            ])
            ->filters([
                Tables\Filters\TrashedFilter::make(),
                Tables\Filters\Filter::make('manual_sync_status')
                    ->form([
                        Forms\Components\Select::make('status')
                            ->label(__('user.manual_sync_status_label'))
                            ->options([
                                'active' => __('user.manual_sync_status.active'),
                                'expired' => __('user.manual_sync_status.expired'),
                                'none' => __('user.manual_sync_status.none'),
                            ]),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                $data['status'] === 'active',
                                fn (Builder $query) => $query->where('ignore_ad_org_sync_until', '>', now())
                            )
                            ->when(
                                $data['status'] === 'expired',
                                fn (Builder $query) => $query->where('ignore_ad_org_sync_until', '<=', now())
                            )
                            ->when(
                                $data['status'] === 'none',
                                fn (Builder $query) => $query->whereNull('ignore_ad_org_sync_until')
                            );
                    }),
            ])
            ->actions([
                Action::make('viewEffectivePermissions')
                    ->label(__('permission.effective.view_action'))
                    ->icon('heroicon-o-shield-check')
                    ->color('gray')
                    ->visible(fn (User $record): bool => Gate::allows('viewEffectivePermissions', $record))
                    ->url(fn (User $record): string => ViewEffectivePermissions::getUrl(['user' => $record->id])),
                EditAction::make(),
                DeleteAction::make(),
                ForceDeleteAction::make(),
                RestoreAction::make(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()->authorizeIndividualRecords('delete'),
                    ForceDeleteBulkAction::make()->authorizeIndividualRecords('forceDelete'),
                    RestoreBulkAction::make()->authorizeIndividualRecords('restore'),
                ]),

                // Bulk action: extend manual AD sync protection
                BulkAction::make('extendManualSync')
                    ->label(__('user.manual_sync_extend'))
                    ->form([
                        Forms\Components\Textarea::make('manual_sync_reason')
                            ->label(__('user.manual_sync_reason'))
                            ->rows(3)
                            ->placeholder(__('user.manual_sync_reason_placeholder')),
                    ])
                    ->authorizeIndividualRecords('update')
                    ->action(function ($records, $data) {
                        if ($records->isEmpty()) {
                            return;
                        }

                        $days = config('ldap_sync.manual_sync_extension_days', 90);
                        $until = now()->addDays($days);

                        $records->each(function ($record) use ($until, $data) {
                            $record->update([
                                'ignore_ad_org_sync_until' => $until,
                                'manual_sync_reason' => $data['manual_sync_reason'] ?? null,
                            ]);
                        });

                        Notification::make()->title(__('user.manual_sync_extended'))->success()->send();
                    }),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\OrganizationRelationManager::class,
            RelationManagers\TokensRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUsers::route('/'),
            'create' => Pages\CreateUser::route('/create'),
            'edit' => Pages\EditUser::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ])
            ->with(['roles', 'permissions', 'organizations.roles', 'organizations.permissions']);
    }

    public static function canViewAny(): bool
    {
        return auth()->user()->can('viewAny', User::class);
    }

    public static function canCreate(): bool
    {
        return auth()->user()->can('create', User::class);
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
        return auth()->user()->can('delete', User::class);
    }
}
