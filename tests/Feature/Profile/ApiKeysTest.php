<?php

namespace Tests\Feature\Profile;

use App\Enums\FolderPermissionType;
use App\Enums\TokenAbility;
use App\Livewire\Common\ActivityHistoryV2;
use App\Livewire\Profile\V2\ApiKeys;
use App\Mcp\Tools\GetFoldersTool;
use App\Models\ApiKey;
use App\Models\CustomActivity;
use App\Models\Folder;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ApiKeyService;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Sanctum\NewAccessToken;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * API キーの発行と停止（#672）と、本人の活動の行（#666）。
 */
class ApiKeysTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private User $user;

    private Tenant $space;

    private ApiKeyService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        config(['ledgerleap.features.ledger_v2' => true]);
        $this->tenant = $this->getTenant();
        $this->user = $this->member('編集一郎', FolderPermissionType::WRITE);
        $this->service = app(ApiKeyService::class);
        tenancy()->end();
        $this->actingAs($this->user);
    }

    protected function tearDown(): void
    {
        putenv('MCP_AUTH_TOKEN');
        putenv('MCP_TENANT');
        parent::tearDown();
    }

    #[Test]
    public function the_value_is_returned_once_and_never_kept(): void
    {
        $component = Livewire::test(ApiKeys::class)->call('issue', '社内 AI 連携', 'mcp:*', 90);
        $issued = $component->effects['returns'][0];

        $key = $this->user->tokens()->sole();
        $this->assertTrue(ApiKey::findToken($issued['value'])->is($key));
        $this->assertSame(['mcp:*'], $key->abilities);
        $this->assertSame(now()->addDays(90)->format('Y-m-d'), $key->expires_at->format('Y-m-d'));
        $this->assertSame($this->user->id, $key->issued_by);

        $secret = explode('|', $issued['value'])[1];
        $this->assertStringNotContainsString($secret, json_encode($component->snapshot).$component->html());
        $this->assertStringNotContainsString($secret, json_encode($component->call('$refresh')->effects));
        $this->assertStringNotContainsString($secret, json_encode(session()->all()));
        $this->assertStringNotContainsString($secret, CustomActivity::withoutTenancy()->get()->toJson());
        $this->assertStringNotContainsString($key->token, CustomActivity::withoutTenancy()->get()->toJson());
    }

    #[Test]
    public function the_server_refuses_what_the_screen_does_not_offer(): void
    {
        $errors = fn (mixed ...$arguments): array => array_keys(Livewire::test(ApiKeys::class)->call('issue', ...$arguments)->effects['returns'][0]['errors'] ?? []);

        $this->assertSame(['name'], $errors(' ', 'read:*', 90));
        $this->assertSame(['days'], $errors('鍵', 'read:*', 3650));
        $this->assertSame(['ability'], $errors('鍵', 'etl:*', 90));

        // 書き込みできるフォルダーが無い人は、閲覧のみ。理由を見せ、送られてきても拒む。
        $this->actingAs($this->member('閲覧一郎', FolderPermissionType::READ));
        Livewire::test(ApiKeys::class)->assertSee(__('api_key.form.viewer_only'));
        $this->assertSame(['ability'], $errors('鍵', 'mcp:*', 90));
        $this->assertSame(['ability'], $errors('鍵', '*', 90));
        $this->assertSame([], $errors('鍵', 'read:*', 90));

        // ロールが無い人は発行できない。
        $this->actingAs(User::factory()->create());
        Livewire::test(ApiKeys::class)->assertSee(__('api_key.no_role'))->assertDontSee('api-key-issue-form', false);
        $this->assertSame(['form'], $errors('鍵', 'read:*', 90));

        $this->assertSame(1, ApiKey::query()->count());
    }

    #[Test]
    public function ten_usable_keys_are_the_limit_and_the_query_count_does_not_grow(): void
    {
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::test(ApiKeys::class);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $first = $this->issue('同じ名前');
        $this->issue('同じ名前')->accessToken->forceFill(['expires_at' => now()->subDay()])->save();
        $few = $queries();
        foreach (range(1, 9) as $n) {
            $this->issue("鍵{$n}");
        }
        $this->assertSame($few, $queries());

        $component = Livewire::test(ApiKeys::class)->assertSee('10/10')->assertSeeHtml('id="pf-api-limit"');
        $this->assertArrayHasKey('form', $component->call('issue', '11 本目', 'read:*', 30)->effects['returns'][0]['errors']);

        // 止めると 1 本ぶん空く。
        $component->call('stop', $first->accessToken->id)->assertSee('9/10');
        $this->assertArrayHasKey('value', $component->call('issue', '11 本目', 'read:*', 30)->effects['returns'][0]);
    }

    #[Test]
    public function only_the_owner_can_see_and_stop_a_key(): void
    {
        $token = $this->issue('編集一郎の鍵');

        $this->actingAs($this->member('ほかの人', FolderPermissionType::ADMIN));
        Livewire::test(ApiKeys::class)->assertDontSee('編集一郎の鍵')->call('stop', $token->accessToken->id)->assertSet('stoppedName', '');
        $this->assertNull($token->accessToken->fresh()->stopped_at);

        $this->actingAs($this->user);
        Livewire::test(ApiKeys::class)->call('stop', $token->accessToken->id)
            ->assertSee(__('api_key.stopped_notice', ['name' => '編集一郎の鍵']))
            ->assertSee(__('api_key.state.stopped'));
        $this->assertSame($this->user->id, $token->accessToken->fresh()->stopped_by);
    }

    #[Test]
    public function a_stopped_expired_or_ownerless_key_is_refused_at_every_entrance(): void
    {
        $break = [
            'stopped' => fn (NewAccessToken $t) => $this->service->stop($t->accessToken, $this->user),
            'expired' => fn (NewAccessToken $t) => $t->accessToken->forceFill(['expires_at' => now()->subMinute()])->save(),
            'ownerless' => fn () => $this->user->delete(),
        ];
        foreach ($break as $name => $apply) {
            $token = $this->issue($name, TokenAbility::All);
            $this->assertSame([200, 200, true], $this->entrances($token), $name);
            $apply($token);
            $this->assertSame([401, 401, false], $this->entrances($token), $name);
        }
    }

    #[Test]
    public function the_history_tells_who_did_what_to_whose_key(): void
    {
        $admin = $this->member('管理一郎', FolderPermissionType::ADMIN);
        $own = $this->issue('自分で止める鍵')->accessToken;
        $byAdmin = $this->issue('管理者が止める鍵')->accessToken;
        $this->service->stop($own, $this->user);
        // 管理画面はスペースの文脈の中で動く。それでも、行はスペースに結びつけない。
        $this->tenant->run(fn () => $this->service->stop($byAdmin, $admin, '漏えいの疑い'));

        $rows = CustomActivity::withoutTenancy()->where('log_name', ApiKeyService::LOG_NAME)->orderBy('id')->get();
        $this->assertSame(['api_key_issued', 'api_key_issued', 'api_key_stopped', 'api_key_stopped_by_admin'], $rows->pluck('event')->all());
        $this->assertSame([$this->user->id, $this->user->id, $this->user->id, $admin->id], $rows->pluck('causer_id')->all());
        $this->assertSame([null], $rows->pluck('tenant_id')->unique()->all());
        $last = $rows->last();
        $this->assertSame(['編集一郎', '閲覧のみ', $byAdmin->expires_at->format('Y-m-d')], array_values($last->attribute_changes['attributes']));
        $this->assertSame(['warning', '漏えいの疑い'], [$last->properties['severity'], $last->properties['comments']]);

        // 持ち主は 4 行とも見える。ほかの人（止めた管理者でも、監査の権限が無ければ）には出ない。監査は全部見る。
        $shown = fn (User $viewer): int => $this->tenant->run(function () use ($viewer): int {
            $this->actingAs($viewer);

            return Livewire::test(ActivityHistoryV2::class, ['filterByKind' => 'api_key'])->assertSet('filterByKind', 'api_key')->viewData('total');
        });
        $this->assertSame(4, $shown($this->user));
        $this->assertSame(0, $shown($admin));
        $this->assertSame(0, $shown($this->member('無関係', FolderPermissionType::WRITE)));
        $auditor = $this->member('監査一郎', FolderPermissionType::READ);
        $auditor->roles->first()->givePermissionTo(Permission::findOrCreate('view_activity_logs', 'web'));
        $this->assertSame(4, $shown($auditor->fresh()));
    }

    #[Test]
    public function the_profile_leads_to_the_guide_and_to_the_own_rows(): void
    {
        $this->issue('期限の近い鍵', TokenAbility::Read, 30)->accessToken->forceFill(['expires_at' => now()->addDays(5)])->save();

        $this->get(route('profile.edit'))->assertOk()
            ->assertSee('href="#api"', false)->assertSee('expiringKeys: 1', false)
            ->assertSee(__('api_key.state.near', ['days' => 5]))
            ->assertSee('href="'.route('profile.api-key-guide').'"', false)
            ->assertSee(e(route('notifications.index', ['tab' => 'activity', 'kind' => 'api_key'])), false);
        tenancy()->end();

        $this->get(route('profile.api-key-guide'))->assertOk()
            ->assertSee('Authorization: Bearer')->assertSee('MCP_AUTH_TOKEN=')->assertSee('MCP_TENANT=')
            ->assertSee(url('/'.$this->tenant->id.'/mcp/ledgerleap'));
        tenancy()->end();

        $this->get(route('notifications.index', ['tab' => 'activity', 'kind' => 'api_key']))->assertOk()
            ->assertSee(__('ledger.activity.event.api_key_issued'))->assertSee('期限の近い鍵');
    }

    #[Test]
    public function deleting_the_account_records_who_did_it(): void
    {
        $this->delete('/profile', ['password' => 'password'])->assertRedirect('/');

        $row = CustomActivity::withoutTenancy()->where('subject_type', User::class)->where('subject_id', $this->user->id)->where('event', 'deleted')->sole();
        $this->assertSame($this->user->id, $row->causer_id);
    }

    private function issue(string $name, TokenAbility $ability = TokenAbility::Read, int $days = 90): NewAccessToken
    {
        return $this->service->issue($this->user, $name, $ability->value, $days, $this->user);
    }

    /** REST、MCP の HTTP の応答の番号と、stdio で呼び出せたか。 */
    private function entrances(NewAccessToken $token): array
    {
        $fresh = function (): void {
            tenancy()->end();
            $this->app['auth']->forgetGuards();
            $this->app->forgetInstance('mcp.stdio.user');
        };
        $fresh();
        $rest = $this->withToken($token->plainTextToken)->getJson("/{$this->tenant->id}/api/v1/ledger-defines")->status();
        $fresh();
        $http = $this->withToken($token->plainTextToken)->postJson("/{$this->tenant->id}/mcp/ledgerleap", ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->status();
        $fresh();
        putenv('MCP_AUTH_TOKEN='.$token->plainTextToken);
        putenv('MCP_TENANT='.$this->tenant->id);
        $stdio = ! app()->call([app(GetFoldersTool::class), 'handle'], ['request' => new Request([])])->isError();
        $fresh();

        return [$rest, $http, $stdio];
    }

    private function member(string $name, FolderPermissionType $permission): User
    {
        return $this->tenant->run(function () use ($name, $permission): User {
            $role = Role::create(['name' => 'role-'.$name, 'guard_name' => 'web']);
            RoleFolderPermission::create(['role_id' => $role->id, 'folder_id' => Folder::factory()->create()->id, 'permission' => $permission]);

            return User::factory()->create(['name' => $name])->assignRole($role);
        });
    }
}
