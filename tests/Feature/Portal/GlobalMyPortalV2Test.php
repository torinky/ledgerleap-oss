<?php

namespace Tests\Feature\Portal;

use App\Enums\WorkflowStatus;
use App\Http\Controllers\GlobalMyPortalController;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ChangeContactService;
use App\Services\WorkflowService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 全体のマイポータル（スペースの外の /my-portal、#648）。
 *
 * 所属が 1 つなら転送、0 か 2 以上なら選ぶ画面。ledger_v2 が ON なら v2 の画面で、
 * 各スペースの待っている作業の件数は上部バーと同じ数え方（WorkflowService）。
 * 所属の導出（ロールのフォルダ権限）はこのクラスの対象外なので、allowTenantAccess で差し替える。
 */
#[CoversClass(GlobalMyPortalController::class)]
class GlobalMyPortalV2Test extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    private User $user;

    private Tenant $first;

    private Tenant $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->first = $this->getTenant();
        $this->second = Tenant::create(['name' => '大阪支社']);
        $this->user = User::factory()->create();
        tenancy()->end();
    }

    #[Test]
    public function a_user_with_one_space_lands_on_its_portal(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $this->allowTenantAccess($this->first);

        $this->actingAs($this->user)->get(route('global.my-portal'))
            ->assertRedirect(route('my-portal', ['tenant' => $this->first->id]));
    }

    #[Test]
    public function a_user_with_two_spaces_sees_the_v2_list_with_the_top_bar_count(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $this->allowTenantAccess($this->first, $this->second);
        $this->makePendingInspection($this->second);

        $response = $this->actingAs($this->user)->get(route('global.my-portal'))
            ->assertOk()
            ->assertViewIs('portal.v2.global')
            ->assertSee('data-m="全体のポータル: スペース"', false)
            ->assertSee(route('my-portal', ['tenant' => $this->second->id]), false);

        $spaces = collect($response->viewData('spaces'))->keyBy('id');
        $counts = app(WorkflowService::class)->getPendingTaskCountsForUser($this->user, (string) $this->second->id);

        // 同値テスト: 行の件数は上部バーの件数（点検待ちと承認待ちの和）と同じ。
        $this->assertSame(1, $spaces[(string) $this->second->id]['waiting']);
        $this->assertSame($counts['inspection'] + $counts['approval'], $spaces[(string) $this->second->id]['waiting']);
        $this->assertSame(0, $spaces[(string) $this->first->id]['waiting']);
    }

    #[Test]
    public function a_user_with_no_space_is_told_to_ask_an_administrator(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $this->allowTenantAccess();

        $this->actingAs($this->user)->get(route('global.my-portal'))
            ->assertOk()
            ->assertSee(__('tenant.no_membership'))
            ->assertSee(__('ledger.portal_v2.global.ask_admin'))
            ->assertDontSee('data-ll-membership-contact', false);

        $admin = User::factory()->create(['name' => '管理 花子', 'email' => 'hanako@example.com']);
        $admin->assignRole(Role::findOrCreate(Role::SUPER_ADMIN, 'web'));

        $this->get(route('global.my-portal'))->assertOk()
            ->assertSee(ChangeContactService::displayName($admin))
            ->assertSee('mailto:hanako@example.com?subject='.rawurlencode(__('ledger.portal_v2.roles.ask_subject')), false);
    }

    #[Test]
    public function the_old_page_stays_when_the_flag_is_off(): void
    {
        config(['ledgerleap.features.ledger_v2' => false]);
        $this->allowTenantAccess($this->first, $this->second);

        $this->actingAs($this->user)->get(route('global.my-portal'))
            ->assertOk()
            ->assertViewIs('my-portal')
            ->assertSee(__('tenant.select'));
    }

    private function makePendingInspection(Tenant $tenant): void
    {
        $tenant->run(function () use ($tenant) {
            $define = LedgerDefine::factory()->create(['workflow_enabled' => true]);
            $ledger = Ledger::factory()->create([
                'ledger_define_id' => $define->id,
                'tenant_id' => $tenant->id,
                'status' => WorkflowStatus::PENDING_INSPECTION,
            ]);
            $diff = LedgerDiff::factory()->create([
                'ledger_id' => $ledger->id,
                'ledger_define_id' => $define->id,
                'inspector_id' => $this->user->id,
                'status' => WorkflowStatus::PENDING_INSPECTION,
            ]);
            DB::table('ledgers')->where('id', $ledger->id)->update(['latest_diff_id' => $diff->id]);
        });
    }
}
