# 変更履歴機能

## 概要

変更履歴機能は、LedgerLeap
において、データの変更内容を記録し、追跡するための機能です。この機能により、誰が、いつ、どのようにデータを変更したのかを把握し、データの透明性と信頼性を確保することができます。Ledger（台帳）のレコードや、LedgerDefine(
台帳定義)の変更は、`App\Models\LedgerDiff`で管理します。ユーザーの操作は、`Spatie\Activitylog`パッケージを利用して、
`App\Models\CustomActivity`に記録されます。

## 機能詳細

### 台帳の変更記録

* 台帳のデータの追加、更新、削除などの操作が行われた場合、`App\Models\LedgerDiff`にその変更履歴が記録されます。
* `App\Models\LedgerDiff`には、変更が行われた時刻、変更を行ったユーザー、変更前後の値などが記録されます。
* `App\Models\LedgerDefine`の変更内容についても、`App\Models\LedgerDiff`に記録されます。

### ユーザーのアクティビティ

* ユーザーが台帳データやLedgerDefineに対して行った操作（作成、更新、削除など）は、`Spatie\Activitylog`パッケージによって
  `App\Models\CustomActivity`に記録されます。
* 変更したユーザーや、変更した日時を確認することができます。

### 変更履歴の確認

* 台帳やLedgerDefineの変更履歴は、詳細画面で確認することができます。
* 変更前の値と変更後の値を比較することができます。
* 台帳やLedgerDefineを変更したユーザーを確認することができます。
* 台帳を変更した時の通知については、`App\Services\NotificationService`で管理します。

### CSV 取り込みで作られる版

`App\Models\LedgerDiff` の `change_source` は、版がどの経路で作られたかを示します。
画面の編集は `edit`、CSV 取り込みは `import_create`、`import_revive`、`import_update`、`import_fill_approved`、`import_change_approved`、`import_attach` のいずれかです。
`ledger_import_id` は、版を作った取り込みの番号です。画面の編集では 0 です。

履歴タブは、取り込みで作られた版に種類のバッジと取り込み番号（`#12` のような表示）を出します。
取り込み番号は、管理者が `ledger-import:attach-files` コマンドで添付待ちを片付けるときの引数になります。

`import_attach` の版は、管理者のコマンドが添付を足したときに、1 回の実行につき 1 レコード 1 つ作られます。

- 内容は添付の追加だけです。
- レコードの状態、更新日時、作成者、更新者は変わりません。
- 点検待ちや承認待ちのレコードでも作成中へ戻りません。承認者は、点検の後に添付が増えた事実をこの版で知ります。
- 版の更新者は、取り込みを実行した利用者です。

### 変更のトリガー

変更履歴は、以下のタイミングで記録されます。

* 台帳データの作成
* 台帳データの更新
* 台帳データの削除
* 台帳定義の作成
* 台帳定義の更新
* 台帳定義の削除
* モデルが変更された時

## 関連ファイル

* `App\Models\LedgerDiff`: 台帳データの変更履歴を管理するモデル。
* `App\Models\CustomActivity`: ユーザーのアクティビティを記録するモデル。
* `Spatie\Activitylog`: ユーザーの操作を記録するパッケージ。
* `App\Services\NotificationService`: 変更の通知を管理するサービス。
* `/lang/ja/ledger.php`: 日本語の翻訳ファイル
