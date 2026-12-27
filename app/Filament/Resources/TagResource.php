<?php

namespace App\Filament\Resources;

use App\Filament\Resources\TagResource\Pages;
use App\Filament\Resources\TagResource\RelationManagers\LedgerDefinesRelationManager;
use App\Models\Tag;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class TagResource extends Resource
{
    public static bool $shouldRegisterNavigation = false;

    public static function getNavigationGroup(): ?string
    {
        return __('tag.navigation_label');
    }

    protected static ?string $model = Tag::class;

    //    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-rectangle-stack';
    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-tag';

    protected static ?int $navigationSort = 3; // 適切な数字に調整

    public static function getNavigationLabel(): string
    {
        return __('tag.tag');
    }

    public static function getLabel(): string
    {
        return __('tag.tag');
    }

    public static function getModelLabel(): string
    {
        return __('tag.tag');
    }

    public static function getPluralLabel(): string
    {
        return __('tag.tag');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Forms\Components\TextInput::make('name')
                    ->label(__('tag.tag'))
                    ->required()
                    ->maxLength(255),
                /*                Forms\Components\Select::make('roles')
                    ->multiple()
                    ->relationship('roles', 'name')
                    ->preload(),*/
                //
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label(__('tag.tag'))
                    ->sortable()
                    ->searchable(),
                //                Tables\Columns\TagsColumn::make('roles.name'),
                Tables\Columns\TextColumn::make('ledgerDefines')
                    ->label(__('ledger.title'))
                    ->badge()
                    ->getStateUsing(fn ($record) => $record->ledgerDefine()->pluck('title')),
                Tables\Columns\TextColumn::make('creator.name')->label(__('common.creator'))
                    ->sortable()
                    ->searchable(),
                Tables\Columns\TextColumn::make('created_at')->label(__('common.created_at'))
                    ->sortable(),
            ])
            ->filters([
                //
            ])
            ->actions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    // レコードごとに TagPolicy::delete を通す。分類（システムが付けたタグ）を一括削除で消さない（IMP-06c）。
                    DeleteBulkAction::make()->authorizeIndividualRecords('delete'),
                ]),
            ])
            ->defaultSort('name');
    }

    public static function getRelations(): array
    {
        return [
            LedgerDefinesRelationManager::class,
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTags::route('/'),
            'create' => Pages\CreateTag::route('/create'),
            'edit' => Pages\EditTag::route('/{record}/edit'),
        ];
    }

    public static function canViewAny(): bool
    {
        return auth()->user()->can('viewAny', Tag::class);
    }

    public static function canCreate(): bool
    {
        return auth()->user()->can('create', Tag::class);
    }

    public static function canEdit(Model $record): bool
    {
        return auth()->user()->can('update', $record);
    }

    public static function canDelete(Model $record): bool
    {
        return auth()->user()->can('delete', $record);
    }

    public static function canDeleteAny(): bool
    {
        return auth()->user()->can('delete', Tag::class);
    }
}
