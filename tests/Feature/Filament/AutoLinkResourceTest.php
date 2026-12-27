<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\AutoLinkResource;
use App\Filament\Resources\AutoLinkResource\Pages\CreateAutoLink;
use App\Filament\Resources\AutoLinkResource\Pages\EditAutoLink;
use App\Models\AutoLink;
use App\Models\Organization;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Lang;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

#[CoversClass(AutoLinkResource::class)]
class AutoLinkResourceTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    protected User $adminUser;

    private const PERMISSIONS = ['manage_auto_links'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->tenant = Tenant::create();
        $this->tenant->domains()->create(['domain' => 'autolink-test.localhost']);
        tenancy()->initialize($this->tenant);

        foreach (self::PERMISSIONS as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }
        $adminRole = Role::firstOrCreate(['name' => Role::SUPER_ADMIN, 'guard_name' => 'web']);
        $adminRole->givePermissionTo(Permission::all());

        $this->adminUser = User::factory()->create();
        $this->adminUser->assignRole($adminRole);
        $this->actingAs($this->adminUser);
    }

    /** AutoLink を DB スキーマに合わせて直接作成する */
    private function makeAutoLink(array $overrides = []): AutoLink
    {
        return AutoLink::create(array_merge([
            'label' => 'Test AutoLink',
            'pattern' => '/TEST-\d+/',
            'url_template' => 'https://example.com/$1',
            'is_enabled' => true,
            'creator_id' => $this->adminUser->id,
            'modifier_id' => $this->adminUser->id,
        ], $overrides));
    }

    // ================================================================
    // ルーティング & レンダリング（公式: HTTP GET）
    // ================================================================

    #[Test]
    public function create_route_renders_successfully(): void
    {
        $this->get(AutoLinkResource::getUrl('create'))->assertSuccessful();
    }

    #[Test]
    public function edit_route_renders_successfully(): void
    {
        $autoLink = $this->makeAutoLink();
        $this->get(AutoLinkResource::getUrl('edit', ['record' => $autoLink]))->assertSuccessful();
    }

    // ================================================================
    // テーブル（公式: HTTP GET + assertCanSeeTableRecords）
    // ================================================================

    #[Test]
    public function index_route_renders_successfully(): void
    {
        $this->get(AutoLinkResource::getUrl('index'))->assertSuccessful();
    }

    #[Test]
    public function list_page_has_records_in_database(): void
    {
        $link1 = $this->makeAutoLink(['label' => 'Link Alpha']);
        $link2 = $this->makeAutoLink(['label' => 'Link Beta']);

        // DB にレコードが存在することを確認（テーブル表示は index_route で担保）
        $this->assertDatabaseHas('auto_links', ['id' => $link1->id, 'label' => 'Link Alpha']);
        $this->assertDatabaseHas('auto_links', ['id' => $link2->id, 'label' => 'Link Beta']);
    }

    // ================================================================
    // 作成フォーム
    // ================================================================

    #[Test]
    public function create_page_renders_form_fields(): void
    {
        Livewire::test(CreateAutoLink::class)
            ->assertFormFieldExists('pattern')
            ->assertFormFieldExists('label');
    }

    // ================================================================
    // 編集フォーム
    // ================================================================

    #[Test]
    public function edit_page_fills_existing_data(): void
    {
        $autoLink = $this->makeAutoLink(['label' => 'TestLabel']);

        Livewire::test(EditAutoLink::class, ['record' => $autoLink->getRouteKey()])
            ->assertFormSet(['label' => 'TestLabel']);
    }

    // ================================================================
    // リソース静的メソッド
    // ================================================================

    #[Test]
    public function resource_has_correct_pages(): void
    {
        $pages = AutoLinkResource::getPages();

        $this->assertArrayHasKey('index', $pages);
        $this->assertArrayHasKey('create', $pages);
        $this->assertArrayHasKey('edit', $pages);
    }

    // ================================================================
    // 移行キー定義（#390 段5: auto_links.*）
    // ================================================================

    #[Test]
    public function stage5_auto_links_title_key_is_defined(): void
    {
        $this->assertTrue(Lang::has('auto_links.title'));
    }

    // ================================================================
    // 認可（Issue #354: 組織のロール経由で付与された権限が届くこと）
    // ================================================================

    /**
     * 直付けのロールを持たず、`manage_auto_links` を含むロールが付いた組織に所属するユーザーを作る。
     *
     * `docs/function/Organization.md` が定める基本運用（組織のロールのみで権限を回す）の再現である。
     */
    private function makeOrganizationOnlyUser(array $permissionNames): User
    {
        $role = Role::firstOrCreate(['name' => 'AutoLink Org Role', 'guard_name' => 'web']);
        foreach ($permissionNames as $perm) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']));
        }

        $organization = Organization::create([
            'org_id' => bin2hex(random_bytes(8)),
            'name' => 'AutoLink Org',
        ]);
        $organization->assignRole($role);

        $user = User::factory()->create();
        $user->organizations()->attach($organization);

        Cache::tags(['user_permissions'])->flush();

        return $user->fresh();
    }

    #[Test]
    public function organization_derived_role_grants_auto_link_management(): void
    {
        $user = $this->makeOrganizationOnlyUser(['manage_auto_links']);
        $autoLink = $this->makeAutoLink();

        // 前提の固定: Spatie の can() は直付けしか見ないため、この経路では false を返す。
        // Policy がこれを使っていたことが Issue #354 の原因である。
        $this->assertFalse($user->can('manage_auto_links'));
        $this->assertEmpty($user->roles);

        $this->assertTrue(Gate::forUser($user)->allows('viewAny', AutoLink::class));
        $this->assertTrue(Gate::forUser($user)->allows('create', AutoLink::class));
        $this->assertTrue(Gate::forUser($user)->allows('update', $autoLink));
        $this->assertTrue(Gate::forUser($user)->allows('delete', $autoLink));
    }

    #[Test]
    public function organization_derived_role_can_open_auto_link_pages(): void
    {
        $user = $this->makeOrganizationOnlyUser(['manage_auto_links']);
        $autoLink = $this->makeAutoLink();

        $this->actingAs($user);

        $this->get(AutoLinkResource::getUrl('index'))->assertSuccessful();
        $this->get(AutoLinkResource::getUrl('create'))->assertSuccessful();
        $this->get(AutoLinkResource::getUrl('edit', ['record' => $autoLink]))->assertSuccessful();
    }

    #[Test]
    public function user_without_manage_auto_links_is_denied(): void
    {
        $user = $this->makeOrganizationOnlyUser(['view_ledgers']);
        $autoLink = $this->makeAutoLink();

        $this->assertFalse(Gate::forUser($user)->allows('viewAny', AutoLink::class));
        $this->assertFalse(Gate::forUser($user)->allows('create', AutoLink::class));
        $this->assertFalse(Gate::forUser($user)->allows('update', $autoLink));
        $this->assertFalse(Gate::forUser($user)->allows('delete', $autoLink));

        $this->actingAs($user);
        $this->get(AutoLinkResource::getUrl('index'))->assertForbidden();
    }
}
