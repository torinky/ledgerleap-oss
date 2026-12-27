{{-- 入力画面のプレビュー（#542 X8）の上の帯と透かし。モック v13 の pvBar と pvCanvas。
     帯はプレビューであることと、プレビューに使うレコードの選択を持つ。端末の幅の切り替えは外（編集の画面のシート）が持つ。
     透かしは押せず、読み上げない。色は base-content、不透明度 0.09（Q18）。
     帯の地は base-100、プレビューの印は info の下線と文字（外の破線の枠も info）にする。帯を info で塗ると、枠と同じ色になりテーマ（特にダーク）で目に刺さる。帯の文字が要件を負う（透かしは装飾）。
     受け取る変数: $previewRecords, $recordId（FormPreview の公開プロパティ）。 --}}
<header class="absolute inset-x-0 top-0 z-[60] flex items-center gap-2 border-b-4 border-info bg-base-100 px-3 text-base-content" style="height: var(--ll-topbar-h)" data-ll-preview-band>
    <span class="inline-flex shrink-0 items-center gap-1 text-base font-black tracking-widest text-info"><x-mary-icon name="o-eye" class="h-5 w-5 shrink-0" />{{ __('ledger.define_v2.preview.word') }}</span>
    <span class="order-last min-w-0 truncate text-sm text-base-content/70 max-[1100px]:hidden" data-ll-preview-hint>{{ __('ledger.define_v2.preview.hint') }}</span>
    <span class="flex min-w-0 items-center gap-2">
        <label class="flex min-w-0 items-center gap-1 text-sm">
            <x-mary-icon name="o-document-text" class="h-4 w-4 shrink-0" /><span class="max-md:hidden">{{ __('ledger.define_v2.preview.record') }}</span>
            <select class="select select-sm h-[max(var(--ll-hit),2rem)] w-40 min-w-0 text-base-content max-sm:w-32" aria-label="{{ __('ledger.define_v2.preview.record_aria') }}"
                    wire:change="selectRecord($event.target.value)" data-ll-preview-record>
                <option value="0" @selected($recordId === 0)>{{ __('ledger.define_v2.preview.record_new') }}</option>
                @php($listed = collect($previewRecords)->pluck('id')->all())
                @if ($recordId > 0 && ! in_array($recordId, $listed, true))
                    <option value="{{ $recordId }}" selected>#{{ $recordId }}</option>
                @endif
                @foreach ($previewRecords as $record)
                    <option value="{{ $record['id'] }}" @selected($recordId === $record['id'])>{{ $record['label'] }}</option>
                @endforeach
            </select>
        </label>
        <label class="flex items-center gap-1 text-sm max-md:hidden">
            <x-mary-icon name="o-magnifying-glass" class="h-4 w-4 shrink-0" /><span class="sr-only">{{ __('ledger.define_v2.preview.record_find') }}</span>
            <input type="search" inputmode="numeric" class="input input-sm h-[max(var(--ll-hit),2rem)] w-24 text-base-content" placeholder="{{ __('ledger.define_v2.preview.record_find_ph') }}"
                   wire:model="recordQuery" wire:keydown.enter="findRecord" data-ll-preview-find>
        </label>
    </span>
</header>
{{-- 記録の選択や定義の受け取りで往復しているあいだ、画面を薄くして読み込み中を出す（短い往復ではちらつかないよう遅らせる）。 --}}
<div class="absolute inset-0 z-[55] hidden items-center justify-center bg-base-100/60 pt-[var(--ll-topbar-h)]" wire:loading.flex.delay.short wire:target="selectRecord,findRecord,applyDraft,tryValidate" role="status" data-ll-preview-loading>
    <span class="loading loading-spinner loading-lg text-info" aria-hidden="true"></span><span class="sr-only">{{ __('ledger.define_v2.preview.record_loading') }}</span>
</div>
<div class="pv-watermark" aria-hidden="true" data-ll-preview-watermark>
    @foreach ([[8, 10], [48, 30], [8, 58], [52, 82]] as [$left, $top])
        <span style="left: {{ $left }}%; top: {{ $top }}%">{{ __('ledger.define_v2.preview.word') }}</span>
    @endforeach
</div>
