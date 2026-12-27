<?php

namespace App\Filament\Support;

use App\Models\ApiKey;
use App\Models\User;
use App\Services\ApiKeyService;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;

/**
 * API キーの列と停止の操作（#672）。利用者の編集画面の中の一覧と、利用者をまたぐ一覧が使う。
 */
class ApiKeyTable
{
    /** @return list<TextColumn> */
    public static function columns(): array
    {
        return [
            TextColumn::make('name')->label(__('api_key.column.name'))->wrap()->searchable(),
            TextColumn::make('ability')->label(__('api_key.column.ability'))->badge()->color('gray')
                ->state(fn (ApiKey $record): string => $record->abilityLabel()),
            TextColumn::make('created_at')->label(__('api_key.column.issued_on'))->date('Y-m-d')->sortable(),
            TextColumn::make('expires_at')->label(__('api_key.column.expires_on'))->date('Y-m-d')->sortable()
                ->placeholder(__('api_key.no_expiry')),
            TextColumn::make('last_used_at')->label(__('api_key.column.last_used'))->date('Y-m-d')->sortable()
                ->placeholder(__('api_key.unused')),
            TextColumn::make('state')->label(__('admin.api_key_state'))->badge()
                ->state(fn (ApiKey $record): string => $record->stateLabel() ?? __('api_key.state.active'))
                ->color(fn (ApiKey $record): string => $record->state() === 'near' ? 'warning' : 'gray')
                ->tooltip(fn (ApiKey $record): ?string => $record->stop_reason),
            TextColumn::make('issuer')->label(__('admin.api_key_issuer'))
                ->state(fn (ApiKey $record): string => match (true) {
                    $record->issued_by === null => __('admin.api_key_issuer_unknown'),
                    $record->issued_by === (int) $record->tokenable_id => __('admin.api_key_issuer_self'),
                    default => $record->issuer->name ?? __('admin.api_key_issuer_unknown'),
                }),
        ];
    }

    /** 行の「止める」。確認と理由つき。削除はしない。 */
    public static function stopAction(): Action
    {
        return Action::make('stop')
            ->label(__('admin.api_key_stop'))
            ->icon('heroicon-o-no-symbol')
            ->color('danger')
            ->authorize('stop')
            ->visible(fn (ApiKey $record): bool => ! $record->isInactive())
            ->requiresConfirmation()
            ->modalHeading(fn (ApiKey $record): string => __('admin.api_key_stop_title', ['name' => $record->name]))
            ->modalDescription(__('admin.api_key_stop_note'))
            ->modalSubmitActionLabel(__('admin.api_key_stop'))
            ->schema([self::reasonField()])
            ->action(function (ApiKey $record, array $data): void {
                if (app(ApiKeyService::class)->stop($record, self::actor(), $data['reason'])) {
                    Notification::make()->title(__('admin.api_key_stopped'))->success()->send();
                }
            });
    }

    public static function reasonField(): Textarea
    {
        return Textarea::make('reason')->label(__('admin.api_key_stop_reason'))->required()->maxLength(500)->rows(2);
    }

    public static function notifyCount(int $count): void
    {
        Notification::make()->title(__('admin.api_key_stopped_count', ['count' => $count]))->success()->send();
    }

    public static function actor(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
