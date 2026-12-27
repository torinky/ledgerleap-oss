<?php

namespace Tests\Traits;

use App\Models\Tenant;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * DatabaseMigrationsOnce トレイト
 *
 * Mroonga 全文検索テストなど、トランザクションロールバックでは代替できないテスト向け。
 *
 * 通常の DatabaseMigrations との違い:
 *   - DatabaseMigrations : 各テストメソッドごとに migrate:fresh を実行（テスト数 × 13秒）
 *   - DatabaseMigrationsOnce: テストクラスで 1 回だけ migrate:fresh を実行し、
 *                              各テスト後は TRUNCATE でデータをクリーンアップ（クラス単位で 13秒）
 *
 * なぜトランザクションではなく TRUNCATE か:
 *   Mroonga の全文検索インデックスはトランザクション外で更新される。
 *   トランザクションをロールバックしても Mroonga インデックスには残留データが残り、
 *   次テストに影響する。よって各テスト後に TRUNCATE でテーブルを完全にクリーンアップする。
 *
 * 使用方法:
 *   class MyTest extends TestCase
 *   {
 *       use DatabaseMigrationsOnce;
 *
 *       protected function setUp(): void
 *       {
 *           parent::setUp();
 *           $this->setUpDatabaseMigrationsOnce();
 *       }
 *
 *       protected function tearDown(): void
 *       {
 *           $this->tearDownDatabaseMigrationsOnce();
 *           parent::tearDown();
 *       }
 *   }
 */
trait DatabaseMigrationsOnce
{
    use ResetsTenantRuntimeState;

    /** テストクラスで migrate:fresh を実行済みかどうかのフラグ（クラスごと） */
    protected static array $migratedOnceByClass = [];

    /** テストクラスで共有するテナント */
    protected static $sharedTenantForMigrationsOnce = null;

    /**
     * TRUNCATE クリーンアップ専用の生コネクション（Facade を経由しない）
     *
     * テスト本体が `DB::shouldReceive(...)` で DB Facade を Mockery モックに
     * 差し替えることがある。差し替え後は Facade 越しの呼び出し（DB::statement() 等）が
     * 全てモックへ渡り、スタブされていないメソッドで例外になる。
     * setUp() の時点（テスト本体実行前 = Facade がまだ差し替わっていない時点）で
     * 実コネクションを取得・保持しておき、tearDown の TRUNCATE では常にこれを使う。
     */
    protected $dbConnectionForMigrationsOnceCleanup;

    /**
     * TRUNCATE 対象のテーブル一覧（テストクラスでオーバーライド可能）
     */
    protected function getTablesToTruncateForMigrationsOnce(): array
    {
        return [
            'ledgers',
            'ledger_chunks',
            'attached_files',
            'activity_log',
            'taggables',
            'tags',
        ];
    }

    /**
     * setUp() から呼び出す初期化メソッド
     *
     * CI環境では migrate:fresh / tenants:migrate はワークフローで実行済みのためスキップし、
     * ci-test-tenant を再利用する。ローカルでは従来通りクラス初回に migrate:fresh を実行する。
     */
    protected function setUpDatabaseMigrationsOnce(): void
    {
        // テスト本体が DB::shouldReceive(...) を呼ぶ前に実コネクションを確保する
        $this->dbConnectionForMigrationsOnceCleanup = DB::connection();

        $this->resetTenantRuntimeState();
        $className = static::class;

        if (env('CI')) {
            // ワークフローで migrate --force / tenants:migrate は実行済みだが、
            // FolderTest / RestoreTenantBoundaryTest（生の DatabaseMigrations、
            // テスト後に自動 migrate:rollback）が同じジョブ内のどこかで走ると、
            // 直近に追加したマイグレーションだけがロールバック対象の最新バッチに
            // 乗って消える。database/schema/*.sql のベースラインに焼き込み済みの
            // 古いテーブル（tenants 等）だけが生き残るため、特定テーブルの有無で
            // 「DB が壊れていないか」を判定する方式は、新しいマイグレーションを
            // 追加するたびに再現し得る（このクラスが初回か否かに関わらず）。
            // migrate --force は未適用分だけを当てる冪等な呼び出しなので、
            // 何が消えていたとしても setUp のたびに常に実行して復旧する。
            Artisan::call('migrate', ['--force' => true]);
        }

        if (empty(static::$migratedOnceByClass[$className])) {
            if (env('CI')) {
                $existing = Tenant::find('ci-test-tenant') ?? Tenant::first();
                if ($existing) {
                    static::$sharedTenantForMigrationsOnce = $existing;
                } else {
                    $newTenant = Tenant::firstOrCreate(['id' => 'ci-test-tenant']);
                    Artisan::call('tenants:migrate', [
                        '--tenants' => [$newTenant->id],
                        '--force' => true,
                    ]);
                    static::$sharedTenantForMigrationsOnce = $newTenant;
                }
            } else {
                // ローカル: クラスで初回だけ migrate:fresh を実行
                Artisan::call('migrate:fresh');

                if (! static::$sharedTenantForMigrationsOnce) {
                    static::$sharedTenantForMigrationsOnce = Tenant::factory()->create();
                }
                Artisan::call('tenants:migrate', [
                    '--tenants' => [static::$sharedTenantForMigrationsOnce->id],
                ]);
            }

            static::$migratedOnceByClass[$className] = true;
        }

        tenancy()->initialize(static::$sharedTenantForMigrationsOnce);
    }

    /**
     * tearDown() から呼び出すクリーンアップメソッド
     * Mroonga インデックスも含め完全にクリーンアップするため TRUNCATE を使用する
     */
    protected function tearDownDatabaseMigrationsOnce(): void
    {
        if (static::$sharedTenantForMigrationsOnce) {
            try {
                if (! tenancy()->initialized) {
                    tenancy()->initialize(static::$sharedTenantForMigrationsOnce);
                }
                $this->truncateTenantTablesForMigrationsOnce();
            } catch (\Throwable $e) {
                // TRUNCATE 失敗を握りつぶすと、次テストに前テストの ledger_chunks 等の
                // 残留データが持ち越され、Mroonga 全文検索/ベクトル検索の結果が
                // 原因不明に汚染される（診断できないまま断続的なCI失敗として現れる）。
                // 失敗自体は許容するが、必ず可視化する。
                fwrite(STDERR, sprintf(
                    "[DatabaseMigrationsOnce] TRUNCATE cleanup failed for %s: %s\n",
                    static::class,
                    $e->getMessage()
                ));
            }
        }
    }

    /**
     * テナントテーブルを TRUNCATE する
     *
     * Note: DB::connection('tenant') is NOT available in this project's tenancy
     * config (template_tenant_connection=null). Tenancy works through the default
     * mysql_testing connection.
     *
     * DB Facade ではなく setUp() で確保した実コネクション
     * ($dbConnectionForMigrationsOnceCleanup) を使う — テスト本体が
     * DB::shouldReceive(...) で Facade をモックに差し替えていても影響を受けない。
     * フォールバックで DB::connection() を使わないのは、それがまさに今回修正した
     * Facade 経由の問題を再発させるため。契約上 setUp() が必ず先に走るので、
     * 未設定なら呼び出し順序のバグとして例外を出して気づけるようにする。
     */
    private function truncateTenantTablesForMigrationsOnce(): void
    {
        $connection = $this->dbConnectionForMigrationsOnceCleanup;

        $connection->statement('SET FOREIGN_KEY_CHECKS=0');
        foreach ($this->getTablesToTruncateForMigrationsOnce() as $table) {
            if ($connection->getSchemaBuilder()->hasTable($table)) {
                $connection->table($table)->truncate();
            }
        }
        $connection->statement('SET FOREIGN_KEY_CHECKS=1');
    }
}
