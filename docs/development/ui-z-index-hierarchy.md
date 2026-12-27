# LedgerLeap UI Z-Index 階層管理

UIコンポーネント間の重なり順（z-index）を管理し、モーダルがパネルの裏に隠れる現象を防止します。

## 主要な Z-Index 値

| z-index | 用途 | ファイル/場所 | 備考 |
|---------|------|--------------|------|
| **10000** | トースト通知 (`.toast`) | `app.blade.php` | 最前面。`x-teleport="body"` で body 直下に配置 |
| **999** | MaryUI トースト、取り込みの進行トースト | `<x-mary-toast>`, `livewire/ledger/import-progress-toast.blade.php` | MaryUI 標準の `.toast`。進行トーストは `z-[55]` に下げた（ナビの▾ は 60 で、開いた利用者メニューを隠さない）。位置は `top: calc(6rem + var(--admin-announcement-banner-offset, 0px))` で、お知らせの帯の高さに追従する |
| **9999** | DaisyUI 重要モーダル・ダイアログ | `close-window-button.blade.php`, `column-options.blade.php`, `delete-column-modal.blade.php` | `x-teleport="body"` 使用。スタッキングコンテキスト問題を回避 |
| **~80** | MaryUI モーダル (box) | `page-qr-code.blade.php` (`box-class="max-w-4xl z-80"`) | 個別に高い z-index を指定したケース |
| **~70** | MaryUI モーダル (backdrop) | `page-qr-code.blade.php` (`class="backdrop-blur z-70"`) | backdrop 用 |
| **60** | ナビゲーションバー ラッパー | `appWithDrawer.blade.php` (`fixed top-0 w-full z-60`) | navbar 全体を包含する stacking context。内部の dropdown (`z-60`) がこのスタックにスコープされるため、ラッパーの z-index が dropdown の実効上限になる |
| **60** | ナビゲーションドロップダウン | `daisyuiNavigation.blade.php` (`dropdown-content z-60`) | navbar 内のメニュー。navbar ラッパー (`z-60`) の stacking context 内 |
| **60** | ファイルインスペクターパネル | `livewire/attached-file/file-inspector.blade.php` | フルスクリーン右パネル |
| **55** | 秘密区分スタンプ（`confidentiality-stamp`、クリック可能） | `components/ledger/confidentiality-stamp.blade.php` | `fixed top-16 right-4`。編集 URL あり。nav dropdown (`z-60`) より下 |
| **55** | ファイルインスペクターの背景 (backdrop) | `file-inspector.blade.php` (`z-55`) | 半透明オーバーレイ |
| **50** | 秘密区分スタンプ（`confidentiality-stamp`、非クリック） | `components/ledger/confidentiality-stamp.blade.php` | `fixed top-16 right-4`。編集 URL なし。nav dropdown (`z-60`) より下 |
| **50** | 全体通知アラート（sticky/critical/warning） | `<x-admin.announcement-banner>` (`sticky top-0 z-50`) | 重要な運用通知を最前面に |
| **50** | モーダル、ボトムアクションバー、ツールチップ、ポップオーバー | `modal.blade.php`, `sticky-action-bar.blade.php`, `user-card-popover.blade.php`, `dropdown.blade.php` | DaisyUI 標準約 `z-50` |
| **40** | フォルダツリードロワー（drawer-side） | `appWithDrawer.blade.php` (`drawer-side z-40`) | サイドバー。xl 以上で常時表示、xl 未満でオーバーレイ |
| **40** | 全体通知アラート（非sticky / info） | `<x-admin.announcement-banner>` (`relative z-40`) | 通常フロー内の通知 |
| **35** | バリデーションエラーサマリーのスティッキーヘッダー | `validation-error-summary.blade.php` (`z-[35]`) | フォーム上部に固定 |
| **30** | ツールチップ（DaisyUI デフォルト） | — | `before:z-[30]` 相当 |
| **20** | 検索セクション（sticky header） | `livewire/ledger/index-manager.blade.php` (`sticky top-16 z-20`) | 検索入力欄を含む sticky ヘッダー。info-block (`z-10`) より上、nav dropdown (`z-[65]`) より下 |
| **10** | sticky info / summary strips | `index-manager.blade.php` (`info-block sticky z-10`) | 検索結果のサマリー情報 |
| **0** (default) | 通常ページコンテンツ | cards, tables, forms | — |

## 新一覧（`/ledger-v2`）の階層

新一覧は、画面全体（`.ll-shell`）の中に、上部バー、検索バンド、レール、ドロワー、一覧が重なる。
値は 2026-10-08 に、ブラウザで `getComputedStyle` から読み取った（デスクトップは幅 1820px、モバイルは 375 × 812）。
定義は `resources/css/ledger-list-v2.css`（ヘッダのコメントにも同じ階層を書いている）と、各 Blade の `z-*`。

| z-index | 用途 | 定義の場所 | 備考 |
|---------|------|-----------|------|
| **999** | DaisyUI のモーダル（保存した検索、削除確認など） | `<x-mary-modal>`（DaisyUI 標準） | 画面全体より上。ファイルインスペクタの上にも出る |
| **100** | ファイルインスペクタの外枠（`wire:name="attached-file.file-inspector"`） | `ledger-list-v2.css` の `.ll-shell [wire\:name=...]` | 共有部品の初期値は `z-50`。新一覧では、関連案件パネル（80）とドロワー（70）より上へ上げる。中のパネル（60）と背景（55）は、この外枠の中の重なり |
| **90** | モーダルを開いた台帳ヘッダ | `.ll-shell .ll-define-head:has(dialog[open])` | 台帳ヘッダ（40）の中の取り込みや出力のモーダルが、表（30 台）の裏に回らないよう、開いている間だけ上げる |
| **85** | モバイルの下部バー（`.ll-m-foot`） | `ledger-list-v2.css` | シート（80）より上 |
| **80** | 関連案件パネル、リンク先パネル、モバイルのシート（その他、検索） | `related-panel.blade.php`、`link-panel.blade.php`、`.ll-m-more` ほか | 右から出る面と中央の面。`role="dialog"` |
| **70** | フォルダドロワー | `index-manager.blade.php`（`z-[70]`） | レール（50）の上に重なる |
| **60** | 上部バー（`#ll-topbar`）とメニュー（`ul.dropdown-content`） | `index-manager.blade.php`、`daisyuiNavigation.blade.php` | 共有のナビ。メニューは上部バーの中の重なり |
| **55** | 検索バンド（`#ll-searchband`） | `index-manager.blade.php` | 検索欄、候補、「列の表示」のパネルを含む |
| **50** | レール（`.ll-m-rail`） | `index-manager.blade.php` | 畳んだアイコンの列 |
| **41** | ページャ（`.ll-pager-float`）と進行バー（`.ll-busybar`） | `ledger-list-v2.css` | 一覧の下端に浮く帯と、遅い往復のときの上端の線 |
| **40** | 台帳ヘッダ（`.ll-define-head`、sticky） | `ledger-list-v2.css` | 列見出し（30 台）より上 |
| **35** | フォルダの帯（`.ll-folderstrip`、sticky） | `ledger-list-v2.css` | 今いるフォルダと対象 |
| **33 / 32** | 列見出しの右端固定 / 左端固定（`thead th.ll-pin-r`、`th.ll-pin-l`） | `ledger-list-v2.css` | 横スクロールで留まる列 |
| **30** | 列見出し（`thead th`） | `ledger-list-v2.css` | |
| **27 / 26** | 行の右端固定 / 左端固定（`td.ll-pin-r`、`td.ll-pin-l`） | `ledger-list-v2.css` | 列見出しの固定（32、33）より下 |
| **2000** | ツールチップ（`.ll-tip`） | `ledger-list-v2.css` | 新一覧の JS ツールチップ。どの面より上 |
| **5 / 2 / 1** | ドロワーの幅を変えるつまみ / 列の幅を変えるつまみ / レールの件数の印 | `ledger-list-v2.css` | 親の重なりの中の小さな重なり |

```
最前面: ツールチップ (2000) > モーダル (999) > ファイルインスペクタ (100)
        > モーダルを開いた台帳ヘッダ (90) > 下部バー (85) > 関連案件パネルなど (80)
        > ドロワー (70) > 上部バー (60) > 検索バンド (55) > レール (50)
        > ページャ (41) > 台帳ヘッダ (40) > フォルダの帯 (35)
        > 列見出し (30〜33) > 固定列 (26〜27)
```

- 旧一覧の秘密区分スタンプ（`fixed top-16 right-4`、55 と 50）は、新一覧に出さない。機密区分は台帳ヘッダのチップで示す。
- 上部バー（60）の中のメニューは、検索バンド（55）より手前に出る。検索バンドの候補は、検索バンドの中の重なり（`z-40`）に収まる。
- 新しい面を足すときは、上の表のどこへ入るかを決めてから値を選ぶ。任意値（`z-[…]`）は、表に無い値を作らない。

## 新フォーム（台帳フォーム再設計）の階層

台帳の作成と編集の新フォームは、単独画面と、新一覧の上に開くサイドシートの 2 つの入れ物で同じ部品を使う。
値は 2026-10-11 に、本番 Blade の試作（F3）でブラウザの `getComputedStyle` と `elementFromPoint` から読み取った（デスクトップは幅 1820px、モバイルは 375 × 812 と 375 × 480）。
定義は `resources/css/ledger-form-v2.css` と、新フォームの Blade（`resources/views/livewire/ledger/v2/form.blade.php`、`livewire/ledger/v2/form-sheet-host.blade.php`）。
構成の全体は [台帳フォーム（新）の構成](ledger-form-v2.md) にある。

| z-index | 用途 | 定義の場所 | 備考 |
|---------|------|-----------|------|
| **999** | 担当者の選択、点検依頼のコメント、版の衝突のモーダル | DaisyUI の `.modal` | シートの中にあるときは、シート（90）の重なりの中の 999。シートの面に `transform` と `backdrop-filter` が無いので、画面全体を覆って中央に出る |
| **100** | ファイルインスペクタの外枠 | 新一覧と同じ（`.ll-shell [wire\:name=...]`） | シート（90）より上。背景（55）がシートも覆う |
| **95** | 閉じる前の確認（未保存の変更があるとき） | `form.blade.php`（`z-[95]`） | フォームの重なりの中で、目次のシート（90）より上 |
| **90** | 新一覧の上のシートと、その背景 | `form-sheet-host.blade.php`（`z-[90]`） | モバイルの下部バー（85）より上。80 にすると、下部バーがシートの保存バーに被って保存を押せなかった（F3 で測った） |
| **90** | 目次のシート（入れ物の幅 900px 以下） | `.ll-form-tocsheet` | フォームの重なりの中で、保存バー（85）より上 |
| **85** | 保存バー（`.ll-form-savebar`） | `ledger-form-v2.css` | フォームの重なりの中。下端に付く |
| **60** | 上部バー（単独画面）とシートの見出し | `form.blade.php`（`z-[60]`） | フォームの重なりの中 |
| **20** | 区切りの見出し（`.ll-sec-head`、sticky） | `ledger-form-v2.css` | スクロールの面の上端に付く |

```
シートで開いたとき: モーダル（シートの中の 999）≒ シート (90) の中で最前面
        ファイルインスペクタ (100) > シートと背景 (90) > 下部バー (85) > 関連案件パネルなど (80)
シートの中: 目次のシート (90) > 保存バー (85) > 見出し (60) > 区切りの見出し (20)
```

- 区切りの見出しの高さは `--ll-form-sec-head-h` で持つ。新一覧の `--ll-sec-head-h` は `ledger-list-v2.js` が台帳ヘッダの高さ（モバイルで 153px）で上書きするため、借りると見出しが 153px になった。
- シートの中のモーダルは、Esc で閉じない（担当者の選択）。シートの Esc は、開いたモーダルがあるときは閉じない。

### モーダル系の補足

- **MaryUI `<x-mary-modal>`**: DaisyUI の `modal` クラスをラップ。デフォルトでは `z-50` 以上（DaisyUI 標準）。プロジェクト内では重要なダイアログで `z-[9999]` を明示的に指定するケースあり。
- **DaisyUI `.modal`**: デフォルトで `position: fixed` + `z-index` 持ち。 backdrop は同じスタッキングコンテキスト内で低い値、modal-box が高い値。
- **権限ダイアログ / 活動履歴ダイアログ**: `records-table.blade.php` 内で `<x-mary-modal>` 使用。backdrop-blur 付き。z-index は MaryUI/DaisyUI デフォルトに依存。

## 定義の編集の試作（台帳定義とフォルダ v2、R6）

台帳定義の編集 v2 の試作（R6。X4 で `LedgerDefine\V2\DefineEdit` へ移した）で、2026-10-24 にヘッドレスの Chrome の `elementFromPoint` と `getComputedStyle` から読み取った（デスクトップ 1440x900、タッチ 390x844）。

| z-index | 用途 | 備考 |
|---------|------|------|
| **95** | 保存前の確認 | 画面全体を覆う。シートより上 |
| **90** | プレビューのシートと背景 | 保存バー（85）と上部バー（60）を覆う。台帳フォームのシートと同じ値 |
| **88** | 木の行と区切りの「⋯」のメニュー（`fixed`） | 木のスクロール枠（`overflow-y: auto`）の中に置くと、下の行で枠に切られ、保存バーに隠れた。`fixed` にして保存バー（85）の上へ出す |
| **85** | 保存バー | 台帳フォームの保存バーと同じ |
| **60** | 上部バー | 一覧と同じ |

- `.ll-form` は `container-type: inline-size` を持つので、`fixed` の座標は `.ll-form` の左上が基準になる。入れ物の左上を引いて決める
- 試作に sticky の要素は無い。木の検索帯と保存バーは、スクロール枠の外（`flex-none`）に置いた

## G4 で測って足した値（2026-12-05）

G4の R6 で、G4 の 9 画面（幅 1280 と 375）の `position: fixed`、`position: sticky`、`z-index` が `auto` でない要素を、`getComputedStyle` から読んだ。
新しい階層の値は要らない。表に無かった値は次の 3 つで、どれも今の値と矛盾しない。

| z-index | 用途 | 定義の場所 | 備考 |
|---------|------|-----------|------|
| **30** | 読み込み中の覆い（`absolute inset-0`） | `components/element/loading-overlay.blade.php` | 関連レコードのタブで読み込み中に出る。列見出し（30 台）と同じ層で、親の重なりの中に閉じる |
| **25** | 記録の本体の `sticky` の帯（`.ll-rb--page`） | `ledger-list-v2.css` | 記録の詳細で上に貼り付く。上部バー（60）より下、タブ（2）より上 |
| **85** | 保存バー（`.ll-form-savebar`）を、記録の詳細でも使う | `ledger-form-v2.css` | フォーム以外（詳細）にも出る。下部バー（85）と同じ値 |

`tr.hover.z-30`（関連レコードの見出しの行）は `position: static` なので、`z-index` は効かない。

## レイヤー分けの原則

```
最前面:  トースト (10000) > 重要モーダル (9999) > 通常モーダル (~50-80)
         > navbar wrapper (60) > nav dropdown (60, ラッパー内)
         > confidentiality-stamp (55/50) > sticky announcement (50)
         > drawer-side (40) > validation-error-summary (35)
         > sticky search header (20) > info-block (10) > 通常コンテンツ (0)
```

- **navbar wrapper (60)** が stacking context を作り、内部の dropdown (z-60) を包含。stamp (55) より上位。
- **confidentiality-stamp (55/50)** は navbar wrapper (60) より下 — dropdown メニューを隠さない。
- **sticky search header (20)** は通常コンテンツより上で十分。

## 修正履歴
- 2026-10-11: 新フォーム（台帳フォーム再設計 F3）の階層を、ブラウザで測って追加した。新一覧の上のシートは 90（モバイルの下部バー 85 より上）、保存バーは 85、目次のシートは 90、区切りの見出しは 20。
- 2026-10-08: 新一覧（`/ledger-v2`）の階層を、ブラウザで測って追加した。ファイルインスペクタの外枠は 100、関連案件パネルは 80、ドロワーは 70、上部バーは 60、検索バンドは 55、レールは 50。
- 2026-09-27: CSV 取り込みの進行トーストを追加。`fixed bottom-4 right-4 z-100`（未生成の任意値）では台帳リストの後ろに隠れたため、MaryUI トーストと同じ層 `z-[999]` に置き直し、位置を `fixed top-24 right-4` に移した。navbar ラッパー (60) より下の上部に置くことで、ドロップダウンメニューを隠さない。
- 2026-07-13: `tenant-switcher.blade.php` のドロップダウンパネルを `min-w-max` (`z-10`) から `w-72`（テナント名は折り返し表示）+ `z-60` に修正。sm 未満は `max-sm:fixed max-sm:left-2 max-sm:right-2 max-sm:top-14 max-sm:w-auto` で画面全幅の fixed 表示に切り替え、モバイル (375px) でのパネル左側見切れを解消。nav dropdowns の既存 `z-60` 系列（レイヤー表参照）と整合。
- 2026-07-12: sticky search header の z-index 修正 (`z-40` → `z-20`) に続き、さらに `confidentiality-stamp` (`z-[55]`/`z-[45]` → `z-55`/`z-50`) と `nav dropdown` (`z-[30]` → `z-60`) を修正。**根本原因**は `appWithDrawer.blade.php` の navbar ラッパー (`fixed top-0 w-full z-30`) が stacking context を作り、内部の dropdown を閉じ込めていたこと。ラッパーを `z-30` → `z-60` に引き上げて解決。Tailwind v4 では任意値 `z-[N]` がビルド生成されないことがあるため、ビルド済みスケール内の値を選択する必要がある点を併記。
- 2026-06-13: 検索サジェスト dropdown (`components/ledger/search.blade.php`) を `z-40` 階層に追加。親ラッパーにも `z-40` を設定し、`records-table` の `z-20` fixed footer 等より前面に表示。
- 2026-01-17: `close-window-button.blade.php` のモーダルが `z-[35]` のバリデーションパネルの裏に回ることがあったため、`z-[50]` から `z-[100]` に引き上げ。
- 2026-01-17: 整合性の追求のため `column-options.blade.php` も `z-[100]` に修正。
- 2026-01-17 (追加修正): `x-teleport="body"` を導入し、z-index を `z-[9999]` に一括引き上げ。
- 2026-01-17 (追加修正): トースト通知がテレポートされたモーダルの裏に隠れる問題を解決するため、トーストを `x-teleport="body"` 化し、z-index を `10000` に設定。
- 2026-01-26: `delete-column-modal.blade.php` がスティッキーなプレビューパネルの裏に隠れる問題を解決するため、`x-teleport="body"` を導入し z-index を `z-[9999]` に設定。
- 2026-05-01: 秘密区分スタンプ (`z-[45]`) と全体通知アラート (`z-40`/`z-50`) を追加。フォルダツリードロワー (`z-40`)、page-qr-code モーダル (`z-70`/`z-80`)、MaryUI/DaisyUI モーダルの補足を追記。
- 2026-10-12: 新フォームの閉じる前の確認（95）を追加した。試作の Blade の参照を、移した先（`livewire/ledger/v2/form.blade.php`）に直した。
