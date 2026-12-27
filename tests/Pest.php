<?php

use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenantForPest;

TestCase::abortIfTestsShouldNotRunInCurrentRuntime();

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
| tests/Feature 配下の Pest スタイルファイル（test()/it() を使う手続き型のファイル）は、この
| 設定を経由して標準 Illuminate\Foundation\Testing\RefreshDatabase を暗黙に受け取っていた。
| クラスベースの各テストファイルで RefreshDatabaseWithTenant への変換を進めても、この設定が
| 標準 RefreshDatabase のままだと、直列実行時に Pest ファイルの migrate:fresh が共有テナントを
| 破壊する（Issue #420 と同型）。RefreshDatabaseWithTenantForPest は Pest\Concerns\Testable が
| 定義する setUpBeforeClass との衝突を避けるためのラッパー（詳細はそのファイルのコメント参照）。
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabaseWithTenantForPest::class)
    ->beforeEach(function () {
        $this->setUpRefreshDatabaseWithTenant();
    })
    ->in('Feature', 'Feature/Livewire');

// tests/Browser は pest-plugin-browser（Playwright）で実ブラウザを動かす。
// サーバは試験と同じプロセスで動くため、同じ DB トランザクションと共有テナントをそのまま使える。
pest()->extend(TestCase::class)
    ->use(RefreshDatabaseWithTenantForPest::class)
    ->beforeEach(function () {
        $this->setUpRefreshDatabaseWithTenant();
    })
    ->in('Browser');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

function tenant_route_url(string $name, array $parameters = []): string
{
    return route($name, array_merge(['tenant' => tenant('id')], $parameters));
}
