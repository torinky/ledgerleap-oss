{{-- 添付の列（新しいフォーム、F5、モック v1.4 の「添付」）。
     FilePond は落とす、選ぶ、アップロードだけを担う（根を落とす枠だけに畳む。ledger-form-v2.css の .ll-fp）。
     一覧は FilePond の外に Alpine で描く（resources/js/ledgerFormFiles.js）。保存済みの行はサーバが渡し、今回の追加は FilePond のイベントで増える。
     処理の状態は、5 秒おきに refreshAttachmentStates で取り直す（待ちか処理中の行があるあいだだけ）。
     外す予定の欄と取り下げは F6、撮影は F9（#531）。添付待ち（取り込み）は、この下の別枠（pending-attachments）に出す。
     全体を wire:ignore で囲む（Alpine の状態を、Livewire の再描画で壊さない）。
     受け取る変数: $column、$cid、$pendingAttachments。 --}}
@php
    $t = __('ledger.form_v2.files');
    // 列の制約（#565）。設定の無い列は、全体の上限だけで断り、制約の文を出さない。
    $filesType = $column->getInputType();
    $limits = $filesType instanceof \App\Models\ColumnTypes\FilesType ? $filesType : new \App\Models\ColumnTypes\FilesType;
    $limitText = $limits->constraintText();
@endphp
<div class="files-box" wire:ignore wire:key="ll-files-{{ $cid }}" data-ll-files="{{ $cid }}" @ll-attachments-saved.window="if ($event.detail.formId === componentId) onSaved()"
     x-data="llFormFiles({ columnId: {{ $cid }}, componentId: @js($this->getId()), rows: @js($this->formAttachmentRows($cid)), maxKb: {{ $limits->maxSizeKb() }}, accept: @js($limits->acceptedMimeTypes()), acceptLabel: @js($limits->acceptLabel()), maxFiles: @js($limits->maxFiles), t: @js($t), preview: @js(($mode ?? '') === 'preview') })">
    {{-- アイコンは、Blade で 1 度だけ描いて、Alpine が名前で引く（アイコンの形を JS に書かない）。 --}}
    <div hidden x-ref="icons">
        @foreach (['x-mark', 'arrow-down-tray', 'arrow-path', 'clock', 'exclamation-triangle', 'document', 'document-text', 'table-cells', 'archive-box', 'squares-2x2', 'arrow-uturn-left', 'list-bullet', 'plus-circle', 'chevron-down', 'chevron-up'] as $iconName)
            <span data-icon="{{ $iconName }}"><x-mary-icon name="o-{{ $iconName }}" /></span>
        @endforeach
    </div>

    {{-- 1. FilePond の落とす枠。ラベルは FilePond の labelIdle に渡す。 --}}
    <template x-ref="idle">
        <span class="ll-fp-idle">
            <x-mary-icon name="o-cloud-arrow-up" class="ll-fp-cloud" />
            <span class="ll-fp-text"><span class="ll-fp-title">{{ $t['drop_title'] }}</span></span>
            <span class="filepond--label-action ll-fp-pick btn btn-outline ll-tap-secondary">
                <x-mary-icon name="o-arrow-up-tray" class="h-4 w-4" />{{ $t['pick'] }}
            </span>
        </span>
    </template>
    <div class="ll-fp" data-ll-fp>
        <input type="file" x-ref="input" id="ll-in-{{ $cid }}" multiple aria-label="{{ $column->name }}"
               @if ($limitText) aria-describedby="ll-files-limit-{{ $cid }}" @endif>
    </div>
    @if ($limitText)
        <p class="mt-1 text-sm text-base-content/70" id="ll-files-limit-{{ $cid }}" data-ll-files-limit>{{ $limitText }}</p>
    @endif

    {{-- 1b. 撮影（狭い幅だけ。カメラが使えると確かめられたときだけ出す。写真は FilePond の追加経路へ流す） --}}
    <div class="mt-2 @[600px]:hidden" x-show="camera" x-cloak data-ll-files-camera>
        <input type="file" class="hidden" accept="image/*" capture="environment" x-ref="camera" @change="takePhoto($event)" tabindex="-1" aria-hidden="true">
        <button type="button" class="btn btn-outline w-full gap-1 ll-tap-secondary" @click="preview || $refs.camera.click()">
            <x-mary-icon name="o-camera" class="h-4 w-4" />{{ $t['take_photo'] }}
        </button>
    </div>

    {{-- 2. 件数（アイコンと数字）と、並べ方の切替 --}}
    <div class="files-sum" x-show="items.length" x-cloak>
        <span class="badge border-base-300 bg-base-300 text-base-content badge-sm gap-1 font-mono tabular-nums" x-show="counts.saved" role="img" tabindex="0"
              :aria-label="t.count_saved.replace(':count', counts.saved)" :title="t.count_saved.replace(':count', counts.saved)">
            <span x-html="icon('archive-box')" class="ll-fi"></span>{{ $t['label_saved'] }}<b x-text="counts.saved"></b>
        </span>
        <span class="badge badge-info badge-soft badge-sm gap-1 font-mono tabular-nums" x-show="counts.added" role="img" tabindex="0"
              :aria-label="t.count_added.replace(':count', counts.added)" :title="t.count_added.replace(':count', counts.added)">
            <span x-html="icon('plus-circle')" class="ll-fi"></span>{{ $t['label_added'] }}<b x-text="counts.added"></b>
        </span>
        <span class="badge border-base-300 bg-base-300 text-base-content badge-sm gap-1 font-mono tabular-nums" x-show="counts.busy" role="img" tabindex="0"
              :aria-label="t.count_busy.replace(':count', counts.busy)" :title="t.count_busy.replace(':count', counts.busy)">
            <span class="loading loading-spinner loading-xs"></span><b x-text="counts.busy"></b>
        </span>
        <span class="badge badge-error badge-soft badge-sm gap-1 font-mono tabular-nums" x-show="counts.err" role="img" tabindex="0"
              :aria-label="t.count_error.replace(':count', counts.err)" :title="t.count_error.replace(':count', counts.err)">
            <span x-html="icon('exclamation-triangle')" class="ll-fi"></span><b x-text="counts.err"></b>
        </span>
        <span class="ll-seg ml-1" role="group" aria-label="{{ $t['view_mode'] }}" x-show="items.length >= 3">
            <button type="button" class="ll-seg-btn ll-tap-secondary" :class="currentView === 'list' && 'is-active'" @click="view = 'list'"
                    :aria-pressed="currentView === 'list'" aria-label="{{ $t['view_list'] }}" title="{{ $t['view_list'] }}">
                <span x-html="icon('list-bullet')" class="ll-fi"></span></button>
            <button type="button" class="ll-seg-btn ll-tap-secondary" :class="currentView === 'grid' && 'is-active'" @click="view = 'grid'"
                    :aria-pressed="currentView === 'grid'" aria-label="{{ $t['view_grid'] }}" title="{{ $t['view_grid'] }}">
                <span x-html="icon('squares-2x2')" class="ll-fi"></span></button>
        </span>
    </div>

    {{-- 3a. 一覧（1 ファイル 1 カード。幅は 24rem まで、余る面では複数列） --}}
    <ul class="file-list" x-show="currentView === 'list'" x-cloak role="list">
        <template x-for="item in shown" :key="item.key">
            <li class="file-row" :class="[item.isNew && 'is-new', (item.failed || item.group === 'err') && 'st-err']">
                <button type="button" class="file-thumb" @click="open(item)" :disabled="item.isNew"
                        :aria-label="t.open_named.replace(':name', item.name)">
                    <img x-show="thumbOf(item)" :src="thumbOf(item)" alt="" loading="lazy" class="file-thumb-in">
                    <span class="file-tile" x-show="!thumbOf(item)" :data-kind="kind(item)" :class="isSkeleton(item) && 'is-skel'">
                        <span x-html="icon(tileIcon(item))"></span><b x-text="extLabel(item)"></b>
                    </span>
                </button>
                <div class="file-main">
                    <button type="button" class="file-name" @click="open(item)" :disabled="item.isNew" x-text="item.name" :title="item.name"></button>
                    <div class="file-meta">
                        <span class="font-mono" x-show="item.sizeText" x-text="item.sizeText"></span>
                        <span x-show="item.isNew && item.pct === null && !item.failed">{{ $t['unsaved'] }}</span>
                        <span x-show="!item.isNew && item.by" class="inline-flex flex-wrap gap-x-1.5">
                            <span x-text="item.by"></span><span class="whitespace-nowrap" x-text="item.at"></span></span>
                    </div>
                    <progress class="progress progress-info w-full" x-show="item.pct !== null" :value="item.pct ?? 0" max="100"
                              :aria-label="item.name"></progress>
                </div>
                <div class="file-act">
                    <a class="btn btn-ghost btn-xs btn-square ll-tap-secondary" x-show="item.download && item.pct === null" :href="item.download" target="_blank" rel="noopener"
                       aria-label="{{ $t['download'] }}" title="{{ $t['download'] }}"><span x-html="icon('arrow-down-tray')" class="ll-fi"></span></a>
                    <button type="button" class="btn btn-ghost btn-xs btn-square ll-tap-secondary" @click="remove(item)"
                            :aria-label="t.remove_named.replace(':name', item.name)" :title="item.pct !== null ? t.cancel_upload : (item.isNew ? t.cancel_add : t.remove)">
                        <span x-html="icon('x-mark')" class="ll-fi"></span></button>
                </div>
                <div class="file-stat" role="status" x-show="item.pct !== null || item.failed || item.group"
                     :class="item.failed || item.group === 'err' ? 'is-err' : (item.group === 'busy' || item.pct !== null ? 'is-busy' : 'is-wait')"
                     :title="item.tip || ''">
                    {{-- 記号と語は 1 つの塊にする（狭い幅で、記号だけが 1 行に取り残されないように）。 --}}
                    <span class="file-stat-text">
                        <span class="loading loading-spinner loading-xs shrink-0" x-show="item.group === 'busy' || item.pct !== null"></span>
                        <span x-show="stateIcon(item)" x-html="icon(stateIcon(item) || 'clock')" class="ll-fi shrink-0"></span>
                        <span x-text="stateLabel(item)"></span>
                    </span>
                    <button type="button" class="btn btn-ghost btn-xs gap-1 ll-tap-secondary" x-show="item.group === 'err' && item.id" @click="retry(item)">
                        <span x-html="icon('arrow-path')" class="ll-fi"></span>{{ $t['retry'] }}</button>
                    <button type="button" class="btn btn-ghost btn-xs gap-1 ll-tap-secondary" x-show="item.failed && ! item.rejected" @click="retryUpload(item)">
                        <span x-html="icon('arrow-path')" class="ll-fi"></span>{{ $t['retry_upload'] }}</button>
                </div>
            </li>
        </template>
    </ul>

    {{-- 3b. サムネイルを並べる --}}
    <ul class="file-grid" x-show="currentView === 'grid'" x-cloak role="list">
        <template x-for="item in shown" :key="item.key">
            <li class="file-card" :class="[item.isNew && 'is-new', (item.failed || item.group === 'err') && 'st-err']">
                <button type="button" class="file-card-img" @click="open(item)" :disabled="item.isNew"
                        :aria-label="t.open_named.replace(':name', item.name)">
                    <img x-show="thumbOf(item)" :src="thumbOf(item)" alt="" loading="lazy" class="file-thumb-in">
                    <span class="file-tile" x-show="!thumbOf(item)" :data-kind="kind(item)" :class="isSkeleton(item) && 'is-skel'">
                        <span x-html="icon(tileIcon(item))"></span><b x-text="extLabel(item)"></b>
                    </span>
                    <span class="file-card-stat" x-show="item.pct !== null || item.failed || item.group"
                          :class="item.failed || item.group === 'err' ? 'is-err' : (item.group === 'busy' || item.pct !== null ? 'is-busy' : '')"
                          :title="item.tip || ''">
                        <span class="loading loading-spinner loading-xs" x-show="item.group === 'busy' || item.pct !== null"></span>
                        <span x-show="stateIcon(item)" x-html="icon(stateIcon(item) || 'clock')" class="ll-fi"></span>
                        <span x-text="stateLabel(item)"></span>
                    </span>
                </button>
                <div class="file-card-name" :title="item.name" x-text="item.name"></div>
                <button type="button" class="file-card-x" @click="remove(item)"
                        :aria-label="t.remove_named.replace(':name', item.name)" :title="item.pct !== null ? t.cancel_upload : (item.isNew ? t.cancel_add : t.remove)">
                    <span x-html="icon('x-mark')" class="ll-fi"></span></button>
            </li>
        </template>
    </ul>

    <button type="button" class="btn btn-ghost btn-sm gap-1 ll-tap-secondary" x-show="! more && items.length > limit" x-cloak @click="more = true">
        <span x-html="icon('chevron-down')" class="ll-fi"></span>{{ $t['more'] }}
        <span class="badge border-base-300 bg-base-300 text-base-content badge-sm font-mono tabular-nums" x-text="'+' + (items.length - limit)"></span>
    </button>
    <button type="button" class="btn btn-ghost btn-sm gap-1 ll-tap-secondary" x-show="more && items.length > limit" x-cloak @click="more = false">
        <span x-html="icon('chevron-up')" class="ll-fi"></span>{{ $t['fold'] }}
    </button>

    {{-- 4. 外す予定（保存で確定する。保存するまでは、外すのをやめられる。実ファイルは消さず、論理削除にとどめる） --}}
    <div class="file-removed" x-show="removedItems.length" x-cloak data-ll-files-removed>
        <div class="mb-1 text-xs font-bold opacity-70">{{ $t['removed_title'] }}</div>
        <template x-for="item in removedItems" :key="item.key">
            <div class="flex flex-wrap items-center gap-x-2 gap-y-1 py-0.5 text-sm">
                <span class="min-w-0 break-all line-through opacity-70" x-text="item.name"></span>
                <button type="button" class="btn btn-ghost btn-xs gap-1 whitespace-nowrap ll-tap-secondary" @click="restore(item)"
                        :aria-label="t.restore_named.replace(':name', item.name)">
                    <span x-html="icon('arrow-uturn-left')" class="ll-fi"></span>{{ $t['restore'] }}</button>
            </div>
        </template>
    </div>
</div>
