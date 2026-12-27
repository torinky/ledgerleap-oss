{{-- v2 部品: permission-label。権限の段を、アイコンと語で出す。何ができるかはツールチップに出す。文で説明しない。 --}}
@props(['permission', 'tip' => 'tooltip-left'])
<span {{ $attributes->class(['tooltip', $tip]) }} data-tip="{{ __('ledger.folder_permission.can_'.$permission->value) }}" tabindex="0"><span class="flex items-center gap-1 whitespace-nowrap text-xs"><x-mary-icon :name="$permission->heroicon()" class="h-3.5 w-3.5 flex-none" />{{ $permission->label() }}</span></span>
