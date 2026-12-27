<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\AdminAnnouncementResource;
use App\Filament\Resources\ApiKeyResource;
use App\Filament\Resources\HangingAttachedFileResource;
use App\Models\Tenant;
use App\Support\LedgerListUrl;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;

class DashboardLinksWidget extends Widget
{
    protected string $view = 'filament.widgets.dashboard-links-widget';

    public ?string $from_tenant = null;

    protected int|string|array $columnSpan = [
        'sm' => 2,
        'md' => 3,
        'lg' => 4,
        'xl' => 6,
    ];

    protected function onTenantContext(): void
    {
        if ($this->from_tenant && ! session()->has('tenant_context_notified_'.$this->from_tenant)) {
            $tenant = Tenant::find($this->from_tenant);
            if ($tenant) {
                Notification::make()
                    ->title(__('tenant.context_notification_title'))
                    ->body(__('tenant.context_notification_body', ['name' => $tenant->name ?: $tenant->id]))
                    ->info()
                    ->send();
                session()->put('tenant_context_notified_'.$this->from_tenant, true);
            }
        }
    }

    public function mount(): void
    {
        $this->from_tenant = session('filament_from_tenant_id');
        $this->onTenantContext();
    }

    public static function canView(): bool
    {
        return true; // 必要に応じて、表示条件を設定
    }

    protected function getViewData(): array
    {
        return [
            'groups' => $this->getGroups(),
        ];
    }

    protected function getGroups(): array
    {
        $groups = [];

        // URLから遷移元テナントIDを取得
        $fromTenantId = $this->from_tenant;

        // テナントIDが存在する場合、テナント固有の設定グループを配列の先頭に追加
        if ($fromTenantId && $tenant = Tenant::find($fromTenantId)) {
            $groups[] = [
                'title' => __('tenant.current').': '.($tenant->name ?: $tenant->id),
                'icon' => 'heroicon-o-identification',
                'links' => [
                    [
                        'title' => __('ledger.ledger_define'),
                        'icon' => 'heroicon-o-document-text',
                        'url' => LedgerListUrl::defineEntry((string) $fromTenantId),
                        'color' => 'primary',
                    ],
                    [
                        'title' => __('ledger.settings.folder'),
                        'icon' => 'heroicon-o-folder',
                        'url' => route('filament.admin.resources.folders.index', ['tenant' => $fromTenantId]),
                        'color' => 'primary',
                    ],
                    [
                        'title' => __('tenant.back_to_tenant'),
                        'icon' => 'heroicon-o-arrow-uturn-left',
                        'url' => route('my-portal', ['tenant' => $fromTenantId]),
                        'color' => 'secondary',
                    ],
                ],
            ];
        }

        // 既存の中央管理設定グループ
        $centralGroups = [
            [
                'title' => __('common.navigation_system_management'),
                'icon' => 'heroicon-o-wrench-screwdriver',
                'links' => array_merge(
                    HangingAttachedFileResource::canViewAny()
                        ? [[
                            'title' => __('attached_file.hang_monitor.title'),
                            'icon' => 'heroicon-o-exclamation-triangle',
                            'url' => HangingAttachedFileResource::getUrl('index'),
                            'color' => 'warning',
                        ]]
                        : [],
                    [],
                ),
            ],
            [
                'title' => __('common.navigation_user_management'),
                'icon' => 'heroicon-o-users',
                'links' => [
                    [
                        'title' => __('user.user'),
                        'icon' => 'heroicon-o-user',
                        'url' => route('filament.admin.resources.users.index'),
                        'color' => 'danger',
                    ],
                    [
                        'title' => __('organization.organization'),
                        'icon' => 'heroicon-o-building-office',
                        'url' => route('filament.admin.resources.organizations.index'),
                        'color' => 'warning',
                    ],
                    ...(ApiKeyResource::canViewAny() ? [[
                        'title' => __('admin.api_keys'),
                        'icon' => 'heroicon-o-key',
                        'url' => ApiKeyResource::getUrl('index'),
                        'color' => 'info',
                    ]] : []),
                ],
            ],
            [
                'title' => __('common.navigation_access_control'),
                'icon' => 'heroicon-o-shield-check',
                'links' => [
                    [
                        'title' => __('role.role'),
                        'icon' => 'heroicon-o-user-group',
                        'url' => route('filament.admin.resources.roles.index'),
                        'color' => 'info',
                    ],
                    [
                        'title' => __('permission.title'),
                        'icon' => 'heroicon-o-key',
                        'url' => route('filament.admin.resources.permissions.index'),
                        'color' => 'info',
                    ],
                ],
            ],
            [
                'title' => __('common.navigation_contents'),
                'icon' => 'heroicon-o-cog-6-tooth',
                'links' => [
                    [
                        'title' => __('announcement.banner_title').' '.__('common.setting'),
                        'icon' => 'heroicon-o-megaphone',
                        'url' => AdminAnnouncementResource::getUrl('index').($fromTenantId ? '?tenant='.$fromTenantId : ''),
                        'color' => 'warning',
                    ],
                    [
                        'title' => __('tenant.tenant'),
                        'icon' => 'heroicon-o-building-office',
                        'url' => route('filament.admin.resources.tenants.index'),
                        'color' => 'success',
                    ],
                    [
                        'title' => __('synonym.technical_term'),
                        'icon' => 'heroicon-o-academic-cap',
                        'url' => route('filament.admin.resources.synonym.technical-term-groups.index'),
                        'color' => 'success',
                    ],
                    /*                    [
                        'title' => __('ledger.settings.folder'),
                        'icon' => 'heroicon-o-folder',
                        'url' => route('filament.admin.resources.folders.index'),
                        'color' => 'success',
                    ],*/
                    [
                        'title' => __('tag.tags'),
                        'icon' => 'heroicon-o-tag',
                        'url' => route('filament.admin.resources.tags.index'),
                        'color' => 'success',
                    ],
                    [
                        'title' => __('auto_links.title'),
                        'icon' => 'heroicon-o-link',
                        'url' => route('filament.admin.resources.auto-links.index'),
                        'color' => 'info',
                    ],
                ],
            ],
        ];

        return array_merge($groups, $centralGroups);
    }
}
