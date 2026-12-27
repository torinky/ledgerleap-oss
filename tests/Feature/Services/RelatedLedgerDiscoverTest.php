<?php

namespace Tests\Feature\Services;

use App\Enums\FolderPermissionType;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\RoleFolderPermission;
use App\Models\Tag;
use App\Models\User;
use App\Services\Ledger\RelatedLedgerService;
use App\Services\RagSearchService;
use App\Services\UserService;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tests\Traits\DatabaseMigrationsOnce;

/**
 * #676 U1: RelatedLedgerService::discover() の試験。
 * Mroonga の MATCH を使うので DatabaseMigrationsOnce を使う。意味検索は rag.enabled を偽にして外す。
 */
#[Group('database-migrations')]
class RelatedLedgerDiscoverTest extends TestCase
{
    use DatabaseMigrationsOnce;

    protected bool $fakeQueue = true;

    private User $user;

    private Folder $folder;

    private LedgerDefine $define;

    protected function getTablesToTruncateForMigrationsOnce(): array
    {
        return ['ledgers', 'ledger_chunks', 'attached_files', 'activity_log', 'taggables', 'tags', 'role_folder_permissions', 'folders', 'ledger_defines', 'ledger_identity_values', 'ledger_identity_terms'];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDatabaseMigrationsOnce();
        config(['rag.enabled' => false]);

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'view_ledgers']));
        $role = Role::firstOrCreate(['name' => 'u1_reader']);
        $this->user->assignRole($role);
        app(UserService::class)->clearUserPermissionsCache($this->user);

        $this->folder = Folder::factory()->create(['creator_id' => $this->user->id, 'modifier_id' => $this->user->id]);
        RoleFolderPermission::create(['role_id' => $role->id, 'folder_id' => $this->folder->id, 'permission' => FolderPermissionType::READ->value, 'modifier_id' => $this->user->id]);
        $this->define = $this->makeDefine($this->folder);
    }

    protected function tearDown(): void
    {
        $this->tearDownDatabaseMigrationsOnce();
        parent::tearDown();
    }

    /** 列: 0 管理番号、1 題（表示レベル 1）、2 取引先、3 本文。 */
    private function makeDefine(Folder $folder): LedgerDefine
    {
        return LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'column_define' => [
                ['id' => 0, 'name' => '管理番号', 'type' => 'auto_number', 'order' => 1, 'options' => ['prefix' => 'EQ-', 'digits' => 3, 'revision' => ''], 'display_level' => 1],
                ['id' => 1, 'name' => '題', 'type' => 'text', 'order' => 2, 'options' => [], 'display_level' => 1],
                ['id' => 2, 'name' => '取引先', 'type' => 'text', 'order' => 3, 'options' => [], 'display_level' => 2],
                ['id' => 3, 'name' => '本文', 'type' => 'textarea', 'order' => 4, 'options' => [], 'display_level' => 3],
            ],
        ]);
    }

    private function ledger(array $content, ?LedgerDefine $define = null, ?string $updatedAt = null): Ledger
    {
        // 先頭の列が無い配列は、保存のときに添字が振り直されるため、空の値で埋める
        $content += [0 => ''];
        ksort($content);
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => ($define ?? $this->define)->id,
            'content' => $content,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);
        if ($updatedAt) {
            \DB::table('ledgers')->where('id', $ledger->id)->update(['updated_at' => $updatedAt]);
            $ledger->refresh();
        }

        return $ledger;
    }

    /** よく出る語を外す段（読める記録の 2 割超）に掛からないよう、無関係な記録で母数を増やす。 */
    private function fillers(int $count = 30): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->ledger([1 => '無関係な記録'.$i, 2 => '別会社'.$i, 3 => '総務の連絡事項'.$i]);
        }
    }

    private function ids(array $rows): array
    {
        return array_map(fn (array $r) => $r['ledger']->id, $rows);
    }

    private function discover(Ledger $source): array
    {
        return app(RelatedLedgerService::class)->discover($source, $this->user);
    }

    #[Test]
    public function a_record_without_a_number_is_found_by_the_name_and_the_hit_has_the_column(): void
    {
        $this->fillers();
        $source = $this->ledger([1 => '定期点検の依頼', 2 => '山田製作所', 3 => 'x']);
        $other = $this->ledger([1 => '納品の連絡', 2 => '山田製作所', 3 => 'y']);

        $result = $this->discover($source);

        $this->assertContains($other->id, $this->ids($result['items']));
        $row = collect($result['items'])->first(fn ($r) => $r['ledger']->id === $other->id);
        $hit = collect($row['hits'])->firstWhere('kind', 'name');
        $this->assertSame('山田製作所', $hit['value']);
        $this->assertSame('取引先', $hit['column']);
        $this->assertNotContains($source->id, $this->ids($result['items']));
    }

    #[Test]
    public function two_matching_words_go_to_items_and_one_matching_word_goes_to_weak(): void
    {
        $this->fillers();
        $source = $this->ledger([1 => '別件', 2 => '会社甲', 3 => '軸受と潤滑油の交換']);
        $two = $this->ledger([1 => '二語の記録', 2 => '会社乙', 3 => '軸受と潤滑油を確認']);
        $one = $this->ledger([1 => '一語の記録', 2 => '会社丙', 3 => '軸受だけ']);

        $result = $this->discover($source);

        $this->assertContains($two->id, $this->ids($result['items']));
        $this->assertNotContains($two->id, $this->ids($result['weak']));
        $this->assertContains($one->id, $this->ids($result['weak']));
        $this->assertNotContains($one->id, $this->ids($result['items']));
        $this->assertSame(['items' => count($result['items']), 'weak' => count($result['weak'])], $result['counts']);
    }

    #[Test]
    public function stop_words_and_one_character_words_are_not_clues(): void
    {
        $this->fillers();
        $source = $this->ledger([1 => '別件', 2 => '会社甲', 3 => '確認と対応を実施。油の点検']);

        $values = array_column(array_filter($this->discover($source)['clues'], fn ($c) => $c['kind'] === 'word'), 'value');

        foreach (['確認', '対応', '実施', '油'] as $banned) {
            $this->assertNotContains($banned, $values);
        }
        $this->assertContains('点検', $values);
    }

    #[Test]
    public function a_record_matched_by_number_and_words_ranks_above_one_matched_by_words_only(): void
    {
        $this->fillers();
        $source = $this->ledger([0 => 'EQ-501', 1 => '別件', 2 => '会社甲', 3 => '軸受と潤滑油の交換']);
        $both = $this->ledger([0 => 'EQ-501', 1 => '番号と語', 2 => '会社乙', 3 => '軸受と潤滑油'], null, '2026-01-01 00:00:00');
        $wordsOnly = $this->ledger([1 => '語だけ', 2 => '会社丙', 3 => '軸受と潤滑油'], null, '2026-06-01 00:00:00');

        $items = $this->discover($source)['items'];
        $ids = $this->ids($items);

        $this->assertLessThan(array_search($wordsOnly->id, $ids, true), array_search($both->id, $ids, true));
        $this->assertGreaterThan($items[1]['rrf'], $items[0]['rrf']);
    }

    #[Test]
    public function records_in_an_unreadable_folder_are_in_no_group(): void
    {
        $this->fillers();
        $hiddenFolder = Folder::factory()->create(['creator_id' => $this->user->id, 'modifier_id' => $this->user->id]);
        $hiddenDefine = $this->makeDefine($hiddenFolder);
        $source = $this->ledger([1 => '別件', 2 => '山田製作所', 3 => '軸受と潤滑油の交換']);
        $hidden = $this->ledger([1 => '隠れた記録', 2 => '山田製作所', 3 => '軸受と潤滑油の交換'], $hiddenDefine);

        $result = $this->discover($source);

        $this->assertNotContains($hidden->id, $this->ids($result['items']));
        $this->assertNotContains($hidden->id, $this->ids($result['weak']));
    }

    #[Test]
    public function names_and_words_stop_at_their_limits(): void
    {
        $columns = [['id' => 0, 'name' => '番号', 'type' => 'auto_number', 'order' => 1, 'options' => ['prefix' => 'ZZ-', 'digits' => 3, 'revision' => ''], 'display_level' => 3]];
        for ($i = 1; $i <= 14; $i++) {
            $columns[] = ['id' => $i, 'name' => '名前'.$i, 'type' => 'text', 'order' => $i + 1, 'options' => [], 'display_level' => 3];
        }
        $define = LedgerDefine::factory()->create(['folder_id' => $this->folder->id, 'creator_id' => $this->user->id, 'modifier_id' => $this->user->id, 'column_define' => $columns]);
        foreach (range(1, 15) as $i) {
            Tag::create(['folder_id' => $this->folder->id, 'ledger_define_id' => $define->id, 'creator_id' => $this->user->id, 'modifier_id' => $this->user->id, 'name' => 'タグ種'.$i]);
        }
        $content = [];
        for ($i = 1; $i <= 14; $i++) {
            $content[$i] = '取引先名'.$i;
        }
        $source = $this->ledger($content, $define);

        $clues = $this->discover($source)['clues'];
        $kinds = array_count_values(array_column($clues, 'kind'));

        $this->assertSame(10, $kinds['name']);
        $this->assertSame(10, $kinds['word']);
    }

    #[Test]
    public function search_by_identifiers_does_not_fail_when_one_clue_hits_more_than_the_candidate_limit(): void
    {
        config(['ledgerleap.related_discovery.candidate_limit' => 3]);
        $source = $this->ledger([0 => 'EQ-777', 1 => '元']);
        foreach (range(1, 8) as $i) {
            $this->ledger([0 => 'EQ-777', 1 => '同番号'.$i]);
        }

        $rows = app(RelatedLedgerService::class)->searchByIdentifiers(['EQ-777' => ['source' => 'auto_number', 'column' => '管理番号']], $this->user, $source->id);

        $this->assertCount(3, $rows);
    }

    #[Test]
    public function a_record_is_found_only_by_the_reverse_lookup_when_the_order_number_of_its_marked_column_is_written_in_the_body(): void
    {
        $columns = [
            ['id' => 0, 'name' => '管理番号', 'type' => 'auto_number', 'order' => 1, 'options' => ['prefix' => 'EQ-', 'digits' => 3, 'revision' => ''], 'display_level' => 1],
            ['id' => 1, 'name' => '題', 'type' => 'text', 'order' => 2, 'options' => [], 'display_level' => 1],
            ['id' => 2, 'name' => '取引先', 'type' => 'text', 'order' => 3, 'options' => [], 'display_level' => 2],
            ['id' => 3, 'name' => '本文', 'type' => 'textarea', 'order' => 4, 'options' => [], 'display_level' => 3],
            ['id' => 4, 'name' => '注文番号', 'type' => 'text', 'order' => 5, 'options' => [], 'display_level' => 2, 'disclose_identity' => true],
        ];
        $partnerDefine = LedgerDefine::factory()->create(['folder_id' => $this->folder->id, 'creator_id' => $this->user->id, 'modifier_id' => $this->user->id, 'column_define' => $columns]);
        $this->fillers();
        $partner = $this->ledger([1 => '発注', 2 => '', 3 => '', 4 => 'PO-778899'], $partnerDefine);
        $source = $this->ledger([1 => '督促の連絡', 2 => '', 3 => '発注番号 po-778899 の納期を確認']);

        $result = $this->discover($source);

        $this->assertContains($partner->id, $this->ids($result['items']));
        $row = collect($result['items'])->first(fn ($r) => $r['ledger']->id === $partner->id);
        $hit = collect($row['hits'])->firstWhere('kind', 'name');
        // 札には、当たった記録に書かれたままの値を出す（控えの揃えた形の po-778899 ではない。#676 の場面 B）
        $this->assertSame('PO-778899', $hit['value']);
        $this->assertSame('注文番号', $hit['column']);
    }

    /** 意味の近さの検索をモックし、渡された問い合わせの文を $captured に取る。 */
    private function mockRag(array $rows, ?array &$captured = null): void
    {
        config(['rag.enabled' => true]);
        $this->mock(RagSearchService::class, function ($mock) use ($rows, &$captured) {
            $mock->shouldReceive('searchLedgers')->andReturnUsing(function (...$args) use ($rows, &$captured) {
                $captured = $args;

                return $rows;
            });
        });
    }

    private function semDefine(): LedgerDefine
    {
        return LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'column_define' => [
                ['id' => 0, 'name' => '管理番号', 'type' => 'auto_number', 'order' => 1, 'options' => ['prefix' => 'EQ-', 'digits' => 3, 'revision' => ''], 'display_level' => 1],
                ['id' => 1, 'name' => '日付', 'type' => 'YMD', 'order' => 2, 'options' => [], 'display_level' => 1],
                ['id' => 2, 'name' => '日時', 'type' => 'YMDHM', 'order' => 3, 'options' => [], 'display_level' => 1],
                ['id' => 3, 'name' => '本文', 'type' => 'textarea', 'order' => 4, 'options' => [], 'display_level' => 3],
            ],
        ]);
    }

    #[Test]
    public function the_semantic_query_leaves_out_date_columns_and_dates_written_in_the_body(): void
    {
        $source = $this->ledger([1 => '2026-12-09', 2 => '2026-12-09 10:30', 3 => '2026-12-10 と 2026/12/11 に異音がした'], $this->semDefine());

        $query = app(RelatedLedgerService::class)->buildSemanticQuery($source);

        $this->assertSame('と に異音がした', $query);
    }

    #[Test]
    public function the_semantic_query_keeps_numbers_that_only_look_like_dates(): void
    {
        // 年月で始まる採番と電話番号は日付ではないので残す（審査の指摘、#676）
        $source = $this->ledger([1 => '2026-12-09', 2 => '', 3 => 'SUP-2026-01-0042 の件で 0120-12-3456 に電話した'], $this->semDefine());

        $query = app(RelatedLedgerService::class)->buildSemanticQuery($source);

        $this->assertSame('SUP-2026-01-0042 の件で 0120-12-3456 に電話した', $query);
    }

    #[Test]
    public function the_semantic_query_is_empty_when_only_dates_remain_and_rag_is_not_called(): void
    {
        $source = $this->ledger([1 => '2026-12-09', 3 => '2026-12-10'], $this->semDefine());
        config(['rag.enabled' => true]);
        $this->mock(RagSearchService::class)->shouldNotReceive('searchLedgers');

        $this->assertSame('', app(RelatedLedgerService::class)->buildSemanticQuery($source));
        $this->assertSame([], $this->discover($source)['items']);
    }

    #[Test]
    public function semantic_candidates_below_the_minimum_score_are_dropped_and_the_boundary_stays(): void
    {
        $source = $this->ledger([1 => '安全大会の打合せ']);
        $keep = $this->ledger([1 => '境界']);
        $edge = $this->ledger([1 => '下']);
        $high = $this->ledger([1 => '上']);
        $this->mockRag([
            ['ledger_id' => $high->id, 'max_score' => 0.88],
            ['ledger_id' => $keep->id, 'max_score' => 0.815],
            ['ledger_id' => $edge->id, 'max_score' => 0.8149],
        ]);

        $result = $this->discover($source);
        $all = array_merge($result['items'], $result['weak'] ?? []);
        $found = $this->ids($all);

        $this->assertContains($high->id, $found);
        $this->assertContains($keep->id, $found);
        $this->assertNotContains($edge->id, $found);
    }

    #[Test]
    public function the_minimum_score_setting_changes_what_is_kept(): void
    {
        $source = $this->ledger([1 => '安全大会の打合せ']);
        $other = $this->ledger([1 => '別の記録']);
        $rows = [['ledger_id' => $other->id, 'max_score' => 0.80]];

        $this->mockRag($rows);
        $this->assertNotContains($other->id, $this->ids(array_merge($this->discover($source)['items'], $this->discover($source)['weak'] ?? [])));

        config(['rag.model.available_models.ruri-v3-310m.related_min_score' => 0.79]);
        $this->assertContains($other->id, $this->ids(array_merge($this->discover($source)['items'], $this->discover($source)['weak'] ?? [])));
    }

    #[Test]
    public function the_override_wins_over_the_model_value(): void
    {
        $source = $this->ledger([1 => '安全大会の打合せ']);
        $other = $this->ledger([1 => '別の記録']);
        $this->mockRag([['ledger_id' => $other->id, 'max_score' => 0.80]]);

        config(['rag.related_min_score_override' => 0.79]);
        $this->assertContains($other->id, $this->ids(array_merge($this->discover($source)['items'], $this->discover($source)['weak'] ?? [])));
    }

    #[Test]
    public function a_model_without_a_measured_value_uses_no_semantic_candidates_and_logs_a_warning_once(): void
    {
        $source = $this->ledger([1 => '安全大会の打合せ']);
        $other = $this->ledger([1 => '別の記録']);
        config(['rag.model.available_models.ruri-v3-310m.related_min_score' => null]);
        config(['rag.enabled' => true]);
        $this->mock(RagSearchService::class)->shouldNotReceive('searchLedgers');

        Log::spy();

        $first = $this->discover($source);
        $this->discover($source);

        $this->assertNotContains($other->id, $this->ids(array_merge($first['items'], $first['weak'] ?? [])));
        Log::shouldHaveReceived('warning')->once();
    }
}
