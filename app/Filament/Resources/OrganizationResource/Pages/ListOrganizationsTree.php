<?php

namespace App\Filament\Resources\OrganizationResource\Pages;

use App\Filament\Resources\OrganizationResource;
use App\Models\Organization;
use App\Services\SuperAdminAppointmentService;
use Filament\Actions;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\Validation\ValidationRule;
use Kalnoy\Nestedset\QueryBuilder;
use Studio15\FilamentTree\Components\TreePage;

class ListOrganizationsTree extends TreePage
{
    protected static string $resource = OrganizationResource::class;

    /**
     * ページのタイトルを定義します。
     */
    public function getTitle(): string|Htmlable
    {
        return __('organization.organization');
    }

    /**
     * TreePageで必須のメソッド：使用するモデルを返します。
     */
    public static function getModel(): string|QueryBuilder
    {
        return Organization::class;
    }

    /**
     * ツリー上で新しいノードを作成する際のモーダルフォームを定義します。
     */
    public static function getCreateForm(): array
    {
        return [
            TextInput::make('org_id')
                ->label(__('organization.id'))
                ->unique(ignoreRecord: true)
                ->rule(fn (?Organization $record): ValidationRule => app(SuperAdminAppointmentService::class)->identityRule($record, 'org_id'))
                ->maxLength(255),
            TextInput::make('name')
                ->label(__('organization.name'))
                ->required()
                ->rule(fn (?Organization $record): ValidationRule => app(SuperAdminAppointmentService::class)->identityRule($record, 'name'))
                ->maxLength(255),
            Textarea::make('description')
                ->label(__('common.description'))
                ->maxLength(65535),
            Select::make('roles')
                ->label(__('role.roles'))
                ->multiple()
                ->relationship('roles', 'name')
                ->rule(fn (?Organization $record): ValidationRule => app(SuperAdminAppointmentService::class)->roleSelectionRule($record)),
        ];
    }

    /**
     * ツリーの各ノードを編集する際のモーダルフォームを定義します。
     */
    public static function getEditForm(): array
    {
        return static::getCreateForm();
    }

    public static function configureParentSelect(Select $select): Select
    {
        return $select->rule(fn (Organization $record): ValidationRule => app(SuperAdminAppointmentService::class)->parentRule($record));
    }

    /**
     * ツリーの各ノードに表示する情報を定義します。
     */
    public static function getInfolistColumns(): array
    {
        return [
            TextEntry::make('name')
                ->label(__('organization.name')),
            TextEntry::make('org_id')
                ->label(__('organization.id')),
            TextEntry::make('roles.name')
                ->label(__('role.roles'))
                ->badge(),
            TextEntry::make('description')
                ->label(__('common.description'))
                ->limit(50),
        ];
    }

    /**
     * ツリーの各ノードに表示するアクションを定義します。
     */
    public function getTreeActions(): array
    {
        return [
            Actions\EditAction::make()
                ->url(fn (Organization $record): string => OrganizationResource::getUrl('edit', ['record' => $record])),
            Actions\DeleteAction::make(),
            Actions\ForceDeleteAction::make(),
            Actions\RestoreAction::make(),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()
                ->url(OrganizationResource::getUrl('create'))
                ->icon('heroicon-o-plus'),
            Actions\Action::make('list_view')
                ->label(__('common.view_list'))
                ->icon('heroicon-o-list-bullet')
                ->color('info')
                ->url(OrganizationResource::getUrl('index')),
        ];
    }
}
