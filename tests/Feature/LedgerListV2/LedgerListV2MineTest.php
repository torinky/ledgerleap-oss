<?php

namespace Tests\Feature\LedgerListV2;

use App\Enums\FolderPermissionType;
use App\Exports\LedgerExport;
use App\Livewire\Ledger\V2\IndexManager as IndexManagerV2;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\Ledger\ExportCacheService;
use App\Services\LedgerService;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\FakesUnavailableEmbeddingService;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 台帳リスト v2 の「自分の」（#656）。作った人か直近で変えた人が自分のレコードだけに絞る。
 * 一覧、台帳ごとの件数、CSV 出力、保存した検索、MCP の検索が、同じ条件（Ledger::ownedBy）で絞られることを確かめる。
 */
class LedgerListV2MineTest extends TestCase
{
    use FakesUnavailableEmbeddingService;
    use RefreshDatabaseWithTenant;

    private User $me;

    private User $other;

    private Folder $folder;

    private LedgerDefine $define;

    /** @var array<string, Ledger> */
    private array $records = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeUnavailableEmbeddingService();
        $this->setUpRefreshDatabaseWithTenant();
        Livewire::withoutLazyLoading();

        $this->me = User::factory()->create(['email' => 'mine.'.Str::random(8).'@example.com']);
        $this->other = User::factory()->create(['email' => 'other.'.Str::random(8).'@example.com']);
        $root = Folder::factory()->create(['parent_id' => null]);
        $this->folder = Folder::factory()->create(['parent_id' => $root->id]);
        $this->define = LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'column_define' => [
                ['id' => 0, 'name' => 'テキスト', 'type' => 'text', 'order' => 1, 'display_level' => 1],
            ],
        ]);

        $this->actingAs($this->me);
        foreach (['view_ledger_defines', 'ledgerView', 'view_auto_links'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        $this->me->givePermissionTo(['view_ledger_defines', 'ledgerView', 'view_auto_links']);

        // MCP の検索は、読めるフォルダー（ロールのフォルダー権限）の中だけを引く。
        $reader = Role::create(['name' => 'mine-reader', 'guard_name' => 'web']);
        $reader->givePermissionTo(Permission::findOrCreate('view_ledgers', 'web'));
        $this->me->assignRole($reader);
        RoleFolderPermission::create([
            'role_id' => $reader->id,
            'folder_id' => $this->folder->id,
            'permission' => FolderPermissionType::READ,
            'creator_id' => $this->me->id,
            'modifier_id' => $this->me->id,
        ]);

        $this->records = [
            // 自分が作り、あとから別の人が変えた。作った人の側からは外れない。
            'created_then_changed_by_other' => $this->makeRecord($this->me, $this->other),
            // 別の人が作り、直近で自分が変えた。
            'modified_by_me' => $this->makeRecord($this->other, $this->me),
            'both' => $this->makeRecord($this->me, $this->me),
            'not_mine' => $this->makeRecord($this->other, $this->other),
        ];
    }

    protected function getTablesToTruncate(): array
    {
        return ['folders', 'ledgers', 'ledger_defines', 'auto_links', 'personal_access_tokens'];
    }

    private function makeRecord(User $creator, User $modifier): Ledger
    {
        return Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => 'record '.Str::random(6)],
            'tenant_id' => $this->getTenant()->id,
            'creator_id' => $creator->id,
            'modifier_id' => $modifier->id,
        ]);
    }

    private function v2(array $extra = [])
    {
        $params = $extra + ['f' => [$this->folder->id], 'l' => [$this->define->id], 'cf' => $this->folder->id, 'pp' => 100, 'sh' => 'table'];

        return Livewire::withQueryParams($params)->test(IndexManagerV2::class, ['shape' => 'table']);
    }

    /** @return array<int, int> */
    private function listedIds($component): array
    {
        return collect($component->instance()->listPage->records->items())->pluck('id')->sort()->values()->all();
    }

    private function ids(string ...$keys): array
    {
        return collect($keys)->map(fn ($key) => $this->records[$key]->id)->sort()->values()->all();
    }

    #[Test]
    public function the_list_and_the_counts_show_only_records_i_created_or_last_modified(): void
    {
        $this->assertCount(4, $this->listedIds($this->v2()));

        $component = $this->v2(['mine' => '1']);
        $component->assertSet('mine', true);
        $this->assertSame($this->ids('created_then_changed_by_other', 'modified_by_me', 'both'), $this->listedIds($component));
        $this->assertSame(3, $component->instance()->listPage->total);
        $this->assertSame(3, $component->instance()->listPage->defineCounts[$this->define->id]['hits']);
    }

    #[Test]
    public function toggling_recounts_and_the_url_keeps_the_state(): void
    {
        $component = $this->v2();
        $this->assertSame(4, $component->instance()->listPage->total);

        $component->set('mine', true);
        $this->assertSame(3, $component->instance()->listPage->total);

        $component->set('mine', false);
        $this->assertSame(4, $component->instance()->listPage->total);
    }

    #[Test]
    public function it_works_for_a_define_without_an_identifier_column(): void
    {
        // 識別番号の列を持たない台帳（この定義）でも、作った人と変えた人で絞れる。
        $this->assertSame(
            $this->ids('created_then_changed_by_other', 'modified_by_me', 'both'),
            $this->listedIds($this->v2(['mine' => '1'])),
        );
    }

    #[Test]
    public function another_users_view_of_mine_is_their_own_records(): void
    {
        $this->actingAs($this->other);
        $this->other->givePermissionTo(['view_ledger_defines', 'ledgerView', 'view_auto_links']);

        $this->assertSame(
            $this->ids('created_then_changed_by_other', 'modified_by_me', 'not_mine'),
            $this->listedIds($this->v2(['mine' => '1'])),
        );
    }

    #[Test]
    public function the_control_lives_in_the_options_card_and_the_applied_chip_follows_the_state(): void
    {
        // 操作は検索オプションのカードの中。帯に「自分の」のチップも、説明の行も置かない。
        $off = $this->v2()
            ->assertSeeHtml('data-ll-opt-mine')
            ->assertSee(__('ledger.v2_search.mine.hint'))
            ->assertDontSeeHtml('data-ll-chip="mine"')
            ->assertDontSeeHtml('data-ll-mine-hint');
        // オフのときは適用中のチップを隠した状態で描く（オンへ切り替えると、往復を待たずに出す）。
        $this->assertMatchesRegularExpression('/data-ll-mine-applied[^>]*style="display: none"/s', $off->html());

        $on = $this->v2(['mine' => '1']);
        $this->assertDoesNotMatchRegularExpression('/data-ll-mine-applied[^>]*style="display: none"/s', $on->html());
        $on->assertSeeHtml('data-ll-mine-applied');
    }

    #[Test]
    public function the_options_button_counts_mine_as_a_changed_option(): void
    {
        $this->v2()->assertDontSeeHtml('data-ll-options-changed');
        $this->v2(['mine' => '1'])->assertSeeHtml('data-ll-options-changed');
    }

    #[Test]
    public function clearing_all_conditions_resets_mine(): void
    {
        $this->v2(['mine' => '1'])
            ->call('clearAllConditions')
            ->assertSet('mine', false);
    }

    #[Test]
    public function a_saved_search_keeps_and_restores_mine(): void
    {
        $component = $this->v2(['mine' => '1']);
        $conditions = (fn () => $this->currentSearchConditions())->call($component->instance());
        $this->assertTrue($conditions['mine']);
        $this->assertTrue((fn () => $this->hasMeaningfulSearchConditions())->call($component->instance()));
        $conditions = ['f' => [], 'cf' => null, 'l' => []] + $conditions;

        $other = $this->v2();
        $other->call('applySearch', $conditions)->assertSet('mine', true);
        unset($conditions['mine']);
        $other->call('applySearch', $conditions)->assertSet('mine', false);
    }

    #[Test]
    public function the_export_follows_the_list(): void
    {
        $options = $this->v2(['mine' => '1'])->instance()->exportSearchOptions;
        $this->assertSame($this->me->id, $options['owner_id']);
        $this->assertArrayNotHasKey('owner_id', $this->v2()->instance()->exportSearchOptions);

        $columns = collect($this->define->column_define);
        $ids = fn (?int $ownerId) => (new LedgerExport($this->define->id, [], [], $columns, ownerId: $ownerId))
            ->query()->pluck('id')->sort()->values()->all();
        $this->assertCount(4, $ids(null));
        $this->assertSame($this->ids('created_then_changed_by_other', 'modified_by_me', 'both'), $ids($this->me->id));

        $cache = new ExportCacheService;
        $this->assertNotSame(
            $cache->buildFilename($this->define->id, [], [], ['owner_id' => $this->me->id]),
            $cache->buildFilename($this->define->id, [], [], []),
        );
        $this->assertSame(
            $cache->buildFilename($this->define->id, [], [], []),
            $cache->buildFilename($this->define->id, [], [], ['owner_id' => 0]),
        );
    }

    #[Test]
    public function the_mcp_search_takes_mine(): void
    {
        $service = app(LedgerService::class);

        $all = $service->searchLedgersForApi($this->me, ['ledger_define_id' => [$this->define->id]], false);
        $mine = $service->searchLedgersForApi($this->me, ['ledger_define_id' => [$this->define->id], 'mine' => true], false);

        $this->assertSame(4, $all['total']);
        $this->assertSame($this->ids('created_then_changed_by_other', 'modified_by_me', 'both'), collect($mine['ledgers'])->pluck('id')->sort()->values()->all());
        $this->assertSame(3, $mine['total']);
    }

    #[Test]
    public function the_mcp_search_refuses_mine_with_semantic_sorting(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(LedgerService::class)->searchLedgersForApi($this->me, ['q' => '検索', 'order_by' => 'semantic_score', 'mine' => true], false);
    }

    /** @return array<string, array{0: string, 1: string, 2: bool}> 打った語 => [残る検索語, 「自分の」が入るか] */
    public static function mineWords(): array
    {
        return [
            '語だけ' => ['@自分', '', true],
            'ほかの語と' => ['record @自分', 'record', true],
            '全角の空白と記号' => ['＠自分　record', 'record', true],
            '2 つ' => ['@自分 record @自分', 'record', true],
            'つながった語' => ['@自分たち', '@自分たち', false],
            '前につながった語' => ['a@自分', 'a@自分', false],
            '記号なし' => ['自分', '自分', false],
            '引用符の中' => ['#"報告 @自分 用"', '#"報告 @自分 用"', false],
        ];
    }

    #[Test]
    #[DataProvider('mineWords')]
    public function the_word_at_mine_becomes_the_switch(string $typed, string $rest, bool $mine): void
    {
        $component = $this->v2()->call('executeSearch', $typed)
            ->assertSet('search', $rest)
            ->assertSet('mine', $mine);

        $mine
            ? $component->assertSeeHtml('data-ll-mine-word')->assertSee(__('ledger.v2_search.mine.from_word'))
            : $component->assertDontSeeHtml('data-ll-mine-word');
        if ($rest === '') {
            $this->assertSame($this->ids('created_then_changed_by_other', 'modified_by_me', 'both'), $this->listedIds($component));
        }
    }

    #[Test]
    public function the_notice_goes_away_when_the_switch_or_the_words_change(): void
    {
        $this->v2()->call('executeSearch', 'record @自分')->assertSeeHtml('data-ll-mine-word')
            ->set('mine', false)->assertDontSeeHtml('data-ll-mine-word');
        $this->v2()->call('executeSearch', 'record @自分')
            ->call('executeSearch', 'other')->assertSet('mine', true)->assertDontSeeHtml('data-ll-mine-word');
    }

    #[Test]
    public function the_word_at_mine_works_from_the_url_and_from_a_saved_search(): void
    {
        // 台帳を選ばずに URL で開いても、?mine=1 と同じレコードが出る。
        $open = fn (array $query) => Livewire::withQueryParams($query + ['pp' => 100, 'sh' => 'table'])->test(IndexManagerV2::class);
        $fromUrl = $open(['q' => '@自分'])->assertSet('search', '')->assertSet('mine', true)->assertSeeHtml('data-ll-mine-word');
        $this->assertSame($this->listedIds($open(['mine' => '1'])), $this->listedIds($fromUrl));
        $this->assertCount(3, $this->listedIds($fromUrl));

        // 「自分の」を持たない古い保存でも、語があれば切り替わる。
        $conditions = (fn () => $this->currentSearchConditions())->call($this->v2()->instance());
        $this->v2()->call('applySearch', ['q' => '@自分', 'mine' => false, 'f' => [], 'cf' => null, 'l' => [$this->define->id]] + $conditions)
            ->assertSet('search', '')->assertSet('mine', true);
    }

    #[Test]
    public function the_conditions_can_be_saved_with_only_mine(): void
    {
        $button = fn ($component) => preg_match('/openSaveSearchModal[^>]*?\bdisabled\b/s', $component->html());
        $this->assertSame(1, $button($this->v2()));
        $this->assertSame(0, $button($this->v2(['mine' => '1'])));
    }
}
