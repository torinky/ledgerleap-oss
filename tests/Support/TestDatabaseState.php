<?php

namespace Tests\Support;

use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * テストDBグローバル状態の管理クラス
 *
 * RefreshDatabaseWithTenant トレイトが持つ静的プロパティを
 * トレイト外から操作するためのヘルパー。
 *
 * PHP では trait の静的メンバーをトレイトを use していないクラスから
 * 直接呼び出すことは非推奨のため、このクラス自身がトレイトを use して
 * resetState() メソッド経由でリセットを行う。
 *
 * 状態管理用の static プロパティは Tests\TestCase 側に定義されている
 * （Issue #420 — trait static は use するクラスごとに分離されるため）。
 * このクラスが Tests\TestCase を継承していない場合、実際にテストを走らせて
 * いる他のテストクラス（同じく Tests\TestCase を継承）とは別のストレージを
 * 参照してしまい、reset() が無意味になる。
 *
 * 使用例（setUp() 内で migrate:fresh を実行したテストクラス）:
 *   TestDatabaseState::reset();
 */
class TestDatabaseState extends TestCase
{
    use RefreshDatabaseWithTenant;

    /**
     * RefreshDatabaseWithTenant が管理するグローバル状態を全てリセットする。
     *
     * migrate:fresh を実行した後に呼び出すことで、後続の
     * RefreshDatabaseWithTenant 使用テストが再マイグレーションを正常に実行できる。
     */
    public static function reset(): void
    {
        static::resetState();
    }
}
