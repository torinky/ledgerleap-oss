@props(['permission'])
{{-- 権限の札（#668）。アイコンは閲覧 eye、書き込み pencil-square、点検 magnifying-glass、承認 check-badge、管理 key（モック r4-access-related の PERM_ICON）。 --}}
<span {{ $attributes->class(['badge ll-tag badge-ghost badge-sm gap-1']) }}><x-mary-icon :name="$permission->heroicon()" class="h-3.5 w-3.5" />{{ $permission->getLabel() }}</span>
