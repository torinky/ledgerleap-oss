<?php

namespace App\Filament\Resources\FolderResource\RelationManagers;

use App\Filament\Resources\FolderResource;
use App\Models\Folder;
use CodeWithDennis\FilamentSelectTree\SelectTree;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

class ChildrenRelationManager extends RelationManager
{
    protected static string $relationship = 'children';

    protected static ?string $recordTitleAttribute = 'title';

    public static function getTitle($ownerRecord, string $pageClass): string
    {
        return __('ledger.folder.containing');
    }

    public static function getModelLabel(): string
    {
        return __('ledger.folders');
    }

    public static function getPluralLabel(): string
    {
        return __('ledger.folders');
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Forms\Components\TextInput::make('title')
                    ->label(__('ledger.folder.title'))
                    ->required()
                    ->maxLength(255),
                ...FolderResource::confidentialityFormFields(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('title')
                    ->label(__('ledger.folder.title')),
                Tables\Columns\TextColumn::make('creator.name')
                    ->label(__('common.creator')),
                Tables\Columns\TextColumn::make('modifier.name')
                    ->label(__('common.modifier')),
                Tables\Columns\TextColumn::make('created_at')
                    ->label(__('common.created_at'))
                    ->dateTime()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                Action::make('attach_children')
                    ->label(__('ledger.attach_existing_folder'))
                    ->icon('heroicon-o-paper-clip')
                    ->form([
                        SelectTree::make('children_ids')
                            ->label(__('ledger.folders_to_attach_under'))
                            ->multiple()
                            ->relationship('parent', 'title', 'parent_id')
                            ->enableBranchNode()
                            ->searchable()
                            ->clearable()
                            ->placeholder(__('ledger.select_folders_to_attach'))
                            ->hiddenOptions(function (RelationManager $livewire): array {
                                $ownerRecord = $livewire->getOwnerRecord();
                                // この関係の持ち主はフォルダー。別の型なら隠す候補は無い
                                if (! $ownerRecord instanceof Folder) {
                                    return [];
                                }
                                $ancestorAndSelfIds = $ownerRecord->newQuery()->ancestorsAndSelf($ownerRecord->id)->pluck('id')->toArray();
                                $childrenIds = $ownerRecord->children()->pluck('id')->toArray();

                                return array_merge($ancestorAndSelfIds, $childrenIds);
                            })
                            ->required(),
                    ])
                    ->action(function (array $data, RelationManager $livewire): void {
                        $ownerRecord = $livewire->getOwnerRecord();
                        $refused = 0;

                        // 1 件ずつ、移すフォルダーと移す先の両方の管理を確かめ、モデルを通して入れ子の値を保つ（#581）。
                        // 1 件動かすたびに左右の値が変わるので、毎回読み直してから判定する
                        foreach ($data['children_ids'] as $folderId) {
                            $owner = $ownerRecord->fresh();
                            $folder = Folder::find($folderId);
                            if (! $owner instanceof Folder
                                || ! $folder
                                || (string) $folder->tenant_id !== (string) $owner->tenant_id
                                || ! Gate::allows('update', $folder)
                                || ! FolderResource::canPlaceUnder((string) $owner->tenant_id, $owner->id, $folder)) {
                                $refused++;

                                continue;
                            }
                            $folder->appendToNode($owner)->save();
                        }

                        if ($refused > 0) {
                            Notification::make()->title(__('messages.error.unauthorized'))->danger()->send();
                        }
                    })
                    ->modalWidth('3xl'),
                CreateAction::make()
                    ->icon('heroicon-o-plus'),
            ])
            ->actions([
                EditAction::make()
                    ->url(fn (Folder $record): string => FolderResource::getUrl('edit', ['record' => $record])),
                Action::make('detach_child')
                    ->label(__('common.detach'))
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    // ルートへの移動は編集フォームが拒む。外すも同じ規則に従い、動かせないときは出さない（#581）
                    ->visible(fn (Folder $record): bool => FolderResource::canPlaceUnder((string) $record->tenant_id, null, $record))
                    ->requiresConfirmation()
                    ->modalHeading(__('common.detach_confirmation_title'))
                    ->modalDescription(__('organization.detach_confirmation_description'))
                    ->action(function (Folder $record, RelationManager $livewire): void {
                        // ルートへの移動は編集フォームと同じ規則に従う（#581）
                        if (! FolderResource::canPlaceUnder((string) $record->tenant_id, null, $record)) {
                            Notification::make()->title(__('messages.error.unauthorized'))->danger()->send();

                            return;
                        }
                        $record->saveAsRoot();
                    }),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()->before(FolderResource::bulkDeleteGuard()),
                ]),
            ]);
    }
}
