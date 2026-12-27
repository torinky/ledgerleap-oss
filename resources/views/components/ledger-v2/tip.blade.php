@props(['label', 'btnClass' => ''])
{{-- 説明を開くボタン（#636 案 D）。指を乗せる、Tab で移る、押す（押すと固定。もう一度押すか Esc、外を押すと閉じる）。
     枠も面も付けない情報の見た目のまま。focus の輪だけ出す。名前（label）は読み上げ用。
     ワークフローの名前の隣のアイコンと、段のアイコンで共用する。 --}}
<span {{ $attributes->class(['relative inline-flex align-middle']) }}
      x-data="{ shown: false, pinned: false,
          place() { this.$nextTick(() => requestAnimationFrame(() => { const p = this.$refs.panel; p.style.left = '0px'; const r = p.getBoundingClientRect(); const over = r.right - (window.innerWidth - 8); if (over > 0) { p.style.left = Math.max(-(this.$el.getBoundingClientRect().left - 8), -over) + 'px'; } })); },
          open() { this.shown = true; this.place(); },
          shut() { if (! this.pinned) { this.shown = false; } },
          close() { this.pinned = false; this.shown = false; } }"
      @mouseenter="open()" @mouseleave="shut()"
      @focusin="open()" @focusout="if (! $el.contains($event.relatedTarget)) shut()"
      @keydown.escape.window="close()" @click.outside="close()">
    <button type="button" class="ll-tip-btn {{ $btnClass }}" aria-label="{{ $label }}" :aria-expanded="shown ? 'true' : 'false'"
            @click="pinned = ! pinned; if (pinned) { open(); } else { shown = false; }">{{ $slot }}</button>
    <div x-ref="panel" x-show="shown" x-cloak role="tooltip" data-ll-tip-panel
         class="absolute left-0 top-full z-30 mt-1 w-max max-w-[min(20rem,calc(100vw-1rem))] rounded-box border border-base-300 bg-base-100 p-3 text-sm font-normal shadow-md">{{ $panel }}</div>
</span>
