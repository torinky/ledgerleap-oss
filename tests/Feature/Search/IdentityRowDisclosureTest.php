<?php

namespace Tests\Feature\Search;

use App\Enums\FolderPermissionType;
use App\Livewire\Ledger\V2\RelatedLedgers;
use App\Livewire\Ledger\V2\RelatedPanel;
use App\Mcp\Tools\GetOutsideSpaceHitsTool;
use App\Mcp\Tools\GetRelatedLedgersTool;
use App\Models\CustomActivity;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Bi\ActivityTransferLogBuilder;
use App\Services\Ledger\RelatedLedgerService;
use App\Services\Search\OutsideSpaceHitService;
use App\Services\UserService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * #661 識別番号の完全一致で、読めない台帳の印の列だけを返す。
 * 返る: 完全一致。返らない: 部分一致、キーワード一致（本文だけに書かれた番号）、印の無い列、印を付けられない型、別テナント、読める台帳（二重）。
 * Web（/l/ のサービス、関連の画面）、REST、MCP が同じ判定を通ること、回数の上限が別の入れ物であること、記録に値を残さないことを見る。
 */
class IdentityRowDisclosureTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private const NUMBER = 'SUP-0042';

    private User $user;

    private Tenant $mine;

    private Tenant $quality;

    private Role $role;

    private Folder $readableFolder;

    private Folder $hiddenFolder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        config(['rag.enabled' => false, 'ledgerleap.outside_space_hits.spaces_are_departments' => true]);
        // Mroonga の表は transaction で戻らない。truncate は暗黙の commit で他の記録を残すので、delete で消す
        DB::table('ledgers')->delete();

        $this->mine = tenant();
        $this->user = User::factory()->create(['name' => '田中 一郎', 'email' => 'tanaka-'.uniqid().'@example.com']);
        $this->actingAs($this->user);
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'view_ledgers']));
        $this->role = Role::firstOrCreate(['name' => 'c661_reader']);
        $this->user->assignRole($this->role);
        app(UserService::class)->clearUserPermissionsCache($this->user);

        $this->readableFolder = Folder::factory()->create();
        $this->hiddenFolder = Folder::factory()->create();
        RoleFolderPermission::create(['role_id' => $this->role->id, 'folder_id' => $this->readableFolder->id, 'permission' => FolderPermissionType::READ->value, 'modifier_id' => $this->user->id]);

        $this->quality = $this->makeOtherSpace();
        tenancy()->initialize($this->mine);

        foreach (['agent', 'human'] as $who) {
            RateLimiter::clear("identity-rows:{$who}:{$this->user->id}");
            RateLimiter::clear("outside-space-hits:{$who}:{$this->user->id}");
        }
    }

    /** 列: 0 識別番号（印）、1 題（印）、2 本文（印なし）。 */
    private function columns(bool $markId = true, string $idType = 'text'): array
    {
        return [
            ['id' => 0, 'name' => '番号', 'type' => $idType, 'order' => 1, 'options' => [], 'disclose_identity' => $markId],
            ['id' => 1, 'name' => '題', 'type' => 'text', 'order' => 2, 'options' => [], 'disclose_identity' => $markId],
            ['id' => 2, 'name' => '本文', 'type' => 'text', 'order' => 3, 'options' => []],
        ];
    }

    private function makeOtherSpace(): Tenant
    {
        Tenant::query()->whereKey('quality-space')->first()?->delete();
        $tenant = Tenant::factory()->create(['id' => 'quality-space', 'name' => '品質管理部']);
        tenancy()->initialize($tenant);
        $owner = User::factory()->create(['name' => '品質 太郎', 'email' => 'owner-'.uniqid().'@example.com']);

        $marked = LedgerDefine::factory()->create(['title' => '部品供給契約（秘密の枠）', 'column_define' => $this->columns()]);
        $unmarked = LedgerDefine::factory()->create(['title' => '印の無い枠', 'column_define' => $this->columns(false)]);
        $unmarkable = LedgerDefine::factory()->create(['title' => '長文の枠', 'column_define' => $this->columns(true, 'textarea')]);

        $make = fn (LedgerDefine $d, array $content) => Ledger::factory()->create([
            'ledger_define_id' => $d->id, 'content' => $content, 'creator_id' => $owner->id, 'modifier_id' => $owner->id,
        ]);
        $make($marked, [0 => self::NUMBER, 1 => '東京工場 部品供給契約', 2 => '内部の本文 ZEBRAQ77']);
        $make($marked, [0 => 'SUP-00420', 1 => '部分一致の別番号', 2 => '内部の本文']);
        $make($marked, [0 => 'X-1', 1 => '本文だけに番号がある題', 2 => self::NUMBER.' は本文にだけ書いた']);
        $make($unmarked, [0 => self::NUMBER, 1 => '印が無い定義の題', 2 => 'x']);
        $make($unmarkable, [0 => self::NUMBER, 1 => '付けられない型の題', 2 => 'x']);
        tenancy()->end();

        return $tenant;
    }

    private function service(): OutsideSpaceHitService
    {
        return app(OutsideSpaceHitService::class);
    }

    private function identities(string $term, string $channel = OutsideSpaceHitService::CHANNEL_WEB): array
    {
        $space = collect($this->service()->forUser($this->user, $term, $channel)['spaces'])->firstWhere('tenant_id', 'quality-space');

        return $space['identities'] ?? [];
    }

    #[Test]
    public function an_exact_match_returns_the_identifier_and_title_of_the_marked_columns_only(): void
    {
        $rows = $this->identities(self::NUMBER);

        $this->assertSame([['identifier' => self::NUMBER, 'title' => '東京工場 部品供給契約']], $rows);
    }

    #[Test]
    public function partial_and_keyword_matches_return_no_identity_row_but_keep_the_count(): void
    {
        foreach (['SUP-004', 'SUP', '東京工場', 'ZEBRAQ77', '部品供給契約'] as $term) {
            RateLimiter::clear("outside-space-hits:human:{$this->user->id}");
            $space = collect($this->service()->forUser($this->user, $term)['spaces'])->firstWhere('tenant_id', 'quality-space');
            $this->assertSame([], $space['identities'] ?? [], "「{$term}」は部分一致またはキーワード一致");
        }

        $this->assertGreaterThan(0, collect($this->service()->forUser($this->user, 'SUP-004')['spaces'])->firstWhere('tenant_id', 'quality-space')['count'], '件数は今までどおり');
    }

    #[Test]
    public function a_record_whose_unmarked_body_contains_the_number_is_not_returned(): void
    {
        $rows = $this->identities(self::NUMBER);

        $this->assertNotContains('本文だけに番号がある題', array_column($rows, 'title'));
        $this->assertCount(1, $rows);
    }

    #[Test]
    public function definitions_without_a_mark_or_with_an_unmarkable_type_are_not_used(): void
    {
        $json = json_encode($this->identities(self::NUMBER), JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString('印が無い定義の題', $json);
        $this->assertStringNotContainsString('付けられない型の題', $json);
    }

    #[Test]
    public function case_width_and_surrounding_spaces_are_normalized_but_never_widened_to_a_prefix(): void
    {
        $this->assertSame('東京工場 部品供給契約', $this->identities(' sup-0042 ')[0]['title'] ?? null);
        RateLimiter::clear("outside-space-hits:human:{$this->user->id}");
        $this->assertSame('東京工場 部品供給契約', $this->identities('ＳＵＰ－００４２')[0]['title'] ?? null);
        $this->assertSame('sup-0042', RelatedLedgerService::normalizeIdentifier('  ｓｕｐ-0042 '));
        $this->assertNotSame(RelatedLedgerService::normalizeIdentifier('SUP-0042'), RelatedLedgerService::normalizeIdentifier('SUP-00420'));
    }

    #[Test]
    public function the_presented_form_has_no_link_record_id_or_unmarked_content(): void
    {
        $json = json_encode(OutsideSpaceHitService::present($this->service()->forUser($this->user, self::NUMBER)), JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('東京工場 部品供給契約', $json);
        $this->assertStringNotContainsString('http', $json);
        $this->assertStringNotContainsString('ledger_id', $json);
        $this->assertStringNotContainsString('内部の本文', $json);
        $this->assertStringNotContainsString('ZEBRAQ77', $json);
        $this->assertStringNotContainsString('部品供給契約（秘密の枠）', $json, '台帳定義の名前は構造の層');
    }

    #[Test]
    public function web_rest_and_mcp_return_the_same_identity_rows(): void
    {
        $expected = OutsideSpaceHitService::present($this->service()->forUser($this->user, self::NUMBER))['spaces'];
        $this->assertNotSame([], $expected[0]['identities']);
        RateLimiter::clear("outside-space-hits:human:{$this->user->id}");

        Sanctum::actingAs($this->user, ['mcp:*']);
        $rest = $this->getJson('http://127.0.0.1/api/v1/outside-spaces?q='.self::NUMBER);
        $rest->assertOk();
        $this->assertSame($expected, $rest->json('data'));
        $this->assertFalse($rest->json('meta.identity_limited'));

        tenancy()->initialize($this->mine);
        $response = (new GetOutsideSpaceHitsTool)->handle(new McpRequest(['q' => self::NUMBER]), $this->service());
        $this->assertFalse($response->isError(), (string) $response->content());
        $payload = json_decode((string) $response->content(), true);
        $this->assertSame($expected, $payload['spaces']);
        $this->assertFalse($payload['identity_limited']);
    }

    #[Test]
    public function the_identity_limit_is_separate_from_the_outside_count_limit_and_hides_only_the_rows(): void
    {
        config(['ledgerleap.identity_rows.limit_per_minute_agent' => 1, 'ledgerleap.outside_space_hits.limit_per_minute_agent' => 10]);

        $first = $this->service()->forUser($this->user, self::NUMBER, OutsideSpaceHitService::CHANNEL_MCP);
        $this->assertFalse($first['identity_limited']);
        $this->assertNotSame([], $first['spaces'][0]['identities']);

        $second = $this->service()->forUser($this->user, self::NUMBER, OutsideSpaceHitService::CHANNEL_MCP);
        $this->assertFalse($second['limited'], '件数の上限は別の入れ物');
        $this->assertTrue($second['identity_limited']);
        $this->assertSame([], $second['spaces'][0]['identities']);
        $this->assertGreaterThan(0, $second['spaces'][0]['count'], '件数は返る');

        $human = $this->service()->forUser($this->user, self::NUMBER);
        $this->assertFalse($human['identity_limited'], '人の上限は別に数える');
        $this->assertNotSame([], $human['spaces'][0]['identities']);
    }

    #[Test]
    public function the_search_record_counts_identity_rows_but_keeps_no_value_and_bi_gets_none(): void
    {
        $this->service()->forUser($this->user, self::NUMBER);

        $activity = CustomActivity::query()->withoutGlobalScopes()->where('log_name', 'cross_space_search')->where('tenant_id', 'quality-space')->latest('id')->first();
        $this->assertNotNull($activity);
        $this->assertSame(1, $activity->properties['identity_rows']);
        $this->assertStringNotContainsString('東京工場', json_encode($activity->properties, JSON_UNESCAPED_UNICODE));

        $payload = json_encode(app(ActivityTransferLogBuilder::class)->build($activity), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('東京工場', $payload);
        $this->assertStringNotContainsString('部品供給契約', $payload);
    }

    #[Test]
    public function a_space_the_user_belongs_to_is_never_in_the_outside_rows(): void
    {
        $spaces = collect($this->service()->forUser($this->user, self::NUMBER)['spaces'])->pluck('tenant_id')->all();

        $this->assertNotContains((string) $this->mine->id, $spaces);
    }

    #[Test]
    public function the_lookup_page_shows_the_row_without_a_link_and_shows_nothing_for_a_partial_term(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);

        $html = $this->actingAs($this->user)->get('/ledgers/lookup/'.self::NUMBER)->assertOk()
            ->assertSee('data-ll-ident-row', false)
            ->assertSee('東京工場 部品供給契約')
            ->assertDontSee('本文だけに番号がある題')
            ->assertDontSee('highlight=', false)
            ->getContent();
        preg_match('/data-ll-ident-rows.*?<\/ul>/s', $html, $m);
        $this->assertNotEmpty($m);
        $this->assertStringNotContainsString('<a ', $m[0], '識別の行にリンクは出ない');

        RateLimiter::clear("outside-space-hits:human:{$this->user->id}");
        $this->actingAs($this->user)->get('/ledgers/lookup/SUP-004')->assertOk()->assertDontSee('data-ll-ident-row', false);
    }

    // ---- 自分のスペースの、読めない台帳（関連レコード）----

    private function mineDefines(): array
    {
        // 関連の起点は auto_number の列から識別番号を取る。印は auto_number にも付けられる
        $readable = LedgerDefine::factory()->for($this->readableFolder)->create(['title' => '読める台帳', 'column_define' => $this->columns(true, 'auto_number')]);
        $hidden = LedgerDefine::factory()->for($this->hiddenFolder)->create(['title' => '読めない台帳', 'column_define' => $this->columns(true, 'auto_number')]);
        $make = fn (LedgerDefine $d, array $c) => Ledger::factory()->for($d, 'define')->for($this->user, 'creator')->for($this->user, 'modifier')->create(['content' => $c]);

        return [
            'source' => $make($readable, [0 => self::NUMBER, 1 => '起点', 2 => 'b']),
            'readable' => $make($readable, [0 => self::NUMBER, 1 => '読める同番号', 2 => 'b']),
            'hidden' => $make($hidden, [0 => self::NUMBER, 1 => '読めない同番号', 2 => '秘密の本文']),
            'hiddenBody' => $make($hidden, [0 => 'Y-1', 1 => '本文に番号', 2 => self::NUMBER]),
        ];
    }

    #[Test]
    public function the_readable_ledger_stays_in_the_old_result_and_is_not_repeated_in_the_identity_rows(): void
    {
        $r = $this->mineDefines();
        $service = app(RelatedLedgerService::class);

        $readable = $service->searchByIdentifiers([self::NUMBER => ['source' => 'auto_number', 'column' => '番号']], $this->user, $r['source']->id);
        $this->assertSame([$r['readable']->id], $readable->pluck('ledger.id')->all(), '読める台帳の結果は今のまま');

        $disclosed = $service->discloseIdentities([self::NUMBER => []], $this->user, $r['source']->id, 'web');
        $this->assertSame(['読めない同番号'], $disclosed['rows']->pluck('title')->all());
        $this->assertNotContains($r['readable']->id, $disclosed['rows']->pluck('ledger.id')->all());
        $this->assertNotContains($r['hiddenBody']->id, $disclosed['rows']->pluck('ledger.id')->all(), '印の無い列の本文に当たった記録は返さない');
    }

    #[Test]
    public function another_tenants_marked_definition_is_not_returned_from_the_current_tenant(): void
    {
        $r = $this->mineDefines();

        // quality-space には同じ番号の印つき記録がある。現在のテナントの問い合わせからは返らない
        $rows = app(RelatedLedgerService::class)->discloseIdentities([self::NUMBER => []], $this->user, $r['source']->id, 'web')['rows'];

        $this->assertNotContains('東京工場 部品供給契約', $rows->pluck('title')->all());
        $this->assertSame($this->mine->id, tenant()->id);
    }

    #[Test]
    public function a_user_who_can_read_every_marked_definition_gets_no_identity_rows_and_uses_no_count(): void
    {
        // 印を付けた定義が、どれも読めるフォルダーにある
        $define = LedgerDefine::factory()->for($this->readableFolder)->create(['title' => '全部読める', 'column_define' => $this->columns(true, 'auto_number')]);
        $source = Ledger::factory()->for($define, 'define')->for($this->user, 'creator')->for($this->user, 'modifier')->create(['content' => [0 => self::NUMBER, 1 => '起点', 2 => 'b']]);
        Ledger::factory()->for($define, 'define')->for($this->user, 'creator')->for($this->user, 'modifier')->create(['content' => [0 => self::NUMBER, 1 => '同番号', 2 => 'b']]);
        $r = ['source' => $source];

        // 上限を 0 にしても limited にならない = 回数の入れ物を使っていない
        config(['ledgerleap.identity_rows.limit_per_minute_agent' => 0]);
        $result = app(RelatedLedgerService::class)->discloseIdentities([self::NUMBER => []], $this->user, $r['source']->id, 'mcp');

        $this->assertSame([], $result['rows']->all());
        $this->assertFalse($result['limited']);
    }

    #[Test]
    public function the_related_tab_shows_the_row_without_a_link_and_does_not_change_the_count(): void
    {
        $r = $this->mineDefines();

        $c = Livewire::withoutLazyLoading()->test(RelatedLedgers::class, ['ledgerId' => $r['source']->id]);

        $c->assertSee('data-ll-related-disclosed', false)
            ->assertSee('読めない同番号')
            ->assertDontSee('本文に番号')
            ->assertDontSee('秘密の本文')
            ->assertDontSee(route('ledger.show', ['tenant' => tenant()->id, 'ledgerId' => $r['hidden']->id]), false);
        // 読める関連レコードの件数は読める台帳の 1 件だけ（読めない行を混ぜない）
        $c->assertSee(__('ledger.v2_related.readable_count', ['count' => 1]));
    }

    #[Test]
    public function mcp_related_tool_returns_the_same_rows_without_links_and_has_its_own_limit(): void
    {
        $r = $this->mineDefines();
        $service = app(RelatedLedgerService::class);
        Sanctum::actingAs($this->user, ['mcp:*']);
        config(['ledgerleap.identity_rows.limit_per_minute_agent' => 1]);

        $expected = RelatedLedgerService::presentDisclosed($service->discloseIdentities([self::NUMBER => []], $this->user, $r['source']->id, 'web')['rows']);
        $this->assertNotSame([], $expected);

        $tool = app(GetRelatedLedgersTool::class);
        $first = json_decode((string) $tool->handle(new McpRequest(['ledger_id' => $r['source']->id, 'include_semantic' => false, 'format' => 'raw']))->content(), true);
        $this->assertSame($expected, $first['disclosed_identities']);
        $this->assertStringNotContainsString('http', json_encode($first['disclosed_identities']));
        $this->assertFalse($first['identity_limited']);

        $second = json_decode((string) $tool->handle(new McpRequest(['ledger_id' => $r['source']->id, 'include_semantic' => false, 'format' => 'raw']))->content(), true);
        $this->assertTrue($second['identity_limited']);
        $this->assertSame([], $second['disclosed_identities']);
        $this->assertSame($first['total_count'], $second['total_count'], '読める台帳の結果は上限で変わらない');
    }

    // ---- 数字だけの識別番号（PHP は数字だけの文字列キーを int にする）----

    private function addOtherSpaceLedger(string $number, string $title): void
    {
        tenancy()->initialize($this->quality);
        $define = LedgerDefine::query()->where('title', '部品供給契約（秘密の枠）')->firstOrFail();
        $owner = User::factory()->create(['email' => 'num-'.uniqid().'@example.com']);
        Ledger::factory()->create(['ledger_define_id' => $define->id, 'content' => [0 => $number, 1 => $title, 2 => 'x'], 'creator_id' => $owner->id, 'modifier_id' => $owner->id]);
        tenancy()->initialize($this->mine);
    }

    #[Test]
    public function digits_only_and_leading_zero_numbers_match_on_web_rest_and_mcp(): void
    {
        $this->addOtherSpaceLedger('20260042', '数字だけの番号');
        $this->addOtherSpaceLedger('00420', '先頭が 0 の番号');

        foreach (['20260042' => '数字だけの番号', '00420' => '先頭が 0 の番号'] as $number => $title) {
            $number = (string) $number;
            foreach (['agent', 'human'] as $who) {
                RateLimiter::clear("identity-rows:{$who}:{$this->user->id}");
                RateLimiter::clear("outside-space-hits:{$who}:{$this->user->id}");
            }
            $web = $this->identities($number);
            $this->assertSame([$title], array_column($web, 'title'), "Web: {$number}");
            $this->assertSame($number, (string) $web[0]['identifier']);

            $expected = OutsideSpaceHitService::present($this->service()->forUser($this->user, $number))['spaces'];
            RateLimiter::clear("outside-space-hits:human:{$this->user->id}");
            Sanctum::actingAs($this->user, ['mcp:*']);
            $rest = $this->getJson('http://127.0.0.1/api/v1/outside-spaces?q='.$number);
            $rest->assertOk();
            $this->assertSame($expected, $rest->json('data'), "REST: {$number}");

            tenancy()->initialize($this->mine);
            $response = (new GetOutsideSpaceHitsTool)->handle(new McpRequest(['q' => $number]), $this->service());
            $payload = json_decode((string) $response->content(), true);
            $this->assertSame($expected, $payload['spaces'], "MCP: {$number}");
        }
    }

    #[Test]
    public function digits_only_numbers_match_on_the_related_path_too(): void
    {
        $readable = LedgerDefine::factory()->for($this->readableFolder)->create(['column_define' => $this->columns(true, 'auto_number')]);
        $hidden = LedgerDefine::factory()->for($this->hiddenFolder)->create(['title' => '読めない台帳', 'column_define' => $this->columns(true, 'auto_number')]);
        $make = fn (LedgerDefine $d, array $c) => Ledger::factory()->for($d, 'define')->for($this->user, 'creator')->for($this->user, 'modifier')->create(['content' => $c]);
        $source = $make($readable, [0 => '00420', 1 => '起点', 2 => 'b']);
        $make($hidden, [0 => '00420', 1 => '数字の読めない同番号', 2 => 'x']);

        $rows = app(RelatedLedgerService::class)->discloseIdentities(['00420' => []], $this->user, $source->id, 'web')['rows'];
        $this->assertSame(['数字の読めない同番号'], $rows->pluck('title')->all());

        Sanctum::actingAs($this->user, ['mcp:*']);
        $json = json_decode((string) app(GetRelatedLedgersTool::class)->handle(new McpRequest(['ledger_id' => $source->id, 'include_semantic' => false, 'format' => 'raw']))->content(), true);
        $this->assertSame(['数字の読めない同番号'], array_column($json['disclosed_identities'], 'title'));
    }

    #[Test]
    public function repeated_livewire_round_trips_on_the_related_tab_do_not_use_the_identity_limit(): void
    {
        $r = $this->mineDefines();
        config(['ledgerleap.identity_rows.limit_per_minute_human' => 1]);
        RateLimiter::clear("identity-rows:human:{$this->user->id}");

        $c = Livewire::withoutLazyLoading()->test(RelatedLedgers::class, ['ledgerId' => $r['source']->id]);
        $c->assertSee('読めない同番号');
        for ($i = 0; $i < 3; $i++) {
            $c->call('refreshRows')->assertSee('読めない同番号')->assertDontSee('data-ll-identity-limited', false);
        }
        $this->assertSame(1, RateLimiter::attempts("identity-rows:human:{$this->user->id}"), '開いたときの 1 回だけ');
    }

    // ---- 位置の固定、候補の漏れ、ページ送り（#661 の持ち越し）----

    #[Test]
    public function the_identifier_stays_in_the_first_marked_column_whichever_column_matched(): void
    {
        $this->addOtherSpaceLedger('FIX-001', '位置固定の件名');

        $byNumber = $this->identities('FIX-001');
        RateLimiter::clear("outside-space-hits:human:{$this->user->id}");
        $byTitle = $this->identities('位置固定の件名');

        $this->assertSame([['identifier' => 'FIX-001', 'title' => '位置固定の件名']], $byNumber);
        $this->assertSame($byNumber, $byTitle, '件名で当たっても、識別番号は管理番号の列のまま');
    }

    #[Test]
    public function a_matching_record_is_not_lost_among_many_records_that_only_mention_the_number_in_the_body(): void
    {
        tenancy()->initialize($this->quality);
        $define = LedgerDefine::query()->where('title', '部品供給契約（秘密の枠）')->firstOrFail();
        $owner = User::factory()->create(['email' => 'many-'.uniqid().'@example.com']);
        for ($i = 0; $i < 60; $i++) {
            Ledger::factory()->create(['ledger_define_id' => $define->id, 'content' => [0 => "B-{$i}", 1 => "本文だけ {$i}", 2 => 'BODYNUM-9 を本文に書いた'], 'creator_id' => $owner->id, 'modifier_id' => $owner->id]);
        }
        Ledger::factory()->create(['ledger_define_id' => $define->id, 'content' => [0 => 'BODYNUM-9', 1 => '本当に一致する契約', 2 => 'x'], 'creator_id' => $owner->id, 'modifier_id' => $owner->id]);
        tenancy()->initialize($this->mine);

        $space = collect($this->service()->forUser($this->user, 'BODYNUM-9')['spaces'])->firstWhere('tenant_id', 'quality-space');

        $this->assertSame([['identifier' => 'BODYNUM-9', 'title' => '本当に一致する契約']], $space['identities']);
        $this->assertSame(1, $space['identity_total']);
        $this->assertFalse($space['identity_capped']);
    }

    #[Test]
    public function the_scan_says_n_or_more_instead_of_cutting_silently_when_the_safety_limit_is_reached(): void
    {
        for ($i = 1; $i <= 6; $i++) {
            $this->addOtherSpaceLedger('CAP-1', "上限の題 {$i}");
        }
        config(['ledgerleap.identity_rows.max_matches' => 4]);

        $space = collect($this->service()->forUser($this->user, 'CAP-1')['spaces'])->firstWhere('tenant_id', 'quality-space');

        $this->assertSame(4, $space['identity_total']);
        $this->assertTrue($space['identity_capped']);
    }

    private function addManyOtherSpaceLedgers(string $number, int $count): void
    {
        tenancy()->initialize($this->quality);
        $define = LedgerDefine::query()->where('title', '部品供給契約（秘密の枠）')->firstOrFail();
        $owner = User::factory()->create(['email' => 'pg-'.uniqid().'@example.com']);
        for ($i = 1; $i <= $count; $i++) {
            Ledger::factory()->create(['ledger_define_id' => $define->id, 'content' => [0 => $number, 1 => sprintf('ページ題 %02d', $i), 2 => 'x'], 'creator_id' => $owner->id, 'modifier_id' => $owner->id]);
        }
        tenancy()->initialize($this->mine);
    }

    #[Test]
    public function paging_the_outside_rows_shows_other_rows_and_does_not_use_the_identity_limit_or_search_again(): void
    {
        $this->addManyOtherSpaceLedgers('PAGE-1', 25);
        $key = "identity-rows:human:{$this->user->id}";
        RateLimiter::clear($key);

        $first = collect($this->service()->forUser($this->user, 'PAGE-1')['spaces'])->firstWhere('tenant_id', 'quality-space');
        $this->assertCount(20, $first['identities']);
        $this->assertSame(25, $first['identity_total']);
        $this->assertSame(1, RateLimiter::attempts($key));

        // 2 ページ目は、覚えた結果から切り出す。検索を呼ぶ口を壊しても通る
        $second = collect($this->service()->forUser($this->user, 'PAGE-1', identityPages: ['quality-space' => 2])['spaces'])->firstWhere('tenant_id', 'quality-space');
        $this->assertCount(5, $second['identities']);
        $this->assertSame(25, $second['identity_total']);
        $this->assertSame([], array_intersect(array_column($first['identities'], 'title'), array_column($second['identities'], 'title')));
        $this->assertSame(1, RateLimiter::attempts($key), 'ページ送りでは回数を使わない');

        // REST と MCP は offset と limit で同じ 2 ページ目を取れる
        RateLimiter::clear("outside-space-hits:human:{$this->user->id}");
        Sanctum::actingAs($this->user, ['mcp:*']);
        $rest = $this->getJson('http://127.0.0.1/api/v1/outside-spaces?q=PAGE-1&identity_offset=20&identity_limit=20');
        $rest->assertOk();
        $this->assertSame(25, $rest->json('data.0.identity_total'));
        $this->assertSame(array_column($second['identities'], 'title'), array_column($rest->json('data.0.identities'), 'title'));
        $this->assertSame(1, RateLimiter::attempts($key));

        tenancy()->initialize($this->mine);
        $payload = json_decode((string) (new GetOutsideSpaceHitsTool)->handle(new McpRequest(['q' => 'PAGE-1', 'identity_offset' => 20]), $this->service())->content(), true);
        $this->assertSame(25, $payload['spaces'][0]['identity_total']);
        $this->assertSame(array_column($second['identities'], 'title'), array_column($payload['spaces'][0]['identities'], 'title'));
    }

    #[Test]
    public function the_lookup_page_shows_the_count_and_pages_with_links_that_carry_no_record_id(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $this->addManyOtherSpaceLedgers('PAGE-2', 25);

        $this->actingAs($this->user)->get('/ledgers/lookup/PAGE-2')->assertOk()
            ->assertSee('data-ll-ident-count', false)->assertSee('25件')->assertSee('data-ll-ident-pager', false)
            ->assertSee('ページ題 01')->assertDontSee('ページ題 21');

        RateLimiter::clear("outside-space-hits:human:{$this->user->id}");
        $this->actingAs($this->user)->get('/ledgers/lookup/PAGE-2?ipage[quality-space]=2')->assertOk()
            ->assertSee('ページ題 21')->assertDontSee('ページ題 01');
        $this->assertSame(1, RateLimiter::attempts("identity-rows:human:{$this->user->id}"));
    }

    #[Test]
    public function the_related_tab_pages_the_identity_rows_without_using_the_limit_and_keeps_ids_out_of_html_and_state(): void
    {
        $r = $this->mineDefines();
        $hiddenDefine = $r['hidden']->define;
        for ($i = 1; $i <= 24; $i++) {
            Ledger::factory()->for($hiddenDefine, 'define')->for($this->user, 'creator')->for($this->user, 'modifier')->create(['content' => [0 => self::NUMBER, 1 => sprintf('ページ題 %02d', $i), 2 => 'x']]);
        }
        RateLimiter::clear("identity-rows:human:{$this->user->id}");

        $c = Livewire::withoutLazyLoading()->test(RelatedLedgers::class, ['ledgerId' => $r['source']->id]);
        $c->assertSee('25件')->assertSee('data-ll-ident-pager', false)->assertSet('identityPage', 1);
        $firstHtml = $c->html();
        $c->call('identityNext')->assertSet('identityPage', 2);
        $secondHtml = $c->html();
        $this->assertNotSame($firstHtml, $secondHtml, '2 ページ目は 1 ページ目と違う行');
        $this->assertSame(1, RateLimiter::attempts("identity-rows:human:{$this->user->id}"), '開いたときの 1 回だけ');

        $hiddenIds = Ledger::query()->where('ledger_define_id', $hiddenDefine->id)->pluck('id');
        $this->assertStringNotContainsString('/ledger/'.$r['hidden']->id.'"', $secondHtml);
        $state = json_encode($c->snapshot);
        foreach ($hiddenIds as $id) {
            $this->assertStringNotContainsString('"ledger_id":'.$id, $state);
        }
        $this->assertStringNotContainsString('読めない同番号', json_encode($c->snapshot), '行の中身は状態に持たない');
    }

    #[Test]
    public function the_side_panel_shows_identity_rows_and_uses_the_limit_only_when_a_marked_unreadable_define_exists(): void
    {
        $key = "identity-rows:human:{$this->user->id}";
        $r = $this->mineDefines();
        RateLimiter::clear($key);

        $c = Livewire::withoutLazyLoading()->test(RelatedPanel::class)->call('open', $r['source']->id);
        $c->assertSee('data-ll-related-disclosed', false)->assertSee('読めない同番号')->assertDontSee('秘密の本文');
        $this->assertStringNotContainsString('/ledger/'.$r['hidden']->id.'"', $c->html());
        $this->assertSame(1, RateLimiter::attempts($key));
        $c->call('identityNext')->call('identityPrev');
        $this->assertSame(1, RateLimiter::attempts($key), 'ページ送りでは使わない');

        // 印のある読めない台帳が無い空間では枠を使わない
        $r['hidden']->define->update(['column_define' => $this->columns(false, 'auto_number')]);
        RateLimiter::clear($key);
        $c = Livewire::withoutLazyLoading()->test(RelatedPanel::class)->call('open', $r['source']->id);
        $c->assertDontSee('data-ll-related-disclosed', false);
        $this->assertSame(0, RateLimiter::attempts($key));
    }

    #[Test]
    public function the_mcp_related_tool_returns_the_total_and_the_second_page_by_offset(): void
    {
        $r = $this->mineDefines();
        $hiddenDefine = $r['hidden']->define;
        for ($i = 1; $i <= 24; $i++) {
            Ledger::factory()->for($hiddenDefine, 'define')->for($this->user, 'creator')->for($this->user, 'modifier')->create(['content' => [0 => self::NUMBER, 1 => sprintf('ページ題 %02d', $i), 2 => 'x']]);
        }
        Sanctum::actingAs($this->user, ['mcp:*']);
        config(['ledgerleap.identity_rows.limit_per_minute_agent' => 1]);
        $tool = app(GetRelatedLedgersTool::class);
        $call = fn (array $args) => json_decode((string) $tool->handle(new McpRequest(['ledger_id' => $r['source']->id, 'include_semantic' => false, 'format' => 'raw'] + $args))->content(), true);

        $first = $call([]);
        $this->assertSame(25, $first['identity_total']);
        $this->assertCount(20, $first['disclosed_identities']);
        $second = $call(['identity_offset' => 20]);
        $this->assertFalse($second['identity_limited'], 'ページ送りは回数を使わない');
        $this->assertCount(5, $second['disclosed_identities']);
        $this->assertSame([], array_intersect(array_column($first['disclosed_identities'], 'title'), array_column($second['disclosed_identities'], 'title')));
    }

    // ---- #676 U5: MCP の関連の契約（手がかり、読めない側の行と件数、回数の枠は 1 回）----

    #[Test]
    public function the_mcp_related_contract_never_returns_ids_links_or_content_of_unreadable_ledgers(): void
    {
        $r = $this->mineDefines();
        Sanctum::actingAs($this->user, ['mcp:*']);

        $json = json_decode((string) app(GetRelatedLedgersTool::class)->handle(new McpRequest(['ledger_id' => $r['source']->id, 'include_semantic' => false, 'format' => 'raw']))->content(), true);

        $this->assertContains(['kind' => 'num', 'kind_label' => '番号', 'value' => self::NUMBER, 'column' => '番号', 'source' => 'auto_number'], $json['clues']);
        $this->assertSame([$r['readable']->id], array_column($json['related_ledgers'], 'id'), '読める記録だけ');
        $this->assertContains('num', $json['related_ledgers'][0]['matched_kinds']);
        $this->assertSame(['読めない同番号'], array_column($json['disclosed_identities'], 'title'));

        // 本文にだけ番号がある読めない記録は、台帳ごとの件数にだけ入る
        $counts = collect($json['unreadable_counts'])->keyBy('ledger_type');
        $this->assertGreaterThanOrEqual(1, $counts['読めない台帳']['numbers_and_names_count'] ?? 0);
        $this->assertSame(['ledger_type', 'folder_path', 'numbers_and_names_count', 'words_count', 'owners'], array_keys($counts['読めない台帳']));

        $encoded = json_encode($json, JSON_UNESCAPED_UNICODE);
        foreach (['hidden', 'hiddenBody'] as $key) {
            $this->assertStringNotContainsString('/ledger/'.$r[$key]->id.'"', $encoded, '読めない記録のリンクを返さない');
            $this->assertNotContains($r[$key]->id, array_merge(array_column($json['related_ledgers'], 'id'), array_column($json['weak_related_ledgers'], 'id')));
        }
        $this->assertStringNotContainsString('秘密の本文', $encoded);
        $this->assertStringNotContainsString('本文に番号', $encoded, '印の無い列で当たった記録の題を返さない');
        foreach ($json['unreadable_counts'] as $row) {
            foreach ($row['owners'] as $unit) {
                $this->assertNotSame(1, $unit['unit'], '件数の段は記録ごとの単位 1 を返さない');
            }
        }
    }

    #[Test]
    public function one_mcp_related_call_uses_the_limit_once_and_paging_uses_none(): void
    {
        $r = $this->mineDefines();
        Sanctum::actingAs($this->user, ['mcp:*']);
        config(['ledgerleap.identity_rows.limit_per_minute_agent' => 5]);
        $key = "identity-rows:agent:{$this->user->id}";
        $tool = app(GetRelatedLedgersTool::class);
        $call = fn (array $args) => json_decode((string) $tool->handle(new McpRequest(['ledger_id' => $r['source']->id, 'include_semantic' => false, 'format' => 'raw'] + $args))->content(), true);

        $first = $call([]);
        $this->assertNotSame([], $first['disclosed_identities']);
        $this->assertNotSame([], $first['unreadable_counts']);
        $this->assertSame(1, RateLimiter::attempts($key), '識別の行と件数で 1 回');

        $page = $call(['identity_offset' => 1]);
        $this->assertSame(1, RateLimiter::attempts($key), 'ページ送りは回数を使わない');
        $this->assertSame($first['unreadable_counts'], $page['unreadable_counts'], '件数は覚えた結果を読む');
        $this->assertSame($first['identity_total'], $page['identity_total']);
    }

    #[Test]
    public function the_web_and_mcp_related_paths_return_the_same_identity_rows(): void
    {
        $r = $this->mineDefines();
        $expected = RelatedLedgerService::presentDisclosed(app(RelatedLedgerService::class)->discloseRelatedIdentities($r['source'], $this->user, 'web')['rows']);
        Sanctum::actingAs($this->user, ['mcp:*']);

        $json = json_decode((string) app(GetRelatedLedgersTool::class)->handle(new McpRequest(['ledger_id' => $r['source']->id, 'format' => 'raw']))->content(), true);

        $this->assertSame($expected, $json['disclosed_identities']);
    }

    // ---- レビューの指摘（回数の抜け、古い覚えの結果、期限切れ、所属の確かめ）----

    private function makeSecondSpace(string $id, string $number): void
    {
        Tenant::query()->whereKey($id)->first()?->delete();
        $tenant = Tenant::factory()->create(['id' => $id, 'name' => '第二 '.$id]);
        tenancy()->initialize($tenant);
        $owner = User::factory()->create(['email' => $id.'-'.uniqid().'@example.com']);
        $define = LedgerDefine::factory()->create(['title' => '別の枠 '.$id, 'column_define' => $this->columns()]);
        Ledger::factory()->create(['ledger_define_id' => $define->id, 'content' => [0 => $number, 1 => '第二の題', 2 => 'x'], 'creator_id' => $owner->id, 'modifier_id' => $owner->id]);
        tenancy()->initialize($this->mine);
    }

    #[Test]
    public function an_offset_of_one_or_more_on_two_spaces_still_checks_the_limit_when_nothing_is_remembered(): void
    {
        $this->addOtherSpaceLedger('FRESH-1', '品質の題');
        $this->makeSecondSpace('second-space', 'FRESH-1');
        config(['ledgerleap.identity_rows.limit_per_minute_human' => 1]);
        $key = "identity-rows:human:{$this->user->id}";
        RateLimiter::clear($key);
        RateLimiter::hit($key, 60); // 回数は使い切っている

        $result = $this->service()->forUser($this->user, 'FRESH-1', identityOffset: 1);

        $this->assertTrue($result['identity_limited']);
        $this->assertGreaterThanOrEqual(2, count($result['spaces']));
        foreach ($result['spaces'] as $space) {
            $this->assertSame([], $space['identities'], 'どのスペースも検索し直さず、空');
        }
        $this->assertSame(1, RateLimiter::attempts($key), '回数を足してもいない');
    }

    #[Test]
    public function after_unmarking_a_column_paging_does_not_show_its_values(): void
    {
        $this->addManyOtherSpaceLedgers('PAGE-2', 25);
        $this->service()->forUser($this->user, 'PAGE-2'); // 覚える
        tenancy()->initialize($this->quality);
        $define = LedgerDefine::query()->where('title', '部品供給契約（秘密の枠）')->firstOrFail();
        $columns = $this->columns();
        $columns[1]['disclose_identity'] = false; // 題の印を外す
        $define->update(['column_define' => $columns]);
        tenancy()->initialize($this->mine);

        $second = collect($this->service()->forUser($this->user, 'PAGE-2', identityPages: ['quality-space' => 2])['spaces'])->firstWhere('tenant_id', 'quality-space');

        $this->assertNotEmpty($second['identities'], '識別番号の列は今も印がある');
        foreach ($second['identities'] as $row) {
            $this->assertSame('PAGE-2', $row['identifier']);
            $this->assertStringNotContainsString('ページ題', $row['title'], '印を外した列の値は出さない');
        }

        // 印を全部外せば、覚えた結果があっても何も出さず、回数も使わない
        tenancy()->initialize($this->quality);
        $define->update(['column_define' => $this->columns(false)]);
        tenancy()->initialize($this->mine);
        $none = collect($this->service()->forUser($this->user, 'PAGE-2', identityPages: ['quality-space' => 2])['spaces'])->firstWhere('tenant_id', 'quality-space');
        $this->assertSame([], $none['identities'] ?? []);
    }

    #[Test]
    public function a_render_without_a_remembered_result_does_not_use_the_limit_and_says_it_expired(): void
    {
        $r = $this->mineDefines();
        $key = "identity-rows:human:{$this->user->id}";
        RateLimiter::clear($key);
        $c = Livewire::withoutLazyLoading()->test(RelatedLedgers::class, ['ledgerId' => $r['source']->id]);
        $c->assertSee('読めない同番号');
        $this->assertSame(1, RateLimiter::attempts($key));

        Cache::flush(); // 覚えた結果の期限切れ
        $c->call('refreshRows')->assertDontSee('読めない同番号')->assertSee(__('ledger.identity_rows.expired'))->assertSee('data-ll-identity-expired', false);
        $c->call('refreshRows');
        $this->assertSame(0, RateLimiter::attempts($key), '描画では回数を使わない（Cache::flush で回数の記録も消えているので 0 のまま）');

        // 右パネルも同じ
        RateLimiter::clear($key);
        $p = Livewire::withoutLazyLoading()->test(RelatedPanel::class)->call('open', $r['source']->id);
        $p->assertSee('読めない同番号');
        $this->assertSame(1, RateLimiter::attempts($key));
        Cache::flush();
        $p->call('identityNext')->assertSee(__('ledger.identity_rows.expired'))->assertDontSee('読めない同番号');
        $this->assertSame(0, RateLimiter::attempts($key));
    }

    #[Test]
    public function a_user_outside_the_records_tenant_does_not_get_the_tenant_initialized_for_identity_rows(): void
    {
        $r = $this->mineDefines();
        $outsider = User::factory()->create(['email' => 'outsider-'.uniqid().'@example.com']);
        $ensure = new \ReflectionMethod(RelatedLedgers::class, 'ensureTenancyFor');

        tenancy()->end();
        $this->actingAs($outsider);
        $ensure->invoke(new RelatedLedgers, $r['source']);
        $this->assertFalse(tenancy()->initialized, '所属しないテナントでは決めない');

        $this->actingAs($this->user);
        $ensure->invoke(new RelatedLedgers, $r['source']);
        $this->assertTrue(tenancy()->initialized, '所属するテナントでは決める');
        tenancy()->initialize($this->mine);
    }

    #[Test]
    public function a_huge_page_number_is_clamped_and_the_scan_limit_is_not_reached_by_an_exact_count(): void
    {
        $this->addManyOtherSpaceLedgers('PAGE-3', 3);
        $result = $this->service()->forUser($this->user, 'PAGE-3', identityPages: ['quality-space' => PHP_INT_MAX]);
        $space = collect($result['spaces'])->firstWhere('tenant_id', 'quality-space');
        $this->assertCount(3, $space['identities'], '範囲の外は最後のページへ丸める');

        // 候補がちょうど上限の数なら「以上」にしない
        config(['ledgerleap.identity_rows.max_scan' => 3]);
        Cache::flush();
        RateLimiter::clear("identity-rows:human:{$this->user->id}");
        $space = collect($this->service()->forUser($this->user, 'PAGE-3')['spaces'])->firstWhere('tenant_id', 'quality-space');
        $this->assertFalse($space['identity_capped']);
        $this->assertSame(3, $space['identity_total']);
    }
}
