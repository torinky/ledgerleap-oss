<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\DashboardLinksWidget;
use App\Models\Folder;
use App\Models\Tenant;
use Exception;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Gate;

class Dashboard extends \Filament\Pages\Dashboard
{
    public static bool $shouldRegisterNavigation = false;

    public ?string $fromTenant = null;

    public function mount(): void
    {
        $this->fromTenant = request()->query('from_tenant');
    }

    public function getWidgets(): array
    {
        return [
            DashboardLinksWidget::class,
        ];
    }

    //    protected static ?string $navigationIcon = 'heroicon-o-document-text';

    //    protected static string $view = 'filament.pages.dashboard';

    public function getTitle(): string|Htmlable
    {
        return static::$title ?? __('common.setting');
    }

    protected function getHeaderActions(): array
    {
        return [
            /*            Action::make('updateModel')
                ->label(__('ledger.folder.fix'))
                ->action('fixFolderTree')
                ->icon('heroicon-o-wrench')
                ->color('info'),*/
        ];
    }

    public function fixFolderTree()
    {
        // 木の修復はスペース全体に及ぶので、スペースの管理者に限る（#581）
        Gate::authorize('update', Tenant::class);

        try {
            Folder::fixtree();
            Notification::make()
                ->title(__('common.success'))
                ->body(__('common.action_success'))
                ->success()
                ->send();
        } catch (Exception $e) {
            Notification::make()
                ->title(__('common.error_title'))
                ->body(__('common.action_error').' '.$e->getMessage())
                ->danger()
                ->send();
        }
    }
}
