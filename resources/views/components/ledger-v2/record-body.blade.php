{{-- 記録 1 件の本文（#553 S1〜S4、計画 §2.1・§2.5・§2.6・§2.7）。
      要約の帯、直近の変更の帯、節、項目、長文、添付、コピーまで。
      サーバが描いた wire:ignore の入れ物（table-row.blade.php）へ JS が差し込むため、
      入れ子の Livewire 部品は描かない（添付は x-ledger.attachment-list）。
      これは部品タグ経由ではなく view() で描かれるプレーンな Blade 部分である。

      画面側（Alpine）が使う印。
      - data-ll-record-body（根）: 本文の根。ドロワーから節を開く合図の宛先
      - data-ll-record-name: 呼び名（無ければ空）。data-ll-record-define / -no / -unnamed: 台帳名、レコード ID、呼び名が無い印。ドロワーの見出しは JS がこの 4 つから組む
      - data-ll-field-id / data-ll-field-type / data-ll-field-empty: 種別と空かどうか
      - data-ll-record-section / data-ll-section-index: 節。開閉と目次の送り先
      - data-ll-section-count: 絞り込みの後に画面側が数え直す項目数
      - data-ll-copy: 項目のコピー文字列（FormSaveSummary::format()。添付は元のファイル名を改行でつなぐ）
      - data-ll-copy-*（根）: コピーの知らせの文言。項目名は :name を置き換える
      - data-ll-copy-field / data-ll-copy-section / data-ll-copy-all: コピーのボタン
      - data-ll-copy-live: 読み上げ用（aria-live）。押した結果を 1 行で知らせる
      節の開閉・目次・開き方・コピーは llRecordBody（ledger-list-v2.js）が持つ。
      `open` という名前は使わない（Safari の window.open と衝突する。計画 §2.6）。 --}}
@php
    $isReader = ($variant ?? 'row') === 'reader';
    // 全画面（記録の詳細。#636 S1）。見出しの帯と要約は持たず、道具は見出しの下の帯（detail-tools）が受け持つ。
    $isPage = ($variant ?? 'row') === 'page';
    // 閉じた区切りの記憶の鍵。テナントと台帳の定義ごとに分ける（別テナントの同じ番号の定義と混ざらない）。
    $rememberKey = $isPage ? 'll-rb-closed:'.($body['tenantId'] ?? '0').':'.$body['define']->id : null;
    $record = $body['record'];
    $summary = $body['summary'];
    $recent = $body['recent'] ?? null;
    $sections = $body['sections'];
    $emptyValue = __('ledger.form_v2.confirm_empty');
    $wideTypes = ['textarea', 'file', 'files'];
    $changedFields = [];
    foreach ($sections as $si => $section) {
        foreach ($section['fields'] as $field) {
            if ($field['changed']) {
                $changedFields[] = ['section' => $si, 'id' => $field['id'], 'name' => $field['name']];
            }
        }
    }
    // 写せる項目があるときだけコピーのボタンを出す（#553 S4。空の項目は写さない。計画 §2.5）。
    $copyable = fn (array $field) => ! $field['empty'] && $field['copy'] !== '';
    $canCopyRecord = collect($sections)->contains(
        fn (array $section) => collect($section['fields'])->contains($copyable)
    );
    // グループを設定していない台帳は、全列が「その他」の 1 節にまとまる。
    // そのときは節のカードと見出しを出さず、幅いっぱいに項目を並べる（追加指示）。
    $ungrouped = count($sections) === 1 && $sections[0]['name'] === __('ledger.form.group_default');
    // 行の展開と読むパネルは常に全項目。選べるのは詳細ページだけ。
    $initialLevel = $isPage && in_array((int) ($level ?? 3), [1, 2, 3], true) ? (int) ($level ?? 3) : 3;
    $sectionNames = array_map(fn (array $section) => $section['name'], $sections);
@endphp

<div class="ll-rb {{ $isReader ? 'll-rb--reader' : ($isPage ? 'll-rb--page' : 'll-rb--row') }}"
     data-ll-record-body
     @if ($isPage) data-m="詳細: 本文" data-ll-remember-key="{{ $rememberKey }}" @endif
     data-ll-record-name="{{ $body['recordName']->label ?? '' }}"
     data-ll-record-define="{{ $body['recordName']->defineTitle }}"
     data-ll-record-no="{{ $body['recordName']->recordId }}"
     data-ll-record-unnamed="{{ $body['recordName']->isUnnamed() ? '1' : '0' }}"
     data-ll-record-id="{{ $record->id }}"
     data-ll-copy-named="{{ __('ledger.v2_record.copied_named', ['name' => ':name']) }}"
     data-ll-copy-record-done="{{ __('ledger.v2_record.copied_record') }}"
     data-ll-restored="{{ __('ledger.v2_record.restored', ['count' => ':count']) }}"
     data-ll-copy-failed="{{ __('ledger.v2_record.copy_failed') }}"
     :class="! markOn && 'll-rb--mark-off'"
     @ll-reveal-field="revealField($event.detail.fieldId)"
     @if ($isPage) @ll-rb-cmd.window="onCommand($event.detail)" @endif
     x-data="llRecordBody({ secOpen: @js(array_fill(0, max(1, count($sections)), true)), level: {{ $initialLevel }}, rememberKey: @js($rememberKey), sectionNames: @js($sectionNames), page: @js($isPage) })">
    @if (! $isReader && ! $isPage)
        {{-- 記録の見出し（§2.6）。1 段目にどのレコードの中身かと、すべてコピー、読むドロワー、閉じる。2 段目に開き方と目次。
             状態、関連、詳細は行と操作の列に出ているので、ここには出さない。
             呼び名は、開いたところがレコードの中身だと分かるように出す（2026-12-26 の指摘）。貼り付くのは、最後に開いた 1 件だけ（表の Alpine の lastOpenId）。 --}}
        <div class="ll-rb-bar" data-m="本文: 道具の帯（行の展開）" :class="{ 'll-rb-bar--sticky': lastOpenId === {{ (int) $record->id }} }" data-ll-record-bar>
            <div class="ll-rb-bar-in">
                <div class="ll-rb-title" data-m="本文: どのレコードの中身か">
                    <x-mary-icon name="o-document-text" class="h-5 w-5 shrink-0" />
                    <span class="min-w-0 break-words"><strong><x-ledger-v2.record-name :name="$body['recordName']" mode="id" /></strong> {{ __('ledger.v2_record.contents_of') }}</span>
                    <span class="ll-rb-title-sub">
                        <span class="font-mono" title="{{ __('ledger.v2_record.version') }}">v{{ $summary['version'] }}</span>
                        @if ($summary['show_url'])<a class="ll-rb-link" href="{{ $summary['show_url'] }}">{{ __('ledger.v2_record.history') }}</a>@endif
                        <span class="font-mono" title="{{ __('ledger.v2_record.updated') }}">{{ $summary['updated_at']->format('Y-m-d H:i') }}</span>
                        @if ($summary['modifier_name'])<span>{{ $summary['modifier_name'] }}</span>@endif
                    </span>
                </div>
                {{-- すべてコピー（S4、計画 §2.5）。項目名と値を並べ、2 列の表も一緒に写す。 --}}
                @if ($canCopyRecord)
                    <button type="button" class="btn btn-sm ll-rb-action ll-rb-copy-all"
                            data-m="本文: すべてコピー（行）"
                            data-ll-copy-all @click="copyRecord($event)"
                            title="{{ __('ledger.v2_record.copy_all') }}" aria-label="{{ __('ledger.v2_record.copy_all') }}">
                        <x-mary-icon name="o-clipboard-document" class="ll-copy-off h-4 w-4" />
                        <x-mary-icon name="o-check" class="ll-copy-on h-4 w-4" />
                        <span class="ll-rb-btn-label">{{ __('ledger.v2_record.copy_all') }}</span>
                    </button>
                @endif
                <button type="button" class="btn btn-sm ll-rb-action"
                        @click="$dispatch('ll-open-reader', { ledgerId: {{ (int) $record->id }}, columnId: null, tenantId: @js((string) $record->tenant_id) })"
                        title="{{ __('ledger.v2_record.read_pane') }}" aria-label="{{ __('ledger.v2_record.read_pane') }}">
                    <x-mary-icon name="o-book-open" class="h-4 w-4" />
                    <span class="ll-rb-btn-label">{{ __('ledger.v2_record.read_pane') }}</span>
                </button>
                <button type="button" class="btn btn-ghost btn-sm btn-square ll-icon-btn"
                        @click="toggleRow({{ (int) $record->id }})"
                        aria-label="{{ __('ledger.v2_record.close_row') }}" title="{{ __('ledger.v2_record.close_row') }}">
                    <x-mary-icon name="o-x-mark" class="h-4 w-4" />
                </button>

                <div class="ll-rb-tools">
                    {{-- 行の展開では表示レベルを選ばせない。一覧の上の表示レベル（列の量）と同じものと受け取られ、2 つが別の値を持って混乱した。詳細ページの道具の帯（detail-tools）には残る。 --}}
                    <x-ledger-v2.rb-modes data-m="本文: 開き方" />
                    <nav class="ll-rb-toc" data-m="本文: 目次（行の展開）" aria-label="{{ __('ledger.v2_record.toc') }}">
                        @foreach ($sections as $si => $section)
                            @php
                                $sectionShort = trim(\Illuminate\Support\Str::before($section['name'], '（'));
                                $sectionShort = $sectionShort === '' ? $section['name'] : $sectionShort;
                            @endphp
                            <button type="button" class="ll-rb-toc-item"
                                    :class="{ 'is-current': activeSection === {{ $si }}, 'is-folded': ! secOpen[{{ $si }}] }"
                                    :aria-current="activeSection === {{ $si }} ? 'true' : 'false'"
                                    @click="goSection({{ $si }})"
                                    title="{{ $section['name'] }}">
                                <span class="ll-rb-toc-name">{{ $sectionShort }}</span>
                                @if ($section['changed'])
                                    <span class="ll-rb-chg-ico" title="{{ __('ledger.v2_record.section_changed') }}" aria-label="{{ __('ledger.v2_record.section_changed') }}"></span>
                                @endif
                                <span class="ll-rb-count" title="{{ __('ledger.v2_record.field_count', ['count' => count($section['fields'])]) }}">
                                    {{ count($section['fields']) }}
                                </span>
                            </button>
                        @endforeach
                    </nav>
                </div>
            </div>
        </div>

    @endif

    <div class="ll-rb-in">
            {{-- 要約の帯（§2.6）。読むドロワーでは全部、行の展開では見出しに無いものだけを出す（版と更新は見出しが持つ）。 --}}
            @php
                $hasSummary = $isReader || ($summary['workflow_enabled'] && $summary['status']) || $summary['waiting'] || $summary['attachments']['files'] > 0;
            @endphp
            @if (! $isPage && $hasSummary)
            <dl class="ll-rb-summary ll-record-summary">
                @if ($summary['workflow_enabled'] && $summary['status'])
                    <div>
                        <dt>{{ __('ledger.v2_record.status') }}</dt>
                        <dd>
                            <span class="badge ll-tag badge-soft badge-sm gap-1 {{ $summary['status']->colorClass() }}">
                                <i class="{{ $summary['status']->icon() }}" aria-hidden="true"></i> {{ $summary['status']->label() }}
                            </span>
                        </dd>
                    </div>
                @endif
                @if ($summary['waiting'])
                    <div>
                        <dt>{{ __('ledger.v2_record.waiting') }}</dt>
                        <dd>{{ $summary['waiting']['label'] }}: <span class="font-bold">{{ $summary['waiting']['name'] }}</span></dd>
                    </div>
                @endif
                @if ($isReader)
                <div>
                    <dt>{{ __('ledger.v2_record.version') }}</dt>
                    <dd>
                        <span class="font-mono">v{{ $summary['version'] }}</span>
                        @if ($summary['show_url'])
                            <a class="ll-rb-link" href="{{ $summary['show_url'] }}">{{ __('ledger.v2_record.history') }}</a>
                        @endif
                    </dd>
                </div>
                <div>
                    <dt>{{ __('ledger.v2_record.updated') }}</dt>
                    <dd class="font-mono">
                        {{ $summary['updated_at']->format('Y-m-d H:i') }}
                        @if ($summary['modifier_name'])<span class="font-bold">{{ $summary['modifier_name'] }}</span>@endif
                    </dd>
                </div>
                @endif
                @if ($summary['attachments']['files'] > 0)
                    <div>
                        <dt>{{ __('ledger.v2_record.attachments') }}</dt>
                        <dd class="font-mono">{{ number_format($summary['attachments']['files']) }}{{ __('ledger.v2_record.attachments_unit') }} {{ \Illuminate\Support\Number::fileSize($summary['attachments']['bytes'], 1) }}</dd>
                    </div>
                @endif
            </dl>
            @endif

            {{-- 直近の変更の帯（§2.7）。変わった項目へ飛び、強調はスイッチで消せる（既定は入）。 --}}
            @if (! $isReader && $recent && $changedFields !== [])
                <div class="ll-rb-recent" data-ll-recent data-m="本文: 直近の変更の帯">
                                        <span><strong>{{ __('ledger.v2_record.recent_title') }}</strong>
                        <span class="font-mono">v{{ $recent['from_version'] }} → v{{ $recent['to_version'] }}</span>
                        @if ($recent['at'])<span class="font-mono">{{ $recent['at'] }}</span>@endif
                        @if ($recent['who'] !== ''){{ $recent['who'] }}@endif
                    </span>
                    @foreach ($changedFields as $changed)
                        <button type="button" class="ll-rb-jump"
                                @click="revealField({{ (int) $changed['id'] }}, {{ (int) $changed['section'] }})">
                            {{ $changed['name'] }}
                        </button>
                    @endforeach
                    <span class="ll-rb-spacer"></span>
                    <label class="ll-rb-switch">
                        <input type="checkbox" class="toggle toggle-sm" x-model="markOn" data-ll-mark-toggle>
                        <span>{{ __('ledger.v2_record.mark_toggle') }}</span>
                    </label>
                </div>
            @endif
    </div>

    @unless ($isReader)
        {{-- 閉じた区切りを覚えていて、前回の閉じ方で開いたときの知らせ（全画面だけ。#636 S1）。 --}}
        @if ($isPage)
            <div class="ll-rb-in" :hidden="restoredCount === 0" hidden>
                <div class="alert alert-soft text-sm" role="status" data-m="詳細: 再訪の知らせ">
                    <x-mary-icon name="o-clock" class="h-5 w-5" />
                    <span x-text="restoredText"></span>
                    <button type="button" class="btn btn-soft btn-xs" @click="setMode('all')">{{ __('ledger.v2_record.restored_open_all') }}</button>
                </div>
            </div>
        @endif
        {{-- 表示レベルで隠した項目の数を、本文の上に 1 行で言う（#636 S1）。 --}}
        <p class="ll-rb-in flex flex-wrap items-center gap-2 text-xs" :hidden="hiddenCount === 0" hidden data-m="本文: 隠した項目の数（1 行）"
           data-ll-hidden-note data-text="{{ __('ledger.v2_record.hidden_fields', ['count' => ':count']) }}">
            <span x-text="hiddenText()"></span>
            <button type="button" class="btn btn-soft btn-xs" @click="setLevel(3)">{{ __('ledger.v2_record.show_all_fields') }}</button>
        </p>
    @endunless

    {{-- 節への目次（読むドロワーだけ。決定 J）。節が 1 つ以下の台帳では出さない。
         見た目は行の展開の目次と同じ（現在の節は太字と主色の枠）。本文の上端に貼り付く。
         狭い幅では「目次」ボタンの下にたたみ、本文を押しのけない。 --}}
    @if ($isReader && count($sections) > 1)
        <div class="ll-rb-readtoc" data-ll-record-bar data-ll-readtoc :class="{ 'is-toc-open': tocOpen }">
            <button type="button" class="ll-rb-readtoc-toggle" @click="tocOpen = ! tocOpen"
                    :aria-expanded="tocOpen ? 'true' : 'false'" aria-controls="ll-rb-readtoc-{{ (int) $record->id }}">
                <x-mary-icon name="o-list-bullet" class="h-4 w-4" />
                <span>{{ __('ledger.v2_record.toc') }}</span>
                <span class="ll-rb-count">{{ count($sections) }}</span>
                <x-mary-icon name="o-chevron-down" class="h-4 w-4 transition-transform" ::class="tocOpen ? 'rotate-180' : ''" />
            </button>
            <nav class="ll-rb-toc" id="ll-rb-readtoc-{{ (int) $record->id }}" aria-label="{{ __('ledger.v2_record.toc') }}">
                @foreach ($sections as $si => $section)
                    @php
                        $sectionShort = trim(\Illuminate\Support\Str::before($section['name'], '（'));
                        $sectionShort = $sectionShort === '' ? $section['name'] : $sectionShort;
                    @endphp
                    <button type="button" class="ll-rb-toc-item" data-ll-toc-section="{{ $si }}"
                            :class="{ 'is-current': activeSection === {{ $si }}, 'is-folded': ! secOpen[{{ $si }}] }"
                            :aria-current="activeSection === {{ $si }} ? 'true' : 'false'"
                            @click="goSection({{ $si }}); tocOpen = false"
                            title="{{ $section['name'] }}">
                        <span class="ll-rb-toc-name">{{ $sectionShort }}</span>
                        @if ($section['changed'])
                            <span class="ll-rb-chg-ico" title="{{ __('ledger.v2_record.section_changed') }}" aria-label="{{ __('ledger.v2_record.section_changed') }}"></span>
                        @endif
                        <span class="ll-rb-count" title="{{ __('ledger.v2_record.field_count', ['count' => count($section['fields'])]) }}">
                            <span data-ll-toc-count>{{ count($section['fields']) }}</span>
                        </span>
                    </button>
                @endforeach
            </nav>
        </div>
    @endif

    {{-- 節（column.group ごと）。見出しはフォーム v2 の区切りと同じ形にし、開閉は x-collapse で動かす。
         読むドロワー（variant=reader）では、見出しの帯と要約を出さず、節だけを出す。 --}}
    <div class="ll-rb-content">
    <div class="ll-rb-secs{{ $ungrouped ? ' ll-rb-secs--plain' : '' }}">
        @foreach ($sections as $si => $section)
            @php
                $shortFields = [];
                $wideFields = [];
                foreach ($section['fields'] as $field) {
                    if (in_array($field['type'], $wideTypes, true) && ! $field['empty']) {
                        $wideFields[] = $field;
                    } else {
                        $shortFields[] = $field;
                    }
                }
                // 添付を持つ節は、2 列に並べたときも節の幅いっぱいを使う（添付の札を増やすため）。
                $hasFileField = collect($section['fields'])->contains(fn ($field) => ! empty($field['files']));
                // 写せる項目が無い節には、節のコピーを出さない（#553 S4）。
                $canCopySection = collect($section['fields'])->contains($copyable);
            @endphp
            <section class="ll-rb-sec{{ $hasFileField ? ' ll-rb-sec--span' : '' }}{{ $ungrouped ? ' ll-rb-sec--plain' : '' }}" data-ll-record-section data-ll-section-index="{{ $si }}" data-ll-section-name="{{ $section['name'] }}"
                     @if ($hasFileField) data-grid-column="99" @endif
                     :class="secOpen[{{ $si }}] && 'is-open'">
                <h3 class="ll-rb-sec-head">
                    <button type="button" class="ll-rb-sec-toggle"
                            @click="toggleSection({{ $si }})"
                            :aria-expanded="secOpen[{{ $si }}] ? 'true' : 'false'"
                            aria-controls="ll-rb-sec-{{ (int) $record->id }}-{{ $si }}">
                        <x-mary-icon name="o-chevron-right" class="ll-rb-sec-chevron" />
                        <span class="ll-rb-sec-name" title="{{ $section['name'] }}">{{ $section['name'] }}</span>
                        @if ($section['changed'])
                            <span class="ll-rb-chg-ico" title="{{ __('ledger.v2_record.section_changed') }}" aria-label="{{ __('ledger.v2_record.section_changed') }}"></span>
                        @endif
                        <span class="ll-rb-count" title="{{ __('ledger.v2_record.field_count', ['count' => count($section['fields'])]) }}"><span data-ll-section-count>{{ count($section['fields']) }}</span></span>
                        @if ($hasFileField && ($variant ?? 'page') === 'page')
                            {{-- 添付の件数は、ワークフローとは関係が無いので、添付の欄を持つ節の見出しへ置く（2026-11-21）。 --}}
                            <span class="ll-rb-count" data-ll-attachments-count>{{ __('ledger.v2_detail.attachments_count', ['count' => number_format(collect($section['fields'])->sum(fn ($f) => in_array($f['type'], ['file', 'files'], true) ? count($f['files'] ?? []) : 0))]) }}</span>
                        @endif
                    </button>
                    {{-- 節のコピー（S4）。項目名と値を並べ、2 列の表も一緒に写す。 --}}
                    @if ($canCopySection)
                        <button type="button" class="ll-rb-copy"
                                data-ll-copy-section @click="copySection($event)"
                                aria-label="{{ __('ledger.v2_record.copy_named', ['name' => $section['name']]) }}"
                                title="{{ __('ledger.v2_record.copy_section') }}">
                            <x-mary-icon name="o-clipboard-document" class="ll-copy-off h-3.5 w-3.5" />
                            <x-mary-icon name="o-check" class="ll-copy-on h-3.5 w-3.5" />
                        </button>
                    @endif
                </h3>
                <div class="ll-rb-sec-body" id="ll-rb-sec-{{ (int) $record->id }}-{{ $si }}"
                     x-show="secOpen[{{ $si }}]" x-collapse.duration.200ms>
                    <div class="ll-rb-sec-pad">
                        @if ($shortFields !== [])
                            <dl class="ll-rb-kv {{ count($section['fields']) === 1 ? 'll-rb-kv--single' : '' }}">
                                @foreach ($shortFields as $field)
                                    @php $isNumber = $field['type'] === 'number'; @endphp
                                    <div class="ll-rb-field {{ $isNumber ? 'll-rb-field--number' : '' }} {{ $field['changed'] ? 'll-rb-field--changed' : '' }}"
                                         id="ll-rb-field-{{ (int) $record->id }}-{{ (int) $field['id'] }}"
                                         data-ll-field-id="{{ $field['id'] }}"
                                         data-ll-field-level="{{ $field['level'] }}"
                                         data-ll-field-type="{{ $field['type'] }}"
                                         data-ll-field-empty="{{ $field['empty'] ? '1' : '0' }}"
                                         @if ($field['changed']) data-ll-changed="{{ $field['id'] }}" @endif>
                                        <dt class="ll-rb-field-name">
                                            {{ $field['name'] }}
                                            @if ($field['required'])<span class="badge ll-tag badge-ghost badge-xs" data-ll-required-mark>{{ __('ledger.form_v2.required') }}</span>@endif
                                            @if ($field['changed'])
                                                <span class="ll-rb-chg-badge">{{ __('ledger.v2_record.changed') }}</span>
                                            @endif
                                            @if ($isPage && $field['hint'] !== '')<span class="ll-rb-hint" data-ll-field-hint>{{ $field['hint'] }}</span>@endif
                                        </dt>
                                        <dd class="ll-rb-field-value" data-ll-copy="{{ $field['copy'] }}">
                                            <span class="ll-rb-val">
                                                @if ($field['empty'])
                                                    {{-- 空の欄は、一覧の表と旧の詳細と同じ「データなし」（アイコンと語）。添付の欄も同じにする（点線の枠と雲は、ファイルを落とす場所に見える）。 --}}
                                                    <x-ledger.empty-message tag="span" class="inline-flex" data-ll-empty />
                                                @else
                                                    {!! $field['html'] !!}
                                                @endif
                                            </span>
                                            @if ($field['changed'] && $field['old_value'] !== null && $field['old_value'] !== '')
                                                <span class="ll-rb-was">{{ __('ledger.v2_record.changed_before') }} <del>{{ $field['old_value'] }}</del></span>
                                            @endif
                                            @if (! $field['empty'] && $field['copy'] !== '')
                                                {{-- 項目のコピー（S4）。値だけを写す（保存確認の書式。計画 §2.5）。 --}}
                                                <button type="button" class="ll-rb-copy"
                                                        data-ll-copy-field @click="copyField($event)"
                                                        aria-label="{{ __('ledger.v2_record.copy_named', ['name' => $field['name']]) }}"
                                                        title="{{ __('ledger.v2_record.copy') }}">
                                                    <x-mary-icon name="o-clipboard-document" class="ll-copy-off h-3.5 w-3.5" />
                                                    <x-mary-icon name="o-check" class="ll-copy-on h-3.5 w-3.5" />
                                                </button>
                                            @endif
                                        </dd>
                                    </div>
                                @endforeach
                            </dl>
                        @endif

                        @foreach ($wideFields as $field)
                            @php
                                $isLongText = $field['type'] === 'textarea' && ! $isReader && ! $isPage
                                    && (substr_count((string) $field['copy'], "\n") + 1 > 6 || mb_strlen((string) $field['copy']) > 240);
                            @endphp
                            <div class="ll-rb-wide {{ $field['files'] !== null ? 'll-rb-wide--files' : '' }} {{ $field['changed'] ? 'll-rb-field--changed' : '' }}"
                                 id="ll-rb-field-{{ (int) $record->id }}-{{ (int) $field['id'] }}"
                                 data-ll-field-id="{{ $field['id'] }}"
                                 data-ll-field-level="{{ $field['level'] }}"
                                 data-ll-field-type="{{ $field['type'] }}"
                                 data-ll-field-empty="{{ $field['empty'] ? '1' : '0' }}"
                                 @if ($field['changed']) data-ll-changed="{{ $field['id'] }}" @endif>
                                <dt class="ll-rb-field-name">
                                    {{ $field['name'] }}
                                    @if ($field['required'])<span class="badge ll-tag badge-ghost badge-xs" data-ll-required-mark>{{ __('ledger.form_v2.required') }}</span>@endif
                                    @if ($field['changed'])
                                        <span class="ll-rb-chg-badge">{{ __('ledger.v2_record.changed') }}</span>
                                    @endif
                                    @if ($isPage && $field['hint'] !== '')<span class="ll-rb-hint" data-ll-field-hint>{{ $field['hint'] }}</span>@endif
                                </dt>
                                @if (! $field['empty'] && $field['copy'] !== '')
                                    {{-- 長文・添付は、項目名の右の枠（.ll-rb-acts）にコピーを置く（S4）。 --}}
                                    <div class="ll-rb-acts">
                                        <button type="button" class="ll-rb-copy"
                                                data-ll-copy-field @click="copyField($event)"
                                                aria-label="{{ __('ledger.v2_record.copy_named', ['name' => $field['name']]) }}"
                                                title="{{ __('ledger.v2_record.copy') }}">
                                            <x-mary-icon name="o-clipboard-document" class="ll-copy-off h-3.5 w-3.5" />
                                            <x-mary-icon name="o-check" class="ll-copy-on h-3.5 w-3.5" />
                                        </button>
                                    </div>
                                @endif
                                <dd class="ll-rb-field-value" data-ll-copy="{{ $field['copy'] }}">
                                    @if ($field['files'] !== null)
                                        <div class="ll-rb-val ll-rb-val--files">
                                            <x-ledger.attachment-list :files="$field['files']" mode="full" :tenant-id="$tenantId" :column-id="$field['id']"
                                                :collapse-label="__('ledger.v2_record.less')" />
                                        </div>
                                    @else
                                        <div class="ll-rb-val">
                                            <div class="ll-rb-long" :class="longOpen[{{ (int) $field['id'] }}] && 'is-open'">
                                                {!! $field['html'] !!}
                                            </div>
                                        </div>
                                    @endif
                                    @if ($isLongText)
                                        {{-- 複数行の展開と畳む（追加指示）。添付ファイルの「もっと見る」と同じ形
                                             （全幅の ghost ボタン、開いたら地、回るシェブロン）にする。 --}}
                                        <button type="button"
                                                class="btn btn-ghost btn-sm w-full gap-2 ll-rb-long-more shadow-xs transition-all duration-300 hover:bg-base-200"
                                                @click="toggleLong($event)"
                                                :aria-expanded="longOpen[{{ (int) $field['id'] }}] ? 'true' : 'false'"
                                                :class="{ 'btn-active bg-base-200 is-open': longOpen[{{ (int) $field['id'] }}] }">
                                            <span x-show="! longOpen[{{ (int) $field['id'] }}]">{{ __('ledger.v2_record.more') }}</span>
                                            <span x-show="longOpen[{{ (int) $field['id'] }}]" x-cloak>{{ __('ledger.v2_record.less') }}</span>
                                            <x-mary-icon name="o-chevron-down" class="ll-rb-chev h-4 w-4" />
                                        </button>
                                    @endif
                                    @if ($field['changed'] && $field['old_value'] !== null && $field['old_value'] !== '')
                                        <button type="button" class="ll-rb-more ll-rb-was-toggle"
                                                @click="wasOpen[{{ (int) $field['id'] }}] = ! wasOpen[{{ (int) $field['id'] }}]"
                                                :aria-expanded="wasOpen[{{ (int) $field['id'] }}] ? 'true' : 'false'">
                                            <span x-show="! wasOpen[{{ (int) $field['id'] }}]">{{ __('ledger.v2_record.changed_before_show') }}</span>
                                            <span x-show="wasOpen[{{ (int) $field['id'] }}]" x-cloak>{{ __('ledger.v2_record.changed_before_hide') }}</span>
                                        </button>
                                        <div class="ll-rb-was-box" x-show="wasOpen[{{ (int) $field['id'] }}]" x-collapse.duration.200ms>
                                            <del>{{ $field['old_value'] }}</del>
                                        </div>
                                    @endif
                                </dd>
                            </div>
                        @endforeach
                    </div>
                </div>
            </section>
        @endforeach
    </div>
    </div>

    @if (! $isReader && ! $isPage)
        <div class="ll-rb-in ll-rb-foot">
            <button type="button" class="btn btn-sm ll-rb-action"
                    @click="toggleRow({{ (int) $record->id }})">
                <x-mary-icon name="o-chevron-up" class="h-4 w-4" />
                {{ __('ledger.v2_record.close_row') }}
            </button>
            <span class="ll-rb-spacer"></span>
            <span class="ll-rb-note">{{ __('ledger.v2_record.note') }}</span>
        </div>
    @endif

    {{-- コピーの結果を読み上げる（S4）。見た目の知らせは、押したボタンのアイコンを 2 秒だけチェックに替える。 --}}
    <span class="sr-only" aria-live="polite" data-ll-copy-live></span>
</div>
