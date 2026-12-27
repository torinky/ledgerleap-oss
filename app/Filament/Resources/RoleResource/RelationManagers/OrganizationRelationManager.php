<?php

namespace App\Filament\Resources\RoleResource\RelationManagers;

// 追加
use App\Models\Organization;
use App\Models\Role;
use App\Services\SuperAdminAppointmentService;
use CodeWithDennis\FilamentSelectTree\SelectTree; // 追加
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager; // 変更
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class OrganizationRelationManager extends RelationManager
{
    // Laravelの命名規則に合わせて小文字に変更
    protected static string $relationship = 'organizations';

    public static function getRecordTitleAttribute(): ?string
    {
        return 'name';
    }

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
        // このフォームはAttach/Detachのみのため、直接は使用されない
        return $schema
            ->schema([
                TextInput::make('name')
                    ->label(__('organization.name')),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            // 翻訳キーを修正
            ->heading(__('organization.organization'))
            ->columns([
                TextColumn::make('full_name') // 内部的な識別子を full_name に変更
                    ->label(__('organization.full_name')) // ラベルをフルネーム用に変更
                // getStateUsing で表示内容（full_name）を明示的に取得
                    ->getStateUsing(fn (Model $record): ?string => $record->full_name)
                    // 検索は実際の 'name' カラムに対して行うよう明示
                    ->searchable(['name'])
                    // ソートも実際の 'name' カラムに対して行うよう明示
                    ->sortable(['name']),
            ])
            ->filters([
                //
            ])->headerActions([
                // 標準のAttachActionをカスタムアクションに置き換え
                Action::make('attach')
                    ->label(__('common.attach_relation')) // より適切な翻訳キーに変更
                    ->icon('heroicon-o-paper-clip')
                    ->visible(fn (RelationManager $livewire): bool => self::canAssignOwnerRole($livewire))
                    ->form([
                        SelectTree::make('organization_ids')
                            ->label(__('organization.organization'))
                            ->multiple()
                            ->relationship('parent', 'name', 'parent_id')
                            ->enableBranchNode()
                            ->searchable()
                            ->placeholder(__('organization.select_to_attach'))
                            // 既に紐付けられている組織は選択肢から除外する
                            ->hiddenOptions(function (RelationManager $livewire): array {
                                return $livewire->getOwnerRecord()->organizations()->pluck('id')->toArray();
                            })
                            ->required(),
                    ])
                    ->action(function (array $data, RelationManager $livewire): void {
                        // ActivityLog記録のため Organization::assignRole() 経由で紐付ける
                        $role = $livewire->getOwnerRecord();
                        Organization::query()->whereIn('id', $data['organization_ids'])->get()->each(
                            fn (Organization $organization) => $organization->assignRole($role)
                        );
                    })
                    ->modalWidth('3xl'), // 見やすくするためにモーダルの幅を広げる
            ])->actions([
                // ActivityLog記録のため、標準DetachActionではなく removeRole() を呼ぶカスタムActionを使用する
                Action::make('detach')
                    ->visible(fn (RelationManager $livewire): bool => self::canUnassignOwnerRole($livewire))
                    ->label(__('common.detach'))
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(function (Organization $record, RelationManager $livewire): void {
                        $record->removeRole($livewire->getOwnerRecord());
                    }),
            ])->bulkActions([
                //
            ]);
    }

    /**
     * N+1問題を回避するため、full_nameで必要となるリレーションをEager Loadする
     */
    public function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('ancestors');
    }
}
