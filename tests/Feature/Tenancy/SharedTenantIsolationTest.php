<?php

namespace Tests\Feature\Tenancy;

use App\Models\Folder;
use App\Models\Tenant;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 直列実行の共有テナントは専用のものだけを使う（#610）。
 *
 * テストが migrate:fresh を実行すると、ワークフローが用意した共有テナント
 * （ci-test-tenant）が消える。そのとき「残っている別テナント」を借りると、
 * そのテナントにコミット済みの行が共有テナントの中身として後続のテストへ漏れ、
 * 「このテナントには N 個しか無い」という前提を壊す。共有テナントは専用の ID で
 * 作り直すこと。
 */
class SharedTenantIsolationTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
    }

    #[Test]
    public function a_leftover_tenant_is_not_adopted_as_the_shared_tenant(): void
    {
        $leftover = Tenant::create(['id' => 'leftover-'.uniqid()]);
        Folder::factory()->create(['tenant_id' => $leftover->id]);

        $previousTenant = static::$sharedTenantsByProcess[static::currentProcessKey()] ?? null;
        $sharedTenantId = $this->getTenant()->id;

        // 共有テナントが消えた状態（テストが migrate:fresh を実行した後）を作る
        Tenant::query()->whereKey($sharedTenantId)->delete();

        try {
            $this->runAsCiEnvironment(function (): void {
                $this->createSharedTenant();
            });

            $resolved = $this->getTenant();

            $this->assertNotSame(
                $leftover->id,
                $resolved->id,
                '残っている別テナントを共有テナントに借りてはいけない'
            );
            $this->assertSame(
                0,
                Folder::withoutGlobalScopes()->where('tenant_id', $resolved->id)->count(),
                '共有テナントに別のテストの行を持ち込んではいけない'
            );
        } finally {
            static::$sharedTenantsByProcess[static::currentProcessKey()] = $previousTenant;
        }
    }

    /**
     * CI 相当の分岐（専用 ID の作り直し）を動かす。終了時に環境変数を元へ戻す。
     */
    private function runAsCiEnvironment(callable $callback): void
    {
        $keys = ['CI', 'GITHUB_ACTIONS'];
        $backup = [];

        foreach ($keys as $key) {
            $backup[$key] = [
                'server' => $_SERVER[$key] ?? null,
                'env' => $_ENV[$key] ?? null,
                'getenv' => getenv($key),
            ];
            unset($_SERVER[$key], $_ENV[$key]);
            putenv($key);
        }

        $_SERVER['CI'] = 'true';
        $_ENV['CI'] = 'true';
        putenv('CI=true');

        try {
            $callback();
        } finally {
            foreach ($keys as $key) {
                if ($backup[$key]['server'] === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $backup[$key]['server'];
                }

                if ($backup[$key]['env'] === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $backup[$key]['env'];
                }

                if ($backup[$key]['getenv'] === false) {
                    putenv($key);
                } else {
                    putenv($key.'='.$backup[$key]['getenv']);
                }
            }
        }
    }
}
