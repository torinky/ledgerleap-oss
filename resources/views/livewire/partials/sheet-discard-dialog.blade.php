{{-- シートやダイアログを閉じるとき、入力があれば捨てるかを尋ねる確認（H4）。親のフォームの x-data（ask、tryClose）を使う。
     native の <dialog>（showModal）。囲い込み、背後の inert、閉じたあとの戻り先を持つ。破壊的なので persistent（背景のクリックと枠の × は無い）。Esc は「入力に戻る」と同じ。 --}}
<x-v2.confirm id="ll-sheet-discard" open="ask" close="ask = false" title="{{ __('ledger.define_v2.edit.leave_title') }}" class="backdrop-blur" data-ll="discard">
    <p class="text-sm">{{ __('ledger.define_v2.edit.discard_body') }}</p>
    <x-slot:actions>
        <button type="button" class="btn btn-ghost" @click="ask = false" autofocus><x-mary-icon name="o-arrow-left" class="h-4 w-4"/>{{ __('ledger.define_v2.edit.discard_stay') }}</button>
        <button type="button" class="btn btn-warning" @click="ask = false; {{ ! empty($leaveUrl) ? 'window.location.href = '.\Illuminate\Support\Js::from($leaveUrl) : '$wire.close()' }}" data-ll="discard-ok"><x-mary-icon name="o-trash" class="h-4 w-4"/>{{ __('ledger.define_v2.edit.discard_ok') }}</button>
    </x-slot:actions>
</x-v2.confirm>
