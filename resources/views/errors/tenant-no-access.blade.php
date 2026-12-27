<x-guest-layout>
    <div class="space-y-4" data-testid="tenant-no-access">
        <h1 class="text-lg font-semibold text-gray-900 dark:text-gray-100">{{ __('ledger.tenant_no_access_title') }}</h1>
        <p class="text-sm text-gray-700 dark:text-gray-300">{{ __('ledger.tenant_no_access_status') }}</p>
        <p class="text-sm text-gray-700 dark:text-gray-300">{{ __('ledger.tenant_no_access_ask_admin') }}</p>
        <x-v2.membership-contact :contact="$contact" class="text-gray-700 dark:text-gray-300" />
        <p class="text-sm text-gray-700 dark:text-gray-300">{{ __('ledger.tenant_no_access_other_spaces') }}</p>
        <a href="{{ route('global.my-portal') }}" class="btn btn-primary btn-sm">{{ __('ledger.tenant_no_access_to_portal') }}</a>
    </div>
</x-guest-layout>
