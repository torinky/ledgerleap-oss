{{-- 明暗の切り替え。既定は利用者メニューの 1 行。row が真なら、プロフィール v2 の「表示の設定」の行（#671）。
     同じ画面に 2 つ並ぶことがあるので、変えたら `ll-theme` で互いのスイッチをそろえる。 --}}
@php($row = $row ?? false)
<label class="{{ $row ? 'flex cursor-pointer items-center gap-3' : 'flex justify-between gap-2 cursor-pointer' }}" x-data="{
    isDark: localStorage.getItem('theme') === 'dark' || (!localStorage.getItem('theme') && window.matchMedia('(prefers-color-scheme: dark)').matches),
    toggle() {
        this.isDark = !this.isDark;
        const theme = this.isDark ? 'dark' : 'light';
        const daisyTheme = this.isDark ? '{{ config('daisyui.themes.dark') }}' : '{{ config('daisyui.themes.light') }}';
        localStorage.setItem('theme', theme);
        document.documentElement.classList.toggle('dark', this.isDark);
        document.documentElement.setAttribute('data-theme', daisyTheme);
        this.$dispatch('ll-theme', { dark: this.isDark });
    },
}" @ll-theme.window="isDark = $event.detail.dark">
    @if ($row)
        <span class="w-32 shrink-0 text-base-content/70">{{ __('ledger.navigation.dark_mode') }}</span>
        <x-mary-icon name="o-moon" class="h-4 w-4" />
    @else
        <span class="flex items-center gap-2">
            <x-mary-icon name="o-moon" class="w-4 h-4" />
            <span class="text-sm">{{ __('ledger.navigation.dark_mode') }}</span>
        </span>
    @endif
    <input type="checkbox" class="toggle toggle-sm" :checked="isDark" @change="toggle()" />
</label>
