<?php

namespace App\Filament\Resources\UserResource\RelationManagers;

use App\Enums\TokenAbility;
use App\Filament\Support\ApiKeyTable;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\ApiKeyService;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;

/**
 * 利用者の編集画面の中の API キー（#672）。発行、停止、まとめての停止。
 *
 * 能力、期限、本数の判定は、本人のプロフィールと同じ ApiKeyService を通す。
 * 発行した値はブラウザのイベントで 1 回だけ渡し、通知（セッションに残る）と公開プロパティには入れない。
 */
class TokensRelationManager extends RelationManager
{
    protected static string $relationship = 'tokens';

    protected static ?string $recordTitleAttribute = 'name';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('admin.api_keys');
    }

    public static function getModelLabel(): string
    {
        return __('admin.api_keys');
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['issuer', 'owner.roles', 'owner.organizations.roles', 'owner.organizations.ancestors.roles']))
            ->columns(ApiKeyTable::columns())
            ->defaultSort('created_at', 'desc')
            ->headerActions([$this->stopAllAction(), $this->issueAction()])
            ->recordActions([ApiKeyTable::stopAction()]);
    }

    /** 値を受け取った画面からの合図。描き直すと、画面の属性に残った発行の応答が消える。 */
    #[On('ll-api-key-received')]
    public function forgetIssuedValue(): void {}

    private function issueAction(): Action
    {
        return Action::make('issue')
            ->label(__('admin.api_key_issue'))
            ->icon('heroicon-o-key')
            ->visible(fn (): bool => $this->canManageOwner())
            ->modalHeading(fn (): string => __('admin.api_key_issue_title', ['name' => $this->owner()->name]))
            ->modalDescription(fn (): string => __('admin.api_key_issue_note', ['name' => $this->owner()->name]))
            ->modalSubmitActionLabel(__('admin.api_key_issue'))
            ->schema(fn (): array => $this->issueForm())
            ->action(function (array $data, Action $action): void {
                try {
                    $token = app(ApiKeyService::class)->issue($this->owner(), $data['name'], $data['ability'], (int) $data['days'], ApiKeyTable::actor());
                } catch (ValidationException $e) {
                    Notification::make()->title(__('admin.api_key_refused'))->body(collect($e->errors())->flatten()->implode(' '))->danger()->send();
                    $action->halt();

                    return;
                }
                $this->dispatch('ll-api-key-issued', name: $token->accessToken->name, value: $token->plainTextToken);
            });
    }

    /** @return list<TextInput|Radio|Select> */
    private function issueForm(): array
    {
        $allowed = app(ApiKeyService::class)->abilitiesFor($this->owner());
        $options = collect(TokenAbility::cases());

        return [
            TextInput::make('name')->label(__('api_key.form.name'))->helperText(__('api_key.form.name_hint'))->required()->maxLength(255),
            Radio::make('ability')->label(__('api_key.form.ability'))
                ->options($options->mapWithKeys(fn (TokenAbility $a) => [$a->value => $a->label()])->all())
                ->descriptions($options->mapWithKeys(fn (TokenAbility $a) => [$a->value => in_array($a, $allowed, true) ? $a->description() : __('api_key.error.ability_viewer')])->all())
                ->disableOptionWhen(fn (string $value): bool => ! in_array(TokenAbility::from($value), $allowed, true))
                ->default(TokenAbility::Read->value)->required(),
            Select::make('days')->label(__('api_key.form.days'))
                ->options(collect(ApiKeyService::DAYS)->mapWithKeys(fn (int $days) => [$days => __('api_key.form.days_option', ['days' => $days, 'date' => now()->addDays($days)->format('Y-m-d')])])->all())
                ->default(ApiKeyService::DEFAULT_DAYS)->selectablePlaceholder(false)->required(),
        ];
    }

    /** この利用者の有効なキーを全部止める。漏れた疑い、異動、退職のとき。 */
    private function stopAllAction(): Action
    {
        return Action::make('stopAll')
            ->label(__('admin.api_key_stop_all'))
            ->icon('heroicon-o-no-symbol')
            ->color('danger')
            ->outlined()
            ->visible(fn (): bool => $this->canStop() && $this->activeCount() > 0)
            ->requiresConfirmation()
            ->modalHeading(fn (): string => __('admin.api_key_stop_all_title', ['name' => $this->owner()->name]))
            ->modalDescription(fn (): string => __('admin.api_key_stop_all_note', ['count' => $this->activeCount()]))
            ->modalSubmitActionLabel(__('admin.api_key_stop'))
            ->schema([ApiKeyTable::reasonField()])
            ->action(fn (array $data) => ApiKeyTable::notifyCount(app(ApiKeyService::class)->stopAll($this->owner(), ApiKeyTable::actor(), $data['reason'])));
    }

    private function activeCount(): int
    {
        return app(ApiKeyService::class)->activeCount($this->owner());
    }

    private function canManageOwner(): bool
    {
        return auth()->user()?->can('update', $this->owner()) ?? false;
    }

    private function canStop(): bool
    {
        return $this->canManageOwner() && (auth()->user()?->can('stop', ApiKey::class) ?? false);
    }

    private function owner(): User
    {
        $owner = $this->getOwnerRecord();
        assert($owner instanceof User);

        return $owner;
    }
}
