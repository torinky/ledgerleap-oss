# Search API

## 目的

`GET /api/v1/search` と `POST /api/v1/search` は、LedgerLeap の台帳を検索するための公開 HTTP REST API です。クライアントはキーワード、タグ、フォルダ、台帳定義、作成者、日付範囲などで台帳を検索できます。

## 対象読者

開発者と API 利用者（クライアント実装者、統合者）

## 概要

- 提供エンドポイント: `GET /api/v1/search`, `POST /api/v1/search`
- 認証: Sanctum Bearer token（能力は `read:*` か `*`。[トークンの能力](README.md#トークンの能力ability)）
- 主な機能: 全文検索、タグ/フォルダ/台帳定義/作成者による絞り込み、件数取得（`mode=count`）
- 日本語とマルチバイトの検索は `POST`（JSON ボディ）を推奨

## エンドポイント（契約）

### GET /api/v1/search
クエリ文字列でパラメータを渡します。簡易な呼び出しやブラウザからの確認に適しています。

### POST /api/v1/search
JSON ボディでパラメータを渡します。日本語や長文、複雑な条件を扱うときに推奨します。

## パラメータ

| パラメータ | 型 | 説明 |
|---|---|---|
| `q` | string | 全文検索キーワード（最大 255 文字） |
| `tags` | string | カンマ区切りのタグ名。すべてのタグを持つ台帳に絞り込む（AND） |
| `folder_id` | integer | 指定フォルダと配下を再帰的に検索 |
| `ledger_define_id` | integer | 台帳定義 ID で絞り込み |
| `creator_id` | integer | 作成者ユーザー ID で絞り込み |
| `exclude_q` | string | 除外キーワード |
| `exclude_tags` | string | カンマ区切りの除外タグ名 |
| `created_from` | date | 作成日の開始日 |
| `created_to` | date | 作成日の終了日 |
| `updated_from` | date | 更新日の開始日。増分の取り込みに使う |
| `updated_to` | date | 更新日の終了日 |
| `mode` | string | `search`（デフォルト）または `count`（`count` は件数のみ取得） |
| `limit` | integer | 取得件数。1 から 100 まで、デフォルトは 10 |
| `offset` | integer | 取得開始位置。デフォルトは 0 |
| `order_by` | string | `composite_score`（デフォルト）、`activity_score`、`created_at`、`updated_at`、`id`、`semantic_score`。これ以外の値は 422 |
| `order_direction` | string | `asc` または `desc`（デフォルト） |

日付は `YYYY-MM-DD` 形式で指定します。

`created_between` は形式だけを検査し、このエンドポイントの作成日絞り込みには使われません。作成日は `created_from` と `created_to` で指定します。

`order_by=semantic_score`（意味スコア順）は `q` を伴う場合だけ使えます。

**注意**: GET で日本語を使う場合は URL エンコードが必要です。POST では JSON ボディでそのまま日本語を送信できます。

## レスポンス（例）

通常の検索は `data`（結果配列）と `meta`（ページ情報）を返します。

```json
{
  "data": [
    {
      "id": 58,
      "define": { "id": 52, "name": "[DEMO] 営業日報", "description": "日々の営業活動を記録する台帳です。" },
      "content": { "件名": "4 月の点検", "対応": ["あり"] },
      "folder": { "id": 5, "name": "営業部", "path": "/本社/営業部" },
      "tags": [ { "id": 3, "name": "重要" } ],
      "updated_at": "2026-04-01T09:00:00.000000Z"
    }
  ],
  "meta": { "total": 7, "limit": 10, "offset": 0 }
}
```

`data` の各要素は、ID、台帳定義、内容、フォルダ、タグ、更新日時を持ちます。

`content` は列名をキーにした対応表です。
チェックボックスの列は、選ばれている表示名の並び（例 `["あり"]`）で返します。
`content_attached` は添付ファイルがある台帳だけに付き、配列の添字は列 ID です。
`folder` はフォルダが定まらないときに `null` になります。
`tags` は台帳定義に付いたタグです。

識別番号、ステータス、スコア、作成日時は独立した項目としては返しません。
必要な値は `content` の該当する列から取ります。
返却項目は将来拡張される可能性があります。

`mode=count` を指定した場合は件数のみを返す軽量レスポンスになります:

```json
{ "meta": { "total": 7 } }
```

## エラーと制約

- `401` — 認証トークンが無い、または無効
- `403` — トークンの能力が足りない、またはテナントに所属していない
- `422` — パラメータ形式が不正
- `200` + 0 件 — 検索条件に一致しない、または閲覧権限の範囲外

制約:
- レスポンスは認証済みユーザーが閲覧可能なフォルダに自動で絞り込まれます。画面と同じく `view_ledgers` の権限も必要で、無い場合は 0 件が返ります。権限のないフォルダを指定した場合、403 ではなく 0 件が返ります。
- `order_by=semantic_score` で `q` を省くと、検証は通るものの検索の実行時にサーバーエラー（500）になります。
- 本ページは HTTP REST API の契約です。MCP （SearchLedgersTool など）は別の契約とレスポンス形式を持ちます。MCP に関する利用方法は別ページを参照してください。

## 使用例

### POST（日本語検索）

```bash
curl -X POST http://localhost/api/v1/search \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"q":"株式会社","tags":"重要,新規","limit":10}'
```

### GET（件数確認）

```bash
curl -G http://localhost/api/v1/search \
  -H "Authorization: Bearer YOUR_TOKEN" \
  --data-urlencode "q=営業日報" \
  --data-urlencode "mode=count"
```

## 実装参照

主要な実装ファイル:

- `routes/api.php` — エンドポイント登録
- `app/Http/Controllers/Api/V1/SearchController.php` — 検索処理
- `app/Http/Requests/Api/V1/SearchRequest.php` — バリデーション
- `tests/Feature/Api/SearchApiTest.php` — 振る舞い検証

**テスト実行:**

```bash
./vendor/bin/sail test tests/Feature/Api/SearchApiTest.php
```

## 関連ドキュメント

- [日本語検索 API 利用ガイド](JAPANESE_SEARCH_GUIDE.md)
- [MCP アーキテクチャと動作フロー](../development/MCP_Architecture_and_Flow.md)
