{{-- Permissions Tab --}}
<div class="px-6 py-4 space-y-6 pb-10 min-w-0 max-w-full overflow-x-hidden">
    {{-- 1. 権限概要 --}}
    <section>
        <div class="divider text-base text-base-content/70 divider-start gap-2">
            <i class="fa-solid fa-user-shield text-primary"></i>
            {{ __('ledger.file_inspector.access.your_permissions') }}
        </div>

        <div class="card bg-base-200 border border-base-300 shadow-sm overflow-hidden">
            <div class="p-4 flex items-center justify-between bg-primary/5 border-b border-primary/10">
                <div class="flex items-center gap-3">
                    <div class="avatar placeholder">
                        <div class="bg-primary text-primary-content rounded-full w-10">
                            <span class="text-lg font-bold">{{ mb_substr(auth()->user()->name, 0, 1) }}</span>
                        </div>
                    </div>
                    <div>
                        <p class="text-sm font-bold">{{ auth()->user()->name }}
                        </p>
                        <p class="text-xs opacity-60">
                            {{ auth()->user()->email }}</p>
                    </div>
                </div>
                @php
                    $highestPerm = $this->userPermissions['folder_permission'] ?? 'none';
                    $badgeColor = match ($highestPerm) {
                        'admin' => 'error',
                        'approve' => 'warning',
                        'inspect' => 'info',
                        'write' => 'primary',
                        'read' => 'success',
                        default => 'ghost',
                    };
                @endphp
                <div class="badge badge-{{ $badgeColor }} badge-md font-bold">
                    {{ __('permission.name.' . $highestPerm) }}
                </div>
            </div>

            <div class="p-4 bg-base-100">
                <div class="grid grid-cols-2 gap-y-1 gap-x-16">
                    @foreach (['read', 'write', 'download', 'delete'] as $perm)
                        <div class="flex items-center justify-between">
                            <span class="text-sm opacity-80">{{ __('ledger.file_inspector.access.' . $perm) }}</span>
                            @if ($this->userPermissions[$perm])
                                <x-mary-icon name="o-check-circle" class="text-success w-5 h-5 shrink-0" />
                            @else
                                <x-mary-icon name="o-x-circle" class="text-base-content/20 w-5 h-5 shrink-0" />
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    </section>

    {{-- 2. 公開範囲 (サマリー) --}}
    <section>
        <div class="divider text-base text-base-content/70 divider-start gap-2">
            <i class="fa-solid fa-users-viewfinder text-info"></i>
            {{ __('ledger.file_inspector.access.org_role_settings') }}
        </div>

        <div class="grid grid-cols-2 gap-3">
            {{-- ロール — 量 + リンク誘導 --}}
            @if($this->inThisDetail)
            <div class="card bg-base-200 border border-base-300 p-3 cursor-pointer hover:bg-base-300 transition-colors tooltip"
                data-tip="{{ __('ledger.access_and_permissions.title') }}"
                wire:click="navigateToPermissionsTab">
            @elseif($this->permissionsTabUrl)
            <a href="{{ $this->permissionsTabUrl }}" target="_blank" rel="noopener noreferrer"
                class="card bg-base-200 border border-base-300 p-3 cursor-pointer hover:bg-base-300 transition-colors block tooltip"
                data-tip="{{ __('ledger.access_and_permissions.title') }}">
            @else
            <div class="card bg-base-200 border border-base-300 p-3 opacity-50">
            @endif
                <div class="flex items-center justify-between">
                    <div class="flex items-center gap-3">
                        <div class="size-9 rounded bg-primary/10 flex items-center justify-center text-primary shrink-0">
                            <x-mary-icon name="o-sparkles" class="w-5 h-5" />
                        </div>
                        <div class="flex items-baseline gap-1.5">
                            <span class="text-xs opacity-80">{{ __('ledger.access_and_permissions.roles_with_access') }}</span>
                            <span class="text-lg font-bold text-primary">{{ $this->accessRoles->count() }}</span>
                        </div>
                    </div>
                    @if($this->inThisDetail || $this->permissionsTabUrl)
                        <x-mary-icon name="o-chevron-right" class="w-5 h-5 text-base-content/30 shrink-0" />
                    @endif
                </div>
            @if($this->inThisDetail || !$this->permissionsTabUrl)
            </div>
            @else
            </a>
            @endif

            {{-- 組織 — 量 + リンク誘導 --}}
            @if($this->inThisDetail)
            <div class="card bg-base-200 border border-base-300 p-3 cursor-pointer hover:bg-base-300 transition-colors tooltip"
                data-tip="{{ __('ledger.access_and_permissions.title') }}"
                wire:click="navigateToPermissionsTab">
            @elseif($this->permissionsTabUrl)
            <a href="{{ $this->permissionsTabUrl }}" target="_blank" rel="noopener noreferrer"
                class="card bg-base-200 border border-base-300 p-3 cursor-pointer hover:bg-base-300 transition-colors block tooltip"
                data-tip="{{ __('ledger.access_and_permissions.title') }}">
            @else
            <div class="card bg-base-200 border border-base-300 p-3 opacity-50">
            @endif
                <div class="flex items-center justify-between">
                    <div class="flex items-center gap-3">
                        <div class="size-9 rounded bg-info/10 flex items-center justify-center text-info shrink-0">
                            <x-mary-icon name="o-building-office-2" class="w-5 h-5" />
                        </div>
                        <div class="flex items-baseline gap-1.5">
                            <span class="text-xs opacity-80">{{ __('ledger.access_and_permissions.organizations_with_access') }}</span>
                            <span class="text-lg font-bold text-info">{{ $this->accessOrganizations->count() }}</span>
                        </div>
                    </div>
                    @if($this->inThisDetail || $this->permissionsTabUrl)
                        <x-mary-icon name="o-chevron-right" class="w-5 h-5 text-base-content/30 shrink-0" />
                    @endif
                </div>
            @if($this->inThisDetail || !$this->permissionsTabUrl)
            </div>
            @else
            </a>
            @endif

            {{-- ユーザー — 量 + リンク誘導 --}}
            @if($this->inThisDetail)
            <div class="card bg-base-200 border border-base-300 p-3 cursor-pointer hover:bg-base-300 transition-colors tooltip"
                data-tip="{{ __('ledger.access_and_permissions.title') }}"
                wire:click="navigateToPermissionsTab">
            @elseif($this->permissionsTabUrl)
            <a href="{{ $this->permissionsTabUrl }}" target="_blank" rel="noopener noreferrer"
                class="card bg-base-200 border border-base-300 p-3 cursor-pointer hover:bg-base-300 transition-colors block tooltip"
                data-tip="{{ __('ledger.access_and_permissions.title') }}">
            @else
            <div class="card bg-base-200 border border-base-300 p-3 opacity-50">
            @endif
                <div class="flex items-center justify-between">
                    <div class="flex items-center gap-3">
                        <div class="size-9 rounded bg-success/10 flex items-center justify-center text-success shrink-0">
                            <x-mary-icon name="o-users" class="w-5 h-5" />
                        </div>
                        <div class="flex items-baseline gap-1.5">
                            <span class="text-xs opacity-80">{{ __('ledger.access_and_permissions.users_with_access') }}</span>
                            <span class="text-lg font-bold text-success">{{ $this->accessUsers->count() }}</span>
                        </div>
                    </div>
                    @if($this->inThisDetail || $this->permissionsTabUrl)
                        <x-mary-icon name="o-chevron-right" class="w-5 h-5 text-base-content/30 shrink-0" />
                    @endif
                </div>
            @if($this->inThisDetail || !$this->permissionsTabUrl)
            </div>
            @else
            </a>
            @endif
        </div>
    </section>

    {{-- 3. アクションセクション --}}
    <section>
        <div class="divider text-base text-base-content/70 divider-start gap-2">
            <i class="fa-solid fa-bolt text-warning"></i>
            {{ __('ledger.file_inspector.actions.title') }}
        </div>

        <div class="space-y-3">
            {{-- 全処理を再実行 --}}
            <div class="card bg-base-200 border border-base-300">
                <div class="p-3 flex items-center justify-between">
                    <div class="flex items-center gap-3">
                        <div class="size-9 rounded-lg bg-warning/10 flex items-center justify-center">
                            <x-mary-icon name="o-arrow-path" class="text-warning w-5 h-5" />
                        </div>
                        <div>
                            <p class="text-sm font-semibold">
                                {{ __('ledger.file_inspector.actions.retry_all') }}
                            </p>
                            <p class="text-xs opacity-60">
                                {{ __('ledger.file_inspector.actions.retry_all_description') }}
                            </p>
                        </div>
                    </div>
                    <x-mary-button wire:click="retryProcessing"
                        wire:confirm="{{ __('ledger.file_inspector.messages.retry_confirm') }}"
                        class="btn-xs btn-outline btn-warning" :disabled="!$this->userPermissions['retry']">
                        {{ __('ledger.file_inspector.actions.execute') }}
                    </x-mary-button>
                </div>
            </div>

            {{-- VLM再処理 (管理者) --}}
            @if ($this->userPermissions['is_admin'])
                <div class="card bg-base-200 border border-base-300">
                    <div class="p-3 flex items-center justify-between">
                        <div class="flex items-center gap-3">
                            <div class="size-9 rounded-lg bg-error/10 flex items-center justify-center">
                                <x-mary-icon name="o-sparkles" class="text-error w-5 h-5" />
                            </div>
                            <div>
                                <p class="text-sm font-semibold">
                                    {{ __('ledger.file_inspector.actions.vlm_retry') }}
                                </p>
                                <p class="text-xs opacity-60">
                                    {{ __('ledger.file_inspector.actions.vlm_retry_description') }}
                                </p>
                            </div>
                        </div>
                        <x-mary-button wire:click="retryVlmProcessing"
                            wire:confirm="{{ __('ledger.file_inspector.messages.vlm_retry_confirm') }}"
                            class="btn-xs btn-outline btn-error" :disabled="!$this->userPermissions['admin_retry']">
                            {{ __('ledger.file_inspector.actions.execute') }}
                        </x-mary-button>
                    </div>
                </div>
            @endif
        </div>
    </section>

    {{-- 3. 注意事項 --}}
    <div class="alert alert-ghost border border-base-300 bg-base-200/50 p-3">
        <i class="fa-solid fa-circle-info text-info"></i>
        <div class="text-xs opacity-70">
            {{ __('ledger.file_inspector.permissions.delete_notice') }}
        </div>
    </div>
</div>
