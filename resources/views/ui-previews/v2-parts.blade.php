@php
    /*
     * v2 部品集（resources/views/components/v2）の見本。部品ごとに全部の状態を並べる（P2 #599）。
     * 切り替え: 明暗、枠の幅（375 / 1440 / 全幅）、操作の大きさ 5 段、文字の大きさ 2 段。
     * 枠の幅は見本の枠の幅だけを変える。@media の幅は窓の幅で決まるので、狭い幅の実機の挙動は窓を狭めて見る。
     * 状態の数は data-v2-state の個数で数える（試験と報告が使う）。
     */
    $themes = ['light' => config('daisyui.themes.light'), 'dark' => config('daisyui.themes.dark')];
    $densities = ['tight' => '詰め', 'standard' => '標準', 'comfortable' => 'ゆったり', 'glove' => '手袋', 'thick' => '太指'];
    $levels = ['public' => '公開', 'internal' => '社内', 'confidential' => '部外秘', 'secret' => '極秘'];
@endphp
<!DOCTYPE html>
<html lang="ja" data-theme="{{ $themes['light'] }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>v2 部品集の見本</title>
    @vite(['resources/sass/app.scss', 'resources/css/ledger-list-v2.css', 'resources/css/ledger-view-prefs.css', 'resources/css/ledger-form-v2.css'])
</head>
<body class="bg-base-200 text-base-content"
      x-data="{ theme: 'light', width: 'full', density: 'standard', text: 'standard',
                themes: @js($themes),
                setTheme(t) { this.theme = t; document.documentElement.setAttribute('data-theme', this.themes[t]); },
                cf: false, cfPlain: false, cfSelf: false, sh: false, shPersist: false }">

    {{-- 切り替えの帯。見本の外に置くので、density と text の影響を受けない --}}
    <div class="sticky top-0 z-[70] flex flex-wrap items-center gap-x-4 gap-y-2 border-b border-base-300 bg-base-100 px-4 py-2 text-sm" data-v2-controls>
        <strong>v2 部品集</strong>
        <div class="join" role="group" aria-label="明暗">
            <button type="button" class="btn btn-xs join-item" :class="theme === 'light' && 'btn-active'" @click="setTheme('light')">明</button>
            <button type="button" class="btn btn-xs join-item" :class="theme === 'dark' && 'btn-active'" @click="setTheme('dark')">暗</button>
        </div>
        <div class="join" role="group" aria-label="枠の幅">
            <button type="button" class="btn btn-xs join-item" :class="width === '375px' && 'btn-active'" @click="width = '375px'">375</button>
            <button type="button" class="btn btn-xs join-item" :class="width === '1440px' && 'btn-active'" @click="width = '1440px'">1440</button>
            <button type="button" class="btn btn-xs join-item" :class="width === 'full' && 'btn-active'" @click="width = 'full'">全幅</button>
        </div>
        <div class="join" role="group" aria-label="操作の大きさ">
            @foreach ($densities as $key => $label)
                <button type="button" class="btn btn-xs join-item" :class="density === '{{ $key }}' && 'btn-active'" @click="density = '{{ $key }}'">{{ $label }}</button>
            @endforeach
        </div>
        <div class="join" role="group" aria-label="文字の大きさ">
            <button type="button" class="btn btn-xs join-item" :class="text === 'standard' && 'btn-active'" @click="text = 'standard'">標準</button>
            <button type="button" class="btn btn-xs join-item" :class="text === 'large' && 'btn-active'" @click="text = 'large'">大</button>
        </div>
        <a class="link" href="{{ route('preview.v2-parts.page') }}">page の見本へ</a>
    </div>

    <div class="mx-auto overflow-x-auto" :style="width === 'full' ? '' : 'width: ' + width">
        <div class="ll-shell relative w-full space-y-8 bg-base-200 p-4" :data-density="density" :data-text="text"
             :style="text === 'large' ? 'font-size: 115%' : ''" data-v2-stage>

            {{-- ============ count ============ --}}
            <section data-v2-part="count" class="space-y-2">
                <h2 class="text-lg font-bold">count（件数の札）</h2>
                <div class="flex flex-wrap items-center gap-3 rounded-box bg-base-100 p-3">
                    <x-v2.count data-v2-state="数だけ" label="台帳レコード23件" icon="o-document-text" :value="23" />
                    <x-v2.count data-v2-state="0 件は出さない（空のはず）" label="台帳レコード0件" icon="o-document-text" :value="0" />
                    <x-v2.count data-v2-state="0 件を出す（show-zero）" label="台帳レコード0件" icon="o-document-text" :value="0" show-zero />
                    <x-v2.count data-v2-state="上限超え（9,999+）" label="台帳レコード12,345件" icon="o-document-text" :value="12345" />
                    <x-v2.count data-v2-state="アイコンなし" label="フォルダ7件" :value="7" />
                    <x-v2.count data-v2-state="スロット（範囲）" label="台帳レコード23件中1〜10件目" icon="o-document-text">1〜10 / 23</x-v2.count>
                    <x-v2.count data-v2-state="native（title）" label="フォルダ3件" icon="o-folder" :value="3" native />
                    <x-v2.count data-v2-state="tone: plain（既定）" label="既定" :value="1" />
                    <x-v2.count data-v2-state="tone: success" label="成功" :value="2" tone="success" />
                    <x-v2.count data-v2-state="tone: warning" label="注意" :value="3" tone="warning" />
                    <x-v2.count data-v2-state="tone: error" label="エラー" :value="4" tone="error" />
                </div>
            </section>

            {{-- ============ empty-state ============ --}}
            <section data-v2-part="person" class="space-y-2">
                <h2 class="text-lg font-bold">person（人の行）と owner-chain（情報オーナーの並び）</h2>
                @php
                    $mk = fn (int $id, string $name, string $email) => (new \App\Models\User)->forceFill(['id' => $id, 'name' => $name, 'email' => $email]);
                    $at = \Illuminate\Support\Carbon::parse('2026-10-03 09:00:00');
                    $previewUnits = [
                        ['unit' => 'record', 'creator' => $mk(1, '山田花子', 'yamada@example.com'), 'modifier' => $mk(2, '田中太郎', 'tanaka@example.com'), 'createdAt' => $at, 'modifiedAt' => $at->copy()->addDays(56), 'holders' => collect()],
                        ['unit' => 'define', 'creator' => $mk(3, 'システム管理者', 'admin@example.com'), 'modifier' => $mk(3, 'システム管理者', 'admin@example.com'), 'createdAt' => $at, 'modifiedAt' => $at, 'holders' => collect()],
                        ['unit' => 'folder', 'creator' => null, 'modifier' => null, 'createdAt' => null, 'modifiedAt' => null, 'holders' => collect([
                            (object) ['user' => $mk(4, '鈴木次郎', 'suzuki@example.com'), 'via' => '設備管理者（製造一課に付与）', 'super' => false],
                            (object) ['user' => $mk(5, '運用管理者の名前がとても長い場合の折り返しを確かめるための名前', 'a-very-long-mail-address.for.wrapping@example.com'), 'via' => 'Super Admin', 'super' => true],
                        ])],
                    ];
                    $previewAbouts = [
                        'record' => ['kind' => 'record', 'identifier' => 'INS-2026-00122', 'title' => '射出成形機の点検', 'def' => '[DEMO] 設備点検表'],
                        'define' => ['kind' => 'define', 'name' => '[DEMO] 設備点検表', 'targetId' => 12],
                        'folder' => ['kind' => 'folder', 'name' => '設備点検', 'targetId' => 3],
                    ];
                @endphp
                <div class="space-y-4" data-v2-state="情報オーナーの並び（3 単位）">
                    <x-v2.owner-chain :units="$previewUnits" :abouts="$previewAbouts" tenant-id="demo-tenant" />
                </div>
                <div class="ll-people max-w-xl" data-v2-state="人の行（メールなし、札つき）">
                    <x-v2.person name="Taro Test" :sub="['役目なし']" />
                    <x-v2.person name="山田花子" email="yamada@example.com" :sub="['作った人', '2026-10-03']" mail-href="mailto:yamada@example.com">
                        <span class="badge ll-tag badge-ghost badge-sm">札</span>
                    </x-v2.person>
                </div>
            </section>

            <section data-v2-part="empty-state" class="space-y-2">
                <h2 class="text-lg font-bold">empty-state（空の状態）</h2>
                <div class="grid gap-3 md:grid-cols-2">
                    <div class="rounded-box bg-base-100" data-v2-state="ボタンあり">
                        <x-v2.empty-state icon="fa-folder-open" title="フォルダを選んでください" body="左のツリーからフォルダを選ぶと、台帳が出ます。" action="フォルダを開く" action-icon="fa-folder-tree" action-click="$el.dataset.clicked = '1'" />
                    </div>
                    <div class="rounded-box bg-base-100" data-v2-state="ボタンなし">
                        <x-v2.empty-state icon="fa-magnifying-glass" title="条件に合う記録がありません" body="検索の条件を変えてください。" />
                    </div>
                    <div class="rounded-box bg-base-100" data-v2-state="スロット（入口を並べる）">
                        <x-v2.empty-state icon="fa-book-open" title="記録がまだありません" body="最初の 1 件を追加します。">
                            <a class="btn btn-sm btn-primary ll-tap-secondary" href="#">新規追加</a>
                            <a class="btn btn-sm ll-tap-secondary" href="#">取り込み</a>
                        </x-v2.empty-state>
                    </div>
                    <div class="rounded-box bg-base-100" data-v2-state="見出しだけ">
                        <x-v2.empty-state icon="fa-inbox" title="何もありません" />
                    </div>
                </div>
            </section>

            {{-- ============ skeleton ============ --}}
            <section data-v2-part="skeleton" class="space-y-2">
                <h2 class="text-lg font-bold">skeleton（読み込み中の骨組み）</h2>
                <div class="rounded-box bg-base-100 p-2" data-v2-state="8 行（状態は 1 つ）">
                    <x-v2.skeleton />
                </div>
            </section>

            {{-- ============ confidentiality ============ --}}
            <section data-v2-part="confidentiality" class="space-y-2">
                <h2 class="text-lg font-bold">confidentiality（機密区分の札）</h2>
                <div class="flex flex-wrap items-center gap-3 rounded-box bg-base-100 p-3">
                    @foreach ($levels as $level => $label)
                        <x-v2.confidentiality data-v2-state="{{ $level }}（読むだけ）" :level="$level" :label="$label" />
                    @endforeach
                    @foreach ($levels as $level => $label)
                        <x-v2.confidentiality data-v2-state="{{ $level }}（リンク）" :level="$level" :label="$label" href="#conf" />
                    @endforeach
                    <x-v2.confidentiality data-v2-state="title つき" level="confidential" label="部外秘" title="継承元: 購買フォルダ" />
                </div>
            </section>

            {{-- ============ confirm ============ --}}
            <section data-v2-part="confirm" class="space-y-2">
                <h2 class="text-lg font-bold">confirm（確認ダイアログ）</h2>
                <div class="flex flex-wrap items-center gap-3 rounded-box bg-base-100 p-3">
                    <button type="button" class="btn btn-sm ll-tap-secondary" data-v2-state="alertdialog（既定）" data-open="confirm" @click="cf = true">破壊的な確認を開く</button>
                    <button type="button" class="btn btn-sm ll-tap-secondary" data-v2-state="role なし（入力の画面）" data-open="confirm-plain" @click="cfPlain = true">role なしを開く</button>
                    <button type="button" class="btn btn-sm ll-tap-secondary" data-v2-state="ignoreSelf" data-open="confirm-self" @click="cfSelf = true">ignoreSelf を開く</button>
                </div>
                <x-v2.confirm id="v2-parts-confirm" open="cf" close="cf = false" title="この台帳を削除しますか？">
                    削除すると元に戻せません。
                    <x-slot:actions>
                        <button type="button" class="btn ll-tap-secondary" autofocus @click="cf = false">戻る</button>
                        <button type="button" class="btn btn-error ll-tap-secondary" @click="cf = false">削除する</button>
                    </x-slot:actions>
                </x-v2.confirm>
                <x-v2.confirm id="v2-parts-confirm-plain" open="cfPlain" close="cfPlain = false" title="変更の一覧" :role="null">
                    変更したのは 2 項目です（件名、備考）。
                    <x-slot:actions>
                        <button type="button" class="btn ll-tap-secondary" @click="cfPlain = false">閉じる</button>
                    </x-slot:actions>
                </x-v2.confirm>
                <x-v2.confirm id="v2-parts-confirm-self" open="cfSelf" close="cfSelf = false" title="ignoreSelf の確認" :ignore-self="true">
                    Livewire が中を更新しても、dialog 自身の open は触らない形。
                    <x-slot:actions>
                        <button type="button" class="btn ll-tap-secondary" @click="cfSelf = false">閉じる</button>
                    </x-slot:actions>
                </x-v2.confirm>
            </section>

            {{-- ============ sheet ============ --}}
            <section data-v2-part="sheet" class="space-y-2">
                <h2 class="text-lg font-bold">sheet（右から重ねるシート）</h2>
                <div class="flex flex-wrap items-center gap-3 rounded-box bg-base-100 p-3">
                    <button type="button" class="btn btn-sm ll-tap-secondary" data-v2-state="背景の押下で閉じる" data-open="sheet" @click="sh = true">シートを開く</button>
                    <button type="button" class="btn btn-sm ll-tap-secondary" data-v2-state="persistent" data-open="sheet-persist" @click="shPersist = true">persistent を開く</button>
                </div>
                <x-v2.sheet id="v2-parts-sheet" open="sh" close="sh = false" box-class="sm:w-[32rem] bg-base-100 overflow-auto">
                    <div class="p-4">
                        <h3 class="font-bold">シート</h3>
                        <p class="mt-2 text-sm">背景の押下か Esc で閉じる。</p>
                        <button type="button" class="btn btn-sm mt-4 ll-tap-secondary" @click="sh = false">閉じる</button>
                    </div>
                </x-v2.sheet>
                <x-v2.sheet id="v2-parts-sheet-persist" open="shPersist" close="shPersist = false" persistent box-class="sm:w-[24rem] bg-base-100 overflow-auto">
                    <div class="p-4">
                        <h3 class="font-bold">persistent のシート</h3>
                        <p class="mt-2 text-sm">背景の押下では閉じない。Esc か下のボタンで閉じる。</p>
                        <button type="button" class="btn btn-sm mt-4 ll-tap-secondary" @click="shPersist = false">閉じる</button>
                    </div>
                </x-v2.sheet>
            </section>

            {{-- ============ topbar ============ --}}
            <section data-v2-part="topbar" class="space-y-2">
                <h2 class="text-lg font-bold">topbar（上部バー）</h2>
                <div class="relative overflow-hidden rounded-box border border-base-300 bg-base-100" style="height: calc(var(--ll-topbar-h) + 1rem)" data-v2-state="一覧の設定なし（standaloneViewSettings）">
                    <x-v2.topbar :nav="['listViewSettings' => false, 'standaloneViewSettings' => true]" />
                </div>
            </section>

            {{-- ============ savebar ============ --}}
            <section data-v2-part="savebar" class="space-y-2">
                <h2 class="text-lg font-bold">savebar（保存の帯）</h2>
                <div class="space-y-3">
                    <div class="relative overflow-hidden rounded-box border border-base-300 bg-base-100" style="height: calc(var(--ll-savebar-h, 4rem) + 1rem)">
                        <x-v2.savebar data-v2-state="主ボタンと状態">
                            <span class="text-sm opacity-70">未保存の変更があります</span>
                            <button type="button" class="btn btn-primary ll-tap-primary">保存する</button>
                        </x-v2.savebar>
                    </div>
                    <div class="relative overflow-hidden rounded-box border border-base-300 bg-base-100" style="height: calc(var(--ll-savebar-h, 4rem) + 1rem)">
                        <x-v2.savebar data-v2-state="主ボタンのみ">
                            <button type="button" class="btn btn-primary ll-tap-primary">保存する</button>
                        </x-v2.savebar>
                    </div>
                </div>
            </section>

            {{-- ============ page ============ --}}
            <section data-v2-part="page" class="space-y-2">
                <h2 class="text-lg font-bold">page（単独画面の枠）</h2>
                <div class="rounded-box bg-base-100 p-3 text-sm" data-v2-state="単独の見本（別ページ）">
                    page は文書全体のレイアウトを持つので、ここには並べず、別ページで開く。
                    <a class="link" href="{{ route('preview.v2-parts.page') }}">page の見本を開く</a>
                </div>
            </section>
        </div>
    </div>

    @livewireScriptConfig
    @vite(['resources/js/app.js'])
</body>
</html>
