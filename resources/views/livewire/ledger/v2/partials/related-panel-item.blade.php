{{-- 右の関連パネルの 1 行（#676 U4）。台帳名、更新日、呼び名、つながりの根拠、呼び名が無いときの抜粋。 --}}
<a class="mb-1 flex flex-col gap-0.5 rounded-box border border-base-300 bg-base-100 px-2.5 py-1.5 hover:border-primary"
   wire:key="ll-rel-{{ $group }}-{{ $item['id'] }}"
   href="{{ route('ledger.show', ['tenant' => $tenantForLinks, 'ledgerId' => $item['id']]) }}" target="_blank" data-ll-relpanel-item>
    <span class="flex items-center gap-1 text-xs text-base-content/60">
        <span class="min-w-0 flex-1 truncate">{{ $item['defineTitle'] }}</span>
        @if ($item['updatedAt'])
            <span class="shrink-0 font-mono">{{ $item['updatedAt'] }}</span>
        @endif
    </span>
    <span class="min-w-0 truncate text-sm font-bold"><x-ledger-v2.record-name :name="$item['name']" mode="id" /></span>
    <span class="text-xs" data-m="関連パネル: つながり"><x-ledger-v2.related-evidence :ledger="$item['ledger']" :hits="$item['hits']" /></span>
    @foreach ($item['snippets'] as $snippet)
        <span class="truncate text-xs text-base-content/60" data-ll-relsnippet>{{ $snippet }}</span>
    @endforeach
</a>
