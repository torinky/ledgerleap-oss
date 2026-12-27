<?php

namespace App\Filament\Resources\OrganizationResource\RelationManagers;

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
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

// 追加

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

    public function form(Schema $schema): Schema
    {
        // EditActionでは中間テーブルの情報(is_primary)のみを編集
        return $schema
            ->schema([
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
                    ->label(__('user.name')), // 翻訳キーを修正
                Tables\Columns\TextColumn::make('email')
                    ->label(__('user.email')),

                // IconColumn を ToggleColumn に変更し、排他制御ロジックを追加
                ToggleColumn::make('pivot.is_primary')
                    ->label(__('organization.primary'))
                    ->updateStateUsing(function (RelationManager $livewire, Model $record, bool $state) {
                        // トランザクションを開始して、処理の原子性を保証
                        DB::transaction(function () use ($livewire, $record, $state) {
                            /** @var User $user */
                            $user = $record;

                            // トグルが ON にされた場合のみ排他制御を実行
                            if ($state) {
                                // このユーザーの他の主所属をすべて解除
                                DB::table('user_organizations')
                                    ->where('user_id', $user->id)
                                    ->update(['is_primary' => false]);
                            }

                            // クリックされた組織とユーザーの中間テーブル情報を更新
                            $user->organizations()->updateExistingPivot($livewire->getOwnerRecord()->id, [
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
                    ->visible(fn (): bool => app(SuperAdminAppointmentService::class)->canAddTo($this->organization()))
                    ->form([
                        Forms\Components\Select::make('user_ids')
                            ->label(__('user.user'))
                            ->multiple()
                            ->searchable()
                            ->options(function (RelationManager $livewire): array {
                                $org = $livewire->getOwnerRecord();
                                $attachedIds = $org->users()->pluck('users.id')->toArray();

                                return User::query()
                                    ->whereNotIn('id', $attachedIds)
                                    ->pluck('name', 'id')
                                    ->all();
                            })
                            ->required(),
                        Forms\Components\Toggle::make('is_primary')
                            ->label(__('organization.primary'))
                            ->default(false),
                    ])
                    ->action(function (array $data, RelationManager $livewire): void {
                        $org = $livewire->getOwnerRecord();
                        $isPrimary = $data['is_primary'] ?? false;

                        User::query()->whereIn('id', $data['user_ids'])->get()->each(
                            fn (User $user) => $user->assignOrganization($org, ['is_primary' => $isPrimary])
                        );
                    }),
            ])
            ->actions([
                EditAction::make()
                    // ▼▼▼ afterコールバックを追加して排他制御 ▼▼▼
                    ->after(function (Model $record, array $data) {
                        if ($data['is_primary']) {
                            // $record は編集された User モデル
                            DB::table('user_organizations')
                                ->where('user_id', $record->id)
                                ->where('organization_id', '!=', $this->getOwnerRecord()->id)
                                ->update(['is_primary' => false]);
                        }
                    }),
                Action::make('detach')
                    ->visible(fn (): bool => app(SuperAdminAppointmentService::class)->canRemoveFrom($this->organization()))
                    ->label(__('common.detach'))
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(function (User $record, RelationManager $livewire): void {
                        $record->removeOrganization($livewire->getOwnerRecord());
                    }),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DetachBulkAction::make()
                        ->visible(fn (): bool => app(SuperAdminAppointmentService::class)->canRemoveFrom($this->organization())),
                ]),
            ]);
    }

    private function organization(): Organization
    {
        $organization = $this->getOwnerRecord();
        assert($organization instanceof Organization);

        return $organization;
    }

    // このリレーションマネージャーでは不要なため削除
    // protected function getEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    // {
    //     return parent::getEloquentQuery()->with('organizations.ancestors');
    // }
}
