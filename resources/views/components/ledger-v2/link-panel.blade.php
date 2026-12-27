{{-- 外部リンクの行き先パネル（モック v15 の #linkpanel、#514）。
     一覧の記録のセルにある外部リンク（このシステムの外のホストを指す AutoLink）を押すと、移動の前にここへ出す。
     内部の番号リンク（/l/ の横断検索）と、同じホストへのリンク、修飾キーつきのクリックは対象にしない。
     旧一覧と共有のセルは変えず、新一覧の中のクリックを捕まえるだけにする。サーバは使わない（URL は押したリンクのもの）。 --}}
<div x-data="{
         open: false,
         url: '',
         isExternal(a) {
             const href = a.getAttribute('href') || '';
             if (! /^https?:\/\//i.test(href)) return false;
             let u;
             try { u = new URL(href, location.href); } catch (e) { return false; }
             if (u.host === location.host) return false;
             if (u.pathname === '/l' || u.pathname.startsWith('/l/')) return false;
             return true;
         },
         intercept(e) {
             if (e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
             const a = e.target.closest('a');
             if (! a || ! a.closest('[data-ledger-define-section]') || ! this.isExternal(a)) return;
             e.preventDefault();
             this.url = a.href;
             this.open = true;
             // キーボード利用者のために、開いたら「開く」へフォーカスを移す。
             this.$nextTick(() => this.$refs.go?.focus());
         },
         go() {
             window.open(this.url, '_blank', 'noopener,noreferrer');
             this.open = false;
         },
     }"
     @click.window.capture="intercept($event)"
     x-effect="$store.layers.sync('linkpanel', open, () => { open = false }, { el: $refs.panel, restore: true })"
     data-ll-linkpanel>
    <aside x-show="open" x-cloak x-ref="panel"
           x-transition:enter="ll-anim" x-transition:enter-start="ll-anim-pop-from" x-transition:enter-end="ll-anim-pop-to"
           x-transition:leave="ll-anim" x-transition:leave-start="ll-anim-pop-to" x-transition:leave-end="ll-anim-pop-from"
           class="ll-glass is-active fixed inset-x-0 top-24 z-[80] mx-auto w-[min(420px,calc(100%-24px))] overflow-hidden rounded-box border border-base-300 shadow-2xl"
           role="dialog" aria-labelledby="ll-linkpanel-title" tabindex="-1">
        <div class="flex items-center gap-2 border-b border-base-300 px-3 py-2">
            <x-mary-icon name="o-link" class="h-5 w-5 shrink-0" />
            <span id="ll-linkpanel-title" class="min-w-0 flex-1 truncate text-sm font-bold">{{ __('ledger.v2_link.title') }}</span>
            <button type="button" class="btn btn-ghost btn-sm btn-square ll-tap-secondary ll-icon-btn" @click="open = false"
                    aria-label="{{ __('ledger.v2_link.close') }}" data-ll-linkpanel-close>
                <x-mary-icon name="o-x-mark" class="h-5 w-5" />
            </button>
        </div>
        <div class="space-y-2 px-4 py-3">
            <p class="text-xs font-bold text-base-content/70">{{ __('ledger.v2_link.external_target') }}</p>
            <div class="flex items-center gap-2 rounded-box border border-base-300 bg-base-100 px-2.5 py-1.5">
                <span class="badge badge-outline badge-sm shrink-0">{{ __('ledger.v2_link.external_badge') }}</span>
                <div class="min-w-0 flex-1">
                    <div class="truncate text-sm font-bold" x-text="url" :title="url" data-ll-linkpanel-url></div>
                    <div class="text-xs text-base-content/60">{{ __('ledger.v2_link.new_tab') }}</div>
                </div>
                <button type="button" x-ref="go" class="btn btn-primary btn-sm ll-tap-secondary shrink-0" @click="go()" data-ll-linkpanel-go>{{ __('ledger.v2_link.open') }}</button>
            </div>
            <p class="text-xs text-base-content/60">{{ __('ledger.v2_link.external_note') }}</p>
        </div>
    </aside>
</div>
