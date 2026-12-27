{{-- 下部バーのインジケータ（必須、エラー、変更、送信中）。広い幅の下部バーと狭い幅の下部バーが同じものを使う（#531 の最終案）。
     アイコン + ラベル + 数字。ラベルはフォーム幅 600px 以上で出す。600px 未満はアイコン + 数字で、ラベルは title と aria-label が担う。
     必須は 768px 以上で棒（5rem）を足し、必須の語は外す。色は一貫させる: 必須未は黄、そろえば緑 + チェック、変更と送信中は青、エラーは赤。
     幅の収まり方は form.blade.php の sbFitRun（data-fit）が決める。$narrow が true のとき、data 属性の末尾に -m を付ける。 --}}
@php($s = ($narrow ?? false) ? '-m' : '')
<span class="ll-sb-inds">
    <span role="status" class="ll-ind ll-tap-secondary" :class="[allDone() ? 'll-ind-done' : 'll-ind-todo', celebrate && 'll-celebrate']"
          :title="mustTitle()" :aria-label="mustTitle()" data-ll-form-progress{{ $s }}>
        <x-mary-icon name="o-check-circle" class="h-4 w-4" x-show="allDone()" x-cloak />
        <x-mary-icon name="o-flag" class="h-4 w-4" x-show="! allDone()" />
        <span class="ll-ind-lbl ll-ind-lbl-must">{{ __('ledger.form_v2.required_progress_label') }}</span>
        <span class="tabular-nums"><span x-text="reqDone()"></span>/<span x-text="reqTotal()"></span></span>
        <progress class="progress ll-ind-meter" :class="allDone() ? 'progress-success' : 'progress-warning'" :value="reqDone()" :max="Math.max(reqTotal(), 1)" aria-hidden="true"></progress>
    </span>
    <button type="button" class="ll-ind ll-ind-err ll-tap-secondary" x-show="submitted && ! validationSummaryOpen && validationErrorCount > 0" x-cloak
            @click="$dispatch('toggle-validation-summary')" :title="@js(__('ledger.form_v2.chip_error')) + ' ' + validationErrorCount" :aria-label="@js(__('ledger.form_v2.chip_error')) + ' ' + validationErrorCount"
            data-ll-form-show-errors{{ $s }}>
        <x-mary-icon name="o-exclamation-triangle" class="h-4 w-4" />
        <span class="ll-ind-lbl">{{ __('ledger.form_v2.chip_error') }}</span>
        <span class="tabular-nums" x-text="validationErrorCount"></span>
    </button>
    <span role="status" class="ll-ind ll-ind-info ll-ind-changes ll-tap-secondary" x-show="changedTotal() > 0" x-cloak
          :title="@js(__('ledger.form_v2.indicator_changed')) + ' ' + changedTotal()" :aria-label="@js(__('ledger.form_v2.indicator_changed')) + ' ' + changedTotal()"
          data-ll-bar-changed{{ $s }}>
        <x-mary-icon name="o-pencil" class="h-4 w-4" />
        <span class="ll-ind-lbl">{{ __('ledger.form_v2.indicator_changed') }}</span>
        <span class="tabular-nums" x-text="changedTotal()"></span>
    </span>
    {{-- 送信中は、幅 600px 未満では主ボタンの「送信中 n」が担う（CSS で隠す）。押せない理由は「⋯」のシートの先頭にも出る。 --}}
    <span role="status" class="ll-ind ll-ind-info ll-ind-upload ll-tap-secondary" x-show="uploadingTotal() > 0" x-cloak
          :title="@js(__('ledger.form_v2.indicator_sending_title')).replace(':count', uploadingTotal())" :aria-label="@js(__('ledger.form_v2.indicator_sending_title')).replace(':count', uploadingTotal())"
          data-ll-upload-block>
        <span class="loading loading-spinner loading-xs shrink-0"></span>
        <span class="ll-ind-lbl">{{ __('ledger.form_v2.upload_sending_short') }}</span>
        <span class="tabular-nums" x-text="uploadingTotal()"></span><span class="ll-ind-lbl">{{ __('ledger.form_v2.unit_count') }}</span>
    </span>
</span>
