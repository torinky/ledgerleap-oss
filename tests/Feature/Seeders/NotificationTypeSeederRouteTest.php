<?php

namespace Tests\Feature\Seeders;

use App\Models\NotificationType;
use Database\Seeders\NotificationTypeSeeder;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * NotificationTypeSeeder が持つ行き先のルート名を確かめる。
 *
 * 通知の種類の行き先は文字列でしか持たないため、名前を書き間違えても投入は通る。
 * #607 では `folder.index` と `ledgerDefine.show` という定義の無い名前が残っていた。
 *
 * @see database/seeders/NotificationTypeSeeder.php
 */
class NotificationTypeSeederRouteTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
    }

    public function test_every_notification_type_route_points_to_a_defined_route(): void
    {
        $this->seed(NotificationTypeSeeder::class);

        $missing = NotificationType::query()
            ->whereNotNull('route')
            ->pluck('route', 'name')
            ->reject(fn (string $route): bool => Route::has($route))
            ->all();

        $this->assertSame(
            [],
            $missing,
            '定義の無いルート名が残っている: '.json_encode($missing, JSON_UNESCAPED_UNICODE),
        );
    }

    public function test_folder_deleted_and_ledger_define_routes_point_to_existing_screens(): void
    {
        $this->seed(NotificationTypeSeeder::class);

        $routes = NotificationType::query()
            ->whereIn('name', [
                'folder_deleted',
                'ledger_define_created',
                'ledger_define_updated',
            ])
            ->pluck('route', 'name');

        // 削除済みのフォルダーは開けないので、フォルダーを選ぶ一覧へ送る。
        $this->assertSame('ledger.index', $routes['folder_deleted']);
        // 定義の詳細は編集の画面が担う。
        $this->assertSame('ledgerDefine.edit', $routes['ledger_define_created']);
        $this->assertSame('ledgerDefine.edit', $routes['ledger_define_updated']);
    }
}
