<?php

namespace App\Filament\Resources\Synonym;

use App\Filament\Resources\Synonym\TechnicalTermGroupResource\Pages;
use App\Models\Synonym\TechnicalTermGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class TechnicalTermGroupResource extends Resource
{
    protected static ?string $model = TechnicalTermGroup::class;

    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static bool $shouldRegisterNavigation = false;

    public static function getNavigationGroup(): ?string
    {
        return __('synonym.navigation_label');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Section::make()
                    ->schema([
                        Repeater::make('synonyms')
                            ->label(__('synonym.synonyms'))
                            ->required()
                            ->schema([
                                TextInput::make('synonym')
                                    ->label(__('synonym.synonym'))
                                    ->required(),
                            ])
                            ->columns(2)
                            ->defaultItems(1)
                            ->addActionLabel('Add Synonym'),

                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label(__('common.id'))->sortable(),
                Tables\Columns\TextColumn::make('synonyms')
                    ->label(__('synonym.synonyms'))->limit(500)->searchable(),
                Tables\Columns\TextColumn::make('modifier.name')->label(__('common.modifier')),
                Tables\Columns\TextColumn::make('updated_at')->label(__('common.updated_at')),
                Tables\Columns\TextColumn::make('creator.name')->label(__('common.creator')),
                Tables\Columns\TextColumn::make('created_at')->label(__('common.created_at')),
            ])
            ->searchable() // 検索機能を有効化する場合（オプション）
            ->filters([])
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
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTechnicalTermGroups::route('/'),
            'create' => Pages\CreateTechnicalTermGroup::route('/create'),
            'edit' => Pages\EditTechnicalTermGroup::route('/{record}/edit'),
        ];
    }

    public static function getNavigationLabel(): string
    {
        return __('synonym.technical_term');
    }

    public static function getModelLabel(): string
    {
        return __('synonym.technical_term'); // または適切な翻訳キー
    }

    public static function getPluralModelLabel(): string
    {
        return __('synonym.technical_term'); // 複数形の翻訳キー
    }

    public static function canViewAny(): bool
    {
        return auth()->user()->can('viewAny', TechnicalTermGroup::class);
    }

    public static function canCreate(): bool
    {
        return auth()->user()->can('create', TechnicalTermGroup::class);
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
        return auth()->user()->can('delete', TechnicalTermGroup::class);
    }
}
