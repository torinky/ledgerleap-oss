<?php

namespace App\Filament\Resources\FolderResource\Pages;

use App\Filament\Resources\FolderResource;
use App\Models\Folder;
use Filament\Actions;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;

class ListFolders extends ListRecords
{
    protected static string $resource = FolderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()
                ->icon('heroicon-o-plus')
                ->url(FolderResource::getUrl('create', FolderResource::tenantContextParameters())),
            FolderResource::tenantSwitchAction('index'),
            Actions\Action::make('tree_view')
                ->label(__('common.view_tree'))
                ->color('info')
                ->icon('heroicon-o-share')
                ->url(FolderResource::getUrl('tree', FolderResource::tenantContextParameters())),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => FolderResource::tenantScopedQuery()->withDepth()->orderBy('_lft'))
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label(__('common.id'))
                    ->sortable(),
                Tables\Columns\TextColumn::make('name')
                    ->label(__('ledger.folder.title'))
                    ->searchable(query: function (EloquentBuilder $query, string $search): EloquentBuilder {
                        return $query->where('title', 'like', "%{$search}%");
                    })
                    ->getStateUsing(function (Folder $record) {
                        return str_repeat('・', $record->depth).' '.$record->title;
                    }),
                Tables\Columns\TextColumn::make('description')
                    ->label(__('common.description'))
                    ->limit(50),
                Tables\Columns\TextColumn::make('parent.title')
                    ->label(__('ledger.folder.parent'))
                    ->searchable(query: fn (EloquentBuilder $query, string $search): EloquentBuilder => $query->whereRelation('parent', 'title', 'like', "%{$search}%")),
                Tables\Columns\TextColumn::make('roles.name')
                    ->label(__('role.roles'))
                    ->badge()
                    ->wrap(),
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
            ])
            ->filters([
                Tables\Filters\TrashedFilter::make(),

                // 既存の親フォルダフィルタ
                Tables\Filters\SelectFilter::make('parent_id')
                    ->label(__('ledger.folder.parent'))
                    ->relationship('parent', 'title')
                    ->searchable()
                    ->preload(),

                // 新しく追加する「フォルダで絞り込み」フィルタ
                Tables\Filters\SelectFilter::make('folder_scope') // フィルタを識別する一意なキー
                    ->label(__('ledger.folder.filter_by_folder'))
                    ->options(Folder::pluck('title', 'id')->all()) // 全てのフォルダを選択肢に
                    ->query(function (EloquentBuilder $query, array $data): EloquentBuilder {
                        if (empty($data['value'])) {
                            return $query;
                        }

                        $folder = Folder::find($data['value']);

                        // フォルダが見つからない場合は何もしない
                        if (! $folder) {
                            return $query;
                        }

                        // 選択されたフォルダ自身とその子孫を対象にする
                        return $query->whereIsOrDescendantOf($folder);
                    })
                    ->searchable()
                    ->preload(),
            ])
            ->actions([
                //                \Filament\Actions\ActionGroup::make([
                ViewAction::make(),
                EditAction::make(),
                DeleteAction::make()->before(FolderResource::deleteGuard()),
                ForceDeleteAction::make(),
                RestoreAction::make(),
                //                ]),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()->before(FolderResource::bulkDeleteGuard()),
                    ForceDeleteBulkAction::make(),
                    RestoreBulkAction::make(),
                ]),
            ]);
    }
}
