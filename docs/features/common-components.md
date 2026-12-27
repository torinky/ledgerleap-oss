# 共通 UI コンポーネント

## 概要

LedgerLeap は複数の画面で共用する UI コンポーネントを `App\Livewire\Common` 名前空間に集約しています。

アクティビティ履歴、権限表示、QR コード共有の 3 種類です。

## 目的

各画面に個別に実装すると、アクティビティ履歴や権限テーブルの見た目と動作が画面ごとにばらつきます。

Common コンポーネントに集約することで、見た目と動作を統一し、保守箇所を 1 箇所に絞っています。

## 前提

- LedgerLeap 環境にログインできること
- 対象リソース（台帳、台帳定義、フォルダ）への閲覧権限があること

## 使い方

### アクティビティ履歴（ActivityHistoryDisplay）

台帳、台帳定義、フォルダの操作履歴を時系列で表示します。

作成、更新、削除、ダウンロード、ワークフローイベントなど、監査証跡として記録された項目を一覧できます。

```blade
<livewire:common.activity-history-display
    :resource-id="$ledger->id"
    resource-type="Ledger"
    :include-related-resources="true"
/>
```

パラメーター:

| パラメーター | 型 | 必須 | 説明 |
|---|---|---|---|
| `resource-id` | int | 条件付き | リソース ID。省略時は閲覧できる範囲の履歴を表示 |
| `resource-type` | string | 条件付き | `Ledger` / `LedgerDefine` / `Folder` のいずれか |
| `include-related-resources` | bool | 任意 | 台帳表示時に、親の台帳定義とフォルダのアクティビティも含める |
| `hidden-columns` | array | 任意 | 非表示にしたい列のキーの配列 |

フィルタリング:

- 操作者（複数選択）
- 操作内容（複数選択）
- 説明（完全一致で複数選択）
- 実行経路（`Web画面` / `API` / `MCP（AI）` / `コンソール` のいずれか）
- 期間（開始日、終了日）

ページネーションは 10 件単位です。

```blade
<livewire:common.activity-history-display
    :resource-id="$folder->id"
    resource-type="Folder"
    :hidden-columns="['comment']"
/>
```

### 権限表示（PermissionDisplay）

台帳、台帳定義、フォルダに対してロール、組織、ユーザーごとに付与された権限を表示します。

権限レベルは次の 5 段階です。

| 権限 | 意味 |
|---|---|
| 閲覧 | リソースの読み取り |
| 書き込み | 閲覧に加えて書き換え |
| 点検 | 書き込みに加えて点検 |
| 承認 | 点検に加えて承認 |
| 管理 | 全権限を含む |

上位の権限は下位の権限を含みます（管理 > 承認 > 点検 > 書き込み > 閲覧）。

```blade
<livewire:common.permission-display
    :resource-id="$ledgerDefine->id"
    resource-type="LedgerDefine"
/>
```

パラメーター:

| パラメーター | 型 | 必須 | 説明 |
|---|---|---|---|
| `resource-id` | int | 必須 | リソース ID |
| `resource-type` | string | 必須 | `Ledger` / `LedgerDefine` / `Folder` のいずれか |

1 つの画面に、ロール、組織、ユーザーの 3 つの一覧を並べます。

1. **ロール**: ロールごとの権限レベル
2. **組織**: 組織単位で付与された権限
3. **ユーザー**: ユーザーごとに付与された権限。直接割当と組織経由の継承を区別して表示

各一覧ではロール名、組織名、権限タイプで絞り込みができます。

フォルダの権限は親から子へ継承されます。
子のフォルダで親の権限を取り消すことはできません。

### QR コード共有（PageQrCode）

現在表示中の画面の URL を QR コードで共有します。

台帳作成、台帳編集、台帳複製の画面では、QR コードモーダルの代わりにプリフィルモーダルを開きます。

```blade
<livewire:common.page-qr-code trigger-type="mary"/>
```

パラメーター:

| パラメーター | 型 | 必須 | 説明 |
|---|---|---|---|
| `trigger-type` | string | 任意 | `mary`（デフォルト。MaryUI ボタン）または `filament`（Filament アクション） |
| `hide-trigger` | bool | 任意 | `true` にするとトリガーボタンを非表示にします。外部からイベントでモーダルを開く場合に使用 |

MaryUI の場合、`openModal()` を呼び出して任意のタイミングでモーダルを開けます。

QR コードは 250x250px の SVG で生成され、ダウンロード可能です。ダウンロードファイル名は URL から自動生成されます。

## 確認方法

1. 任意の台帳詳細画面を開く
2. アクティビティ履歴タブで操作履歴が時系列で表示されることを確認
3. 権限表示タブでロール、組織、ユーザーごとの権限が正しく表示されることを確認
4. QR コードボタンからモーダルが開き、読み取り可能なコードが表示されることを確認
5. QR コードをモバイル端末でスキャンして、対象画面が開くことを確認

## 使い分け

| 画面の目的 | 使うコンポーネント |
|---|---|
| 誰がいつ何を変更したかを確認したい | ActivityHistoryDisplay |
| この台帳を誰が閲覧、編集できるかを確認したい | PermissionDisplay |
| この画面を他の人に共有したい | PageQrCode |
| これらをすべて 1 画面にまとめて表示したい | 親コンポーネントで複数を並べて配置 |

## 制約

- ActivityHistoryDisplay は `WithoutUrlPagination` と `WithPagination` を併用します。親コンポーネント側でページネーションキーが競合しないよう注意してください。
- PermissionDisplay は `#[Locked]` 属性で `resource-id` と `resource-type` を固定しています。Livewire の update リクエストで付け替えると、開いたときに検査した対象の外の権限一覧が読めるため、変更はできません。
- PermissionDisplay は `$listeners = ['refreshPermissions' => '$refresh']` で、権限変更後に自動再描画します。
- PageQrCode の QR 生成は `SimpleSoftwareIO\QrCode` パッケージに依存します。

## 関連

- [フォルダとアクセス権限](folders-and-access.md)
- [通知、履歴、お知らせ](notifications-history-and-announcements.md)
- [MCP クライアントガイド](../api/mcp-client-guide.md)
