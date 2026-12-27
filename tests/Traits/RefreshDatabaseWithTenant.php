<?php

namespace Tests\Traits;

use App\Models\Tenant;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\ParallelTesting;
use RuntimeException;

/**
 * RefreshDatabaseWithTenant トレイト
 *
 * テスト実行プロセス全体で1回だけ migrate:fresh + tenants:migrate を行い、
 * 各テストケースはトランザクション内で実行されます。
 *
 * 状態管理用の static プロパティ（$databaseInitializedByClass, $globalDatabaseMigrated,
 * $sharedTenant, $migratedByProcess, $sharedTenantsByProcess, $truncatableTablesCache）は
 * Tests\TestCase 側に定義されている。trait の static プロパティは PHP の仕様上「use する
 * 各クラスごとに独立したストレージ」を持つため、trait 側に置くと「プロセス全体で1回」という
 * 設計が成立しない（Issue #420）。このトレイトを use する全クラスは Tests\TestCase を
 * 継承していることが前提。
 *
 * このトレイトはあえて setUpBeforeClass() を定義しない。`$databaseInitializedByClass[$className]`
 * は未設定時 `?? false` で読むため、クラスごとの初回判定はそれだけで成立する。かつて
 * setUpBeforeClass() でこのキーを明示的に false へリセットしていたが、それは「同一プロセスで
 * 同一クラスを2回実行する」稀なケースへの防御であり、通常の単発実行では不要だった。
 * setUpBeforeClass() は Pest\Concerns\Testable::setUpBeforeClass() と同名衝突するため、
 * Pest スタイルのテストファイル（tests/Pest.php 経由）から use すると PHP が
 * FatalException を投げる（Issue #420 の Feature 直列実行対応中に発覚）。同じ理由で
 * tearDown() も定義しない。その処理（rollback 前にテナントを再初期化する）は
 * Tests\TestCase::tearDown() へ移した。$sharedTenantsByProcess はこのトレイトを
 * use していないクラスでも共有テナントが無ければ no-op になるため、無条件に置いてよい。
 */
trait RefreshDatabaseWithTenant
{
    use ResetsTenantRuntimeState;

    /**
     * グローバル状態を全てリセットする
     *
     * TestDatabaseState::reset() から呼び出す。
     * トレイトの静的プロパティへの外部直接アクセスを避けるための窓口。
     *
     * PHP では trait の静的メンバーをトレイトを use していないクラスから
     * 直接参照することは非推奨のため、このメソッド経由でリセットする。
     */
    public static function resetState(): void
    {
        static::$globalDatabaseMigrated = false;
        static::$sharedTenant = null;
        static::$databaseInitializedByClass = [];
        static::$truncatableTablesCache = null;
        static::$migratedByProcess = [];
        static::$sharedTenantsByProcess = [];
    }

    /**
     * RefreshDatabaseWithTenant の初期化処理
     *
     * テストクラスのsetUp()から明示的に呼び出す必要があります：
     *
     * protected function setUp(): void
     * {
     *     parent::setUp();
     *     $this->setUpRefreshDatabaseWithTenant();
     *     // ... 残りのセットアップ
     * }
     */
    protected function setUpRefreshDatabaseWithTenant(): void
    {
        $this->resetTenantRuntimeState();
        $this->reapplyWorkerDatabaseConnection();

        $className = static::class;
        $initialized = static::$databaseInitializedByClass[$className] ?? false;

        if (! $initialized) {
            // 同じプロセスで先に走った DatabaseMigrationsOnce / DatabaseMigrations のクラスが
            // 独自に migrate:fresh を実行すると、tenants テーブルの共有テナント行が消える。
            // static 側の「移行済み」「共有テナント」の記憶はそのまま残るため、確かめずに
            // 再利用すると後続の INSERT が tenants への外部キー違反（1452）になる。
            // クラスの初回だけ行の有無を確かめ、消えていればプロセスの記憶を捨てて作り直す。
            if (static::hasMigratedForCurrentProcess() && ! $this->sharedTenantStillExists()) {
                static::forgetDatabaseStateForCurrentProcess();
            }

            if (! static::hasMigratedForCurrentProcess()) {
                // refreshDatabase() がワーカー DB への切り替えを内部で行う
                $this->refreshDatabase();
                static::markMigratedForCurrentProcess();
            } else {
                // 同一プロセスの 2 番目以降のテストクラス:
                // createApplication() が LoadConfiguration を再実行して
                // mysql_testing.database を env() のデフォルト値にリセットする。
                // ワーカー DB への接続を復元してから DB アクセスを行う。
                $this->reapplyWorkerDatabaseConnection();
            }

            $tenant = static::getSharedTenantForCurrentProcess();
            if (! $tenant) {
                $this->createSharedTenant();
                $tenant = static::getSharedTenantForCurrentProcess();
                tenancy()->initialize($tenant);
                $this->migrateTenantDatabase();
            } else {
                tenancy()->initialize($tenant);
            }

            $this->createSharedData();
            static::$databaseInitializedByClass[$className] = true;
        } else {
            // 同一クラスの 2 番目以降のテストメソッド:
            // createApplication() が LoadConfiguration を再実行して
            // mysql_testing.database を env() のデフォルト値にリセットする。
            // ワーカー DB への接続を復元してから DB アクセスを行う。
            $this->reapplyWorkerDatabaseConnection();

            if ($tenant = static::getSharedTenantForCurrentProcess()) {
                tenancy()->initialize($tenant);
            }
        }

        $this->beginDatabaseTransaction();
    }

    /**
     * ワーカー DB への接続設定を再適用する
     *
     * createApplication() → LoadConfiguration が実行されるたびに
     * mysql_testing.database が env('DB_DATABASE') の値にリセットされる。
     * parallel 実行時は各テストメソッドの setUp() でこのメソッドを呼び出して
     * ワーカー DB への接続を復元する必要がある。
     *
     * シリアル実行や CI の直列実行（ワーカートークンなし）では何もしない。
     */
    protected function reapplyWorkerDatabaseConnection(): void
    {
        $workerDatabase = $this->currentWorkerDatabaseName() ?: $this->currentTestingDatabaseName();

        DB::purge('mysql_testing');
        config()->set('database.default', 'mysql_testing');
        config()->set('database.connections.mysql_testing.database', $workerDatabase);
        config()->set('tenancy.database.central_connection', 'mysql_testing');
    }

    /**
     * 現在のテストプロセスキーを返す
     */
    protected static function currentProcessKey(): string
    {
        return (string) (ParallelTesting::token() ?: 'global');
    }

    protected static function hasMigratedForCurrentProcess(): bool
    {
        return static::$migratedByProcess[static::currentProcessKey()] ?? false;
    }

    protected function currentTestingDatabaseName(): string
    {
        return $this->normalizeTestingDatabaseName(
            $_SERVER['DB_DATABASE'] ?? $_ENV['DB_DATABASE'] ?? 'ledgerleap_test'
        );
    }

    protected function normalizeTestingDatabaseName(string $databaseName): string
    {
        return preg_replace('/(?:_test_\d+)+$/', '', $databaseName) ?: $databaseName;
    }

    protected function currentWorkerDatabaseName(): ?string
    {
        $token = ParallelTesting::token();

        if (! $token) {
            return null;
        }

        return $this->currentTestingDatabaseName().'_test_'.$token;
    }

    /**
     * `migrate:fresh` の対象がテスト用の名前か確かめる（#613）。
     *
     * `.env.testing` が読めない作業ツリーでは `DB_DATABASE` が開発 DB の名前になり、
     * 直列実行の初期化が開発 DB を空にした（2026-11-08）。実行環境の設定は当てにせず、
     * 名前そのものがテスト用（`〜_test`、並列なら `〜_test_2`）であることを条件にする。
     */
    protected function assertTestingDatabaseName(string $database): void
    {
        if ($database === '') {
            throw new RuntimeException('テストの migrate:fresh の対象 DB 名が空です。.env.testing の DB_DATABASE を確かめてください（#613）。');
        }

        if (preg_match('/_test(?:_\d+)?$/', $database) !== 1) {
            throw new RuntimeException(sprintf(
                'テストの migrate:fresh の対象 `%s` がテスト用の名前ではありません。`_test` で終わる名前にしてください（#613）。',
                $database
            ));
        }
    }

    protected function isCiEnvironment(): bool
    {
        $value = $_SERVER['CI']
            ?? $_ENV['CI']
            ?? $_SERVER['GITHUB_ACTIONS']
            ?? $_ENV['GITHUB_ACTIONS']
            ?? getenv('CI');

        if ($value === false || $value === null || $value === '') {
            $value = getenv('GITHUB_ACTIONS');
        }

        return filter_var($value, FILTER_VALIDATE_BOOL);
    }

    protected static function markMigratedForCurrentProcess(): void
    {
        static::$migratedByProcess[static::currentProcessKey()] = true;
        // 後方互換: 既存のフラグを参照するコードに配慮
        static::$globalDatabaseMigrated = true;
    }

    /**
     * 記憶している共有テナントの行が、いまのテスト DB に残っているか
     *
     * 別のトレイトの migrate:fresh で tenants テーブルごと作り直された場合や、
     * DatabaseMigrations の migrate:rollback でテーブル自体が消えた場合は false を返す。
     * 共有テナントをまだ記憶していなければ、確かめる対象がないので true を返す。
     */
    protected function sharedTenantStillExists(): bool
    {
        $tenant = static::getSharedTenantForCurrentProcess();

        if (! $tenant) {
            return true;
        }

        try {
            return Tenant::query()->whereKey($tenant->getKey())->exists();
        } catch (QueryException) {
            return false;
        }
    }

    /**
     * 現在のプロセスの「移行済み」と「共有テナント」の記憶を捨てる
     *
     * 次の初期化で migrate:fresh と共有テナントの作成をやり直させる。
     */
    protected static function forgetDatabaseStateForCurrentProcess(): void
    {
        $processKey = static::currentProcessKey();

        unset(static::$migratedByProcess[$processKey], static::$sharedTenantsByProcess[$processKey]);
        static::$truncatableTablesCache = null;
    }

    protected static function getSharedTenantForCurrentProcess()
    {
        return static::$sharedTenantsByProcess[static::currentProcessKey()] ?? null;
    }

    protected static function setSharedTenantForCurrentProcess($tenant): void
    {
        static::$sharedTenantsByProcess[static::currentProcessKey()] = $tenant;
        // 後方互換: 既存の参照先を更新
        static::$sharedTenant = $tenant;
    }

    /**
     * データベースのリフレッシュ（プロセス全体で1回のみ実行）
     *
     * - CI環境（CI=true）: migrate:fresh はスキップ。
     *   ワークフローの "Migrate database" ステップで既に実行済みのため。
     * - ローカル並列実行（TEST_TOKEN が設定されている）:
     *   phpunit.xml の $_SERVER['DB_DATABASE']（ベース名）から直接
     *   ワーカーDB名を構築して切り替え、migrate:fresh で初期化する。
     * - ローカル直列実行: 従来通り migrate:fresh で完全リセット。
     */
    protected function refreshDatabase(): void
    {
        $workerDatabase = $this->currentWorkerDatabaseName();

        if ($workerDatabase) {
            $baseDb = $this->currentTestingDatabaseName();
            $this->assertTestingDatabaseName($baseDb);

            DB::purge('mysql_testing');
            config()->set('database.connections.mysql_testing.database', $baseDb);
            try {
                DB::connection('mysql_testing')->statement(
                    "CREATE DATABASE IF NOT EXISTS `{$workerDatabase}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
                );
            } catch (\Throwable $e) {
                // CREATE DATABASE に失敗した場合はワーカーDBが既に存在するとみなして続行
            }

            DB::purge('mysql_testing');
            config()->set('database.connections.mysql_testing.database', $workerDatabase);

            // Artisan::call() を使う — $this->artisan() が返す PendingCommand は
            // __destruct() 時に実行されるため、戻り値を破棄すると実行タイミングが
            // 保証されない（tests-console.instructions.md の既知のトラップ）。
            // 実測では Issue #420 の「テナントが消える」現象の直接原因ではなかった
            // （真因は別のテストクラスが Laravel 標準 RefreshDatabase を使い、
            // 独自に migrate:fresh を実行していたこと）が、予防的措置として残す。
            Artisan::call('migrate:fresh', [
                '--drop-views' => $this->shouldDropViews(),
                '--drop-types' => $this->shouldDropTypes(),
            ]);
            $this->app[Kernel::class]->setArtisan(null);

            return;
        }

        if ($this->isCiEnvironment()) {
            // CI の直列実行: ワークフローで migrate --force 実行済みのため何もしない
            return;
        }

        // ローカル直列実行: 従来通り migrate:fresh（--database で必ずテストDBを対象にする）
        $targetDatabase = config('database.connections.mysql_testing.database');
        $this->assertTestingDatabaseName(is_string($targetDatabase) ? $targetDatabase : '');

        Artisan::call('migrate:fresh', [
            '--database' => 'mysql_testing',
            '--drop-views' => $this->shouldDropViews(),
            '--drop-types' => $this->shouldDropTypes(),
            '--seed' => $this->shouldSeed(),
        ]);

        $this->app[Kernel::class]->setArtisan(null);
    }

    /**
     * テナントデータベースのマイグレーション（最初の1回のみ実行）
     *
     * テナント初期化後に実行される。
     * CI環境ではワークフローの "Setup test tenant" ステップで実行済みのためスキップ。
     * ローカル並列実行時はテナントIDがプロセスキーで分離されているため通常通り実行。
     */
    protected function migrateTenantDatabase(): void
    {
        if ($this->isCiEnvironment()) {
            // CI: ワークフローで tenants:migrate 実行済みのため何もしない
            return;
        }

        $tenant = static::getSharedTenantForCurrentProcess();
        Artisan::call('tenants:migrate', [
            '--tenants' => [$tenant->id],
        ]);

        $this->app[Kernel::class]->setArtisan(null);
    }

    /**
     * 共有テナントの作成（最初の1回のみ実行）
     *
     * CI環境ではワークフローの "Setup test tenant" ステップで ci-test-tenant が
     * 作成済みのため、それを再利用する。共有テナントが消えている場合（テストが
     * migrate:fresh を実行した等）は専用の ID を作り直す。残っている別テナントを
     * 借りると、そのテナントにコミット済みの行（別のテストが残したフォルダー等）が
     * 共有テナントの中身として後続のテストへ漏れ、「このテナントには N 個しか無い」
     * という前提を壊す（#610）。
     */
    protected function createSharedTenant(): void
    {
        $processKey = static::currentProcessKey();

        if ($this->isCiEnvironment()) {
            $candidates = $processKey === 'global'
                ? ['ci-test-tenant']
                : ["ci-test-tenant_{$processKey}", 'ci-test-tenant'];

            foreach ($candidates as $candidateId) {
                $existing = Tenant::find($candidateId);
                if ($existing) {
                    static::setSharedTenantForCurrentProcess($existing);

                    return;
                }
            }

            $tenant = Tenant::firstOrCreate(['id' => $candidates[0]]);
            static::setSharedTenantForCurrentProcess($tenant);

            return;
        }

        $tenantId = $processKey === 'global' ? 'test_tenant' : "test_tenant_{$processKey}";

        $tenant = Tenant::find($tenantId)
            ?? Tenant::factory()->create(['id' => $tenantId]);

        static::setSharedTenantForCurrentProcess($tenant);
    }

    /**
     * トランザクションの開始
     */
    protected function beginDatabaseTransaction(): void
    {
        $database = $this->app->make('db');

        foreach ($this->connectionsToTransact() as $name) {
            try {
                // テナント接続の場合、テナントが初期化されているか確認
                if ($name === 'tenant' && ! tenancy()->initialized) {
                    continue;
                }

                $connection = $database->connection($name);
                $dispatcher = $connection->getEventDispatcher();

                $connection->unsetEventDispatcher();
                $connection->beginTransaction();
                $connection->setEventDispatcher($dispatcher);
            } catch (\InvalidArgumentException $e) {
                // テナント接続が設定されていない場合はスキップ
                if ($name === 'tenant') {
                    continue;
                }
                throw $e;
            }
        }

        $this->beforeApplicationDestroyed(function () use ($database) {
            foreach ($this->connectionsToTransact() as $name) {
                // テナント接続の場合、テナントが初期化されているか確認
                if ($name === 'tenant' && ! tenancy()->initialized) {
                    continue;
                }

                try {
                    $connection = $database->connection($name);
                    $dispatcher = $connection->getEventDispatcher();

                    $connection->unsetEventDispatcher();
                    $connection->rollBack();
                    $connection->setEventDispatcher($dispatcher);
                    // createApplication() が各テストメソッドごとに新しい $app（新しい
                    // DatabaseManager）を生成するため、「次テストが同一接続を再利用する」
                    // 前提は成立しない。disconnect() しないと、この接続はどこからも
                    // 参照されなくなった後もMySQL側にSleep接続として残り続け、後続の
                    // migrate:fresh の DROP TABLE とメタデータロックで衝突する
                    // （Issue #420）。Laravel 標準の RefreshDatabase::beginDatabaseTransaction()
                    // と同じく、ここで明示的に切断する。
                    $connection->disconnect();
                } catch (\InvalidArgumentException $e) {
                    // テナント接続が設定されていない場合はスキップ
                    if ($name === 'tenant') {
                        continue;
                    }
                    throw $e;
                }
            }
        });
    }

    /**
     * 共有テナントを取得
     */
    protected function getTenant()
    {
        return static::getSharedTenantForCurrentProcess();
    }

    /**
     * テナントテーブルをトランケートしてクリーンアップ
     *
     * 各テストの前に呼ばれ、前のテストのデータをクリーンアップします。
     * 共有データ（ユーザーなど）は保持されます。
     */
    protected function truncateTenantTables(): void
    {
        $connection = DB::connection('mysql');

        // 外部キー制約を一時的に無効化してトランケート
        $connection->statement('SET FOREIGN_KEY_CHECKS=0');

        // トランケート対象のテーブルを取得
        $tablesToCheck = $this->getTablesToTruncate();

        if (empty($tablesToCheck)) {
            $connection->statement('SET FOREIGN_KEY_CHECKS=1');

            return;
        }

        foreach ($tablesToCheck as $table) {
            if ($connection->getSchemaBuilder()->hasTable($table)) {
                $connection->table($table)->truncate();
            }
        }

        $connection->statement('SET FOREIGN_KEY_CHECKS=1');
    }

    /**
     * トランケート対象のテーブル一覧を取得
     *
     * テストクラスでオーバーライドまたはプロパティで指定できます。
     * デフォルトでは最小限のテーブルのみトランケートします。
     *
     * @return array<string>
     */
    protected function getTablesToTruncate(): array
    {
        // テストクラスでプロパティが定義されている場合はそれを使用
        if (property_exists($this, 'tablesToTruncate')) {
            return $this->tablesToTruncate;
        }

        // デフォルトでは最小限のテーブルのみトランケート
        return [
            'personal_access_tokens', // トークンはクリーンアップ
        ];
    }

    /**
     * 共有データ（各テストで共通して使用するデータ）を作成
     *
     * テストクラスでオーバーライドして、共有データを作成できます。
     * デフォルトでは何も作成しません。
     */
    protected function createSharedData(): void
    {
        // テストクラスで必要に応じてオーバーライド
        // 例: テスト用ユーザーを作成して static::$sharedUser に保存
    }

    /**
     * トランザクション対象の接続名を取得
     *
     * セントラルとテナントの両方のデータベースに対してトランザクションを開始
     */
    protected function connectionsToTransact(): array
    {
        // プロパティで明示的に指定されている場合はそれを使用
        if (property_exists($this, 'connectionsToTransact')) {
            return $this->connectionsToTransact;
        }

        // セントラル（mysql_testing）とテナント接続の両方を使用
        return ['mysql_testing', 'tenant'];
    }

    /**
     * ビューを削除するかどうか
     */
    protected function shouldDropViews(): bool
    {
        return property_exists($this, 'dropViews') ? $this->dropViews : false;
    }

    /**
     * カスタム型を削除するかどうか
     */
    protected function shouldDropTypes(): bool
    {
        return property_exists($this, 'dropTypes') ? $this->dropTypes : false;
    }

    /**
     * シーディングを実行するかどうか
     */
    protected function shouldSeed(): bool
    {
        return property_exists($this, 'seed') ? $this->seed : false;
    }
}
