<?php

namespace App\Filament\Resources\OrganizationResource\RelationManagers;

use App\Filament\Resources\OrganizationResource;
use App\Models\Organization;
use App\Services\SuperAdminAppointmentService;
use CodeWithDennis\FilamentSelectTree\SelectTree;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Contracts\Validation\ValidationRule;

class ChildrenRelationManager extends RelationManager
{
    protected static string $relationship = 'children';

    protected static ?string $recordTitleAttribute = 'name';

    public static function getTitle($ownerRecord, string $pageClass): string
    {
        return __('organization.children');
    }

    public static function getModelLabel(): string
    {
        return __('organization.organization');
    }

    public static function getPluralLabel(): string
    {
        return __('organization.organization');
    }

    public function form(Schema $schema): Schema
    {
        // このフォームは「新規作成」アクションで使用されます
        return $schema
            ->schema([
                Forms\Components\TextInput::make('org_id')
                    ->label(__('organization.id'))
                    ->unique(ignoreRecord: true) // 他の組織とIDが重複しないようにバリデーション
                    ->maxLength(255),
                Forms\Components\TextInput::make('name')
                    ->label(__('organization.name'))
                    ->required()
                    ->maxLength(255),
                Forms\Components\Textarea::make('description')
                    ->label(__('common.description'))
                    ->maxLength(65535),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label(__('organization.name')),
                Tables\Columns\TextColumn::make('description')
                    ->label(__('common.description'))
                    ->limit(50)
                    ->tooltip(fn (?string $state): ?string => $state),
                Tables\Columns\TextColumn::make('created_at')
                    ->label(__('common.created_at'))
                    ->dateTime()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                // 既存の組織を子として紐付けるアクション
                Action::make('attach_children')
                    ->label(__('organization.attach_existing'))
                    ->icon('heroicon-o-paper-clip')
                    ->form([
                        SelectTree::make('children_ids')
                            ->label(__('organization.to_attach_under'))
                            ->multiple()
                            ->relationship('parent', 'name', 'parent_id')
                            ->enableBranchNode()
                            ->searchable()
                            ->clearable()
                            ->placeholder(__('organization.select_to_attach'))
                            // 子にした組織は、この組織のロールを受け継ぐ
                            ->rule(function (RelationManager $livewire): ValidationRule {
                                $parent = $livewire->getOwnerRecord();
                                assert($parent instanceof Organization);

                                return app(SuperAdminAppointmentService::class)->childrenRule($parent);
                            })
                            ->hiddenOptions(function (RelationManager $livewire): array {
                                $ownerRecord = $livewire->getOwnerRecord();
                                // 循環参照を防ぐため、現在の組織、その先祖、そして既に子である組織は選択肢から除外する
                                $ancestorAndSelfIds = $ownerRecord->ancestorsAndSelf($ownerRecord->id)->pluck('id')->toArray();
                                $childrenIds = $ownerRecord->children()->pluck('id')->toArray();

                                return array_merge($ancestorAndSelfIds, $childrenIds);
                            })
                            ->required(),
                    ])
                    ->action(function (array $data, RelationManager $livewire): void {
                        $ownerRecord = $livewire->getOwnerRecord();
                        // 選択された組織のparent_idを現在の組織のIDに更新する
                        // まとめて update() すると _lft と _rgt が動かず、ロールの継承が親子の表示とずれる
                        foreach ($data['children_ids'] as $childId) {
                            Organization::query()->find($childId)?->update(['parent_id' => $ownerRecord->id]);
                        }
                    })
                    ->modalWidth('3xl'),
                // 新しい子組織を作成するアクション
                CreateAction::make(),
            ])
            ->actions([
                // 子組織の編集画面に直接遷移するアクション
                EditAction::make()
                    ->url(fn (Organization $record): string => OrganizationResource::getUrl('edit', ['record' => $record])),

                // 紐付けを解除するアクション (parent_idをnullにする)
                Action::make('detach_child')
                    ->visible(fn (Organization $record): bool => app(SuperAdminAppointmentService::class)->canMove($record, null))
                    ->label(__('common.detach')) // 翻訳キーに変更
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(__('common.detach_confirmation_title')) // 翻訳キーに変更
                    ->modalDescription(__('organization.detach_confirmation_description'))
                    ->action(fn (Organization $record) => $record->update(['parent_id' => null])),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()->authorizeIndividualRecords('delete'),
                ]),
            ]);
    }
}
