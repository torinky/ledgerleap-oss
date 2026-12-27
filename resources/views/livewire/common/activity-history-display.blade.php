<div class="min-h-[400px]">
    @php use App\Helpers\ActivityLogFormatter; @endphp
    @if(!auth()->check() || !auth()->user()->can('view', \App\Models\CustomActivity::class))
        <div class="rounded-2xl border border-base-300 bg-base-100 px-6 py-8 text-center shadow-sm">
            <p class="text-base-content/70">{{ __('ledger.activity.no_permission') }}</p>
        </div>
    @else
        <div class="relative space-y-6">
            @php
                $activityTargets = 'filterByUserId,filterByEvent,filterByDescription,filterByChannel,filterStartDate,filterEndDate,resetFilters,gotoPage,nextPage,previousPage';
            @endphp

            <x-element.loading-overlay tier="2" target="{{ $activityTargets }}" />

            <x-mary-header>
                <x-slot:actions>
                    <div class="flex flex-wrap items-center justify-end gap-2">
                        <span class="badge badge-outline badge-lg shrink-0">
                            {{ $activities->total() }}
                        </span>
                        <x-mary-button
                            label="{{ __('ledger.reset') }}"
                            wire:click="resetFilters"
                            class="btn-sm btn-ghost"
                            icon="o-arrow-path"
                        />
                    </div>
                </x-slot:actions>
            </x-mary-header>

            <x-mary-card class="border border-base-300 bg-base-100 shadow-sm">
                {{-- 6 項目を 1 行に並べると、複数選択の 3 項目（チップ・クリア・開閉矢印が同居する）が
                     既定表示ですら窮屈になり、チップが 1 個ずつ縦積みになる（2026-08-01 UIレビュー指摘）。
                     3 列にして 2 行へ折り返す。1 行目が複数選択の 3 項目、2 行目が経路（1 枠）と
                     日付範囲（2 枠、内側でさらに 2 分割）。列を増やして 1 行に詰める案は、
                     経路のラベルが切れ日付がカードからはみ出したため取り下げた --}}
                <div class="grid grid-cols-1 gap-4 xl:grid-cols-3">
                    <div>
                        {{-- 実行者・操作内容・説明は複数選択。選択肢が運用規模に比例して増えるため
                             （2026-08-01 UIレビュー指摘。description は実測で既に 66 種類）。
                             選択肢は「表示範囲に実在する値」だけに連動して絞られる（causerOptions()）--}}
                        <x-mary-choices-offline
                            label="{{ __('ledger.activity.column.causer') }}"
                            wire:model.live="filterByUserId"
                            :options="$userOptions"
                            placeholder="{{ __('ledger.all_users') }}"
                            clearable
                            searchable
                        />
                    </div>

                    <div>
                        {{-- 選択肢は render() で構築済みの固定リストなので offline 版（クライアント側で絞る）。
                             x-mary-choices の searchable はサーバ側の search() を呼ぶため使えない --}}
                        <x-mary-choices-offline
                            label="{{ __('ledger.activity.column.operation') }}"
                            :options="$this->eventOptions"
                            option-value="event"
                            option-label="label"
                            wire:model.live="filterByEvent"
                            placeholder="{{ __('ledger.all_operations') }}"
                            clearable
                        />
                    </div>

                    <div>
                        {{-- 説明は選択肢が最も多いため検索必須（実測 66 種類、運用で増える）--}}
                        <x-mary-choices-offline
                            label="{{ __('ledger.activity.column.description') }}"
                            :options="$this->descriptionOptions"
                            option-value="description"
                            option-label="label"
                            wire:model.live="filterByDescription"
                            placeholder="{{ __('ledger.all_operations') }}"
                            clearable
                            searchable
                        />
                    </div>

                    <div>
                        {{-- ADD-11a: 経路（channel）の絞り込み。選択肢が4つ固定のためセレクトでよい --}}
                        <x-mary-select
                            label="{{ __('ledger.activity.filter.channel_label') }}"
                            :options="$this->channelOptions"
                            option-value="value"
                            option-label="label"
                            wire:model.live="filterByChannel"
                            placeholder="{{ __('ledger.activity.filter.channel_all') }}"
                            allow-empty
                        />
                    </div>

                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:col-span-2">
                        <x-mary-datepicker
                            label="{{ __('ledger.activity.filter.start_date') }}"
                            wire:model.live="filterStartDate"
                            icon="o-calendar"
                            :config="['dateFormat' => 'Y-m-d', 'altFormat' => 'Y-m-d', 'showMonths' => 3, 'maxDate' => 'today', 'responsiveMonths' => ['mobile' => 1, 'desktop' => 3]]"
                        />
                        <x-mary-datepicker
                            label="{{ __('ledger.activity.filter.end_date') }}"
                            wire:model.live="filterEndDate"
                            icon="o-calendar"
                            :config="['dateFormat' => 'Y-m-d', 'altFormat' => 'Y-m-d', 'showMonths' => 3, 'responsiveMonths' => ['mobile' => 1, 'desktop' => 3]]"
                        />
                    </div>
                </div>
            </x-mary-card>

            <x-mary-card class="overflow-hidden border border-base-300 bg-base-100 shadow-sm">
                <div wire:loading wire:target="{{ $activityTargets }}">
                    <x-element.skeleton-table rows="10" cols="5" />
                </div>

                <div wire:loading.remove wire:target="{{ $activityTargets }}">
                    <x-mary-table
                        class="table-sm w-full overflow-x-auto bg-base-100"
                        :headers="$headers"
                        :rows="$activities"
                        striped
                        hover
                    >
                        @scope('cell_time', $activity)
                        {{ $activity->created_at->format('Y-m-d H:i') }}<br>
                        <span class="text-sm text-base-content/70">
                            ({{ $activity->created_at->diffForHumans() }})
                        </span>
                        @endscope

                        @scope('cell_causer', $activity)
                        {{ $this->getCauserDisplayName($activity) }}
                        @endscope

                        {{-- ADD-11b: 対象の表示名（Ledger では台帳定義名）はメタデータ層のため常に見せる。
                             詳細への遷移リンクだけが内容層であり、フォルダの READ 権限で絞る。--}}
                        @scope('cell_subject', $activity)
                        @if($this->canViewContent($activity) && $this->getSubjectDetailLink($activity))
                            <a href="{{ $this->getSubjectDetailLink($activity) }}" class="link link-primary">
                                {{ $this->getSubjectDisplay($activity) }}
                            </a>
                        @else
                            {{ $this->getSubjectDisplay($activity) }}
                        @endif
                        @endscope

                        @scope('cell_operation', $activity)
                        {{ ActivityLogFormatter::getOperationDescription($activity) }}
                        @endscope

                        {{-- ADD-11b: 内容層は 3 状態を区別して描く。
                             記録が無ければ台帳リストと同じ「データなし」を出す。
                             表示そのものは台帳リストと共通の x-ledger.empty-message に寄せてある。
                             記録はあるが権限が足りなければ鍵つきで明示し、どちらでもなければ実物を出す。
                             区別しないと「記録が無い」のか「伏せられている」のか読み取れず、
                             異常に気づくというこの画面の目的に反する。
                             内容の有無は権限と独立に決まるため、先に組み立ててから出し分ける。--}}
                        @scope('cell_changes', $activity)
                        @php
                            $changesHtml = ActivityLogFormatter::formatChanges($activity);
                            $changesContent = is_string($changesHtml) ? $changesHtml : $changesHtml->toHtml();
                        @endphp
                        @if(empty($changesContent))
                            <x-ledger.empty-message tag="span" class="inline-flex text-xs" />
                        @elseif(!$this->canViewContent($activity))
                            <span class="inline-flex items-center gap-1 text-xs text-base-content/50">
                                <x-mary-icon name="o-lock-closed" class="h-3.5 w-3.5" />
                                {{ __('ledger.activity.restricted_content') }}
                            </span>
                        @else
                            <x-expandable-content
                                :content="$changesContent"
                                max-height="6rem"
                            />
                        @endif
                        @endscope

                        {{-- ADD-11b: コメント本文も内容層。差し戻し理由などレコード固有の記述を含む。--}}
                        @scope('cell_comment', $activity)
                        @php
                            $comment = ActivityLogFormatter::formatComment($activity);
                        @endphp
                        @if(empty($comment))
                            <x-ledger.empty-message tag="span" class="inline-flex text-xs" />
                        @elseif(!$this->canViewContent($activity))
                            <span class="inline-flex items-center gap-1 text-xs text-base-content/50">
                                <x-mary-icon name="o-lock-closed" class="h-3.5 w-3.5" />
                                {{ __('ledger.activity.restricted_content') }}
                            </span>
                        @else
                            <x-expandable-content
                                :content="e($comment)"
                                max-height="4rem"
                            />
                        @endif
                        @endscope

                        <x-slot:empty>
                            <x-mary-icon name="o-cube" label="{{ __('ledger.activity.no_activities_found') }}" />
                        </x-slot:empty>
                    </x-mary-table>

                    <div class="border-t border-base-200 px-4 py-4 sm:px-6">
                        {!! $activities->links('components.common.pagination-links', ['position' => 'activity']) !!}
                    </div>
                </div>
            </x-mary-card>
        </div>
    @endif
</div>

