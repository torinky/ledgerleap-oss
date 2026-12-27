# マルチテナント開発ガイドライン

## 1. はじめに

本ドキュメントは、LedgerLeapプロジェクトにおいて、マルチテナント機能を意識した開発を行う上での規約や注意点をまとめたものです。開発者は、新しい機能を追加し修正する際に、本ガイドラインを遵守してください。

**参照アーキテクチャ:** [マルチテナント・アーキテクチャ](../architecture/multi-tenancy.md)

## 2. データベースマイグレーション

テーブルを新規作成または修正する際は、そのテーブルが「中央テーブル」か「テナントテーブル」かを明確に意識する必要があります。

### 2.1. テナントテーブルの作成

テナントに帰属するデータを格納するテーブル（例: `ledgers`, `folders`）を作成する場合、マイグレーションファイルに以下の2つの要素を**必ず**含めてください。

1.  **`tenant_id` カラムの追加:**
    ```php
    $table->string('tenant_id');
    ```

2.  **`tenants` テーブルへの外部キー制約:**
    ```php
    $table->foreign('tenant_id')->references('id')->on('tenants')->onUpdate('cascade')->onDelete('cascade');
    ```

これにより、データの整合性を保ちつつ、`stancl/tenancy` の自動スコープ機能が正しく動作します。

### 2.2. 中央テーブルの作成

システム全体で共有されるテーブル（例: `users`, `roles`）には、`tenant_id` カラムは**不要**です。

## 3. Eloquentモデル

### 3.1. テナントモデルへのトレイト適用

テナントテーブルに対応するEloquentモデルには、**必ず** `Stancl\Tenancy\Database\Concerns\BelongsToTenant` トレイトを `use` してください。

```php
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

class Ledger extends Model
{
    use BelongsToTenant; // これを必ず追加

    // ...
}
```

このトレイトが、テナントを初期化したコンテキストのクエリに `WHERE tenant_id = ?` を自動的に付与します。
初期化していないコンテキストではスコープが付かないため、キューとコンソールから実行する処理では、対象のテナントを明示して初期化してからクエリを発行してください。

## 4. バリデーション

### 4.1. ユニーク制約 (`unique`)

テナントテーブルに対してユニーク制約を検証する場合、現在のテナントのスコープ内でのみユニークであることを保証する必要があります。

`Rule::unique()` を使用する際は、`where()` メソッドを使って `tenant_id` を明示的に指定してください。

```php
use Illuminate\Validation\Rule;

// 例: Ledgersテーブルのtitleカラムのユニーク制約
'title' => [
    'required',
    'string',
    Rule::unique('ledgers')->where('tenant_id', tenant('id'))->ignore($this->ledger->id ?? null),
],
```

本プロジェクトでは、このロジックは `app/Rules/UniqueColumnValue.php` や `app/Rules/UniqueAutoNumber.php` にカプセル化されています。新しいユニーク制約を追加する場合は、これらのカスタムルールクラスの利用を検討してください。

## 5. テナントコンテキストの操作

特定のコンテキストでデータベース操作を行う必要がある場合、`stancl/tenancy` が提供するヘルパを適切に利用してください。

### 5.1. 中央コンテキストでの処理

テナントスコープを一時的に無効にし、中央テーブル（例: `users`）のみを操作したい場合や、全テナントを横断するような処理を行いたい場合は、`tenancy()->central()` を使用します。

```php
use Stancl\Tenancy\Facades\Tenancy;

$users = Tenancy::central(function () {
    return User::all();
});
```

### 5.2. 特定テナントのコンテキストでの処理

特定のテナントのコンテキストに切り替えて処理を行いたい場合は、`$tenant->run()` を使用します。

```php
$tenant = Tenant::find('acme');

$tenant->run(function () {
    // このクロージャ内では、'acme'テナントのコンテキストになる
    $ledgers = Ledger::all(); // acmeテナントの台帳のみが取得される
});
```

## 6. テストコード

フィーチャーテストでテナント関連の機能をテストする場合、テストの実行前にテナントのコンテキストを初期化する必要があります。

### 6.1. テストのセットアップ例

`Tests\Traits\RefreshDatabaseWithTenant` を使います。
このトレイトはテストプロセス全体で 1 回だけ `migrate:fresh` と `tenants:migrate` を実行し、各テストのデータはトランザクションで巻き戻します。
共有テナントはトレイトが用意するので、テスト側で作り直す必要はありません。

```php
use App\Models\User;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class LedgerTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        // 1. テナントのコンテキストを初期化
        tenancy()->initialize($this->getTenant());

        // 2. テスト用の中央ユーザーを作成して認証
        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    }

    public function user_can_view_ledgers_in_their_tenant()
    {
        // このテストは共有テナントのコンテキストで実行される
        // ...
    }
}
```

Mroonga の `MATCH AGAINST` を含むテストは `DatabaseMigrationsOnce` を使います。
Mroonga の全文検索インデックスはトランザクションの外で更新されるため、ロールバックでは残留データを消せません。

## 7. データ整合性と監査

テナントに属する全テーブルにおいて、`tenant_id` が確実に設定されていることは、システムの安全性と直結します。

### 7.1. tenant_id 消失の防止

以下のケースでは、`tenant_id` が意図せず `null` になるリスクがあるため、特に注意してください。

- **手動でのレコード作成**: `Model::create([...])` などで属性を直接指定する場合、`tenant_id` を含め忘れると、グローバルアクセス可能な（あるいは誰からも見えない）浮いたデータになります。
- **バックグラウンド処理**: 下位レイヤー（Service等）で直接 DB 操作を行う場合。

### 7.2. データ不整合の自動検知

本プロジェクトでは、定期的にデータ不整合をチェックするテスト (`tests/Feature/DatabaseIntegrityTest.php`) を運用しています。

- **チェック内容**: テナントモデルを factory で作成し、`tenant_id` が現在のテナントで埋まっているかを検証します。
- **推奨**: 新しいテナントテーブルを追加した際は、対応するモデルをこのテストの `getTenantModels()` に追加してください。

---

## 関連ドキュメント

- [stancl/tenancy 技術調査レポート](./stancl-tenancy-research.md)
- [テナント境界の設計](../architecture/multi-tenancy-boundaries.md)
- [権限とフォルダアクセスのモデル](../architecture/permission-and-folder-access-model.md)
