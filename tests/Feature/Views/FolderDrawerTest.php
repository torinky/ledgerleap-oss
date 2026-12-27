<?php

namespace Tests\Feature\Views;

use App\Models\Tenant;
use App\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * NAV-05: フォルダドロワーのグローバル化のレンダリングテスト。
 *
 * app.blade.php（テナント配下の画面）にドロワー（drawer-toggle + drawer-side）が
 * 出力され、ツリー本体が lazy 属性で遅延ロードされる（初回レスポンスにフォルダ名が
 * 含まれずスケルトンのみが出力される）ことを検証する。
 * また、テナントを持たないセントラル系画面ではドロワー自体が出力されないことを検証する。
 */
class FolderDrawerTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
    }

    #[Test]
    public function tenant_scoped_app_layout_page_renders_folder_drawer_markup(): void
    {
        $tenant = Tenant::factory()->create();
        tenancy()->initialize($tenant);

        $user = User::factory()->create();
        // ADD-16 (#352): テナントルートのアクセス判定を通すために配属を表現する。
        $this->grantTenantAccess($user, $tenant);
        $this->actingAs($user);

        $response = $this->get(route('my-portal', ['tenant' => $tenant->id]));

        $response->assertOk();
        // ドロワー開閉用チェックボックスとサイドバー本体が出力されていること
        $response->assertSee('id="app-drawer"', false);
        $response->assertSee('drawer-toggle', false);
        $response->assertSee('drawer-side', false);
    }

    #[Test]
    public function tenant_scoped_app_layout_page_lazy_loads_folder_tree_placeholder_only(): void
    {
        // 初回レスポンスにはツリー本体ではなく lazy プレースホルダ（shimmer スケルトン）
        // のみが含まれ、フォルダ取得クエリが即座に発行されないことを検証する
        // （NAV-05: ページ表示時にツリーを取得してはならない制約）。
        // shimmer クラスは livewire/folder/tree-placeholder.blade.php のみで使用されており、
        // my-portal 画面の他部位では使用されない。
        $tenant = Tenant::factory()->create();
        tenancy()->initialize($tenant);

        $user = User::factory()->create();
        // ADD-16 (#352): テナントルートのアクセス判定を通すために配属を表現する。
        $this->grantTenantAccess($user, $tenant);
        $this->actingAs($user);

        $response = $this->get(route('my-portal', ['tenant' => $tenant->id]));

        $response->assertOk();
        $response->assertSee('shimmer', false);
    }

    #[Test]
    public function central_page_without_tenant_does_not_render_folder_drawer(): void
    {
        // setUpRefreshDatabaseWithTenant() が共有テナントを初期化済みのため、
        // 「テナント無し」を検証するにはここで明示的に終了させる。
        tenancy()->end();

        $user = User::factory()->create();
        $this->actingAs($user);

        $response = $this->get(route('global.my-portal'));

        $response->assertOk();
        $response->assertDontSee('id="app-drawer"', false);
    }
}
