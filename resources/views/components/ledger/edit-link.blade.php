@props([
    'href',
    'target' => null,
    'runId' => null,
    'color' => 'btn-neutral',
    'tooltip' => true,
])

{{-- 編集ボタン（#501 §2.6）。CSV 取り込みの実行中は警告の色にし、押すと確認を出す。
     「それでも編集する」は今までと同じリンク先（target を含む）を開く。取り込んだ人の名前は出さない。
     ボタンの見た目は案内であって統制ではない（保存の時点の判定はサーバ側）。 --}}
@if (empty($runId))
    <a href="{{ $href }}" @if ($target) target="{{ $target }}" @endif
        {{ $attributes->class(['btn', $color]) }}>{{ $slot }}</a>
@else
    <div class="inline-block" data-testid="edit-link-import-running">
        <div @class(['tooltip' => $tooltip, 'tooltip-right' => $tooltip]) @if ($tooltip) data-tip="{{ __('ledger.import_edit.running_tip', ['id' => $runId]) }}" @endif>
            {{-- 確認のダイアログはレイアウトに 1 つだけある（x-ledger.import-edit-confirm） --}}
            <button type="button"
                x-data
                @click="$dispatch('open-import-edit-confirm', { href: @js($href), target: @js($target), runId: @js($runId) })"
                {{ $attributes->except('data-tip')->class(['btn', 'btn-warning']) }}>{{ $slot }}</button>
        </div>
    </div>
@endif
