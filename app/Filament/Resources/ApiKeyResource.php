<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ApiKeyResource\Pages\ListApiKeys;
use App\Filament\Support\ApiKeyTable;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\ApiKeyService;
use Filament\Actions\BulkAction;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * 利用者をまたぐ API キーの一覧（#672）。探して、止める。発行は利用者の編集画面で行う。
 * 値はどこにも無い（発行の直後にだけ表示する）。
 */
class ApiKeyResource extends Resource
{
    protected static ?string $model = ApiKey::class;

    public static bool $shouldRegisterNavigation = false;

    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-key';

    public static function getModelLabel(): string
    {
        return __('admin.api_keys');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.api_keys');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('tokenable_type', User::class)->with(['owner', 'issuer']);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            // 止められるかの判定が、持ち主のロールを行ごとに読む
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['owner.roles', 'owner.organizations.roles', 'owner.organizations.ancestors.roles']))
            ->columns([
                TextColumn::make('owner.name')->label(__('admin.api_key_owner'))->searchable()
                    ->formatStateUsing(fn (ApiKey $record): string => $record->owner?->trashed()
                        ? __('admin.api_key_owner_deleted', ['name' => $record->owner->name])
                        : (string) $record->owner?->name)
                    ->url(fn (ApiKey $record): ?string => $record->owner && ! $record->owner->trashed() && UserResource::canEdit($record->owner)
                        ? UserResource::getUrl('edit', ['record' => $record->owner])
                        : null),
                ...ApiKeyTable::columns(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                Filter::make('near')->label(__('admin.api_key_filter_near', ['days' => ApiKey::NEAR_DAYS]))
                    ->query(fn (Builder $query) => $query->scopes('expiringSoon')),
                Filter::make('expired')->label(__('api_key.state.expired'))
                    ->query(fn (Builder $query) => $query->whereNull('stopped_at')->where('expires_at', '<', now())),
                Filter::make('unused')->label(__('admin.api_key_filter_unused', ['days' => ApiKey::UNUSED_DAYS]))
                    ->query(fn (Builder $query) => $query->scopes('unusedForLong')),
                SelectFilter::make('owner')->label(__('admin.api_key_filter_owner'))->relationship('owner', 'name')->searchable(),
            ])
            ->recordActions([ApiKeyTable::stopAction()])
            ->toolbarActions([
                BulkAction::make('stopSelected')
                    ->label(__('admin.api_key_stop_all'))
                    ->icon('heroicon-o-no-symbol')
                    ->color('danger')
                    ->visible(fn (): bool => auth()->user()?->can('stop', ApiKey::class) ?? false)
                    ->requiresConfirmation()
                    ->modalHeading(__('admin.api_key_stop_selected_title'))
                    ->modalDescription(__('admin.api_key_stop_note'))
                    ->modalSubmitActionLabel(__('admin.api_key_stop'))
                    ->schema([ApiKeyTable::reasonField()])
                    ->action(function (Collection $records, array $data): void {
                        $service = app(ApiKeyService::class);
                        $actor = ApiKeyTable::actor();
                        ApiKeyTable::notifyCount($records->filter(fn ($key) => $key instanceof ApiKey && $actor->can('stop', $key) && $service->stop($key, $actor, $data['reason']))->count());
                    })
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListApiKeys::route('/')];
    }
}
