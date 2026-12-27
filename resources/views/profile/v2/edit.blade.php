{{-- プロフィール（v2、#671）。承認済みモック 内部の設計メモ（v6）。ledger_v2 が ON のときだけ ProfileController が返す。旧は profile/edit.blade.php。
     スペースの外のルート。所属の無い人、スペースに入れない人も開く。 --}}
@php
    $managedByAd = $user->isManagedByAd();
    $sections = [
        'account' => __('ledger.profile_v2.account.title'),
        'org' => __('ledger.profile_v2.org.title'),
        'password' => __('ledger.profile_v2.password.title'),
        'intro' => __('ledger.profile_v2.intro.title'),
        'display' => __('ledger.profile_v2.display.title'),
        'notify' => __('ledger.profile_v2.notify.title'),
        'api' => __('api_key.title'),
        'delete' => __('ledger.profile_v2.delete.title'),
    ];
    // 案内はスペースのマイポータルに出る。入れるスペースが無い人には、出る画面が無いので節ごと出さない。
    if (! $hasSpace) {
        unset($sections['intro']);
    }
    // 保存や誤りのあとは画面ごと開き直すので、押した節から始める。
    $start = match (true) {
        $errors->userDeletion->any() => 'delete',
        $errors->updatePassword->any(), session('status') === 'password-updated' => 'password',
        default => 'account',
    };
    // 目次とカードの頭のアイコン（App\Support\SectionIcon の種類）。
    $kinds = [
        'account' => 'account', 'org' => 'affiliation', 'password' => 'password', 'intro' => 'intro',
        'display' => 'display', 'notify' => 'notifications', 'api' => 'api-keys', 'delete' => 'delete',
    ];
    $card = 'scroll-mt-16 focus:outline-none md:scroll-mt-4';
    $note = 'mt-2 flex items-start gap-2 text-sm text-base-content/80';
    $contactRole = $contact ? __($contact['super'] ? 'ledger.profile_v2.org.contact_super' : 'ledger.profile_v2.org.contact_holder') : '';
    $contactLabel = $contact && $contact['name'] !== $contactRole ? $contact['name'].'（'.$contactRole.'）' : $contactRole;
@endphp
<x-v2.page :title="__('Profile')">
    <main class="min-h-0 flex-1 overflow-y-auto px-3 pb-8 sm:px-6" data-m="プロフィール: 画面" data-ll-profile
          x-data="{
              ids: @js(array_keys($sections)), active: @js($start), heldUntil: 0, expiringKeys: @js($expiringKeys), deleting: @js($errors->userDeletion->any()),
              go(id, smooth = true) {
                  const target = document.getElementById(id);
                  this.active = id;
                  this.heldUntil = Date.now() + 900;
                  target.scrollIntoView({ block: 'start', behavior: smooth && ! matchMedia('(prefers-reduced-motion: reduce)').matches ? 'smooth' : 'instant' });
                  target.focus({ preventScroll: true });
              },
              spy() {
                  if (Date.now() < this.heldUntil) return;
                  const top = this.$root.getBoundingClientRect().top + 80;
                  const atEnd = this.$root.scrollTop > 0 && this.$root.scrollTop + this.$root.clientHeight >= this.$root.scrollHeight - 2;
                  this.active = atEnd ? this.ids.at(-1) : this.ids.findLast((id) => document.getElementById(id).getBoundingClientRect().top <= top) ?? this.ids[0];
              },
          }"
          x-init="
              // 狭い幅の札の列は横に送れるので、いまの節の札が見える位置まで動かす。
              $watch('active', (id) => { const row = $refs.chips, chip = row.querySelector(`[href='#${id}']`); row.scrollTo({ left: chip.offsetLeft - row.offsetLeft - 12 }); });
              // 手順の文書などから #api のように節を指して来たら、その節から始める。
              if (active === 'account' && ids.includes(location.hash.slice(1))) active = location.hash.slice(1);
              if (active !== 'account') $nextTick(() => go(active, false));
          "
          @ll-api-keys-expiring.window="expiringKeys = $event.detail.count"
          @scroll.passive="spy()">
        <div class="mx-auto w-full max-w-5xl">
            <h1 class="mb-4 mt-5 flex items-center gap-2 text-xl font-semibold" data-m="プロフィール: 見出し">
                <x-mary-icon name="o-user-circle" class="h-5 w-5 shrink-0" />{{ __('Profile') }}
            </h1>

            <nav aria-label="{{ __('ledger.profile_v2.toc') }}" x-ref="chips" class="sticky top-0 z-20 -mx-3 mb-3 flex gap-2 overflow-x-auto bg-base-200 px-3 py-2 sm:-mx-6 sm:px-6 md:hidden" data-m="プロフィール: 目次の札（狭い幅）">
                @foreach ($sections as $id => $label)
                    <a href="#{{ $id }}" @click.prevent="go('{{ $id }}')" class="btn btn-soft btn-sm min-h-[var(--ll-hit)] whitespace-nowrap"
                       :class="active === '{{ $id }}' && 'btn-active'" :aria-current="active === '{{ $id }}' ? 'true' : null"><x-mary-icon :name="\App\Support\SectionIcon::of($kinds[$id])" class="h-4 w-4 flex-none" />{{ $label }}@if ($id === 'api')<span class="badge badge-warning badge-soft ll-warn-text badge-xs font-mono tabular-nums" x-show="expiringKeys > 0" x-cloak title="{{ __('ledger.profile_v2.toc_expiring') }}"><span x-text="expiringKeys"></span><span class="sr-only">{{ __('ledger.profile_v2.toc_expiring') }}</span></span>@endif</a>
                @endforeach
            </nav>

            <div class="flex items-start gap-6">
                <nav aria-label="{{ __('ledger.profile_v2.toc') }}" class="sticky top-4 hidden w-52 shrink-0 md:block" data-m="プロフィール: 目次">
                    <ul class="menu menu-sm w-full rounded-box bg-base-100 p-1">
                        @foreach ($sections as $id => $label)
                            <li><a href="#{{ $id }}" @click.prevent="go('{{ $id }}')" class="min-h-[var(--ll-hit)]"
                                   :class="active === '{{ $id }}' && 'menu-active'" :aria-current="active === '{{ $id }}' ? 'true' : null"><x-mary-icon :name="\App\Support\SectionIcon::of($kinds[$id])" class="h-4 w-4 flex-none" />{{ $label }}@if ($id === 'api')<span class="badge badge-warning badge-soft ll-warn-text badge-xs font-mono tabular-nums" x-show="expiringKeys > 0" x-cloak title="{{ __('ledger.profile_v2.toc_expiring') }}"><span x-text="expiringKeys"></span><span class="sr-only">{{ __('ledger.profile_v2.toc_expiring') }}</span></span>@endif</a></li>
                        @endforeach
                    </ul>
                </nav>

                <div class="min-w-0 grow space-y-4">
                    {{-- 1 アカウント --}}
                    <x-v2.section id="account" kind="account" :title="__('ledger.profile_v2.account.title')" heading-id="pf-account" tabindex="-1" aria-labelledby="pf-account" :class="$card" data-m="アカウント: 節">
                        {{-- novalidate: 誤りはブラウザの吹き出しでなく、欄の下に出す。 --}}
                        <form method="post" action="{{ route('profile.update') }}" class="max-w-xl space-y-3" novalidate>
                            @csrf
                            @method('patch')
                            <x-profile.v2.field name="name" :label="__('ledger.profile_v2.account.name')" :value="old('name', $user->name)"
                                                :readonly="$managedByAd" autocomplete="name" required :messages="$errors->get('name')" part="アカウント: 氏名" />
                            <x-profile.v2.field name="email" :label="__('ledger.profile_v2.account.email')" :value="old('email', $user->email)" type="email"
                                                :readonly="$managedByAd" autocomplete="username" required :messages="$errors->get('email')" part="アカウント: メール" />
                            @if ($managedByAd)
                                <p class="{{ $note }}" data-m="アカウント: AD で決まる理由"><x-mary-icon name="o-lock-closed" class="mt-0.5 h-4 w-4 shrink-0" />{{ __('ledger.profile_v2.account.ad_note') }}</p>
                            @endif
                            <div class="fieldset" data-m="アカウント: ログインの後の行き先">
                                <label for="pf-landing" class="fieldset-legend text-xs">{{ __('ledger.profile_v2.account.landing') }}</label>
                                <select id="pf-landing" name="login_landing_page" class="select w-full" aria-describedby="pf-landing-hint">
                                    @foreach (\App\Enums\LoginLandingPage::cases() as $case)
                                        <option value="{{ $case->value }}" @selected(old('login_landing_page', $user->login_landing_page?->value) === $case->value)>{{ $case->label() }}</option>
                                    @endforeach
                                </select>
                                <span id="pf-landing-hint" class="text-xs text-base-content/70">{{ __('ledger.profile_v2.account.landing_hint') }}</span>
                                <x-profile.v2.error id="pf-landing-error" :messages="$errors->get('login_landing_page')" />
                            </div>
                            <x-profile.v2.save :saved="session('status') === 'profile-updated'" part="アカウント: 保存" />
                        </form>
                    </x-v2.section>

                    {{-- 2 所属とロール（閲覧のみ） --}}
                    <x-v2.section id="org" kind="affiliation" :title="__('ledger.profile_v2.org.title')" heading-id="pf-org" tabindex="-1" aria-labelledby="pf-org" :class="$card" data-m="所属: 節">
                        <dl class="space-y-3 text-sm">
                            <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1" data-m="所属: 組織の一覧">
                                <dt class="w-32 shrink-0 text-base-content/70">{{ __('ledger.profile_v2.org.organizations') }}</dt>
                                <dd class="min-w-0 grow space-y-2">
                                    @forelse ($organizations as $organization)
                                        <div class="flex flex-wrap items-center gap-2">
                                            <b class="break-words">{{ $organization->name }}</b>
                                            @if ($organization->id === $primaryOrganizationId)
                                                <span class="badge badge-primary badge-sm whitespace-nowrap" data-m="所属: 主所属の札">{{ __('ledger.profile_v2.org.primary') }}</span>
                                            @endif
                                            @if (filled($organization->description))
                                                <span class="min-w-0 break-words text-base-content/70">{{ $organization->description }}</span>
                                            @endif
                                            @can('view', $organization)
                                                <a href="{{ \App\Filament\Resources\OrganizationResource::getUrl('edit', ['record' => $organization->id]) }}" target="_blank" rel="noopener"
                                                   class="btn btn-soft btn-sm ll-tap-secondary" aria-label="{{ __('ledger.profile_v2.org.detail_label', ['name' => $organization->name]) }}" data-m="所属: 組織の詳細">
                                                    <x-mary-icon name="o-arrow-top-right-on-square" class="h-4 w-4 shrink-0" />{{ __('ledger.profile_v2.org.detail') }}
                                                </a>
                                            @endcan
                                        </div>
                                    @empty
                                        <span class="text-base-content/70" data-m="所属: 空">{{ __('ledger.profile_v2.org.empty') }}</span>
                                    @endforelse
                                </dd>
                            </div>
                            <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1" data-m="所属: ロール">
                                <dt class="w-32 shrink-0 text-base-content/70">{{ __('ledger.profile_v2.org.roles') }}</dt>
                                <dd class="flex min-w-0 grow flex-wrap gap-x-3 gap-y-1">
                                    @forelse ($roles as $role)
                                        <b class="break-words">{{ $role }}</b>
                                    @empty
                                        <span class="text-base-content/70">{{ __('ledger.profile_v2.org.roles_empty') }}</span>
                                    @endforelse
                                </dd>
                            </div>
                            @if ($ownsInformation)
                                <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1" data-m="所属: 情報オーナー">
                                    <dt class="w-32 shrink-0 text-base-content/70">{{ __('ledger.profile_v2.org.owner') }}</dt>
                                    <dd class="min-w-0 grow"><a class="link ll-hit-link" href="{{ $portalUrl }}#portal-owner">{{ __('ledger.profile_v2.org.owner_link') }}</a></dd>
                                </div>
                            @endif
                        </dl>
                        @if ($organizations->isEmpty() && $roles->isEmpty())
                            <p class="{{ $note }}" data-m="所属: 付くまでの案内"><x-mary-icon name="o-information-circle" class="mt-0.5 h-4 w-4 shrink-0" />{{ __('ledger.profile_v2.org.unplaced') }}</p>
                        @endif
                        <div class="mt-3" data-m="所属: 変更の問い合わせ先">
                            @if ($contact)
                                <p class="flex flex-wrap items-center gap-2 text-sm">{{ __('ledger.profile_v2.org.contact_lead') }}
                                    <a class="btn btn-soft btn-sm ll-tap-secondary h-auto" href="mailto:{{ $contact['email'] }}" title="{{ $contact['email'] }}" data-m="所属: メールで問い合わせ">
                                        <x-mary-icon name="o-envelope" class="h-4 w-4 shrink-0" />{{ __('ledger.profile_v2.org.contact_ask', ['name' => $contactLabel]) }}
                                    </a>
                                </p>
                            @else
                                <p class="text-sm text-base-content/80">{{ __('ledger.profile_v2.org.contact_none') }}</p>
                            @endif
                        </div>
                        @if ($user->ad_last_synced_at)
                            <div class="mt-3 flex flex-wrap items-center gap-2 border-t border-base-300 pt-3 text-sm" data-m="所属: AD 連携">
                                <x-mary-icon name="o-arrow-path" class="h-4 w-4 shrink-0 text-base-content/70" />
                                <span class="text-base-content/70">{{ __('ledger.profile_v2.org.ad_synced') }}</span>
                                <span class="font-mono tabular-nums">{{ $user->ad_last_synced_at->format('Y-m-d H:i') }}</span>
                                @if ($user->ignore_ad_org_sync_until?->isFuture())
                                    <span class="badge badge-warning badge-soft badge-sm whitespace-nowrap">{{ __('ledger.profile_v2.org.ad_manual') }}</span>
                                    <span class="font-mono text-xs tabular-nums text-base-content/70">{{ __('ledger.profile_v2.org.ad_until', ['date' => $user->ignore_ad_org_sync_until->format('Y-m-d')]) }}</span>
                                @else
                                    <span class="badge badge-success badge-soft badge-sm whitespace-nowrap">{{ __('ledger.profile_v2.org.ad_auto') }}</span>
                                @endif
                            </div>
                        @endif
                    </x-v2.section>

                    {{-- 3 パスワード --}}
                    <x-v2.section id="password" kind="password" :title="__('ledger.profile_v2.password.title')" heading-id="pf-password" tabindex="-1" aria-labelledby="pf-password" :class="$card" data-m="パスワード: 節">
                        @if ($managedByAd)
                            <p class="{{ $note }}" data-m="パスワード: AD で決まる理由"><x-mary-icon name="o-lock-closed" class="mt-0.5 h-4 w-4 shrink-0" />{{ __('ledger.profile_v2.password.ad_note') }}</p>
                        @else
                            <form method="post" action="{{ route('password.update') }}" class="max-w-xl space-y-3" novalidate>
                                @csrf
                                @method('put')
                                <x-profile.v2.field name="current_password" type="password" :label="__('Current Password')" autocomplete="current-password" required
                                                    :messages="$errors->updatePassword->get('current_password')" part="パスワード: 現在" />
                                <x-profile.v2.field name="password" id="pf-new-password" type="password" :label="__('New Password')" autocomplete="new-password" required
                                                    :messages="$errors->updatePassword->get('password')" />
                                <x-profile.v2.field name="password_confirmation" type="password" :label="__('Confirm Password')" autocomplete="new-password" required
                                                    :messages="$errors->updatePassword->get('password_confirmation')" />
                                <x-profile.v2.save :saved="session('status') === 'password-updated'" part="パスワード: 保存" />
                            </form>
                        @endif
                    </x-v2.section>

                    {{-- 4 はじめに --}}
                    @if ($hasSpace)
                    <x-v2.section id="intro" kind="intro" :title="__('ledger.profile_v2.intro.title')" heading-id="pf-intro" tabindex="-1" aria-labelledby="pf-intro" :class="$card" data-m="はじめに: 節">
                        <livewire:profile.v2.intro-reopen :portal-url="$portalUrl" />
                    </x-v2.section>
                    @endif

                    {{-- 5 表示の設定 --}}
                    <x-v2.section id="display" kind="display" :title="__('ledger.profile_v2.display.title')" heading-id="pf-display" tabindex="-1" aria-labelledby="pf-display" :class="$card" data-m="表示: 節">
                        <livewire:profile.v2.display-settings />
                    </x-v2.section>

                    {{-- 6 通知設定 --}}
                    <x-v2.section id="notify" kind="notifications" :title="__('ledger.profile_v2.notify.title')" heading-id="pf-notify" tabindex="-1" aria-labelledby="pf-notify" :class="$card" data-m="通知: 節">
                        <div class="flex flex-wrap items-center gap-3" data-m="通知: 設定の画面への道">
                            <a href="{{ route('notifications.settings', tenant() ? ['tenant' => tenant()->id] : []) }}" class="btn btn-soft ll-tap-secondary" data-m="通知: 開く">
                                <x-mary-icon name="o-bell" class="h-4 w-4 shrink-0" />{{ __('ledger.profile_v2.notify.open') }}
                            </a>
                        </div>
                    </x-v2.section>

                    {{-- 7 API キー。見出しは件数と「発行」を並べるため、部品の中に置く。 --}}
                    <div id="api" tabindex="-1" class="{{ $card }}" data-m="API キー: 節">
                        <livewire:profile.v2.api-keys :contact="$contact ? ['email' => $contact['email'], 'label' => $contactLabel] : null" :space-id="tenant()?->id" />
                    </div>

                    {{-- 8 アカウントの削除 --}}
                    <x-v2.section id="delete" kind="delete" :title="__('ledger.profile_v2.delete.title')" heading-id="pf-delete" border="border-error/40" tabindex="-1" aria-labelledby="pf-delete" :class="$card" data-m="削除: 節">
                        @if ($managedByAd)
                            <p class="{{ $note }}" data-m="削除: AD の案内"><x-mary-icon name="o-lock-closed" class="mt-0.5 h-4 w-4 shrink-0" /><span class="min-w-0 break-words">{{ __('ledger.profile_v2.delete.ad_note', [
                                'contact' => $contact
                                    ? __('ledger.profile_v2.delete.ad_contact', ['role' => $contactRole, 'name' => $contact['name'] === $contactRole ? '' : $contact['name'], 'email' => $contact['email']])
                                    : __('ledger.profile_v2.delete.ad_contact_none'),
                            ]) }}</span></p>
                        @else
                            <p class="mb-3 text-sm">{{ __('ledger.profile_v2.delete.lead') }}</p>
                            <button type="button" class="btn btn-error btn-soft ll-tap-secondary" @click="deleting = true" data-m="削除: ボタン">
                                <x-mary-icon name="o-trash" class="h-4 w-4 shrink-0" />{{ __('ledger.profile_v2.delete.open') }}
                            </button>
                        @endif
                    </x-v2.section>
                </div>
            </div>
        </div>

        @unless ($managedByAd)
            <x-v2.confirm id="profile-delete" open="deleting" close="deleting = false" :title="__('ledger.profile_v2.delete.title')" data-m="削除: 確認のダイアログ">
                <p class="mb-3 text-sm text-base-content/80">{{ __('ledger.profile_v2.delete.confirm') }}</p>
                <form id="profile-delete-form" method="post" action="{{ route('profile.destroy') }}" novalidate>
                    @csrf
                    @method('delete')
                    <x-profile.v2.field name="password" id="pf-delete-password" type="password" :label="__('Password')" autocomplete="current-password" required
                                        :messages="$errors->userDeletion->get('password')" />
                </form>
                <x-slot:actions>
                    <button type="button" class="btn btn-soft ll-tap-primary" autofocus @click="deleting = false"><x-mary-icon name="o-x-mark" class="h-5 w-5 shrink-0" />{{ __('ledger.profile_v2.delete.cancel') }}</button>
                    <button type="submit" form="profile-delete-form" class="btn btn-error ll-tap-primary"><x-mary-icon name="o-trash" class="h-5 w-5 shrink-0" />{{ __('ledger.profile_v2.delete.submit') }}</button>
                </x-slot:actions>
            </x-v2.confirm>
        @endunless
    </main>
</x-v2.page>
