<?php

namespace Tests\Support;

use RuntimeException;
use Stancl\Tenancy\Tenancy;

/**
 * tenancy()->initialize() が特定の1テナントでだけ例外を投げる状態を再現するためのテスト用差し替え。
 *
 * BackfillActivityLogTransfer が「あるテナントの初期化・処理中に例外が起きても、
 * 後続テナントを処理し続け、tenancy()->end() が必ず呼ばれる」ことを検証するために使う。
 * 対象外のテナントは実際の Tenancy へそのまま委譲するため、通常の初期化・終了イベントの
 * 発火（BelongsToTenant のスコープ解決など）に影響しない。
 */
class ThrowingOnceOnInitializeTenancy extends Tenancy
{
    public function __construct(private readonly string $failForTenantKey) {}

    public function initialize($tenant): void
    {
        $key = is_object($tenant) ? (string) $tenant->getTenantKey() : (string) $tenant;

        if ($key === $this->failForTenantKey) {
            throw new RuntimeException('forced initialize() failure for test');
        }

        parent::initialize($tenant);
    }
}
