<?php

namespace Tests\Traits;

/**
 * Pest スタイルのテストファイル（`uses()`）から RefreshDatabaseWithTenant を使うための薄いラッパー。
 *
 * 単に `uses(RefreshDatabaseWithTenant::class)` と書けない事情は無いが、
 * `tests/Pest.php` 側で `pest()->extend(TestCase::class)->use(...)` の対象を明示する際に
 * 意図を読みやすくするため専用の名前を用意している。
 *
 * 過去に `RefreshDatabaseWithTenant::setUpBeforeClass()` が `Pest\Concerns\Testable::setUpBeforeClass()`
 * と同名衝突して FatalException になっていたが、`RefreshDatabaseWithTenant` から
 * `setUpBeforeClass()` を削除したことで解消した（Issue #420）。
 */
trait RefreshDatabaseWithTenantForPest
{
    use RefreshDatabaseWithTenant;
}
