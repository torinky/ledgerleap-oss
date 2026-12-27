<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Dashboard;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Widgets\DashboardLinksWidget;
use App\Http\Middleware\SanitizeFilamentTenantSession;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Vite;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        // URLクエリパラメータからfrom_tenantを取得し、セッションに保存
        if ($fromTenantId = request()->query('tenant')) {
            session()->put('filament_from_tenant_id', $fromTenantId);
        }
        $fromTenantId = session('filament_from_tenant_id');

        return $panel
            ->default()
            ->id('admin')
            ->path('app')
            ->maxContentWidth(Width::Full)
            ->brandName(config('ledgerleap.branding.app_name', config('app.name')))
            ->brandLogo(config('ledgerleap.branding.logo') ? asset(config('ledgerleap.branding.logo')) : null)
            ->favicon(asset(config('ledgerleap.branding.favicon', 'favicon.ico')))
            ->colors([
                'primary' => Color::Amber,
            ])
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->plugins([
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                //                Pages\Dashboard::class,
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([
                //                Widgets\AccountWidget::class,
                DashboardLinksWidget::class,

                //                Widgets\FilamentInfoWidget::class,
            ])
            ->topNavigation()  // これによりトップナビゲーションが有効になります
            ->globalSearchKeyBindings(['command+k', 'ctrl+k'])
//            ->navigation(false)
            ->navigationItems([
                NavigationItem::make(__('tenant.back_to_tenant'))
                    ->url(function () {
                        $fromTenantId = session('filament_from_tenant_id');

                        return $fromTenantId ? route('my-portal', ['tenant' => $fromTenantId]) : '#';
                    })
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->visible(function () {
                        $fromTenantId = session('filament_from_tenant_id');

                        return ! empty($fromTenantId);
                    })
                    ->sort(0),
            ])
            ->resources([
                // 表示したいリソースのみを列挙
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                // 認証確立後にセッション上のテナント ID を検証し、アクセス不可なら除去する（Issue #320）
                SanitizeFilamentTenantSession::class,
            ])
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => sprintf(
                    '<script type="module" src="%s"></script>',
                    Vite::asset('resources/js/nav-group-state.js')
                ),
            )
            // 発行した API キーを 1 回だけ見せるダイアログ（#672）。通知は値をセッションに置くので使わない。
            ->renderHook(
                PanelsRenderHook::PAGE_END,
                fn (): View => view('filament.api-key-issued'),
                scopes: EditUser::class,
            )
            ->renderHook(
                PanelsRenderHook::FOOTER,
                fn (): View => view('partials.app-footer'),
            );
    }
}
