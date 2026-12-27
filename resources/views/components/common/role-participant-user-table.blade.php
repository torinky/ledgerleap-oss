@props([
    'users',
    'searchModel',
    'mode' => 'resource', // 'resource'（PermissionDisplay: リソース実効権限）| 'role'（RoleParticipants: ロール参加者）
    'effectivePermissionsUrlResolver' => null, // ?Closure(\App\Models\User $user): ?string。roleモードのみ使用。null なら列自体を出さない
])

@php
    $isRoleMode = $mode === 'role';

    $headers = [
        ['key' => 'name', 'label' => __('ledger.access_and_permissions.column.user_name'), 'class' => 'min-w-[8rem]'],
        ['key' => 'email', 'label' => __('ledger.access_and_permissions.column.email'), 'class' => 'min-w-[8rem]'],
        [
            'key' => 'organizations',
            'label' => $isRoleMode
                ? __('ledger.role_participants.grounding_organizations_column')
                : __('ledger.access_and_permissions.column.organizations'),
            'class' => 'min-w-[10rem]',
        ],
        [
            'key' => 'roles',
            'label' => $isRoleMode
                ? __('ledger.role_participants.participation_column')
                : __('ledger.access_and_permissions.column.roles'),
            'class' => 'min-w-[10rem]',
        ],
    ];

    if (! $isRoleMode) {
        $headers[] = ['key' => 'permissions', 'label' => __('ledger.access_and_permissions.column.permissions'), 'class' => 'min-w-[12rem]'];
    }

    if ($isRoleMode && $effectivePermissionsUrlResolver) {
        $headers[] = ['key' => 'actions', 'label' => '', 'class' => 'whitespace-nowrap'];
    }
@endphp

<div>
    <x-mary-input
            wire:model.live.debounce.300ms="{{ $searchModel }}"
            placeholder="{{ __('ledger.access_and_permissions.search_users_placeholder') }}"
            icon="o-magnifying-glass"
            class="bg-base-200 text-base-content placeholder-base-content/50"
    />

    <div class="mt-4">
        @if ($users->isEmpty())
            <div class="alert alert-info bg-info/10 text-info-content border-info">
                <i class="fas fa-users-slash text-info"></i>
                <span>{{ __('ledger.access_and_permissions.no_users_found') }}</span>
            </div>
        @else
            <x-mary-table
                    class="table-compact w-full table-zebra overflow-x-auto"
                    :headers="$headers"
                    :rows="$users"
                    striped
            >
                @scope('cell_name', $user)
                <span class="font-medium text-base-content">{{ $user->name }}</span>
                @endscope

                @scope('cell_email', $user)
                <span class="text-base-content/80">{{ $user->email }}</span>
                @endscope

                @scope('cell_organizations', $user, $isRoleMode)
                <div class="flex flex-wrap gap-1">
                    @if ($isRoleMode)
                        @forelse($user->grounding_organizations as $organization)
                            {{-- 根拠組織は permission-model スキルのACL表示規約に従い、汎用ラベルではなく
                                 Organization::full_name（祖先込みの " > " 区切り階層文字列）をバッジに可視表示する。 --}}
                            <span class="badge badge-neutral text-neutral-content mr-1 mb-1">
                                <x-mary-icon name="o-building-office-2" class="h-3.5 w-3.5 shrink-0"/>
                                {{ $organization->full_name }}
                            </span>
                        @empty
                            <span class="text-base-content/70">{{ __('ledger.role_participants.no_grounding_organization') }}</span>
                        @endforelse
                    @else
                        @forelse($user->organizations->sortBy('name') as $organization)
                            <span class="badge badge-neutral text-neutral-content mr-1 mb-1 tooltip"
                                  data-tip="{{ $organization->full_name }}">
                                {{ $organization->name }}
                                @if($organization->pivot->is_primary)
                                    <span class="text-xs ml-1 font-bold text-info-content/80">(主)</span>
                                @endif
                            </span>
                        @empty
                            <span class="text-base-content/70">{{ __('ledger.access_and_permissions.no_organizations') }}</span>
                        @endforelse
                    @endif
                </div>
                @endscope

                @scope('cell_roles', $user, $isRoleMode)
                <div class="flex flex-wrap gap-1">
                    @if ($isRoleMode)
                        @if ($user->is_direct_participant)
                            <div class="tooltip tooltip-bottom"
                                 data-tip="{{ __('ledger.access_and_permissions.direct_role_hint') }}">
                                <x-mary-badge
                                        :value="__('ledger.role_participants.direct_participation')"
                                        icon="o-arrow-trending-up"
                                        class="badge-primary badge-sm"
                                />
                            </div>
                        @else
                            <div class="tooltip tooltip-bottom"
                                 data-tip="{{ __('ledger.access_and_permissions.inherited_role_hint') }}">
                                <x-mary-badge
                                        :value="__('ledger.role_participants.organization_participation')"
                                        icon="o-link"
                                        class="badge-neutral badge-sm"
                                />
                            </div>
                        @endif
                    @else
                        @forelse(optional($user->categorized_roles)['direct'] ?? [] as $role)
                            <div class="tooltip tooltip-bottom"
                                 data-tip="{{ __('ledger.access_and_permissions.direct_role_hint') }}">
                                <x-mary-badge
                                        :value="$role->name"
                                        icon="o-arrow-trending-up"
                                        class="badge-primary badge-sm"
                                />
                            </div>
                        @empty
                        @endforelse

                        @forelse(optional($user->categorized_roles)['inherited_from_organizations'] ?? [] as $role)
                            <div class="tooltip tooltip-bottom"
                                 data-tip="{{ __('ledger.access_and_permissions.inherited_role_hint') }}">
                                <x-mary-badge
                                        :value="$role->name"
                                        icon="o-link"
                                        class="badge-neutral badge-sm"
                                />
                            </div>
                        @empty
                        @endforelse

                        @if(empty(optional($user->categorized_roles)['direct']) && empty(optional($user->categorized_roles)['inherited_from_organizations']))
                            <span class="text-base-content/70">{{ __('ledger.access_and_permissions.no_roles_assigned') }}</span>
                        @endif
                    @endif
                </div>
                @endscope

                @if ($isRoleMode && $effectivePermissionsUrlResolver)
                    @scope('cell_actions', $user, $effectivePermissionsUrlResolver)
                    @php($effectivePermissionsUrl = $effectivePermissionsUrlResolver($user))
                    @if ($effectivePermissionsUrl)
                        {{-- UserResource::actions() / EditUser::getHeaderActions() と同じ「権限を見る」導線。
                             アイコン(o-shield-check)・色(gray)をそちらの規約に合わせる。 --}}
                        <a href="{{ $effectivePermissionsUrl }}"
                           class="btn btn-ghost btn-sm gap-1 text-sm text-base-content/80 whitespace-nowrap">
                            <x-mary-icon name="o-shield-check" class="h-4 w-4 shrink-0"/>
                            {{ __('permission.effective.view_action') }}
                        </a>
                    @endif
                    @endscope
                @endif

                @unless ($isRoleMode)
                    @scope('cell_permissions', $item)
                    <div class="flex flex-wrap gap-1">
                        @forelse(optional($item->categorized_permissions)['direct'] ?? [] as $permission)
                            <x-mary-badge
                                    :value="$permission->getLabel()"
                                    :icon="$permission->icon()"
                                    class="badge-{{ $permission->getColor() }} badge-sm mr-1 mb-1"
                            />
                        @empty
                        @endforelse

                        @forelse(optional($item->categorized_permissions)['inherited_from_organizations'] ?? [] as $permission)
                            <x-mary-badge
                                    :value="$permission->getLabel()"
                                    :icon="$permission->icon()"
                                    class="badge-{{ $permission->getColor() }} badge-sm mr-1 mb-1"
                            />
                        @empty
                        @endforelse
                    </div>
                    @endscope
                @endunless

                <x-slot:empty>
                    <x-mary-icon name="o-users"
                                 label="{{ __('ledger.access_and_permissions.no_users_found') }}"/>
                </x-slot:empty>
            </x-mary-table>

            <div class="mt-4">
                {{ $users->links() }}
            </div>
        @endif
    </div>
</div>
