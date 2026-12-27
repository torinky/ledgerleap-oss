<?php

namespace App\Filament\Resources\Synonym;

use App\Filament\Resources\Synonym\TansiResource\Pages;
use App\Models\Synonym\Tansi;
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

class TansiResource extends Resource
{
    protected static ?string $model = Tansi::class;

    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static bool $shouldRegisterNavigation = false;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Forms\Components\Textarea::make('pronunciation1')
                    ->label(__('synonym.pronunciation1'))
                    ->columnSpanFull(),
                Forms\Components\Textarea::make('pronunciation2')
                    ->label(__('synonym.pronunciation2'))
                    ->columnSpanFull(),
                Forms\Components\Textarea::make('category1')
                    ->label(__('synonym.category1'))
                    ->columnSpanFull(),
                Forms\Components\Textarea::make('category2')
                    ->label(__('synonym.category2'))
                    ->columnSpanFull(),
                Forms\Components\Textarea::make('CANDIDATES')
                    ->label(__('synonym.candidates'))
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                //
                Tables\Columns\TextColumn::make('pronunciation1')
                    ->label(__('synonym.pronunciation1'))->searchable(),
                Tables\Columns\TextColumn::make('pronunciation2')
                    ->label(__('synonym.pronunciation2'))->searchable(),
                Tables\Columns\TextColumn::make('category1')
                    ->label(__('synonym.category1')),
                Tables\Columns\TextColumn::make('category2')
                    ->label(__('synonym.category2')),
                Tables\Columns\TextColumn::make('CANDIDATES')
                    ->label(__('synonym.candidates'))->searchable(),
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
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageTansis::route('/'),
        ];
    }

    public static function getNavigationGroup(): ?string
    {
        return __('synonym.navigation_label');
    }

    public static function getNavigationLabel(): string
    {
        return __('synonym.tansi');
    }

    public static function getModelLabel(): string
    {
        return __('synonym.tansi');
    }

    public static function getPluralModelLabel(): string
    {
        return __('synonym.tansi');
    }

    public static function getNavigationSort(): ?int
    {
        return 10; // 数字が小さいほど上に表示されます
    }

    public static function getNavigationIcon(): ?string
    {
        return null;
    }

    /**
     * 読みの辞書（tansi_v110.db）が置かれているか。
     *
     * 辞書は圧縮して同梱し、bin/unpack-dictionaries.sh が展開する。展開前は、画面もメニューも出さない。
     */
    public static function isDictionaryInstalled(): bool
    {
        return is_file((string) config('database.connections.tansi.database'));
    }

    public static function canViewAny(): bool
    {
        return static::isDictionaryInstalled() && auth()->user()->can('viewAny', Tansi::class);
    }

    public static function canCreate(): bool
    {
        return auth()->user()->can('create', Tansi::class);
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
        return auth()->user()->can('delete', Tansi::class);
    }
}
