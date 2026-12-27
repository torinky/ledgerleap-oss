@php
    use App\Filament\Pages\ViewEffectivePermissions;
@endphp

<x-filament-panels::page>
    <div class="space-y-4">
        <section class="rounded-2xl border border-base-300 bg-base-100 p-4 shadow-sm sm:p-5">
            <h2 class="text-base font-bold sm:text-lg">{{ __('ledger.role_participants.organizations_title') }}</h2>
            <div class="mt-3 flex flex-wrap gap-2">
                @forelse ($record->organizations as $organization)
                    <span class="badge badge-neutral badge-sm">{{ $organization->full_name }}</span>
                @empty
                    <span class="text-sm text-base-content/70">{{ __('ledger.role_participants.no_organizations') }}</span>
                @endforelse
            </div>
        </section>

        <section class="rounded-2xl border border-base-300 bg-base-100 p-4 shadow-sm sm:p-5">
            <h2 class="text-base font-bold sm:text-lg">{{ __('ledger.role_participants.users_title') }}</h2>
            <div class="mt-3">
                <x-common.role-participant-user-table
                        :users="$this->participantUsers"
                        search-model="searchUserQuery"
                        mode="role"
                        :effective-permissions-url-resolver="fn (\App\Models\User $user) => $this->canViewEffectivePermissions($user)
                            ? ViewEffectivePermissions::getUrl(['user' => $user->id])
                            : null"
                />
            </div>
        </section>
    </div>
</x-filament-panels::page>
