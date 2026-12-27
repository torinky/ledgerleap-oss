{{-- 記録の詳細（全画面）の v2（G2-b3、#636。R4-1 のモック 内部の設計メモ）。
     ledger_v2 が ON のとき Livewire\Ledger\Show がこのビューを返す。旧は livewire/ledger/show.blade.php。
     本文は行の展開と同じ部品（RecordBody と ledger-v2.record-body の variant=page）。表示レベルと開閉は、見出しの下の道具の帯（ledger-v2.detail-tools）が決める。
     操作の帯は画面の下に固定。ワークフローの操作は RecordActions が状態と権限で決め、押すと WorkflowActionHost が実行する。
     閲覧者（編集もワークフローの権限も無い人）には、リストに戻るだけが出る。 --}}
@php
    use App\Enums\WorkflowStatus;
    use App\Services\Ledger\RecordActions;
    use App\Services\Ledger\RecordBody;
    use App\Services\Ledger\ReturnReason;
    use App\Support\LedgerListUrl;

    $user = auth()->user();
    $tenantId = (string) (tenant('id') ?? $ledgerRecord->tenant_id);
    $define = $ledgerDefineRecord;
    $workflowEnabled = (bool) $define->workflow_enabled;
    $status = $ledgerRecord->status;
    $historyTabTitle = $workflowEnabled ? __('ledger.tab.workflow_history') : __('ledger.history_title');

    $body = $canView ? app(RecordBody::class)->forRecord($ledgerRecord, 'page', $highlight) : null;
    $recordName = $body['recordName'] ?? null;
    $actions = $canView ? app(RecordActions::class)->forUser($user, $ledgerRecord) : [];
    $returnReason = $canView ? app(ReturnReason::class)->forLedger($ledgerRecord) : null;
    $progress = $canView && $workflowEnabled && $define->folder ? $ledgerRecord->getRequiredRolesProgressDetails() : [];
    // 見出しのワークフローの段と証跡。閲覧の権限が無い人には作らない（上の canView）。
    $wfEvidence = $canView && $workflowEnabled && $status && $status !== WorkflowStatus::NONE ? app(\App\Services\Ledger\WorkflowEvidence::class)->forLedger($ledgerRecord, $progress) : null;

    // 操作の帯。閲覧者に出さないための判定は、一覧と通知のドロワーと同じ権限（ledgerUpdate、create）を使う。
    $canUpdate = $canView && $user->can('ledgerUpdate', $define);
    $canCreate = $canView && $user->can('create', [\App\Models\Ledger::class, $define]);
    $locked = $ledgerRecord->isLocked();
    // 一覧へ戻ったとき、元の記録の行へ送って目立たせる（focus は一覧の JS が読み、使い終えたら URL から外す）。
    $listUrl = LedgerListUrl::byDefine($define->id, $tenantId, ['focus' => $ledgerRecord->id]);
    $activeImportRunId = $canUpdate ? app(\App\Services\Ledger\LedgerImportActivityService::class)->activeRunFor((int) $define->id)?->id : null;
    $hasBar = $canView;

    $statusBadge = $status?->colorClass() ?? 'badge-ghost';
    // 機密度の印（公開のときは出さない）。編集の画面の見出しと同じ部品と判定。継承元の編集へのリンクは、定義の更新権限がある人にだけ出す。
    $confidentiality = $canView ? \App\Services\ConfidentialityLevelService::getEffectiveLevel($define) : null;
    $confidentiality = $confidentiality && ($confidentiality['level'] ?? 'public') !== 'public' ? $confidentiality : null;
    $canEditConfidentiality = $canView && $user->can('update', $define);
@endphp
<div class="flex min-h-0 flex-1 flex-col" data-ll-detail-v2
     @click="const a = $event.target.closest('[data-ll-back-list]'); if (a) { if (fromNewTab()) { $event.preventDefault(); backOpener = a; backOpen = true; closeFailed = false; } else { forgetNewTab(); } }"
     x-data="{
         // 18 の矢印で新しいタブに開いた詳細か。目印のクエリ（?opened=tab）を読んで URL から外し、sessionStorage に持つ。
         // 目印は sessionStorage（タブごと）に持つので、行の矢印から開いたタブにしか付かない。履歴の件数（history.length）は、ブラウザーによって新しいタブでも 1 にならないので見ない。
         // 目印が無い、または読めないときは、確認を出さず今までどおり。このタブで一覧へ移るときは、目印を消す。
         backOpen: false, backOpener: null, closeFailed: false,
         backKey: 'll.detail.opened.{{ (int) $ledgerRecord->id }}',
         fromNewTab() { try { return window.sessionStorage.getItem(this.backKey) === '1'; } catch (e) { return false; } },
         forgetNewTab() { try { window.sessionStorage.removeItem(this.backKey); } catch (e) { /* 消せなくても、一覧へ移る */ } },
         closeThisTab() { window.close(); setTimeout(() => { if (! window.closed) { this.closeFailed = true; } }, 300); },
         activeTab: @js($selectedTab),
         loadedTabs: @js($loadedTabs),
         relatedCount: @js($relatedCount),
         nameOut: false,
         barOpen: false,
         init() {
             try {
                 if (new URL(window.location.href).searchParams.get('opened') === 'tab') {
                     window.sessionStorage.setItem(this.backKey, '1');
                     // Livewire が読み込みの直後に URL を自分の版へ書き戻すので、少し待ってから、もう一度外す。
                     const strip = () => { const u = new URL(window.location.href); if (u.searchParams.has('opened')) { u.searchParams.delete('opened'); window.history.replaceState(window.history.state, '', u); } };
                     strip();
                     setTimeout(strip, 800);
                 }
             } catch (e) { /* sessionStorage が使えなければ、判別できないので確認を出さない */ }
             // 見出しが画面の上へ出たら、道具の帯の左にレコード名と状態を出す（#636 S2、AP-D22）。
             const head = this.$root.querySelector('[data-ll-detail-head]');
             if (head && 'IntersectionObserver' in window) {
                 new IntersectionObserver(([e]) => { this.nameOut = ! e.isIntersecting && e.boundingClientRect.top < (e.rootBounds?.top ?? 0); }, { root: this.$root.querySelector('main') }).observe(head);
             }
             $wire.$watch('selectedTab', (value) => { this.activeTab = value; this.markLoaded(value); this.updateUrl(value); });
             $wire.$watch('relatedCount', (value) => { this.relatedCount = value; });
         },
         isLoaded(tab) { return this.loadedTabs.includes(tab); },
         markLoaded(tab) { if (! this.loadedTabs.includes(tab)) { this.loadedTabs.push(tab); } },
         updateUrl(tab) { const url = new URL(window.location.href); url.searchParams.set('tab', tab); window.history.replaceState({}, '', url); },
         switchTab(tab) {
             if (this.activeTab === tab) { return; }
             this.activeTab = tab;
             this.updateUrl(tab);
             if (! this.isLoaded(tab)) { this.markLoaded(tab); $wire.call('notifyTabChange', tab); }
         },
     }" x-cloak>
    @include('livewire.ledger.partials.ledger-state-store')

    <main class="min-h-0 flex-1 overflow-y-auto px-3 pt-3 md:px-5" style="padding-bottom: calc(var(--ll-db-h, 0px) + 1.5rem); scroll-padding-bottom: calc(var(--ll-db-h, 0px) + 1rem)">
        <div class="w-full">
            @unless ($canView)
                <div class="alert alert-warning" role="alert" data-m="詳細: 権限なし"><x-mary-icon name="o-lock-closed" class="h-5 w-5" />{{ __('ledger.v2_detail.no_access') }}</div>
            @else
                {{-- パンくず。広い幅は階層、狭い幅は 1 つ上だけ。行き先は新一覧。 --}}
                @php
                    $crumbs = collect($breadcrumbs)->map(fn ($folder) => ['name' => $folder->name, 'url' => LedgerListUrl::byFolder($folder->id, $tenantId)])->all();
                    $crumbs[] = ['name' => (string) $define->title, 'url' => $listUrl];
                    $parent = $crumbs[count($crumbs) - 1];
                @endphp
                <nav class="breadcrumbs text-sm" aria-label="{{ __('ledger.v2_detail.breadcrumb') }}" data-m="詳細: パンくず" data-ll-focus-dim>
                    <ul class="hidden sm:flex">
                        @foreach ($crumbs as $crumb)
                            <li><a href="{{ $crumb['url'] }}" class="link link-hover" @if ($crumb['url'] === $listUrl) data-ll-back-list @endif>{{ $crumb['name'] }}</a></li>
                        @endforeach
                    </ul>
                    <ul class="sm:hidden">
                        <li><a href="{{ $parent['url'] }}" class="link link-hover" @if ($parent['url'] === $listUrl) data-ll-back-list @endif><x-mary-icon name="o-arrow-left" class="h-4 w-4" />{{ $parent['name'] }}</a></li>
                    </ul>
                </nav>

                {{-- 見出し：レコード名、状態、バージョン、更新者、更新日時 --}}
                <div class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-2" data-m="詳細: 見出し" data-ll-detail-head data-ll-focus-dim>
                    <div class="flex items-center gap-1.5"><h1 class="text-xl font-semibold" data-ll-detail-name>@if ($recordName)<x-ledger-v2.record-name :name="$recordName" mode="full" />@else{{ (string) $define->title }}@endif</h1>
                        @if ($wfEvidence)
                            <x-ledger-v2.tip :label="__('ledger.v2_detail.workflow_icon_label')" data-ll-wf-icon>
                                <x-mary-icon name="o-arrow-path-rounded-square" class="h-5 w-5 opacity-80" />
                                <x-slot:panel>
                                    <b class="font-semibold">{{ __('ledger.v2_detail.workflow_icon_title') }}</b>
                                    <div class="mt-1 text-xs opacity-80">{{ __('ledger.v2_detail.workflow_icon_note') }}</div>
                                </x-slot:panel>
                            </x-ledger-v2.tip>
                        @endif
                    </div>
                    @if ($confidentiality)
                        <x-ledger.confidentiality-stamp
                            :level="$confidentiality['level']"
                            :label="$confidentiality['label']"
                            :scopes="$confidentiality['scope_labels']"
                            :tenant-id="tenant('id')"
                            :source-type="$canEditConfidentiality ? ($confidentiality['source']['type'] ?? null) : null"
                            :source-name="$confidentiality['source']['name'] ?? null"
                            :source-id="$canEditConfidentiality ? ($confidentiality['source']['id'] ?? null) : null"
                            :source-path="$confidentiality['source_path'] ?? null"
                            :inherited="$confidentiality['inherited']" />
                    @endif
                    @if ($workflowEnabled && $status)
                        <span class="badge ll-tag badge-soft gap-1 {{ $statusBadge }}" data-m="詳細: 状態の札"><x-mary-icon :name="$status->heroicon()" class="h-3.5 w-3.5" />{{ $status->label() }}</span>
                        <x-ledger-v2.workflow-steps :evidence="$wfEvidence" :updater="$ledgerRecord->modifier" :updated-at="$ledgerRecord->updated_at->format('Y-m-d H:i')" />
                    @endif
                    <span class="text-sm opacity-70">{{ __('ledger.version') }} <span class="font-mono tabular-nums">{{ $ledgerRecord->version }}</span></span>
                    @if ($ledgerRecord->modifier)
                        <span class="inline-flex items-center gap-1 text-sm"><x-mary-icon name="o-user" class="h-4 w-4 opacity-70" /><span class="sr-only">{{ __('ledger.modified_by') }}</span><x-ledger.user-card-popover :user="$ledgerRecord->modifier" /></span>
                    @endif
                    <span class="font-mono text-sm tabular-nums opacity-70"><x-mary-icon name="o-clock" class="mr-1 inline h-4 w-4" /><span class="sr-only">{{ __('common.updated_at') }}</span>{{ $ledgerRecord->updated_at->format('Y-m-d H:i') }}</span>
                </div>

                <x-ledger.import-running-notice :run-id="app(\App\Services\Ledger\LedgerImportActivityService::class)->activeRunFor((int) $define->id)?->id" />

                {{-- 道具の帯。見出しの下、種別のタブの上に 1 本（全タブ共通。#636 S1）。 --}}
                <x-ledger-v2.detail-tools :sections="$body['sections']" :display-level="$displayLevel">
                    <x-slot:ident>
                        <span class="truncate" data-ll-detail-ident-name>@if ($recordName)<x-ledger-v2.record-name :name="$recordName" mode="full" />@else{{ (string) $define->title }}@endif</span>
                        @if ($workflowEnabled && $status)
                            <span class="badge ll-tag badge-soft badge-sm gap-1 flex-none {{ $statusBadge }}" data-m="本文: レコード名（帯）の状態"><x-mary-icon :name="$status->heroicon()" class="h-3 w-3" />{{ $status->label() }}</span>
                        @endif
                    </x-slot:ident>
                </x-ledger-v2.detail-tools>

                {{-- タブ。wire:ignore は、Alpine の状態を Livewire の再描画で壊さないため。 --}}
                <div wire:ignore class="relative mt-3" data-ll-tabs-scroller data-ll-focus-dim
                     x-data="{ tl: false, tr: false,
                         upd() { const t = this.$refs.tl; this.tl = t.scrollLeft > 1; this.tr = t.scrollLeft + t.clientWidth < t.scrollWidth - 1; },
                         go(d) { const t = this.$refs.tl; t.scrollBy({ left: d * t.clientWidth * 0.6, behavior: 'smooth' }); } }"
                     x-init="$nextTick(() => upd()); new ResizeObserver(() => upd()).observe($refs.tl)">
                    {{-- はみ出すときは、送りの棒を見せず、端の薄いぼかしと ‹ › の送りのボタンで続きを示す。指、ホイール、矢印キーの送りは効いたまま。 --}}
                    <div role="tablist" aria-label="{{ __('ledger.v2_detail.tabs') }}" class="tabs tabs-lift ll-tabs-join flex-nowrap overflow-x-auto" data-m="詳細: タブ"
                         x-ref="tl" @scroll.passive="upd()"
                         :style="{ maskImage: 'linear-gradient(to right, ' + (tl ? 'transparent, #000 2.5rem' : '#000, #000 0') + ', ' + (tr ? '#000 calc(100% - 2.5rem), transparent' : '#000 100%, #000') + ')', WebkitMaskImage: 'linear-gradient(to right, ' + (tl ? 'transparent, #000 2.5rem' : '#000, #000 0') + ', ' + (tr ? '#000 calc(100% - 2.5rem), transparent' : '#000 100%, #000') + ')' }">
                        @foreach ([['details', 'o-document-text', __('ledger.tab.details')], ['history', 'o-list-bullet', $historyTabTitle], ['activity', 'o-clock', __('ledger.tab.activity_history')], ['permissions', 'o-shield-check', __('ledger.tab.access_and_permissions')], ['related', 'o-link', __('ledger.tab.related')]] as [$key, $icon, $label])
                            <button type="button" role="tab" class="tab inline-flex flex-nowrap items-center gap-1 whitespace-nowrap"
                                    :class="{ 'tab-active': activeTab === '{{ $key }}' }" :aria-selected="activeTab === '{{ $key }}' ? 'true' : 'false'"
                                    @click="switchTab('{{ $key }}')">
                                <x-mary-icon :name="$icon" class="h-4 w-4" />{{ $label }}
                                @if ($key === 'related')
                                    <span class="badge badge-neutral badge-sm" x-cloak x-show="relatedCount > 0" x-text="relatedCount"></span>
                                @endif
                            </button>
                        @endforeach
                    </div>
                    <button type="button" class="btn btn-ghost btn-xs btn-square absolute left-0 top-1/2 z-10 -translate-y-1/2" x-cloak x-show="tl" tabindex="-1" aria-label="{{ __('ledger.v2_detail.tabs_scroll_prev') }}" @click="go(-1)" data-ll-tabs-prev><x-mary-icon name="o-chevron-left" class="h-4 w-4" /></button>
                    <button type="button" class="btn btn-ghost btn-xs btn-square absolute right-0 top-1/2 z-10 -translate-y-1/2" x-cloak x-show="tr" tabindex="-1" aria-label="{{ __('ledger.v2_detail.tabs_scroll_next') }}" @click="go(1)" data-ll-tabs-next><x-mary-icon name="o-chevron-right" class="h-4 w-4" /></button>
                </div>

                {{-- 基本情報 --}}
                <section x-show="activeTab === 'details'" class="ll-tabs-panel bg-base-100 border-base-300 rounded-box p-4 space-y-4" data-ll-detail-panel="details">
                    {{-- 差し戻しの理由と、承認済みなのに点検が済んでいない警告。あるときだけ、見出しの下に囲みで出す。進み具合と証跡は、見出しの段のアイコン。 --}}
                    @if ($wfEvidence)
                        @php
                            $leftInspect = collect($progress['inspection']['pending_roles'] ?? [])->map(fn ($r) => $r->name)->filter()->implode('、');
                            $rolesIncomplete = $status === WorkflowStatus::APPROVED && ((! ($progress['inspection']['is_all_completed'] ?? true)) || (! ($progress['approval']['is_all_completed'] ?? true)));
                        @endphp
                        @if ($rolesIncomplete)
                            <div class="flex items-center gap-1.5 rounded-box border-l-4 border-error bg-base-200 px-3 py-2 text-sm font-bold text-error" role="alert" data-ll-roles-warning>
                                <x-mary-icon name="o-exclamation-triangle" class="h-4 w-4 shrink-0" />{{ $leftInspect !== '' ? __('ledger.v2_detail.roles_warning', ['roles' => $leftInspect]) : __('ledger.workflow.required_roles_not_completed') }}
                            </div>
                        @endif
                        @if ($returnReason)
                            <div class="flex items-start gap-2 rounded-box border-l-4 border-base-300 bg-base-200 px-3 py-2 text-sm" data-m="詳細: 差し戻しの理由" data-ll-return-reason>
                                <x-mary-icon name="o-arrow-uturn-left" class="mt-0.5 h-4 w-4 flex-none" />
                                <div class="min-w-0">
                                    <div class="text-xs opacity-70">{{ __('ledger.v2_detail.return_reason') }}　{{ __('ledger.v2_detail.returned_by_at', ['name' => $returnReason['by'], 'at' => $returnReason['at']]) }}</div>
                                    <div class="whitespace-pre-line break-words">{{ $returnReason['reason'] !== '' ? $returnReason['reason'] : __('ledger.v2_detail.return_reason_none') }}</div>
                                </div>
                            </div>
                        @endif
                    @endif

                    @if ($define->detail_description)
                        {{-- 開閉は、まとまりの見出しと同じ矢印と Alpine の開閉（details は Livewire の再描画で開いた状態が消える）。 --}}
                        <div class="rounded-box border border-base-300 bg-base-100 p-3" data-m="詳細: 説明と手引き" x-data="{ descOpen: false }" :class="descOpen && 'is-open'" data-ll-description>
                            <button type="button" class="ll-rb-sec-toggle flex w-full items-center gap-2 font-semibold" @click="descOpen = ! descOpen"
                                    :aria-expanded="descOpen ? 'true' : 'false'" aria-controls="ll-detail-description">
                                <x-mary-icon name="o-chevron-right" class="ll-rb-sec-chevron" />
                                <x-mary-icon name="o-information-circle" class="h-4 w-4" />{{ __('common.description') }} / {{ __('ledger.guideline') }}
                            </button>
                            @php
                                $detailDescriptionHtml = app(App\Services\AutoLinkService::class)->convert(
                                    app(Spatie\LaravelMarkdown\MarkdownRenderer::class)->toHtml($define->detail_description), null, $define);
                            @endphp
                            <div id="ll-detail-description" x-show="descOpen" x-collapse x-cloak>
                                <div class="prose prose-sm mt-3 max-w-none border-t border-base-300 pt-3">{!! $detailDescriptionHtml !!}</div>
                            </div>
                        </div>
                    @endif

                    {{-- 本文。表示レベルは帯が決める。JS が項目を隠すので、morph に触らせない（版が変わると key が替わる）。 --}}
                    <div data-m="詳細: 本文の項目" wire:ignore wire:key="detail-body-{{ $ledgerRecord->id }}-{{ $ledgerRecord->version }}-{{ $ledgerRecord->updated_at?->timestamp }}">
                        @include('components.ledger-v2.record-body', ['body' => $body, 'variant' => 'page', 'level' => $displayLevel, 'tenantId' => $tenantId])
                    </div>
                </section>

                {{-- 履歴。初回の訪問まで DOM に足さない。 --}}
                <section x-show="activeTab === 'history'" x-cloak class="ll-tabs-panel bg-base-100 border-base-300 rounded-box p-4" data-ll-detail-panel="history">
                    @if ($this->isTabLoaded('history'))
                        <livewire:ledger.ledger-history-manager :ledgerId="$ledgerRecord->id" :displayLevel="$displayLevel" :highlight="$highlight" :v2="true"
                            wire:key="history-v2-{{ $ledgerRecord->id }}" />
                    @else
                        <x-v2.tab-skeleton />
                    @endif
                </section>

                <section x-show="activeTab === 'activity'" x-cloak class="ll-tabs-panel bg-base-100 border-base-300 rounded-box p-4" data-ll-detail-panel="activity">
                    @if ($this->isTabLoaded('activity') && app()->environment() !== 'testing')
                        <livewire:common.activity-history-v2 :resourceId="$ledgerRecord->id" resourceType="Ledger" :includeRelatedResources="true" :hiddenColumns="['subject']" wire:key="activity-v2-{{ $ledgerRecord->id }}" />
                    @elseif (! $this->isTabLoaded('activity'))
                        <x-v2.tab-skeleton />
                    @endif
                </section>

                <section x-show="activeTab === 'permissions'" x-cloak class="ll-tabs-panel bg-base-100 border-base-300 rounded-box p-4" data-ll-detail-panel="permissions">
                    @if ($this->isTabLoaded('permissions') && app()->environment() !== 'testing')
                        <livewire:common.v2.permission-display :resourceId="$ledgerRecord->id" resourceType="Ledger" surface="tab" wire:key="permissions-v2-{{ $ledgerRecord->id }}" />
                    @elseif (! $this->isTabLoaded('permissions'))
                        {{-- タブを開いてから本物が描かれるまでの待ち。開いた瞬間に出す（Alpine が先にパネルを開く） --}}
                        <x-v2.access-skeleton />
                    @endif
                </section>

                <section x-show="activeTab === 'related'" x-cloak class="ll-tabs-panel bg-base-100 border-base-300 rounded-box p-4" data-ll-detail-panel="related">
                    @if ($this->isTabLoaded('related'))
                        <livewire:ledger.v2.related-ledgers :ledgerId="$ledgerRecord->id" :displayLevel="$displayLevel" :levelControl="false" wire:key="related-v2-{{ $ledgerRecord->id }}" />
                    @else
                        <x-v2.related-skeleton />
                    @endif
                </section>
            @endunless
        </div>
    </main>

    @if ($hasBar)
        {{-- 操作の帯（画面の下に固定）。左は移動、右はこの記録に対する操作。 --}}
        <footer class="ll-glass ll-form-savebar ll-sb ll-db flex flex-none border-t border-base-300" aria-label="{{ __('ledger.v2_detail.actions') }}" data-m="詳細: 操作の帯" data-ll-detail-bar
                :data-open="barOpen ? '' : null"
                x-init="const ro = new ResizeObserver(() => $root.style.setProperty('--ll-db-h', $el.offsetHeight + 'px')); ro.observe($el)">
            {{-- 狭い幅（1024px 未満）の上段: 「リストに戻る」は常に左に出し、残りの操作は右の取っ手で引き上げる。 --}}
            <div class="ll-db-top">
                <a href="{{ $listUrl }}" class="btn btn-soft btn-sm ll-tap-secondary flex-none" data-m="詳細: リストに戻る（狭い幅）" data-ll-back-narrow data-ll-back-list><x-mary-icon name="o-arrow-left" class="h-4 w-4" />{{ __('common.back_to_list') }}</a>
                <button type="button" class="ll-db-handle btn btn-ghost min-w-0 flex-1 ll-tap-primary" style="min-height: 56px" aria-controls="ll-db-row" @click="barOpen = ! barOpen" :aria-expanded="barOpen ? 'true' : 'false'" data-m="詳細: 引き上げの取っ手">
                    <x-mary-icon name="o-chevron-up" class="h-5 w-5 transition-transform" ::class="barOpen && 'rotate-180'" />{{ __('ledger.v2_detail.bar_handle') }}
                </button>
            </div>
            <div id="ll-db-row" class="ll-db-row relative flex w-full flex-nowrap items-center gap-2">
                <div class="ll-sb-left flex flex-nowrap items-center gap-2">
                    <a href="{{ $listUrl }}" class="btn btn-soft btn-sm ll-tap-secondary ll-db-wide" data-m="詳細: リストに戻る" data-ll-back-list><x-mary-icon name="o-arrow-left" class="h-4 w-4" />{{ __('common.back_to_list') }}</a>
                    @if ($canCreate)
                        <a href="{{ route('ledger.duplicate', ['tenant' => $tenantId, 'ledgerId' => $ledgerRecord->id]) }}" class="btn btn-soft btn-sm ll-tap-secondary ll-db-wide" data-m="詳細: この内容で新規作成"><x-mary-icon name="o-document-duplicate" class="h-4 w-4" />{{ __('ledger.duplicate_from_this') }}</a>
                    @endif
                    {{-- 狭い幅は、この 2 つを「その他の操作」に畳む（引き上げた中で届く）。 --}}
                    <div class="ll-db-more relative" x-data="{ menu: false }">
                        <button type="button" class="btn btn-soft btn-sm btn-square ll-tap-secondary ll-icon-btn" aria-controls="ll-db-more-menu" :aria-expanded="menu ? 'true' : 'false'" @click="menu = ! menu" @keydown.escape="menu = false"
                                aria-label="{{ __('ledger.v2_detail.bar_more') }}" title="{{ __('ledger.v2_detail.bar_more') }}" data-m="詳細: その他"><x-mary-icon name="o-ellipsis-horizontal" class="h-5 w-5" /></button>
                        <ul id="ll-db-more-menu" x-show="menu" x-cloak @click.outside="menu = false" @keydown.escape.window="menu = false" class="menu absolute bottom-full left-0 mb-2 w-60 rounded-box border border-base-300 bg-base-100 shadow-lg" data-m="詳細: その他のメニュー">
                            @if ($canCreate)
                                <li><a href="{{ route('ledger.duplicate', ['tenant' => $tenantId, 'ledgerId' => $ledgerRecord->id]) }}" data-ll-duplicate-narrow><x-mary-icon name="o-document-duplicate" class="h-4 w-4" />{{ __('ledger.duplicate_from_this') }}</a></li>
                            @endif
                        </ul>
                    </div>
                </div>
                <div class="ll-sb-sp grow" data-gap-ok="主の操作は帯の右端"></div>
                <div class="flex flex-nowrap items-center justify-end gap-2">
                    @foreach ($actions as $action)
                        <button type="button" class="btn ll-tap-primary {{ $action === 'return' ? 'btn-warning' : 'btn-success' }}"
                                data-m="詳細: {{ ['request_approval' => '承認申請', 'approve' => '承認', 'return' => '戻す', 'claim' => '引き受ける'][$action] ?? $action }}"
                                data-ll-detail-action="{{ $action }}"
                                @click="$dispatch('ll-reader-action', { action: @js($action), ledgerId: {{ (int) $ledgerRecord->id }}, tenantId: @js($tenantId) })">
                            <x-mary-icon :name="['request_approval' => 'o-check-badge', 'approve' => 'o-check-circle', 'return' => 'o-arrow-uturn-left', 'claim' => 'o-hand-raised'][$action] ?? 'o-check'" class="h-5 w-5" />{{ ['request_approval' => __('ledger.workflow.request_approval_short'), 'approve' => __('ledger.workflow.approve'), 'return' => __('ledger.workflow.return_to_draft_short'), 'claim' => __('ledger.workflow.claim_action')][$action] ?? $action }}
                        </button>
                    @endforeach
                    @if ($canUpdate && ! $locked)
                        <x-ledger.edit-link :href="route('ledger.edit', ['tenant' => $tenantId, 'ledgerId' => $ledgerRecord->id, 'from' => 'detail'])" data-ll-no-sheet :run-id="$activeImportRunId" color="btn-primary" class="ll-tap-primary" data-m="詳細: 編集する"><x-mary-icon name="o-pencil" class="h-5 w-5" />{{ __('common.edit') }}</x-ledger.edit-link>
                    @elseif ($canUpdate && $locked)
                        {{-- 押せない理由は、ボタンの近くに文でも出す（aria-disabled。ツールチップはタッチでも長押しで見える）。 --}}
                        <span class="tooltip tooltip-top" data-tip="{{ __('ledger.v2_detail.edit_locked') }}" data-m="詳細: 編集するの理由">
                            <button type="button" class="btn ll-tap-primary" aria-disabled="true" data-ll-edit-locked @click.prevent><x-mary-icon name="o-lock-closed" class="h-5 w-5" />{{ __('common.edit') }}<span class="sr-only">（{{ __('ledger.v2_detail.edit_locked') }}）</span></button>
                        </span>
                    @endif
                </div>
            </div>
        </footer>
    @endif

    {{-- 操作の実行（コメントのダイアログ、承認者の選択）と、添付の閲覧、ロールバックの確認。 --}}
    {{-- 新しいタブで開いた詳細から「リストに戻る」を押したとき（18 の矢印で開き、そのタブで移動していないとき）だけ出す確認。
         一覧は元のタブに残っているので、このタブを閉じるのを主にする。Esc とフォーカスの戻し先は、他の v2 の確認（x-v2.confirm）と同じ。 --}}
    <x-v2.confirm id="ll-detail-back" open="backOpen" close="backOpen = false; backOpener?.focus()" role="dialog" title="{{ __('ledger.v2_detail.back_new_tab_title') }}" data-ll-detail-back-dialog>
        <p class="text-sm">{{ __('ledger.v2_detail.back_new_tab_body') }}</p>
        <p class="mt-2 text-sm text-warning" x-show="closeFailed" x-cloak role="status" data-ll-detail-back-failed>{{ __('ledger.v2_detail.back_close_failed') }}</p>
        <x-slot:actions>
            <div class="flex w-full flex-col-reverse gap-2 @[600px]:flex-row @[600px]:flex-wrap @[600px]:justify-end">
                <button type="button" class="btn btn-soft w-full ll-tap-secondary @[600px]:w-auto" @click="backOpen = false" data-ll-back-cancel><x-mary-icon name="o-x-mark" class="h-5 w-5" />{{ __('ledger.v2_detail.back_cancel') }}</button>
                <a href="{{ $listUrl }}" class="btn btn-soft w-full ll-tap-secondary @[600px]:w-auto" @click="forgetNewTab()" data-ll-back-here><x-mary-icon name="o-arrow-left" class="h-5 w-5" />{{ __('ledger.v2_detail.back_open_here') }}</a>
                <button type="button" class="btn btn-primary w-full ll-tap-secondary @[600px]:w-auto" @click="closeThisTab()" data-ll-back-close autofocus><x-mary-icon name="o-x-circle" class="h-5 w-5" />{{ __('ledger.v2_detail.back_close_tab') }}</button>
            </div>
        </x-slot:actions>
    </x-v2.confirm>

    <livewire:ledger.v2.workflow-action-host :ledger-record="$ledgerRecord" wire:key="wf-host-{{ $ledgerRecord->id }}" />
    <livewire:attached-file.file-inspector :isInLedgerDetailPage="true" :detailLedgerId="(int) $ledgerRecord->id" />
    <livewire:ledger.rollback-confirm-modal :v2="true" />
    @if ($canView && $this->isTabLoaded('related'))
        {{-- 関連レコードの行（別の記録）から開く右のドロワーと、編集のシート。台帳リストと同じ部品。行の操作の対象は行の記録で、今の記録ではない（#668 案 R5）。
             承認の実行は上の workflow-action-host が合図の記録 ID で受ける。添付は上の file-inspector が受ける。 --}}
        <livewire:ledger.v2.related-panel wire:key="related-v2-related-panel" />
        <x-ledger-v2.link-panel />
        <x-ledger-v2.read-pane :tenant="$tenantId" :actions="true" :related="true" />
        @if (config('ledgerleap.features.ledger_v2'))
            <livewire:ledger.v2.form-sheet-host wire:key="related-v2-form-sheet-host" />
        @endif
    @endif
</div>
