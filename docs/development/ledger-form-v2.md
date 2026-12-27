# 台帳フォーム（新）の構成

台帳レコードの作成、編集、複製の新しい画面の構成と、直すときの注意をまとめる。
旧の画面（`CreateColumn`、`ModifyColumn`）は、新旧の比較が終わるまで残る。

## 出し分け

- フラグ `ledger_form_v2`（`config/ledgerleap.php`、環境変数 `LEDGER_FORM_V2_ENABLED`）。初期値は OFF。
- URL は旧と同じ（`ledger/create/{id}`、`ledger/edit/{id}`、`ledger/duplicate/{id}`）。点検箇所に印刷した QR と事前入力のリンクが指すので、変えない。
- コントローラ（`CreateController`、`UpdateController`、`DuplicateController`）が、フラグで旧のビューか新のビュー（`resources/views/ledger/v2/create.blade.php`、`edit.blade.php`）かを選ぶ。権限の判定、事前入力の検証は、旧と同じ処理を通る。

## 部品の構成

| 部品 | 場所 | 役割 |
|---|---|---|
| `FormCreate`、`FormEdit` | `app/Livewire/Ledger/V2/` | 作成と編集の Livewire 部品。`CreateColumn`、`ModifyColumn` を継承し、保存と検証と添付は旧の処理を通す |
| `RendersLedgerForm` | `app/Livewire/Ledger/V2/Concerns/` | テナントへの所属の確認、表示設定、描画、利用者メニューの設定の保存 |
| `HandlesLedgerFormFields` | `app/Livewire/Traits/` | 区切りごとの列、項目単位の検証、必須の進み具合。旧と新で共有する |
| `form.blade.php` | `resources/views/livewire/ledger/v2/` | 単独画面とサイドシートが共有する 1 つのビュー |
| `partials/` | 同上 | `header`、`field`、`choice`、`toc`、`prefill-modal`、`validation-summary`、`files`、`files-pending` |
| `FormAttachmentPresenter` | `app/Services/Ledger/` | 添付 1 行の表示用の形。処理の状態（24 値）を 4 群（待ち、処理中、失敗、無表示）にまとめる |
| `ledgerFormFiles.js` | `resources/js/` | 添付の一覧の Alpine 部品（`llFormFiles`）。FilePond のイベントと、状態の取り直しを持つ |

- 単独画面とシートは、入れ物だけが違う。中身は `form.blade.php` で、`$inSheet` で見出しと閉じ方だけが変わる。
- シートの部品は `/livewire/update` から直接 mount され、ルートの中間処理を通らない。テナントへの所属と権限の判定は、各部品の `mount()` で行う（`assertTenantAccess`）。

## 状態の持ち主

- 項目の値、検証のエラーは Livewire（`content`、`validationErrors`）。
- 区切りの開閉、目次の位置、保存を試みたか（`submitted`）、閉じる確認は Alpine。`form.blade.php` の `x-data` にある。
- 入力済み、変更あり、必須の残り、進捗は、`$wire.content` から Alpine が数える。項目を離れたときの往復で描き直しを省いても、表示が追いつくため。
- 項目の送信は、項目を離れたとき（`wire:model.live.blur`）、選択、ラジオ、チェックは変えたとき（`.live.change`）。素の `.blur` と `.change` は Livewire 4 では送らない。
- 検証が通り、前後ともエラーの無い項目の更新は描き直さない（`skipRenderIfQuiet`。`content.*` の更新だけ）。

## 必須とエラーの表現

- 必須の項目だけに、項目の前の縦棒（`data-ll-req-bar`）を出す。棒は左の余白（`pl-5`）の中に絶対位置で置く。棒の有無と太さで、項目名と入力欄の開始位置はずれない。
- 棒の状態は 3 つ。必須で未入力は橙の実線（4px、#c07d00）、入力済みは青緑の実線（4px、#009e73）、エラーは朱の実線（6px、#cc3311）。赤と緑の組は使わない。色だけに頼らず、「必須」バッジと、エラーの文と、棒の太さを重ねる。値は WCAG 1.4.11 の 3:1 と色覚の模様で選ぶ（`LedgerFormV2ColorContrastTest`）。
- 必須の入力欄の枠は 3px。テーマのデフォルトが 2px なので、2px では差が出ない。
- 項目を離れたときの警告は、棒と項目の下の文の 2 か所だけ。トーストは出さない（`quietValidation()` のフック。旧はデフォルトで出す）。
- 上部の一覧（`partials/validation-summary.blade.php`）、区切りと目次の件数は、保存のボタンを押した後（`submitted`）だけ出す。一覧は GOV.UK の error summary の型で、必須と形式を分けて列挙し、押すとその項目へ移る。出たときはフォーカスを一覧へ移す。

## 選択肢の見せ方

`partials/choice.blade.php`。ラベルの最長の字数と件数で自動で切り替える。

| 最長 | 件数 | 見せ方 |
|---|---|---|
| 12 字まで | 12 件以下 | ボタン（折り返す） |
| 13〜24 字 | 6 件以下 / 12 件以下 | カード 1 列 / 2 列 |
| 25 字以上 | 6 件以下 | カード 1 列 |
| 上以外 | | 検索つき（`window.llChoice`、`resources/js/ledgerEdit.js`） |

検索は画面の中だけで絞る（空白区切り、全角半角と大文字小文字を区別しない）。選ばれた状態は `ledger-form-v2.css` の `:has(input:checked)`。

## 表示設定

利用者メニューの「表示」「文字」は、新一覧と同じ利用者設定（`LedgerListPreferences`）に保存する。
メニュー（`layouts/partials/list-view-settings.blade.php`）は一覧の部品に結びつくので、フォームでは `formSettingsOnly` で 2 つだけを出す。
項目の間、ラベルと入力の間、区切りの余白は、表示 5 段の変数（`--ll-form-gap` ほか。`ledger-form-v2.css`）で変わる。

## テーマと国際化

- flatpickr の本体の CSS は明るい配色の固定値で、JS から後で読まれる。`ledger-form-v2.css` で daisyUI の変数に上書きし、`html` を前置して詳細度で勝つ。
- マークダウン欄（EasyMDE 2.21.0）も同様に、`.ll-form` を前置して上書きする。
- EasyMDE は、`imageTexts` と `errorMessages` を設定で日本語にできる。ツールバーの説明は設定で変えられないので、`ledgerEdit.js` が描画後に置き換える。状態バーの語は CSS の `content` で替える。本体が `translations` に対応したら、置き換えの JS を外す。

## 添付

- FilePond は「落とす、選ぶ、アップロードする」だけを担う。一覧は FilePond の外に Alpine で描く（`partials/files.blade.php`、`ledgerFormFiles.js`）。構造は、モック v1.4 と 2026-10-12 の利用者の決定による。
- 一覧の元は、サーバが渡す保存済みの行（`formAttachmentRows`）と、FilePond のイベント（`addfile`、`processfileprogress`、`processfile`、`removefile`）から作る今回の追加。保存済みの添付は FilePond へ入れない。
- 並べ方は、失敗、アップロード中、処理中や待ち、今回の追加、保存済みの順。表示数は一覧が 5 件、並べる表示が 8 件で、あとは「もっと見る」。画像だけの項目は、並べる表示を初期値にする。
- 処理の状態は、待ちか処理中の行があるあいだだけ、5 秒おきに `refreshAttachmentStates` で取り直す。再試行は `retryAttachment`。どちらも、渡された ID を、このレコードの添付に絞る。
- 処理の状態は、記録を保存して `AttachedFile` の行が作られてから始まる（`AttachmentStoreService::createRecord`）。保存前の添付には、アップロードの進み具合（%）と「保存前」しか無い。保存のあと、サーバが `ll-attachments-saved` を出し（`afterLedgerWritten`）、一覧が「保存前」の行を保存済みの行（状態つき）へ入れ替え、状態の取り直しが始まる。
- アップロードできる大きさは、Livewire の一時アップロードの規則（`livewire.temporary_file_upload.rules`、初期値は 12MB）で決まる。画面は、選んだ時点でこれを超えるファイルを断り、理由を行に出す（`FormAttachmentPresenter::maxUploadKb`）。モックの「1つ20MBまで」は、列の設定が入るまで出さない。
- 編集を中断して開き直したとき（2026-10-12 に確認）: 保存していない追加は、画面から消える。サーバの一時ファイル（`livewire-tmp`）は残るが、記録には付かず、24 時間で片づく。`AttachedFile` の行も作られない。入力途中の値と、追加したファイルの名前を端末に残して戻すか尋ねる動作（ローカル下書き。計画 §5.8、機能対応表 J）は、F6 で入れる。ファイルの中身は端末に残さず、戻したあと付け直してもらう。下書き保存（サーバ）した添付は、記録に付いて処理が始まっており、開き直しても残る。
- 変更は、記録の保存ボタンを押したときにだけ確定する。保存済みの添付を外すと、一覧から「外す予定」の欄へ移るだけで、保存までは戻せる（`handleFileRemoval` が `deletedContent` に積み、`cancelFileRemoval` が戻す）。保存で `AttachedFile` を論理削除し、実ファイルは消さない。過去の版へのロールバックで戻すため（`RollbackService` が論理削除の行も探して戻す）。
- アップロード中は保存できない。一覧が送信中の件数を数え（`uploadingCount`）、`ll-files-uploading` でフォームへ知らせる。フォームは `uploading`（列ごとの件数）を持ち、保存系のボタン（`data-ll-save-action`）を `uploadingTotal() > 0` で無効にし、理由を保存バーに出す。`x-data` の getter は `Object.assign` で値が固定されるので、`uploadingTotal()` はメソッドにしてある。承認済みなどの無効は `data-ll-locked` で受ける。一覧が取り壊されるときは、その列の件数を 0 に戻す。
- FilePond の内蔵の一覧が受けていた操作を、自前の一覧が受ける。送っている途中の中止（`server.process` の `abort`）、送り終えた追加の取り消し（`revert`）、拒否の理由、再送。
- 状態の語は `ledger.uploadedFile.status.*`、色と群は `FormAttachmentPresenter::groupOf`。完了は何も出さない。
- 添付待ち（取り込み）は、`wire:ignore` の外の `files-pending.blade.php` に出す。外す予定の欄と取り下げの確認は F6、カメラは F9、許容形式の設定は台帳定義の側にある。
- 見本の台帳定義と記録（すべての状態、30 件、添付待ち、承認済みなど）は、`DemoFileAttachmentShowcaseSeeder` が demo-tenant に作る。流し方: `./vendor/bin/sail artisan db:seed --class=DemoFileAttachmentShowcaseSeeder`。何度流しても増えない。

## モバイルの下部バー

- 幅 600px 未満（入れ物の幅。`@container llform`）は、別のマークアップの下部バー（`ll-savebar-narrow`）を出し、広い幅のバー（`ll-savebar-wide`）は隠す。どちらも `data-ll-form-savebar` を持ち、内容の下の余白は、見えている方の、測った高さ（`--ll-savebar-live`）に追従する。
- 1 行（52px）。左に目次、中央に必須の進み（数字だけ。棒は目次のシートの中）、右に「⋯」と主ボタン。
- 主ボタンは 1 つ。ワークフローありで作成か下書きなら「点検を依頼」、レビュー中は「変更を保存」、ワークフローなしは「保存」。副操作（下書き保存、事前入力リンクと QR、閉じる）は「⋯」のシート（`ll-form-moresheet`）。閉じるは、見出しの左の ✕ にもある。
- キーボードが出ている間（入力欄にフォーカスがあり、`visualViewport` の高さが 150px 以上縮んだとき。`ledgerFormKeyboard.js`）は、狭い幅のバーを畳む（`data-kbd`）。フォーカスが外れるとバーが戻る。実機でしか確かめられない。
- 送信中は、主ボタンが「送信中 n」になって無効になる（段は増やさない）。

## 落とし穴

- Alpine の式にサーバの値を埋めると、Livewire の morph の後に更新されない。状態は `$wire.<prop>` を読む（棒の状態は `$wire.validationErrors`）。
- `x-show` の要素に `display: grid` を付けると効かない。区切りの中身は `display: flex` の縦並び（`.ll-sec-body`）。
- `x-mary-markdown` の設定は、JSON の末尾の `{}` を削る。入れ子の設定（`imageTexts`、`errorMessages`）を末尾に置くと、編集欄が消える。スカラーの設定を最後に置く。
- フォームの JS（`ledgerEdit.js`）の関数は、Alpine の式より先に読まれる必要がある。サイドシートでは、開くときに読み込む。
- 選択肢の選ばれた状態は、Livewire の JS が input に checked を付ける（`livewire.esm.js`）。サーバの HTML には載らないので、試験で `checked` を探しても通らない。見た目は `ledger-form-v2.css` の `label:has(input:checked)` が受ける。
- エラーを前後へたどる処理（`validationErrorNavigator`）は、旧の `.validation-error-highlight` を探す。v2 には無いので、`form.blade.php` の `updateErrorList()` が `$wire.validationErrors` から数える。
- `x-data` に `init()` を書くと、`Object.assign(validationErrorNavigator(), {...})` の navigator の `init()` を上書きする。エラーをたどる窓口の受け取り（scroll-to-error、navigate-error）が動かなくなる。v2 は `init()` の最初で `validationErrorNavigator().init.call(this)` を呼んで戻す。実機で確かめるまで落とし穴に気づけない。
- 一覧が出たときのフォーカスは、0 件から増えたときだけ移す。1 件ずつ直すたびに移すと、入力中の項目から引きはがす。
- FilePond の根（`.filepond--root`）は、JS が項目から高さを計算して `style` に入れ、さらに `contain: size` を持つ。一覧を隠して落とす枠だけにするには、`height: auto`、`contain: none`、`.filepond--drop-label` の `height: auto`（FilePond の初期値は 0）を、すべて `!important` で上書きする（`ledger-form-v2.css` の `.ll-fp`）。どれか欠けると、枠が 0px に潰れるか、下の一覧に重なる。
- Livewire の公開プロパティは、`/livewire/update` から書き換えられる。`ledgerId` は `#[Locked]` にし、添付の 3 つのアクション（`refreshAttachmentStates`、`retryAttachment`、`formAttachmentRows`）は、公開プロパティでなく開いた記録（`ledgerRecord`）で絞る。再試行は、失敗の群の添付だけを受ける。
- `$this->dispatch('event', component: ...)` の `component` は、Livewire が宛先の部品として扱う（存在しない部品で例外になる）。部品の ID を渡すときは別の名前（`formId`）にする。
- `x-init` の中にコメント（`//`）を書くと、Alpine が式を 1 行にまとめるときにコードを巻き込み、構文エラーになる。説明は Blade のコメントに書く。
- Livewire の morph は、コンポーネント内の要素の `style` を、サーバの HTML に合わせて消す。画面側で測った値（固定した一覧の高さ、保存バーの高さ）は、`document.documentElement` の CSS 変数（`--ll-sticky-top`、`--ll-savebar-live`）に置く。

## テスト

- `tests/Feature/Livewire/Ledger/V2/LedgerFormV2Test.php`: 出し分け、権限、同値（旧と新が同じ記録を作る）、見出し、棒、選択肢、設定、エラーの一覧、取り込み中の注意、閉じる前の確認。
- `tests/Feature/Livewire/Ledger/V2/LedgerFormV2ColorContrastTest.php`: 必須の棒の 3 色が WCAG 1.4.11 の 3:1 を保つこと。
- `tests/Unit/ValidationErrorSummaryStructureTest.php`: 必須と形式の分け方（旧の一覧と共有）。
- `tests/Unit/FormAttachmentPresenterTest.php`、`tests/Feature/Livewire/Ledger/V2/FormAttachmentTest.php`、`tests/js/ledger-form-files.test.js`: 添付の状態の群分け、保存済みの行、状態の取り直しと再試行の範囲、一覧の並べ方と件数。
- 旧の型ごとの試験は、`formClass()` で部品を差し替えられる形にしてあり、`V2/FormCreate*Test` が新の部品に向けて同じ試験を流す。旧の試験を足すときも、この形にする。
