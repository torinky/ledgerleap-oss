{{-- 記録の読むシートと全画面の本文。$full が true なら全画面（閉じるを出さない）。 --}}
@php
    $cols = $ledger->define->column_define->filter(fn ($c) => ($c->display_level ?? 1) <= 1)->take(14);
@endphp
<header class="flex-none border-b border-base-300 bg-base-100 p-4"{!! $full ? '' : ' style="padding-inline-end: 3rem"' !!} data-m="読む: 要約の帯">
    <div class="flex items-start gap-2">
        <div class="min-w-0 flex-1">
            <div class="text-sm text-base-content/60">{{ $ledger->define->title }}</div>
            <h2 class="truncate text-lg font-bold" data-m="詳細: 見出し"><x-ledger-v2.record-name :name="app(\App\Services\Ledger\RecordDisplayName::class)->describe($ledger, $cols, (string) $ledger->define->title)" mode="id" /></h2>
            <div class="mt-1 flex flex-wrap items-center gap-2 text-sm">
                <span class="badge badge-sm gap-1 {{ $ledger->status->colorClass() }}" data-m="詳細: 状態の札"><x-mary-icon :name="$ledger->status->heroicon()" class="size-3" />{{ $ledger->status->label() }}</span>
                <span>{{ $ledger->creator?->name }}</span>
                <span class="text-base-content/60">{{ $ledger->updated_at?->format('Y-m-d H:i') }}</span>
            </div>
        </div>
        {{-- 閉じるは x-v2.sheet の枠の × が持つ（自前の × は二重になるので置かない。data-m は R7 で枠に付ける）。全画面は見出しの右、×の左に置く（利用者の指摘、2026-11-14）。 --}}
        @unless ($full)
            <a class="btn btn-soft btn-sm ll-tap-secondary flex-none" href="{{ route('ledger.show', ['tenant' => tenant('id'), 'ledgerId' => $ledger->id]) }}" data-m="読む: 全画面"><x-mary-icon name="o-arrows-pointing-out" class="size-4" />全画面</a>
        @endunless
    </div>
</header>
<div class="min-h-0 flex-1 overflow-y-auto p-4" data-m="読む: 本文の項目">
    <dl class="grid grid-cols-1 gap-x-6 gap-y-3 sm:grid-cols-2">
        @foreach ($cols as $c)
            @php($v = $ledger->content[$c->id] ?? null)
            @continue(is_array($v) && ! array_is_list($v))
            <div class="min-w-0"><dt class="text-xs text-base-content/60">{{ $c->name }}</dt><dd class="break-words">{{ is_array($v) ? implode('、', $v) : $v }}</dd></div>
        @endforeach
    </dl>
</div>
<footer class="ll-glass flex flex-none items-center gap-2 border-t border-base-300 bg-base-100 p-3" data-m="読む: 操作の帯">
    <span class="flex-1"></span>
    <button type="button" class="btn btn-warning ll-tap-primary" data-m="読む: 戻す">戻す</button>
    <button type="button" class="btn btn-success ll-tap-primary" data-m="読む: 承認">{{ $ledger->status->value === 'pending_approval' ? '承認' : '承認申請' }}</button>
</footer>
