{{-- プロフィール v2 の「API キー」の節の中身（#672）。承認済みモック 内部の設計メモ（v6）。
     ダイアログは wire:ignore の部品（x-v2.confirm）で、開閉と発行した値は Alpine（resources/js/profile-api-keys.js）だけが持つ。 --}}
@php
    $limit = \App\Services\ApiKeyService::LIMIT;
    $icon = 'mt-0.5 h-4 w-4 shrink-0';
    $date = 'whitespace-nowrap font-mono tabular-nums';
    $stateClass = ['near' => 'badge-warning badge-soft ll-warn-text', 'expired' => 'badge-ghost', 'stopped' => 'badge-ghost'];
    $row = fn (\App\Models\ApiKey $key) => [
        'id' => $key->id,
        'name' => $key->name,
        'issued' => $key->created_at?->format('Y-m-d') ?? '',
        'ability' => $key->abilityLabel(),
    ];
@endphp
<div class="@container"
     x-data="llApiKeys(@js([
         'ability' => \App\Enums\TokenAbility::Read->value,
         'days' => \App\Services\ApiKeyService::DEFAULT_DAYS,
         'spaces' => $spaces,
         'space' => collect($spaces)->firstWhere('id', $spaceId)['id'] ?? $spaces[0]['id'] ?? '',
         'failed' => __('api_key.form.failed'),
     ]))">
    <x-v2.section kind="api-keys" :title="__('api_key.title')" heading-id="pf-api" aria-labelledby="pf-api" :count="$canHold ? $activeCount.'/'.$limit : null" :count-label="__('api_key.count_title', ['count' => $activeCount, 'limit' => $limit])">
    <x-slot:actions>
        <a href="{{ route('profile.api-key-guide') }}" class="btn btn-soft btn-sm ll-tap-secondary" data-m="API キー: 手順の文書"><x-mary-icon name="o-book-open" class="h-4 w-4 shrink-0" />{{ __('api_key.help.guide_link') }}</a>
        @if ($canHold)
            <button type="button" class="btn btn-primary btn-sm ll-tap-secondary" @click="openIssue()" @disabled($atLimit) @if ($atLimit) aria-describedby="pf-api-limit" @endif data-m="API キー: 発行">
                <x-mary-icon name="o-key" class="h-4 w-4 shrink-0" />{{ __('api_key.issue') }}
            </button>
        @endif
    </x-slot:actions>
    <p class="mb-3 text-sm">{{ __('api_key.lead') }}</p>

    @unless ($canHold)
        <p class="flex items-start gap-2 text-sm" data-m="API キー: 発行できない理由"><x-mary-icon name="o-information-circle" class="{{ $icon }}" />{{ __('api_key.no_role') }}</p>
    @endunless
    @if ($canHold && $atLimit)
        <p id="pf-api-limit" class="mb-3 flex items-start gap-2 text-sm" data-m="API キー: 上限の理由"><x-mary-icon name="o-information-circle" class="{{ $icon }}" />{{ __('api_key.limit', ['limit' => $limit]) }}</p>
    @endif
    @if ($expiring->isNotEmpty())
        <div class="mb-3 flex items-start gap-2 rounded-box bg-warning/10 px-3 py-2 text-sm" data-m="API キー: 期限の知らせ">
            <x-mary-icon name="o-clock" class="{{ $icon }}" />
            <p class="min-w-0 break-words"><b>{{ trans_choice('api_key.expiring', $expiring->count(), ['count' => $expiring->count()]) }}</b>
                {{ __('api_key.expiring_first', ['name' => $expiring->first()->name, 'date' => $expiring->first()->expires_at->format('Y-m-d')]) }}{{ __('api_key.expiring_advice') }}</p>
        </div>
    @endif

    @if ($total === 0)
        @if ($canHold)
            <p class="text-sm text-base-content/70" data-m="API キー: 空">{{ __('api_key.empty') }}</p>
        @endif
    @elseif ($keys->isNotEmpty())
        {{-- 広い幅: 表 --}}
        <div class="hidden overflow-hidden rounded-box border border-base-300 @3xl:block" data-m="API キー: 一覧（表）">
            <table class="table table-sm" aria-label="{{ __('api_key.list') }}">
                <thead><tr>
                    @foreach (['name', 'ability', 'issued_on', 'expires_on', 'last_used'] as $column)
                        <th scope="col">{{ __('api_key.column.'.$column) }}</th>
                    @endforeach
                    <th scope="col"><span class="sr-only">{{ __('api_key.column.actions') }}</span></th>
                </tr></thead>
                <tbody>
                    @foreach ($keys as $key)
                        <tr wire:key="api-key-row-{{ $key->id }}" class="h-[var(--ll-row-h)] {{ $key->isInactive() ? 'text-base-content/60' : '' }}">
                            <td class="w-full"><b class="line-clamp-2 min-w-24 break-words" title="{{ $key->name }}">{{ $key->name }}</b></td>
                            <td><span class="badge badge-soft badge-sm whitespace-nowrap">{{ $key->abilityLabel() }}</span></td>
                            <td class="{{ $date }}">{{ $key->created_at?->format('Y-m-d') }}</td>
                            <td><span class="{{ $date }}">{{ $key->expires_at?->format('Y-m-d') ?? __('api_key.no_expiry') }}</span>
                                @if ($key->stateLabel()) <span class="badge badge-sm whitespace-nowrap {{ $stateClass[$key->state()] }}">{{ $key->stateLabel() }}</span> @endif</td>
                            <td class="{{ $date }}">{{ $key->last_used_at?->format('Y-m-d') ?? __('api_key.unused') }}</td>
                            <td class="text-right">@include('livewire.profile.v2.partials.api-key-stop')</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{-- 狭い幅: カード --}}
        <ul class="space-y-2 @3xl:hidden" aria-label="{{ __('api_key.list') }}" data-m="API キー: 一覧（カード）">
            @foreach ($keys as $key)
                <li wire:key="api-key-card-{{ $key->id }}" class="rounded-box border border-base-300 px-3 py-2 text-sm {{ $key->isInactive() ? 'text-base-content/60' : '' }}">
                    <div class="flex items-start gap-2"><b class="line-clamp-2 min-w-0 grow break-words">{{ $key->name }}</b><span class="badge badge-soft badge-sm whitespace-nowrap">{{ $key->abilityLabel() }}</span></div>
                    <dl class="mt-1 grid grid-cols-[auto_1fr] gap-x-2 gap-y-0.5 text-xs">
                        <dt>{{ __('api_key.column.issued_on') }}</dt><dd class="{{ $date }}">{{ $key->created_at?->format('Y-m-d') }}</dd>
                        <dt>{{ __('api_key.column.expires_on') }}</dt><dd><span class="{{ $date }}">{{ $key->expires_at?->format('Y-m-d') ?? __('api_key.no_expiry') }}</span>
                            @if ($key->stateLabel()) <span class="badge badge-sm whitespace-nowrap {{ $stateClass[$key->state()] }}">{{ $key->stateLabel() }}</span> @endif</dd>
                        <dt>{{ __('api_key.column.last_used') }}</dt><dd class="{{ $date }}">{{ $key->last_used_at?->format('Y-m-d') ?? __('api_key.unused') }}</dd>
                    </dl>
                    <div class="mt-2 empty:hidden">@include('livewire.profile.v2.partials.api-key-stop')</div>
                </li>
            @endforeach
        </ul>
    @endif
    @if ($foldable)
        <button type="button" class="btn btn-soft btn-sm ll-tap-secondary mt-2" wire:click="$toggle('showInactive')" aria-expanded="{{ $showInactive ? 'true' : 'false' }}" data-m="API キー: 期限切れを畳む">
            <x-mary-icon :name="$showInactive ? 'o-chevron-up' : 'o-chevron-down'" class="h-4 w-4 shrink-0" />{{ __($showInactive ? 'api_key.hide_inactive' : 'api_key.show_inactive') }}
            <x-v2.count show-zero :value="$inactiveCount" />
        </button>
    @endif

    <div role="status">
        @if ($stoppedName !== '')
            <p class="mt-3 flex items-start gap-2 text-sm" data-m="API キー: 止めた後の知らせ"><x-mary-icon name="o-check" class="{{ $icon }}" /><span class="min-w-0 break-words">{{ __('api_key.stopped_notice', ['name' => $stoppedName]) }}</span></p>
        @endif
    </div>

    @if ($canHold || $total > 0)
        <div class="mt-4" data-m="API キー: こんなときは">
            <h3 class="flex items-center gap-2 text-sm font-semibold"><x-mary-icon :name="\App\Support\SectionIcon::of('help')" class="h-4 w-4 shrink-0" />{{ __('api_key.help.title') }}</h3>
            <dl class="mt-1 divide-y divide-base-200 text-sm">
                @foreach (['done' => 'o-archive-box', 'leak' => 'o-exclamation-triangle', 'near' => 'o-clock'] as $case => $caseIcon)
                    <div class="flex flex-wrap items-start gap-x-3 gap-y-0.5 py-2">
                        <dt class="flex w-44 items-center gap-2 font-medium"><x-mary-icon :name="$caseIcon" class="h-4 w-4 shrink-0 {{ $case === 'leak' ? 'text-warning' : 'text-base-content/70' }}" />{{ __('api_key.help.'.$case) }}</dt>
                        <dd class="min-w-0 grow basis-60">{{ __('api_key.help.'.$case.'_text') }}</dd>
                    </div>
                @endforeach
            </dl>
            <div class="mt-2 flex flex-wrap gap-2">
                <a href="{{ route('notifications.index', ['tab' => 'activity', 'kind' => 'api_key']) }}" class="btn btn-soft btn-sm ll-tap-secondary" data-m="API キー: 本人の活動履歴"><x-mary-icon name="o-clock" class="h-4 w-4 shrink-0" />{{ __('api_key.help.history_link') }}</a>
                @if ($contact)
                    <a class="btn btn-soft btn-sm ll-tap-secondary h-auto" href="mailto:{{ $contact['email'] }}" title="{{ $contact['email'] }}" data-m="API キー: メールで問い合わせ"><x-mary-icon name="o-envelope" class="h-4 w-4 shrink-0" />{{ __('ledger.profile_v2.org.contact_ask', ['name' => $contact['label']]) }}</a>
                @endif
            </div>
        </div>
    @elseif ($contact)
        <a class="btn btn-soft btn-sm ll-tap-secondary mt-3 h-auto" href="mailto:{{ $contact['email'] }}" title="{{ $contact['email'] }}" data-m="API キー: メールで問い合わせ"><x-mary-icon name="o-envelope" class="h-4 w-4 shrink-0" />{{ __('ledger.profile_v2.org.contact_ask', ['name' => $contact['label']]) }}</a>
    @endif
    </x-v2.section>

    @if ($canHold)
        @include('livewire.profile.v2.partials.api-key-dialogs')
    @endif
    <x-v2.confirm id="api-key-stop" open="stopping !== null" close="stopping = null" :title="__('api_key.stop_dialog.title')" data-m="API キー: 停止の確認のダイアログ">
        <div class="mb-3 rounded-box border border-base-300 bg-base-200 px-3 py-2 text-sm" data-m="API キー: 停止の対象">
            <b class="block break-words" x-text="stopping?.name"></b>
            <div class="mt-1 flex flex-wrap gap-x-2 text-xs text-base-content/80"><span>{{ __('api_key.column.issued_on') }}</span><span class="font-mono tabular-nums" x-text="stopping?.issued"></span><span x-text="stopping?.ability"></span></div>
        </div>
        <ul class="space-y-1 text-sm">
            <li class="flex items-start gap-2"><x-mary-icon name="o-exclamation-triangle" class="{{ $icon }} text-warning" />{{ __('api_key.stop_dialog.final') }}</li>
            <li class="flex items-start gap-2"><x-mary-icon name="o-exclamation-triangle" class="{{ $icon }} text-warning" />{{ __('api_key.stop_dialog.effect') }}</li>
            <li class="flex items-start gap-2"><x-mary-icon name="o-information-circle" class="{{ $icon }} text-base-content/70" />{{ __('api_key.stop_dialog.history') }}</li>
        </ul>
        <x-slot:actions>
            <button type="button" class="btn btn-soft ll-tap-primary" autofocus @click="stopping = null"><x-mary-icon name="o-x-mark" class="h-5 w-5 shrink-0" />{{ __('api_key.form.cancel') }}</button>
            <button type="button" class="btn btn-error ll-tap-primary" @click="confirmStop()" :disabled="busy" data-m="API キー: 止めるを実行"><x-mary-icon name="o-no-symbol" class="h-5 w-5 shrink-0" />{{ __('api_key.stop') }}</button>
        </x-slot:actions>
    </x-v2.confirm>
</div>
