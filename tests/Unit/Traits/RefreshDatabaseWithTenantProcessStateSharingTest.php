<?php

namespace Tests\Unit\Traits;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * ヘルパークラス（テストメソッドを持たないため PHPUnit のテストとして実行されない）。
 * RefreshDatabaseWithTenant を use する「異なる2クラス」を用意し、
 * 状態管理用の static プロパティが本当にプロセス全体で共有されるかを検証する。
 */
class RefreshDatabaseWithTenantProcessStateSharingProbeA extends TestCase
{
    use RefreshDatabaseWithTenant;
}

class RefreshDatabaseWithTenantProcessStateSharingProbeB extends TestCase
{
    use RefreshDatabaseWithTenant;
}

class RefreshDatabaseWithTenantProcessStateSharingTest extends TestCase
{
    /**
     * Issue #420 回帰テスト。
     *
     * trait の static プロパティは PHP の仕様上「use する各クラスごとに独立したストレージ」を持つ。
     * RefreshDatabaseWithTenant はコメント上「プロセス全体で1回だけ migrate:fresh を実行する」設計だが、
     * 状態管理用プロパティが trait 上に定義されていたため、実際には
     * 「このtraitをuseするテストクラスごとに1回」migrate:fresh が実行されてしまい、
     * 並列テストが DROP TABLE のメタデータロック待ちで無期限にハングする原因になっていた。
     */
    #[Test]
    public function migrated_flag_set_by_one_class_is_visible_to_a_different_class_using_the_same_trait(): void
    {
        $key = 'regression_test_'.uniqid('', true);

        try {
            RefreshDatabaseWithTenantProcessStateSharingProbeA::$migratedByProcess[$key] = true;

            $this->assertTrue(
                RefreshDatabaseWithTenantProcessStateSharingProbeB::$migratedByProcess[$key] ?? false,
                'RefreshDatabaseWithTenant の $migratedByProcess は、trait を use する別クラスからも'
                .'同じ状態が見えなければならない（プロセス全体で1回だけ migrate:fresh を行う設計のため）。'
            );
        } finally {
            unset(
                RefreshDatabaseWithTenantProcessStateSharingProbeA::$migratedByProcess[$key],
                RefreshDatabaseWithTenantProcessStateSharingProbeB::$migratedByProcess[$key]
            );
        }
    }

    #[Test]
    public function shared_tenant_set_by_one_class_is_visible_to_a_different_class_using_the_same_trait(): void
    {
        $key = 'regression_test_tenant_'.uniqid('', true);
        $sentinel = new \stdClass;

        try {
            RefreshDatabaseWithTenantProcessStateSharingProbeA::$sharedTenantsByProcess[$key] = $sentinel;

            $this->assertSame(
                $sentinel,
                RefreshDatabaseWithTenantProcessStateSharingProbeB::$sharedTenantsByProcess[$key] ?? null,
                'RefreshDatabaseWithTenant の $sharedTenantsByProcess も、trait を use する別クラス間で'
                .'共有されなければならない。'
            );
        } finally {
            unset(
                RefreshDatabaseWithTenantProcessStateSharingProbeA::$sharedTenantsByProcess[$key],
                RefreshDatabaseWithTenantProcessStateSharingProbeB::$sharedTenantsByProcess[$key]
            );
        }
    }
}
