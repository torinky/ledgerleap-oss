<?php

namespace App\Filament\Resources\Synonym;

use App\Filament\Resources\Synonym\WordResource\Pages;
use App\Filament\Resources\Synonym\WordResource\RelationManagers;
use App\Models\Synonym\Word;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class WordResource extends Resource
{
    protected static ?string $model = Word::class;

    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static bool $shouldRegisterNavigation = false;

    public static function getNavigationGroup(): ?string
    {
        return __('synonym.navigation_label');
    }

    public static function getNavigationLabel(): string
    {
        return __('synonym.word');
    }

    public static function getModelLabel(): string
    {
        return __('synonym.word');
    }

    public static function getPluralModelLabel(): string
    {
        return __('synonym.word');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Forms\Components\Textarea::make('wordid')
                    ->label(__('synonym.wordid'))
                    ->columnSpanFull(),
                Forms\Components\Textarea::make('lang')
                    ->label(__('synonym.lang'))
                    ->columnSpanFull(),
                Forms\Components\Textarea::make('lemma')
                    ->label(__('synonym.lemma'))
                    ->columnSpanFull(),
                Forms\Components\Textarea::make('pron')
                    ->label(__('synonym.pron'))
                    ->columnSpanFull(),
                Forms\Components\Textarea::make('pos')
                    ->label(__('synonym.pos'))
                    ->columnSpanFull(),
                //
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('wordid')
                    ->label(__('synonym.wordid')),
                Tables\Columns\TextColumn::make('lang')
                    ->label(__('synonym.lang')),
                Tables\Columns\TextColumn::make('lemma')
                    ->label(__('synonym.lemma'))->searchable(),
                Tables\Columns\TextColumn::make('pron')
                    ->label(__('synonym.pron')),
                Tables\Columns\TextColumn::make('pos')
                    ->label(__('synonym.pos')),
                //
            ])
            ->filters([
                Filter::make('jpn')
                    ->query(fn (Builder $query): Builder => $query->where('lang', 'jpn')),
                Filter::make('eng')
                    ->query(fn (Builder $query): Builder => $query->where('lang', 'eng')),
            ])

            ->actions([
                EditAction::make(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\SynonymsRelationManager::class,
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListWords::route('/'),
            'create' => Pages\CreateWord::route('/create'),
            'edit' => Pages\EditWord::route('/{record}/edit'),
        ];
    }

    public static function getNavigationIcon(): ?string
    {
        return null;
    }

    public static function canViewAny(): bool
    {
        return auth()->user()->can('viewAny', Word::class);
    }

    public static function canCreate(): bool
    {
        return auth()->user()->can('create', Word::class);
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
        return auth()->user()->can('delete', Word::class);
    }
}
