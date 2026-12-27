<?php

namespace App\Filament\Resources\UserResource\RelationManagers;

use App\Models\Organization;
use App\Models\User;
use App\Services\SuperAdminAppointmentService;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DetachBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class OrganizationRelationManager extends RelationManager
{
    protected static string $relationship = 'organizations';

    /*
     * Support changing tab title in RelationManager.
     */
    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('organization.organization');
    }

    protected static function getModelLabel(): string
    {
        return __('organization.organization');
    }

    protected static function getPluralModelLabel(): string
    {
        return __('organization.organization');
    }

    public function form(Schema $schema): Schema
    {
        // この form メソッドは EditAction で使用されます
        return $schema
            ->schema([
                // EditAction のフォームでは Select は不要なため、is_primary のみに絞ります
                Forms\Components\Toggle::make('is_primary')
                    ->label(__('organization.primary'))
                    ->default(false),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label(__('organization.name'))
                    ->searchable(),

                ToggleColumn::make('pivot.is_primary')
                    ->label(__('organization.primary'))
                    // afterStateUpdated の代わりに updateStateUsing を使用して更新ロジックを上書き
                    ->updateStateUsing(function (RelationManager $livewire, Model $record, bool $state) {
                        // トランザクションを開始して、処理の原子性を保証
                        DB::transaction(function () use ($livewire, $record, $state) {
                            /** @var User $user */
                            $user = $livewire->getOwnerRecord();

                            // トグルが ON にされた場合のみ排他制御を実行
                            if ($state) {
                                // このユーザーの他の主所属をすべて解除
                                $user->organizations()
                                    ->wherePivot('is_primary', true)
                                    ->where('organization_id', '!=', $record->id)
                                    ->update(['is_primary' => false]);
                            }

                            // クリックされた組織の中間テーブル情報を更新
                            $user->organizations()->updateExistingPivot($record->id, [
                                'is_primary' => $state,
                            ]);
                        });
                    }),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                Action::make('attach')
                    ->label(__('common.attach'))
                    ->icon('heroicon-o-paper-clip')
                    ->form([
                        Forms\Components\Select::make('organization_ids')
                            ->label(__('organization.organization'))
                            ->multiple()
                            ->searchable()
                            ->options(function (RelationManager $livewire): array {
                                $user = $livewire->getOwnerRecord();
                                $attachedIds = $user->organizations()->pluck('organizations.id')->toArray();

                                return Organization::query()
                                    ->whereNotIn('id', $attachedIds)
                                    ->pluck('name', 'id')
                                    ->all();
                            })
                            ->rule(fn (): ValidationRule => app(SuperAdminAppointmentService::class)->membershipRule())
                            ->required(),
                        Forms\Components\Toggle::make('is_primary')
                            ->label(__('organization.primary'))
                            ->default(false),
                    ])
                    ->action(function (array $data, RelationManager $livewire): void {
                        $user = $livewire->getOwnerRecord();
                        $isPrimary = $data['is_primary'] ?? false;

                        Organization::query()->whereIn('id', $data['organization_ids'])->get()->each(
                            fn (Organization $org) => $user->assignOrganization($org, ['is_primary' => $isPrimary])
                        );
                    }),
            ])
            ->actions([
                EditAction::make()
                    // afterコールバック内の排他制御ロジックは引き続き必要
                    ->after(function (Model $record, array $data) {
                        if ($data['is_primary']) {
                            $this->getOwnerRecord()->organizations()
                                ->where('organization_id', '!=', $record->id)
                                ->update(['is_primary' => false]);
                        }
                    }),
                Action::make('detach')
                    ->visible(fn (Organization $record): bool => app(SuperAdminAppointmentService::class)->canRemoveFrom($record))
                    ->label(__('common.detach'))
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(function (Organization $record, RelationManager $livewire): void {
                        $livewire->getOwnerRecord()->removeOrganization($record);
                    }),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DetachBulkAction::make()
                        ->authorizeIndividualRecords(fn (Organization $record): bool => app(SuperAdminAppointmentService::class)->canRemoveFrom($record)),
                ]),
            ]);
    }
}
