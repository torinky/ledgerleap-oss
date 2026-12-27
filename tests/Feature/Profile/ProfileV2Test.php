<?php

namespace Tests\Feature\Profile;

use App\Livewire\Ledger\V2\ViewSettingsMenu;
use App\Livewire\Portal\V2\Intro;
use App\Livewire\Profile\V2\DisplaySettings;
use App\Livewire\Profile\V2\IntroReopen;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Ledger\LedgerListPreferences;
use App\Services\MembershipContactService;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * プロフィール v2（#671）。スペースの外のルートなので、テナントの文脈を切ってから開く。
 */
class ProfileV2Test extends TestCase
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
        config(['ledgerleap.features.ledger_v2' => true]);

        $this->first = $this->getTenant();
        $this->second = Tenant::create(['name' => '大阪支社']);
        $this->user = User::factory()->create(['name' => '編集一郎', 'email' => 'editor1@example.com']);
        tenancy()->end();
        $this->actingAs($this->user);
    }

    #[Test]
    public function the_flag_decides_which_screen_is_returned(): void
    {
        // 文言のファイルが lang/ja/ledger.php に載っていないと、キーのまま出る。
        $this->get('/profile')->assertOk()->assertViewIs('profile.v2.edit')->assertDontSee('ledger.profile_v2');

        config(['ledgerleap.features.ledger_v2' => false]);
        $this->get('/profile')->assertOk()->assertViewIs('profile.edit');
    }

    #[Test]
    public function the_old_and_new_screens_show_the_same_account_and_organizations(): void
    {
        $main = Organization::factory()->create(['name' => '本社', 'description' => '本社組織']);
        $sub = Organization::factory()->create(['name' => '大阪営業所']);
        $this->user->organizations()->attach([$main->id => ['is_primary' => true], $sub->id => ['is_primary' => false]]);

        $new = $this->get('/profile')->assertOk();
        config(['ledgerleap.features.ledger_v2' => false]);
        $old = $this->get('/profile')->assertOk();

        foreach ([$new, $old] as $response) {
            $response->assertSee('value="編集一郎"', false)->assertSee('value="editor1@example.com"', false)
                ->assertSeeInOrder(['大阪営業所', '本社', '本社組織'])
                ->assertSee('value="my_portal"', false)->assertSee('value="ledgers"', false);
        }
        $this->assertSame($old->viewData('organizations')->modelKeys(), $new->viewData('organizations')->modelKeys());
        $this->assertSame($main->id, $new->viewData('primaryOrganizationId'));
        $this->assertSame($old->viewData('primaryOrganizationId'), $new->viewData('primaryOrganizationId'));
    }

    #[Test]
    public function a_user_without_organization_role_or_space_can_open_it_and_sees_the_system_administrator(): void
    {
        $this->allowTenantAccess();
        $this->makeSystemAdministrator();

        $this->get('/profile')->assertOk()
            ->assertSee(__('ledger.profile_v2.org.empty'))
            ->assertSee(__('ledger.profile_v2.org.roles_empty'))
            ->assertSee(__('ledger.profile_v2.org.unplaced'))
            ->assertSee('mailto:admin@example.com', false)
            // 案内が出る画面を持たないので、「はじめに」の節も目次の行も出さない。
            ->assertDontSee('href="#intro"', false)
            ->assertDontSeeLivewire(IntroReopen::class);
    }

    #[Test]
    public function a_user_who_can_enter_a_space_can_reopen_the_intro(): void
    {
        $this->allowTenantAccess($this->first);

        $this->get('/profile')->assertOk()
            ->assertSee('href="#intro"', false)
            ->assertSeeLivewire(IntroReopen::class);
    }

    #[Test]
    public function the_owner_line_appears_only_when_the_chosen_space_has_the_card(): void
    {
        $this->first->run(fn () => LedgerDefine::factory()->create(['folder_id' => Folder::factory()->create()->id, 'creator_id' => $this->user->id]));
        $link = fn (Tenant $tenant) => route('my-portal', ['tenant' => $tenant->id]).'#portal-owner';
        $open = function (Tenant $tenant) {
            // 前のリクエストのテナントが、同じプロセスに残らないようにする。
            tenancy()->end();

            return $this->get(route('profile.edit', ['tenant' => $tenant->id]));
        };

        // 所属なし、または、まだスペースを選んでいない。
        $this->get('/profile')->assertOk()->assertDontSee('portal-owner', false)->assertDontSee('情報オーナー');

        // 1 つ。
        $this->allowTenantAccess($this->first);
        $open($this->first)->assertOk()->assertSee($link($this->first), false);

        // 複数。範囲の無いスペースを選んでいる間は出さない。
        $this->allowTenantAccess($this->first, $this->second);
        $open($this->second)->assertOk()->assertDontSee('portal-owner', false);
        $open($this->first)->assertOk()->assertSee($link($this->first), false);
    }

    #[Test]
    public function the_contact_is_someone_who_can_change_the_membership_and_never_the_user(): void
    {
        $this->makeSystemAdministrator();
        $organization = Organization::factory()->create(['name' => '本社']);
        $this->user->organizations()->attach($organization->id, ['is_primary' => true]);

        $role = Role::findOrCreate('membership-manager', 'web')->givePermissionTo(Permission::findOrCreate('update_users', 'web'));
        $this->user->assignRole($role);
        $contacts = app(MembershipContactService::class);
        $this->assertSame('admin@example.com', $contacts->for($this->user->fresh())['email']);

        User::factory()->create(['name' => 'あ', 'email' => 'other-org@example.com'])->assignRole($role);
        $near = User::factory()->create(['name' => 'ん', 'email' => 'same-org@example.com'])->assignRole($role);
        $near->organizations()->attach($organization->id, ['is_primary' => true]);

        $contact = $contacts->for($this->user->fresh());
        $this->assertSame('same-org@example.com', $contact['email']);
        $this->assertFalse($contact['super']);
        $this->assertTrue($near->fresh()->can('update', $this->user));
    }

    #[Test]
    public function the_contact_lookup_does_not_query_per_candidate(): void
    {
        $role = Role::findOrCreate('membership-manager', 'web')->givePermissionTo(Permission::findOrCreate('update_users', 'web'));
        $count = function (): int {
            $user = $this->user->fresh();
            DB::enableQueryLog();
            DB::flushQueryLog();
            app(MembershipContactService::class)->for($user);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        User::factory()->create()->assignRole($role);
        $few = $count();
        User::factory()->count(4)->create()->each->assignRole($role);

        $this->assertSame($few, $count());
    }

    #[Test]
    public function the_saved_landing_page_is_selected_when_reopened(): void
    {
        $this->user->forceFill(['login_landing_page' => 'ledgers'])->save();

        $this->get('/profile')->assertOk()->assertSee('<option value="ledgers" selected', false);
    }

    #[Test]
    public function errors_are_shown_next_to_the_fields(): void
    {
        $this->from('/profile')->followingRedirects()
            ->patch('/profile', ['name' => '', 'email' => 'editor1@example', 'login_landing_page' => 'ledgers'])
            ->assertOk()
            ->assertSee(__('ledger.profile_v2.account.name_required'));

        $this->from('/profile')->followingRedirects()
            ->patch('/profile', ['name' => '編集一郎', 'email' => 'not-a-mail', 'login_landing_page' => 'ledgers'])
            ->assertSee(__('ledger.profile_v2.account.email_invalid'));
    }

    #[Test]
    public function an_ad_user_reads_the_reasons_and_can_change_only_the_landing_page(): void
    {
        $this->user->forceFill(['objectguid' => 'guid-1', 'ad_last_synced_at' => '2026-11-29 06:00:00', 'ignore_ad_org_sync_until' => now()->addDays(3)])->save();

        $this->get('/profile')->assertOk()
            ->assertSee(__('ledger.profile_v2.account.ad_note'))
            ->assertSee(__('ledger.profile_v2.password.ad_note'))
            ->assertSee(__('ledger.profile_v2.org.ad_manual'))
            ->assertSee('2026-11-29 06:00')
            ->assertDontSee('name="current_password"', false)
            ->assertDontSee('profile-delete-form', false);

        $this->patch('/profile', ['name' => '書き換え', 'email' => 'changed@example.com', 'login_landing_page' => 'ledgers'])
            ->assertSessionHasNoErrors()->assertRedirect('/profile');

        $this->user->refresh();
        $this->assertSame(['編集一郎', 'editor1@example.com', 'ledgers'], [$this->user->name, $this->user->email, $this->user->login_landing_page->value]);
    }

    #[Test]
    public function a_wrong_password_reopens_the_delete_dialog_and_a_deletion_is_recorded(): void
    {
        $this->from('/profile')->followingRedirects()->delete('/profile', ['password' => 'wrong'])
            ->assertOk()->assertSee('deleting: true', false)->assertSee('id="pf-delete-password-error"', false);

        $this->delete('/profile', ['password' => 'password'])->assertRedirect('/');
        $this->assertSoftDeleted($this->user);
        $this->assertTrue(Activity::query()->where('subject_type', $this->user->getMorphClass())
            ->where('subject_id', $this->user->id)->where('event', 'deleted')->exists());
    }

    #[Test]
    public function the_intro_stays_closed_after_display_changes_and_reopens_only_on_request(): void
    {
        $this->user->forceFill(['ui_preferences' => ['portal_intro_dismissed' => true, 'density' => 'glove']])->save();

        Livewire::test(DisplaySettings::class)->set('textSize', 'large')
            ->assertDispatched('ll-view-prefs', density: 'glove', text: 'large');
        $this->assertTrue($this->user->fresh()->ui_preferences['portal_intro_dismissed']);
        $this->actingAs($this->user->fresh());
        Livewire::test(Intro::class)->assertSet('dismissed', true);

        Livewire::test(IntroReopen::class, ['portalUrl' => '/my-portal'])
            ->assertDontSee(__('ledger.profile_v2.intro.shown'))
            ->call('reopen')
            ->assertSee(__('ledger.profile_v2.intro.shown'))->assertSee('/my-portal', false);

        $preferences = app(LedgerListPreferences::class)->forUser($this->user->fresh());
        $this->assertSame(['glove', 'large'], [$preferences['density'], $preferences['text_size']]);
        $this->actingAs($this->user->fresh());
        Livewire::test(Intro::class)->assertSet('dismissed', false);
    }

    #[Test]
    public function the_display_section_and_the_user_menu_read_the_same_values(): void
    {
        $menu = Livewire::test(ViewSettingsMenu::class)->assertSet('density', 'standard');
        Livewire::test(DisplaySettings::class)->set('density', 'thick');

        $menu->call('syncPreferences')->assertSet('density', 'thick')->assertSet('textSize', 'standard')
            ->assertNotDispatched('ll-view-prefs');
        // 読み直したあとに元の値へ戻しても、保存まで届く。
        $menu->set('density', 'standard')->assertDispatched('ll-view-prefs', density: 'standard', text: 'standard');
    }

    #[Test]
    public function it_returns_to_the_space_that_was_just_chosen(): void
    {
        $this->allowTenantAccess($this->first, $this->second);
        // 前のスペースがセッションに残っていても、入口が渡したスペースへ戻る。
        $this->withSession(['filament_from_tenant_id' => (string) $this->first->id])
            ->get(route('profile.edit', ['tenant' => $this->second->id]))
            ->assertOk()
            ->assertViewHas('portalUrl', route('my-portal', ['tenant' => $this->second->id]));
    }

    #[Test]
    public function the_top_menu_and_the_portal_open_it_with_the_current_space(): void
    {
        $this->allowTenantAccess($this->first, $this->second);
        $link = e(route('profile.edit', ['tenant' => $this->second->id]));

        $html = $this->get(route('my-portal', ['tenant' => $this->second->id]))->assertOk()->getContent();

        // 利用者メニューと、ポータルの見出しの丸いボタン。
        $this->assertSame(2, substr_count($html, 'href="'.$link.'"'));
        // ポータルの見出しの「通知の設定」も、同じスペースを渡す。
        $this->assertStringContainsString('href="'.e(route('notifications.settings', ['tenant' => $this->second->id])).'"', $html);
    }

    private function makeSystemAdministrator(): User
    {
        return User::factory()->create(['name' => '山田花子', 'email' => 'admin@example.com'])
            ->assignRole(Role::findOrCreate(Role::SUPER_ADMIN, 'web'));
    }
}
