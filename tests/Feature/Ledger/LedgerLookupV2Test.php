<?php

namespace Tests\Feature\Ledger;

use App\Enums\FolderPermissionType;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\Search\SpaceLookupService;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\DatabaseMigrationsOnce;
use Tests\Traits\GrantsTenantAccess;

/**
 * #669 検索の結果（/l/、/ledgers/lookup/）の v2 と、#653 の漏れの修正。
 * 旧と新が同じ記録を返すこと、読めない記録と所属していないスペースの台帳名とリンクが出ないこと、0 件の文を見る。
 */
#[Group('database-migrations')]
class LedgerLookupV2Test extends TestCase
{
    use DatabaseMigrationsOnce;
    use GrantsTenantAccess;

    private const ID = 'LK-4401';

    private User $user;

    private Tenant $mine;

    private Tenant $other;

    private LedgerDefine $readableDefine;

    private LedgerDefine $unreadableDefine;

    private LedgerDefine $otherDefine;

    protected function tearDown(): void
    {
        $this->tearDownDatabaseMigrationsOnce();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDatabaseMigrationsOnce();
        DB::table('ledgers')->truncate();
        config(['ledgerleap.outside_space_hits.spaces_are_departments' => true]);

        $this->user = User::factory()->create();
        $this->user->givePermissionTo(Permission::findOrCreate('view_ledgers', 'web'));
        RateLimiter::clear('outside-space-hits:human:'.$this->user->id);

        $this->mine = $this->tenant('lk-mine', '製造部');
        $this->other = $this->tenant('lk-other', 'LKOTHERSPACE');

        tenancy()->initialize($this->mine);
        $this->readableDefine = $this->define('読める台帳');
        $this->unreadableDefine = $this->define('読めない台帳');
        $this->record($this->readableDefine);
        $this->record($this->unreadableDefine);
        tenancy()->end();

        tenancy()->initialize($this->other);
        $this->otherDefine = $this->define('別のスペースの秘密の台帳');
        $this->record($this->otherDefine);
        $this->record($this->otherDefine);
        tenancy()->end();

        // 自分のスペースでは、1 つの台帳定義のフォルダーだけ読める（これが所属の根拠にもなる）
        $role = Role::firstOrCreate(['name' => 'tenant-access-test-role', 'guard_name' => 'web']);
        $this->user->assignRole($role);
        DB::table('role_folder_permissions')->insertOrIgnore([
            'role_id' => $role->id,
            'folder_id' => $this->readableDefine->folder_id,
            'permission' => FolderPermissionType::READ->value,
            'modifier_id' => $this->user->id,
        ]);
        app(UserService::class)->flushAllUserPermissionsCache();
        app(TenantAccessService::class)->clearAllCache();
        app(WritableFolderRepository::class)->clearAllCache($this->user);
    }

    private function tenant(string $id, string $name): Tenant
    {
        Tenant::query()->whereKey($id)->first()?->delete();

        return Tenant::factory()->create(['id' => $id, 'name' => $name]);
    }

    private function define(string $title): LedgerDefine
    {
        return LedgerDefine::factory()->create([
            'title' => $title,
            // ファクトリーは既存のフォルダーから無作為に選ぶので、台帳定義ごとに別のフォルダーを置く
            'folder_id' => Folder::factory()->create()->id,
            'column_define' => [['id' => 0, 'name' => '番号', 'type' => 'auto_number', 'order' => 1, 'options' => []]],
        ]);
    }

    private function record(LedgerDefine $define): void
    {
        Ledger::factory()->create(['ledger_define_id' => $define->id, 'content' => [self::ID]]);
    }

    #[Test]
    public function folder_read_alone_does_not_allow_identifier_lookup(): void
    {
        $this->user->revokePermissionTo('view_ledgers');
        app(UserService::class)->flushAllUserPermissionsCache();
        app(TenantAccessService::class)->clearAllCache();
        $user = $this->user->fresh();

        $this->assertTrue(app(TenantAccessService::class)->getAccessibleTenants($user)->contains('id', $this->mine->id));
        $this->mine->run(function () use ($user) {
            $this->assertContains($this->readableDefine->folder_id, app(WritableFolderRepository::class)->getReadableFolderIds($user));
        });
        $this->assertSame([], app(SpaceLookupService::class)->exactMatches($user, self::ID));

        // 中身は返さなくても、読めない記録が何件あるかは返す（ADR 10）。読めない台帳の 1 件と、フォルダーだけ読める台帳の 1 件
        $response = $this->actingAs($user)->get('/ledgers/lookup/'.self::ID)->assertOk();
        $this->assertSame(['lk-mine' => 2], array_column($response->viewData('outside')['unreadable'], 'count', 'tenant_id'));
        $response->assertSee('data-ll-unreadable-spaces', false)->assertDontSee('data-ll-lookup-zero', false);
    }

    /**
     * 読めない記録は、結果に出さないだけでは「無い」と受け取られる。所属するスペースでも、件数と情報オーナーを出す（ADR 4、ADR 10、#689）。
     */
    #[Test]
    public function v2_counts_unreadable_records_of_own_spaces_without_titles_or_links(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $this->mine->run(fn () => Ledger::query()->where('ledger_define_id', $this->readableDefine->id)->delete());

        $response = $this->actingAs($this->user)->get('/ledgers/lookup/'.self::ID)->assertOk();

        $rows = $response->viewData('outside')['unreadable'];
        $this->assertSame(['lk-mine' => 1], array_column($rows, 'count', 'tenant_id'));
        $this->assertSame('record', $rows[0]['units'][0]['unit'], '聞く先も出す');
        $response->assertSee('data-ll-unreadable-space="lk-mine"', false)->assertSee('読めない範囲');
        $response->assertDontSee('読めない台帳')->assertDontSee('/lk-mine/ledger/');
    }

    #[Test]
    public function exact_match_returns_only_readable_records_of_own_spaces(): void
    {
        $rows = app(SpaceLookupService::class)->exactMatches($this->user, self::ID);

        $this->assertCount(1, $rows);
        $this->assertSame('lk-mine', $rows[0]['tenant_id']);
        $this->assertSame('読める台帳', $rows[0]['ledger_title']);
    }

    #[Test]
    public function one_readable_match_goes_straight_to_the_detail_in_both_versions(): void
    {
        foreach ([false, true] as $v2) {
            config(['ledgerleap.features.ledger_v2' => $v2]);

            $response = $this->actingAs($this->user)->get('/l/'.self::ID);

            $response->assertRedirect();
            $this->assertStringContainsString('/lk-mine/ledger/', $response->headers->get('Location'));
        }
    }

    #[Test]
    public function old_and_new_return_the_same_records_for_several_matches(): void
    {
        // 読める台帳をもう 1 つ足して、複数に当てる
        tenancy()->initialize($this->mine);
        $second = $this->define('読める台帳その 2');
        $this->record($second);
        tenancy()->end();
        DB::table('role_folder_permissions')->insertOrIgnore([
            'role_id' => Role::firstOrCreate(['name' => 'tenant-access-test-role', 'guard_name' => 'web'])->id,
            'folder_id' => $second->folder_id,
            'permission' => FolderPermissionType::READ->value,
            'modifier_id' => $this->user->id,
        ]);
        app(WritableFolderRepository::class)->clearAllCache($this->user);

        config(['ledgerleap.features.ledger_v2' => false]);
        $old = $this->actingAs($this->user)->get('/ledgers/lookup/'.self::ID);
        $old->assertViewIs('ledger.lookup.results');
        $oldIds = $old->viewData('results')->pluck('ledger_id')->sort()->values()->all();

        config(['ledgerleap.features.ledger_v2' => true]);
        $new = $this->actingAs($this->user)->get('/ledgers/lookup/'.self::ID);
        $new->assertOk()->assertViewIs('ledger.lookup.v2');
        $newIds = $new->viewData('results')->flatten(1)->pluck('ledger_id')->sort()->values()->all();

        $this->assertCount(2, $oldIds);
        $this->assertSame($oldIds, $newIds);
    }

    #[Test]
    public function v2_shows_the_zero_sentence_when_nothing_matches(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);

        // 読める記録も、所属していないスペースの一致も無い語
        $this->actingAs($this->user)->get('/ledgers/lookup?q=NOTHING-HERE-1')->assertOk()->assertSee('条件に一致するレコードはありません');
    }

    #[Test]
    public function v2_lists_the_outside_space_without_titles_or_links_when_only_outside_matches(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        // 読める記録を消し、別のスペースにだけ当たる状態にする
        tenancy()->initialize($this->mine);
        Ledger::query()->delete();
        tenancy()->end();

        $response = $this->actingAs($this->user)->get('/ledgers/lookup/'.self::ID);

        $response->assertOk()->assertViewIs('ledger.lookup.v2');
        $response->assertSee('所属していないスペース');
        $response->assertSee('LKOTHERSPACE');
        $response->assertSee('2件');
        $response->assertSee('あなたが見られる範囲に、一致するレコードはありません');
        $response->assertDontSee('別のスペースの秘密の台帳');
        $response->assertDontSee('/lk-other/ledger/');
        $response->assertDontSee('読めない台帳');
    }

    #[Test]
    public function v2_shows_many_instead_of_the_count_over_the_limit(): void
    {
        config(['ledgerleap.features.ledger_v2' => true, 'ledgerleap.outside_space_hits.max_count' => 1]);
        tenancy()->initialize($this->mine);
        Ledger::query()->delete();
        tenancy()->end();

        $response = $this->actingAs($this->user)->get('/ledgers/lookup/'.self::ID);

        $response->assertOk()->assertSee('data-ll-outside-many', false);
        $response->assertSee('多数');
        $response->assertSee('1件を超えています');
        $response->assertDontSee('2件');
    }

    #[Test]
    public function separate_organizations_show_the_zero_sentence_only(): void
    {
        config(['ledgerleap.features.ledger_v2' => true, 'ledgerleap.outside_space_hits.spaces_are_departments' => false]);
        tenancy()->initialize($this->mine);
        Ledger::query()->delete();
        tenancy()->end();

        $response = $this->actingAs($this->user)->get('/ledgers/lookup/'.self::ID);

        $response->assertOk()->assertSee('条件に一致するレコードはありません');
        $response->assertDontSee('所属していないスペース');
        // スペース名は上部バーの「その他スペース」に今も出る（存在の層）。件数の面と件数は出ない
        $response->assertDontSee('data-ll-outside-spaces', false);
        $response->assertDontSee('2件');
    }

    #[Test]
    public function old_screen_no_longer_lists_unreadable_or_foreign_records(): void
    {
        config(['ledgerleap.features.ledger_v2' => false]);

        $response = $this->actingAs($this->user)->get('/ledgers/lookup?q=NOPE-0000');
        $response->assertRedirect(route('global.my-portal'));

        $rows = app(SpaceLookupService::class)->exactMatches($this->user, self::ID);
        $this->assertNotContains('別のスペースの秘密の台帳', array_column($rows, 'ledger_title'));
        $this->assertNotContains('読めない台帳', array_column($rows, 'ledger_title'));
    }
}
