<?php

namespace Tests\Unit\Traits;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * テストの `migrate:fresh` が開発 DB を消さないこと（#613）。
 *
 * `.env.testing` が読めない作業ツリーでは `DB_DATABASE` が開発 DB の名前になり、
 * 直列実行の初期化が開発 DB を空にした（2026-11-08）。実行環境の設定は当てにせず、
 * 名前がテスト用（`〜_test`、並列なら `〜_test_2`）であることだけを条件にする。
 */
final class RefreshDatabaseWithTenantGuardTest extends TestCase
{
    #[Test]
    #[DataProvider('acceptedNames')]
    public function テスト用の名前は通す(string $database): void
    {
        $probe = $this->probe();

        $probe->check($database);

        $this->addToAssertionCount(1);
    }

    public static function acceptedNames(): array
    {
        return [
            '直列' => ['ledgerleap_test'],
            '並列' => ['ledgerleap_test_2'],
        ];
    }

    #[Test]
    #[DataProvider('rejectedNames')]
    public function テスト用でない名前は止める(string $database): void
    {
        $probe = $this->probe();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('テスト用の名前ではありません');

        $probe->check($database);
    }

    public static function rejectedNames(): array
    {
        return [
            '開発 DB' => ['ledgerleap'],
            '別の名前' => ['ledgerleap_dev'],
            '末尾だけ似ている' => ['ledgerleap_latest'],
        ];
    }

    #[Test]
    public function 名前が空なら止める(): void
    {
        $probe = $this->probe();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('対象 DB 名が空です');

        $probe->check('');
    }

    private function probe(): object
    {
        return new class
        {
            use RefreshDatabaseWithTenant;

            public function check(string $database): void
            {
                $this->assertTestingDatabaseName($database);
            }
        };
    }
}
