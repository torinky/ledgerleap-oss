# stancl/tenancy 技術調査レポート Vol. 1 (改訂版)

**日付:** 2025年8月27日
**最終更新:** 2026-11-08

このドキュメントは、`stancl/tenancy` パッケージの主要機能に関する調査結果を記録するものです。

---

## A. URLパスによるテナント識別

### 1. 目的
URL形式を `/{tenant}/...` としてテナントを識別するための、公式に推奨される具体的な設定方法を確立する。

### 2. 結論
`InitializeTenancyByPath` をテナント配下のルートグループに置くことで実現できる。
このアプリの解決キーは `tenants.id` であり、`config/tenancy.php` で検索キーを差し替える必要はない。

### 3. 具体的な設定手順

#### 手順1: ミドルウェアの登録
このアプリでは `routes/tenant.php` のルートグループに `InitializeTenancyByPath` を並べている。
`app/Http/Kernel.php` の `web` グループには入れていない。テナントを持たない画面までテナント解決を要求してしまうためである。

#### 手順2: ルート定義の変更
`{tenant}` をプレフィックスに置き、テナントに属するルートをまとめる。

```php
// routes/tenant.php
Route::group([
    'prefix' => '/{tenant}',
    'middleware' => [
        'web',
        InitializeTenancyByPath::class,
        'auth',
        EnsureAuthenticatedUserHasCurrentTenantAccess::class,
    ],
], function () {
    // ...
});
```

`InitializeTenancyByPath` はパスからテナントを解決するだけで、その利用者にアクセス権があるかは見ない。
後段の `EnsureAuthenticatedUserHasCurrentTenantAccess` を外すと、URL のテナント ID を書き換えるだけで他テナントのコンテキストへ入れる。

#### 手順3: 解決キー
`PathTenantResolver` は `{tenant}` の値を `tenancy()->find()` に渡す。
`find()` はテナントモデルの `getTenantKeyName()` を列名に使うため、解決キーは `tenants` テーブルの主キーであり、このアプリでは `tenants.id` である。
`config/tenancy.php` の `tenant_id_generator` も受け取った ID をそのまま返す。
`slug` のような別の列で解決したい場合は、テナントモデルの主キーをその列に変える。v3 の `config/tenancy.php` に `tenant_resolvers` という項目は無い。

### 4. 補足情報
- **テナントが見つからない場合:** デフォルトでは例外が発生するが、`InitializeTenancyByPath::$onFail` プロパティを設定することで、404ページ表示などに動作をカスタマイズできる。
- **`route()` ヘルパー:** テナントルートに対して `route()` を使う場合、毎回 `tenant` パラメータを渡す必要がある点に注意。

---

## B. シングルデータベースモードでのデータ分離

### 1. 目的
単一のデータベース内で、`BelongsToTenant` トレイトを利用してデータをテナントごとに自動的に分離（スコープ）する方法を理解する。

### 2. 結論
モデルに `BelongsToTenant` トレイトを追加し、対象テーブルに `tenant_id` カラムを作成することで、クエリの自動スコープと `tenant_id` の自動設定が有効になる。
このアプリでは `config/tenancy.php` の `bootstrappers` が空で、テナント初期化時にどの bootstrapper も実行されない。
`tenancy()->initialize()` が切り替えるのは singleton が持つ現在のテナントだけで、DB 接続、キャッシュのタグ、キューの文脈、ファイルの保存先は切り替わらない。
分離は `tenant_id` のグローバルスコープと、ミドルウェアおよび Policy による境界の判定が担う。

### 3. 具体的な設定手順

#### 手順1: bootstrapper を有効にしない
シングル DB で運用するため、テナントごとの DB 接続やファイル保存先を切り替える bootstrapper は動かさない。
`config/tenancy.php` は次の状態にしてある。

```php
// config/tenancy.php
'bootstrappers' => [],
```

`DatabaseTenancyBootstrapper` をコメントアウトして残す形にはしない。
設定に残すと、ほかの bootstrapper が働いているように読めるためである。
有効にするなら、まず `TenancyInitialized` の購読を足し、既存のデータとファイルの置き場所が変わらないことを確かめる。

#### 手順2: マイグレーションの作成
テナントに属するモデルのテーブルに、`tenant_id` を格納するカラムを追加する。

```php
// database/migrations/xxxx_xx_xx_create_posts_table.php
$table->string('tenant_id');
// $table->foreign('tenant_id')->references('id')->on('tenants')->onUpdate('cascade')->onDelete('cascade');
```

#### 手順3: モデルへのトレイト適用
テナントに属させたい全てのモデルに `BelongsToTenant` トレイトを追加する。

```php
// app/Models/Post.php
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

class Post extends Model
{
    use BelongsToTenant;
    // ...
}
```

### 4. 機能
- **クエリの自動スコープ:** テナントを初期化したあとの `Post::all()` のようなクエリは、現在のテナントに属する投稿のみを返す。初期化していないコンテキストではスコープが付かない。
- **`tenant_id` の自動設定:** テナントを初期化したあとに `Post::create([...])` を実行すると、新しいレコードの `tenant_id` カラムに現在のテナントIDが自動的に設定される。初期化していないと null のままなので、キューとコンソールから作るレコードは自分で入れる。
- **テナントなしコンテキスト:** 中央アプリケーションなど、テナントが特定されていないコンテキストでは、このスコープは適用されない。

---

## C. DB分離モードとデータ移行

### 1. 目的
マルチデータベースモードへの移行方法と、その際のデータ移行に関する課題とアプローチを理解する。

### 2. `tenants:migrate` コマンドの役割
このコマンドの主な役割は、各テナントのデータベースに対して、`database/migrations/tenant` ディレクトリに配置された**スキーマ**マイグレーションを実行することである。これはテーブル構造の変更や追加を行うものであり、**データを移行する機能は持たない**。

### 3. データ移行の基本アプローチ
シングルDBからマルチDBへ既存のデータを移行するための専用コマンドは、ライブラリには用意されていない。したがって、**自前でカスタムのArtisanコマンドを作成する**必要がある。このコマンドを `tenants:artisan` コマンド経由で全テナントに対して実行するのが、一般的なアプローチとなる。

### 4. シングルDBからマルチDBへの移行に関する留意事項

カスタムのデータ移行コマンドを作成し実行する際には、以下の点に注意する必要がある。

- **メンテナンスモード:** データ移行中はデータの不整合を防ぐため、アプリケーションを必ずメンテナンスモードにすること。
- **冪等性（べきとうせい）:** 移行スクリプトは、途中で失敗しても安全に再実行できるよう、冪等性を担保した設計にすること。（例: 移行先のデータ有無を確認してから挿入する）
- **外部キー制約:** 関連のあるテーブルを移行する際は、データの投入順序（親テーブル→子テーブル）に注意する。あるいは、一時的に外部キー制約を無効にするアプローチも検討する。
- **パフォーマンス:** 大量のデータを扱う場合は、`chunkById()` などを用いてデータを分割処理し、メモリ消費を抑えること。
- **ファイルストレージ:** データベースの移行と並行して、テナントごとのファイルストレージ分離（パスの変更、ファイルの物理的な移動）も計画し実行する必要がある。
- **テスト:** 作成した移行コマンドが正しく動作することを、少量のテストデータを用いて事前に徹底的にテストすること。
- **切り替え計画:** DB接続情報の変更、`tenancy.php` の設定変更（`DatabaseTenancyBootstrapper` の有効化など）、ルーティングの変更など、本番環境での切り替え手順を詳細に計画しておくこと。

---

## D. テスト手法の確立

### 1. 目的
テナントコンテキストを考慮した、信頼性の高い自動テストを記述する方法を確立する。

### 2. 基本的なテスト手順
テナント固有の機能をテストする場合、テストのライフサイクル内でテナントのコンテキストを初期化する。
このアプリでは `Tests\Traits\RefreshDatabaseWithTenant` を使うと、テストプロセス全体で 1 回だけ `migrate:fresh` と `tenants:migrate` を実行し、各テストはトランザクション内で走る。

```php
// tests/Feature/TenantScopeTest.php

use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class TenantScopeTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    public function setUp(): void
    {
        parent::setUp();

        $this->setUpRefreshDatabaseWithTenant();
        tenancy()->initialize($this->getTenant());
    }

    public function test_a_tenant_can_only_see_their_own_data()
    {
        // ... テストロジック
    }
}
```

### 3. 重要な注意点と制約

- **トレイトの使い分け:** 通常のテストは `RefreshDatabaseWithTenant` を使う。Mroonga の `MATCH AGAINST` を含むテストは `DatabaseMigrationsOnce` を使う。Mroonga の全文検索インデックスはトランザクションの外で更新されるため、ロールバックでは残留データを消せない。
- **CI の残留行:** CI では `CI=true` のとき `migrate:fresh` を飛ばす。前のプロセスが残した行が前提を壊さないよう、共有テナントは作り直す。
- **`Event::fake()` の影響:** このアプリでは `TenancyInitialized` を購読する listener が無いため、`Event::fake()` を呼んでもテナントの初期化は止まらない。ただしモデルの observer も止まるので、記録や監査を検証するテストでは `Event::fake([...])` と対象を絞る。

---

## 関連ドキュメント

- [マルチテナント開発ガイドライン](./multi-tenancy-guidelines.md)
- [マルチテナント・アーキテクチャ](../architecture/multi-tenancy.md)
- [テナント境界の設計](../architecture/multi-tenancy-boundaries.md)
