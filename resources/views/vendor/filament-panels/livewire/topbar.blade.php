<div>
    {{ \Filament\Support\Facades\FilamentView::renderHook(\Filament\View\PanelsRenderHook::TOPBAR_START) }}

    @php
        $fromTenantId = session('filament_from_tenant_id');
        if ($fromTenantId && !tenant()) {
            $targetTenant = \App\Models\Tenant::find($fromTenantId);
            // SanitizeFilamentTenantSession で除去済みのはずだが、defense-in-depth として初期化直前にも認可を検証する（Issue #320）
            if ($targetTenant && \App\Support\TenantAccess::canAccessTenantId((string) $fromTenantId)) {
                tenancy()->initialize($targetTenant);
            }
        }
    @endphp

    @push('filament-global-search')
        <li class="border-t border-base-content/10 my-2 !h-0 min-h-0 !p-0"></li>
        <li>
            {{ \Filament\Support\Facades\FilamentView::renderHook(\Filament\View\PanelsRenderHook::GLOBAL_SEARCH_BEFORE) }}
            @if (filament()->isGlobalSearchEnabled())
                @livewire(Filament\Livewire\GlobalSearch::class)
            @endif
            {{ \Filament\Support\Facades\FilamentView::renderHook(\Filament\View\PanelsRenderHook::GLOBAL_SEARCH_AFTER) }}
        </li>
    @endpush

    @include('layouts.daisyuiNavigation', [
        'showDrawerButton' => false,
        'drawerAlwaysOverlay' => false,
    ])

    {{ \Filament\Support\Facades\FilamentView::renderHook(\Filament\View\PanelsRenderHook::TOPBAR_END) }}

    <x-filament-actions::modals />
</div>
