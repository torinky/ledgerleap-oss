<?php

namespace Tests\Feature\Search;

use App\Enums\FolderPermissionType;
use App\Mcp\Tools\GetOutsideSpaceHitsTool;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\Search\OutsideSpaceHitService;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Sanctum\Sanctum;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * #472 所属していないスペースの件数と問い合わせ先。#689 所属するスペースの読めない台帳の件数と問い合わせ先。
 * Web（/l/）、REST（/api/v1/outside-spaces）、MCP（GetOutsideSpaceHitsTool）が同じサービスを通ること、
 * 台帳名と記録の ID とリンクが返らないこと、別々の組織と除外のスペースが数えられないことを見る。
 */
class OutsideSpaceHitServiceTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    private const WORD = 'ZEBRAQ77';

    private User $user;

    private User $owner;

    private Tenant $mine;

    private Tenant $quality;

    private Tenant $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        config(['ledgerleap.outside_space_hits.spaces_are_departments' => true]);
        RateLimiter::clear('outside-space-hits:human:x');

        // Mroonga の表は transaction で戻らない。前の試験の記録を消す
        DB::table('ledgers')->truncate();

        $this->user = User::factory()->create();
        $this->owner = User::factory()->create(['name' => '品質 太郎', 'email' => 'owner-'.uniqid().'@example.com']);

        $this->mine = $this->makeSpace('mine-space', '製造部', 1);
        $this->quality = $this->makeSpace('quality-space', '品質管理部', 2);
        $this->secret = $this->makeSpace('secret-space', '人事部', 1);

        $this->grantTenantAccess($this->user, $this->mine);
    }

    private function makeSpace(string $id, string $name, int $hits): Tenant
    {
        Tenant::query()->whereKey($id)->first()?->delete();
        $tenant = Tenant::factory()->create(['id' => $id, 'name' => $name]);
        tenancy()->initialize($tenant);
        $define = LedgerDefine::factory()->create([
            'title' => $name.'の秘密の台帳定義',
            'column_define' => [['id' => 0, 'name' => 'Memo', 'type' => 'text', 'order' => 1, 'options' => []]],
        ]);
        for ($i = 0; $i < $hits; $i++) {
            Ledger::factory()->create([
                'ledger_define_id' => $define->id,
                'content' => [self::WORD.' '.$id.' '.$i],
                'creator_id' => $this->owner->id,
                'modifier_id' => $this->owner->id,
            ]);
        }
        tenancy()->end();

        return $tenant;
    }

    private function service(): OutsideSpaceHitService
    {
        return app(OutsideSpaceHitService::class);
    }

    #[Test]
    public function it_counts_only_spaces_the_user_does_not_belong_to_and_names_the_owners(): void
    {
        $result = $this->service()->forUser($this->user, self::WORD);

        $this->assertTrue($result['enabled']);
        $byId = collect($result['spaces'])->keyBy('tenant_id');
        $this->assertSame(['quality-space', 'secret-space'], $byId->keys()->sort()->values()->all());
        $this->assertSame(2, $byId['quality-space']['count']);
        $this->assertSame('品質管理部', $byId['quality-space']['name']);
        $this->assertNull($byId->get('mine-space'), '所属するスペースは数えない');

        $units = $byId['quality-space']['units'];
        $this->assertSame('record', $units[0]['unit']);
        $this->assertSame($this->owner->id, $units[0]['creator']->id);
    }

    /**
     * 直近の記録は、Groonga の _key（記録の ID）で引く。_id は Groonga の内部の番号で、ID が飛ぶとずれる（#676）。
     * ID を先へ飛ばした記録を最後に足すと、_id と ID がずれる。_id で引くと別の記録か無い記録になり、この人が出ない。
     */
    #[Test]
    public function the_latest_record_is_found_by_its_id_even_when_groonga_record_numbers_differ(): void
    {
        $latestOwner = User::factory()->create(['name' => '直近 花子', 'email' => 'latest-'.uniqid().'@example.com']);
        tenancy()->initialize($this->quality);
        $ledger = Ledger::factory()->make([
            'ledger_define_id' => LedgerDefine::query()->value('id'),
            'content' => [self::WORD.' latest'],
            'creator_id' => $latestOwner->id,
            'modifier_id' => $latestOwner->id,
        ]);
        $ledger->forceFill(['id' => (int) DB::table('ledgers')->max('id') + 1000])->save();
        DB::table('ledgers')->where('id', $ledger->id)->update(['updated_at' => now()->addDay()]);
        tenancy()->end();

        $byId = collect($this->service()->forUser($this->user, self::WORD)['spaces'])->keyBy('tenant_id');

        $this->assertSame($latestOwner->id, $byId['quality-space']['units'][0]['creator']->id);
    }

    #[Test]
    public function the_presented_form_has_no_titles_ids_or_links(): void
    {
        $presented = OutsideSpaceHitService::present($this->service()->forUser($this->user, self::WORD));
        $json = json_encode($presented, JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString($this->owner->email, $json);
        $this->assertStringContainsString('"hit_count":2', $json);
        $this->assertStringNotContainsString('秘密の台帳定義', $json);
        $this->assertStringNotContainsString('ledger_id', $json);
        $this->assertStringNotContainsString('http', $json);
        $this->assertStringNotContainsString(self::WORD, $json, '中身（記録の値）は返さない');
    }

    #[Test]
    public function separate_organizations_setting_returns_nothing(): void
    {
        config(['ledgerleap.outside_space_hits.spaces_are_departments' => false]);

        $result = $this->service()->forUser($this->user, self::WORD);

        $this->assertFalse($result['enabled']);
        $this->assertSame([], $result['spaces']);
    }

    #[Test]
    public function excluded_spaces_are_not_counted_and_the_reason_is_required(): void
    {
        $this->secret->excludeFromDisclosure('人事の個人情報を含むため');

        $ids = collect($this->service()->forUser($this->user, self::WORD)['spaces'])->pluck('tenant_id')->all();

        $this->assertSame(['quality-space'], $ids);
        $this->assertSame('人事の個人情報を含むため', $this->secret->fresh()->disclosure_excluded_reason);

        $this->expectException(\InvalidArgumentException::class);
        $this->quality->excludeFromDisclosure('  ');
    }

    /**
     * ADR 10（2026-12-04）: 秘密区分を付けた定義とフォルダーも、所属していないスペースの件数に入れる。
     * 旧の方針（ADR 4 批判 1）は、秘密区分の付いたものを数えなかった。改めた後の守りたい枝は、
     * 区分で件数を外さないこと。秘密の強さは、列の印（#660）でどの列を見せるかで表す。
     */
    #[Test]
    public function a_definition_and_folder_classified_secret_are_counted_in_the_space(): void
    {
        $classified = Tenant::factory()->create(['id' => 'classified-space', 'name' => '開発部']);
        tenancy()->initialize($classified);
        $folder = Folder::factory()->create(['confidentiality_level' => 'secret']);
        $define = LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'title' => '開発部の機密台帳',
            'confidentiality_level' => 'secret',
            'column_define' => [['id' => 0, 'name' => 'Memo', 'type' => 'text', 'order' => 1, 'options' => []]],
        ]);
        Ledger::factory()->create([
            'ledger_define_id' => $define->id,
            'content' => [self::WORD.' classified'],
            'creator_id' => $this->owner->id,
            'modifier_id' => $this->owner->id,
        ]);
        tenancy()->end();
        $this->assertSame('secret', $define->fresh()->confidentiality_level, '見本の定義に区分を付けた');

        $byId = collect($this->service()->forUser($this->user, self::WORD)['spaces'])->keyBy('tenant_id');

        $this->assertSame(['classified-space', 'quality-space', 'secret-space'], $byId->keys()->sort()->values()->all());
        $this->assertSame(1, $byId['classified-space']['count'], '区分が秘密でも、件数は出る');
        $this->assertSame('開発部', $byId['classified-space']['name']);
        $this->assertSame($this->owner->id, $byId['classified-space']['units'][0]['creator']->id, '問い合わせ先も出る');
        // 件数を出しても、台帳の名前と区分は出さない
        $json = (string) json_encode(OutsideSpaceHitService::present($this->service()->forUser($this->user, self::WORD)), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('機密台帳', $json);
        $this->assertStringNotContainsString('confidentiality', $json);
    }

    #[Test]
    public function the_search_is_recorded_in_the_searched_space(): void
    {
        $this->service()->forUser($this->user, self::WORD);

        $row = DB::table('activity_log')->where('log_name', 'cross_space_search')->where('tenant_id', 'quality-space')->orderByDesc('id')->first();
        $this->assertNotNull($row);
        $this->assertSame($this->user->id, (int) $row->causer_id);
        $props = json_decode($row->properties, true);
        $this->assertSame(self::WORD, $props['term']);
        $this->assertSame(2, $props['hit_count']);
        $this->assertSame('web', $props['via']);
    }

    #[Test]
    public function agents_have_a_stricter_rate_limit_than_people(): void
    {
        config(['ledgerleap.outside_space_hits.limit_per_minute_agent' => 1, 'ledgerleap.outside_space_hits.limit_per_minute_human' => 3]);
        RateLimiter::clear('outside-space-hits:agent:'.$this->user->id);
        RateLimiter::clear('outside-space-hits:human:'.$this->user->id);

        $this->assertFalse($this->service()->forUser($this->user, self::WORD, OutsideSpaceHitService::CHANNEL_REST)['limited']);
        $second = $this->service()->forUser($this->user, self::WORD, OutsideSpaceHitService::CHANNEL_REST);
        $this->assertTrue($second['limited']);
        $this->assertSame([], $second['spaces']);

        $this->assertFalse($this->service()->forUser($this->user, self::WORD)['limited'], '人の上限は別に数える');
    }

    #[Test]
    public function web_rest_and_mcp_return_the_same_spaces(): void
    {
        RateLimiter::clear('outside-space-hits:agent:'.$this->user->id);
        $expected = OutsideSpaceHitService::present($this->service()->forUser($this->user, self::WORD))['spaces'];
        RateLimiter::clear('outside-space-hits:human:'.$this->user->id);

        Sanctum::actingAs($this->user, ['mcp:*']);
        $rest = $this->getJson('http://127.0.0.1/api/v1/outside-spaces?q='.self::WORD);
        $rest->assertOk();
        $this->assertSame($expected, $rest->json('data'));

        // HTTP の MCP はミドルウェアが先にテナントを初期化する（stdio は MCP_TENANT）。ここでは所属するスペースで初期化済みとして呼ぶ
        tenancy()->initialize($this->mine);
        $response = (new GetOutsideSpaceHitsTool)->handle(new McpRequest(['q' => self::WORD]), $this->service());
        $this->assertFalse($response->isError(), (string) $response->content());
        $payload = json_decode((string) $response->content(), true);
        $this->assertSame($expected, $payload['spaces']);
    }

    #[Test]
    public function a_space_over_the_limit_is_shown_as_many_without_a_count_but_keeps_its_owners(): void
    {
        config(['ledgerleap.outside_space_hits.max_count' => 1]);

        $byId = collect($this->service()->forUser($this->user, self::WORD)['spaces'])->keyBy('tenant_id');

        // quality-space は 2 件で上限（1）を超え、secret-space は 1 件で超えない
        $this->assertTrue($byId['quality-space']['many']);
        $this->assertNull($byId['quality-space']['count']);
        $this->assertFalse($byId['secret-space']['many']);
        $this->assertSame(1, $byId['secret-space']['count']);
        $this->assertSame('record', $byId['quality-space']['units'][0]['unit'], '件数を伏せても情報オーナーは返す');
    }

    #[Test]
    public function the_limit_is_the_same_shape_on_web_rest_and_mcp_and_is_logged_without_the_term(): void
    {
        config(['ledgerleap.outside_space_hits.max_count' => 1]);
        config(['logging.channels.performance' => ['driver' => 'monolog', 'handler' => TestHandler::class]]);
        Log::forgetChannel('performance');

        $expected = OutsideSpaceHitService::present($this->service()->forUser($this->user, self::WORD))['spaces'];
        $quality = collect($expected)->firstWhere('space_id', 'quality-space');
        $this->assertNull($quality['hit_count']);
        $this->assertTrue($quality['many']);

        RateLimiter::clear('outside-space-hits:human:'.$this->user->id);
        Sanctum::actingAs($this->user, ['mcp:*']);
        $this->assertSame($expected, $this->getJson('http://127.0.0.1/api/v1/outside-spaces?q='.self::WORD)->assertOk()->json('data'));

        tenancy()->initialize($this->mine);
        $payload = json_decode((string) (new GetOutsideSpaceHitsTool)->handle(new McpRequest(['q' => self::WORD]), $this->service())->content(), true);
        $this->assertSame($expected, $payload['spaces']);

        $records = Log::channel('performance')->getLogger()->getHandlers()[0]->getRecords();
        $context = collect($records)->first(fn ($r) => str_contains($r->message, 'outside-space-hits'))->context;
        $this->assertTrue($context['cut']);
        $this->assertSame(1, $context['cut_spaces']);
        $this->assertStringNotContainsString(self::WORD, json_encode($context, JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function a_term_with_quotes_and_backslashes_cannot_change_the_command(): void
    {
        foreach (['x" --limit 99', "it's", 'a\\b', '"', "'; drop"] as $term) {
            RateLimiter::clear('outside-space-hits:human:'.$this->user->id);
            $this->assertSame([], $this->service()->forUser($this->user, $term)['spaces'], $term);
        }
    }

    /** 所属するスペースに、読めないフォルダーの台帳を足す。戻りはその台帳。 */
    private function addUnreadableDefine(int $hits): LedgerDefine
    {
        return $this->mine->run(function () use ($hits) {
            $define = LedgerDefine::factory()->create([
                'title' => '製造部の読めない台帳定義',
                'folder_id' => Folder::factory()->create()->id,
                'column_define' => [['id' => 0, 'name' => 'Memo', 'type' => 'text', 'order' => 1, 'options' => []]],
            ]);
            Ledger::factory()->count($hits)->create([
                'ledger_define_id' => $define->id,
                'content' => [self::WORD.' hidden'],
                'creator_id' => $this->owner->id,
                'modifier_id' => $this->owner->id,
            ]);

            return $define;
        });
    }

    /** 記録を読める状態にする。view_ledgers と、最初からある台帳のフォルダーの READ の両方がそろう。 */
    private function grantViewLedgers(): void
    {
        $this->mine->run(function () {
            $folderId = LedgerDefine::query()->where('title', '製造部の秘密の台帳定義')->value('folder_id');
            DB::table('role_folder_permissions')->insertOrIgnore([
                'role_id' => Role::findByName('tenant-access-test-role', 'web')->id,
                'folder_id' => $folderId,
                'permission' => FolderPermissionType::READ->value,
                'modifier_id' => $this->user->id,
            ]);
        });
        $this->user->givePermissionTo(Permission::findOrCreate('view_ledgers', 'web'));
        app(UserService::class)->flushAllUserPermissionsCache();
        app(TenantAccessService::class)->clearAllCache();
        app(WritableFolderRepository::class)->clearAllCache($this->user);
        $this->user = $this->user->fresh();
    }

    /**
     * 所属するスペースでも、読めない記録は件数と聞く先で知らせる。読める記録は数えない（ADR 10、#689）。
     */
    #[Test]
    public function unreadable_records_of_own_spaces_are_counted_on_web_rest_and_mcp(): void
    {
        $this->grantViewLedgers();
        $this->assertSame([], $this->service()->forUser($this->user, self::WORD)['unreadable'], '全部読めるなら出さない');

        $this->addUnreadableDefine(2);
        $result = OutsideSpaceHitService::present($this->service()->forUser($this->user, self::WORD));
        $this->assertSame(['mine-space' => 2], array_column($result['unreadable'], 'hit_count', 'space_id'));
        $json = (string) json_encode($result['unreadable'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString($this->owner->email, $json);
        foreach (['台帳定義', 'ledger_id', 'http', self::WORD] as $hidden) {
            $this->assertStringNotContainsString($hidden, $json);
        }

        RateLimiter::clear('outside-space-hits:agent:'.$this->user->id);
        Sanctum::actingAs($this->user, ['mcp:*']);
        $rest = $this->getJson('http://127.0.0.1/api/v1/outside-spaces?q='.self::WORD)->assertOk();
        $this->assertSame($result['unreadable'], $rest->json('unreadable'));

        tenancy()->initialize($this->mine);
        $response = (new GetOutsideSpaceHitsTool)->handle(new McpRequest(['q' => self::WORD]), $this->service());
        $this->assertSame($result['unreadable'], json_decode((string) $response->content(), true)['unreadable']);
    }

    /** view_ledgers が無ければ、フォルダーを読めても記録は読めない。検索が 0 件になる分を、件数で知らせる。 */
    #[Test]
    public function without_view_ledgers_every_match_of_the_own_space_is_counted_as_unreadable(): void
    {
        $this->addUnreadableDefine(2);

        $result = $this->service()->forUser($this->user, self::WORD);

        $this->assertSame(['mine-space' => 3], array_column($result['unreadable'], 'count', 'tenant_id'));
        $row = DB::table('activity_log')->where('log_name', 'unreadable_search')->where('tenant_id', 'mine-space')->latest('id')->first();
        $this->assertSame(3, json_decode($row->properties, true)['hit_count'], '数えた検索は、そのスペースに記録する');
    }

    #[Test]
    public function separate_organizations_keep_the_own_count_and_an_excluded_space_hides_it(): void
    {
        config(['ledgerleap.outside_space_hits.spaces_are_departments' => false]);
        $result = $this->service()->forUser($this->user, self::WORD);
        $this->assertSame([], $result['spaces']);
        $this->assertSame(['mine-space'], array_column($result['unreadable'], 'tenant_id'));

        $this->mine->excludeFromDisclosure('存在を伏せるため');
        $this->assertSame([], $this->service()->forUser($this->user, self::WORD)['unreadable']);
    }

    #[Test]
    public function rest_requires_a_keyword_and_authentication(): void
    {
        $this->getJson('http://127.0.0.1/api/v1/outside-spaces?q=x')->assertUnauthorized();

        Sanctum::actingAs($this->user, ['mcp:*']);
        $this->getJson('http://127.0.0.1/api/v1/outside-spaces')->assertStatus(422);
    }
}
