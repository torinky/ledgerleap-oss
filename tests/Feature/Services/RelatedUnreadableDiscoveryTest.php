<?php

namespace Tests\Feature\Services;

use App\Enums\FolderPermissionType;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Ledger\RelatedLedgerService;
use App\Services\UserService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tests\Traits\DatabaseMigrationsOnce;

/**
 * #676 U3: 並びの切り替え、候補の Groonga 化、同じスペースの識別の行の拡張、読めない台帳ごとの件数。
 * Mroonga を使うので DatabaseMigrationsOnce を使う。意味検索は rag.enabled を偽にして外す。
 */
#[Group('database-migrations')]
class RelatedUnreadableDiscoveryTest extends TestCase
{
    use DatabaseMigrationsOnce;

    protected bool $fakeQueue = true;

    private User $user;

    private Folder $readableFolder;

    private Folder $hiddenFolder;

    private LedgerDefine $define;

    private LedgerDefine $hiddenDefine;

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
        $role = Role::firstOrCreate(['name' => 'u3_reader']);
        $this->user->assignRole($role);
        app(UserService::class)->clearUserPermissionsCache($this->user);
        RateLimiter::clear('identity-rows:human:'.$this->user->id);

        $this->readableFolder = Folder::factory()->create(['creator_id' => $this->user->id, 'modifier_id' => $this->user->id]);
        RoleFolderPermission::create(['role_id' => $role->id, 'folder_id' => $this->readableFolder->id, 'permission' => FolderPermissionType::READ->value, 'modifier_id' => $this->user->id]);
        $this->hiddenFolder = Folder::factory()->create(['creator_id' => $this->user->id, 'modifier_id' => $this->user->id]);

        $this->define = $this->makeDefine($this->readableFolder, false);
        $this->hiddenDefine = $this->makeDefine($this->hiddenFolder, true);
    }

    protected function tearDown(): void
    {
        $this->tearDownDatabaseMigrationsOnce();
        parent::tearDown();
    }

    /** 列: 0 管理番号（自動採番、印なし）、1 題、2 取引先（印は引数）、3 本文、4 備考（印なし）。 */
    private function makeDefine(Folder $folder, bool $markPartner): LedgerDefine
    {
        return LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'column_define' => [
                ['id' => 0, 'name' => '管理番号', 'type' => 'auto_number', 'order' => 1, 'options' => ['prefix' => 'EQ-', 'digits' => 3, 'revision' => ''], 'display_level' => 1],
                ['id' => 1, 'name' => '題', 'type' => 'text', 'order' => 2, 'options' => [], 'display_level' => 1],
                ['id' => 2, 'name' => '取引先', 'type' => 'text', 'order' => 3, 'options' => [], 'display_level' => 2, 'disclose_identity' => $markPartner],
                ['id' => 3, 'name' => '本文', 'type' => 'textarea', 'order' => 4, 'options' => [], 'display_level' => 3],
                ['id' => 4, 'name' => '備考', 'type' => 'text', 'order' => 5, 'options' => [], 'display_level' => 3],
            ],
        ]);
    }

    private function ledger(array $content, ?LedgerDefine $define = null, ?string $updatedAt = null): Ledger
    {
        $content += [0 => '', 1 => '', 2 => '', 3 => '', 4 => ''];
        ksort($content);
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => ($define ?? $this->define)->id,
            'content' => $content,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);
        if ($updatedAt) {
            DB::table('ledgers')->where('id', $ledger->id)->update(['updated_at' => $updatedAt]);
            $ledger->refresh();
        }

        return $ledger;
    }

    private function service(): RelatedLedgerService
    {
        return app(RelatedLedgerService::class);
    }

    private function ids(array $rows): array
    {
        return array_map(fn (array $r) => $r['ledger']->id, $rows);
    }

    #[Test]
    public function relevance_puts_the_stronger_match_first_and_recent_puts_the_newer_first(): void
    {
        $source = $this->ledger([1 => '起点', 2 => '会社甲', 3 => '軸受と潤滑油と圧力計の交換']);
        $strong = $this->ledger([1 => '強い一致', 2 => '会社乙', 3 => '軸受と潤滑油と圧力計の交換、軸受と潤滑油と圧力計'], null, '2026-01-01 00:00:00');
        $recent = $this->ledger([1 => '新しい一致', 2 => '会社丙', 3 => '軸受と潤滑油'], null, '2026-06-01 00:00:00');

        $relevance = $this->service()->discover($source, $this->user, true, true, false);
        $byRecent = $this->service()->discover($source, $this->user, true, true, false, RelatedLedgerService::ORDER_RECENT);

        $this->assertSame('relevance', $relevance['order']);
        $this->assertSame('recent', $byRecent['order']);
        $this->assertSame([$strong->id, $recent->id], $this->ids($relevance['items']));
        $this->assertSame([$recent->id, $strong->id], $this->ids($byRecent['items']));
        $this->assertSame('relevance', $this->service()->discover($source, $this->user, true, true, false, 'unknown')['order']);
    }

    #[Test]
    public function candidates_exclude_other_tenants_unreadable_defines_and_the_open_record(): void
    {
        $source = $this->ledger([1 => '起点', 2 => '山田製作所', 3 => 'x']);
        $mine = $this->ledger([1 => '読める記録', 2 => '山田製作所', 3 => 'y']);
        $hidden = $this->ledger([1 => '読めない記録', 2 => '山田製作所', 3 => 'z'], $this->hiddenDefine);

        $otherId = null;
        $other = Tenant::factory()->create(['id' => 'u3-other-tenant', 'name' => '別のスペース']);
        $other->run(function () use (&$otherId) {
            $folder = Folder::factory()->create(['creator_id' => $this->user->id, 'modifier_id' => $this->user->id]);
            $define = $this->makeDefine($folder, false);
            $otherId = $this->ledger([1 => '別テナントの記録', 2 => '山田製作所', 3 => 'w'], $define)->id;
        });

        $ids = $this->ids($this->service()->discover($source, $this->user, true, false, false)['items']);

        $this->assertSame([$mine->id], $ids);
        $this->assertNotContains($source->id, $ids);
        $this->assertNotContains($hidden->id, $ids);
        $this->assertNotContains($otherId, $ids);
    }

    #[Test]
    public function a_marked_column_with_the_same_name_gives_an_identity_row_but_an_unmarked_column_does_not(): void
    {
        $source = $this->ledger([1 => '起点', 2 => '山田製作所', 3 => 'x']);
        $marked = $this->ledger([0 => 'EQ-900', 1 => '取引の記録', 2 => '山田製作所', 3 => 'y'], $this->hiddenDefine);
        $unmarkedOnly = $this->ledger([1 => '備考だけ', 2 => '別会社', 4 => '山田製作所'], $this->hiddenDefine);

        $result = $this->service()->discloseRelatedIdentities($source, $this->user, 'web');

        $this->assertFalse($result['limited']);
        $this->assertSame([$marked->id], $result['rows']->pluck('ledger.id')->all());
        $this->assertSame('山田製作所', $result['rows'][0]['identifier']);
        $this->assertSame(1, $result['total']);
        $this->assertNotContains($unmarkedOnly->id, $result['rows']->pluck('ledger.id')->all());
    }

    #[Test]
    public function a_marked_value_written_in_the_body_gives_an_identity_row_by_reverse_lookup(): void
    {
        $partner = $this->ledger([1 => '基本契約', 2 => '東京ポンプ工業'], $this->hiddenDefine);
        $source = $this->ledger([1 => '連絡', 2 => '', 3 => '先日、東京ポンプ工業の山田さんから納期の連絡があった。']);

        $result = $this->service()->discloseRelatedIdentities($source, $this->user, 'web');

        $this->assertSame([$partner->id], $result['rows']->pluck('ledger.id')->all());
    }

    #[Test]
    public function an_auto_number_column_without_a_mark_gives_no_identity_row(): void
    {
        $source = $this->ledger([0 => 'EQ-777', 1 => '起点', 2 => '会社甲', 3 => 'x']);
        $this->ledger([0 => 'EQ-777', 1 => '番号だけ同じ', 2 => '会社乙', 3 => 'y'], $this->hiddenDefine);

        $result = $this->service()->discloseRelatedIdentities($source, $this->user, 'web');

        $this->assertCount(0, $result['rows']);
        $this->assertSame(0, $result['total']);
    }

    #[Test]
    public function counts_use_two_word_pairs_and_names_in_unmarked_columns_and_skip_other_tenants(): void
    {
        $source = $this->ledger([1 => '起点', 2 => '山田製作所', 3 => '軸受と潤滑油の交換']);
        $this->ledger([1 => '二語', 2 => '別会社甲', 3 => '軸受と潤滑油を確認'], $this->hiddenDefine);
        $this->ledger([1 => '一語', 2 => '別会社乙', 3 => '軸受だけ'], $this->hiddenDefine);
        $this->ledger([1 => '備考に社名', 2 => '別会社丙', 3 => 'z', 4 => '山田製作所'], $this->hiddenDefine);

        $other = Tenant::factory()->create(['id' => 'u3-other-count', 'name' => '別のスペース']);
        $other->run(function () {
            $folder = Folder::factory()->create(['creator_id' => $this->user->id, 'modifier_id' => $this->user->id]);
            $define = $this->makeDefine($folder, true);
            $this->ledger([1 => '別テナント', 2 => '山田製作所', 3 => '軸受と潤滑油'], $define);
        });

        $result = $this->service()->countUnreadableByDefine($source, $this->user, 'web');

        $this->assertFalse($result['limited']);
        $this->assertCount(1, $result['defines']);
        $row = $result['defines'][0];
        $this->assertSame($this->hiddenDefine->id, $row['define']->id);
        $this->assertSame(1, $row['numbers_and_names']);
        $this->assertSame(1, $row['words']);
        $this->assertContains('軸受', $result['words_used']);
    }

    #[Test]
    public function the_count_is_skipped_and_limited_when_the_rate_limit_is_exceeded(): void
    {
        config(['ledgerleap.identity_rows.limit_per_minute_human' => 1]);
        $source = $this->ledger([1 => '起点', 2 => '山田製作所', 3 => 'x']);
        $this->ledger([1 => '読めない', 2 => '山田製作所', 3 => 'y'], $this->hiddenDefine);
        // 枠を使い切った状態。1 回目は拒まれ、拒まれたことを入れ物へ残す
        RateLimiter::hit('identity-rows:human:'.$this->user->id, 60);
        $quota = new \ArrayObject(['paid' => false, 'denied' => false]);

        $first = $this->service()->countUnreadableByDefine($source, $this->user, 'web', $quota);
        $second = $this->service()->countUnreadableByDefine($source, $this->user, 'web', $quota);

        $this->assertTrue($first['limited']);
        $this->assertTrue($quota['denied']);
        $this->assertTrue($second['limited']);
        $this->assertSame([], $second['defines']);
    }

    #[Test]
    public function the_count_is_remembered_and_a_paid_quota_is_not_charged_again(): void
    {
        config(['ledgerleap.identity_rows.limit_per_minute_human' => 1]);
        Cache::flush();
        $source = $this->ledger([1 => '起点', 2 => '山田製作所', 3 => 'x']);
        $this->ledger([1 => '読めない', 2 => '山田製作所', 3 => 'y'], $this->hiddenDefine);

        $first = $this->service()->countUnreadableByDefine($source, $this->user, 'web');
        $second = $this->service()->countUnreadableByDefine($source, $this->user, 'web');
        $only = $this->service()->countUnreadableByDefine($source, $this->user, 'web', null, true);

        $this->assertFalse($first['limited']);
        $this->assertCount(1, $first['defines']);
        $this->assertSame($this->ids2($first), $this->ids2($second), '覚えた結果は、枠が尽きていても返る');
        $this->assertFalse($second['limited']);
        $this->assertSame($this->ids2($first), $this->ids2($only));

        Cache::flush();
        $expired = $this->service()->countUnreadableByDefine($source, $this->user, 'web', null, true);
        $this->assertTrue($expired['expired'], '覚えた結果が無ければ、描画用の読みは数えずに期限切れを返す');
        $paid = new \ArrayObject(['paid' => true, 'denied' => false]);
        $this->assertSame(1, count($this->service()->countUnreadableByDefine($source, $this->user, 'web', $paid)['defines']));
        $this->assertSame(0, RateLimiter::attempts('identity-rows:human:'.$this->user->id), '払ってある入れ物は枠を使わない');
    }

    private function ids2(array $result): array
    {
        return array_map(fn (array $r) => [$r['define']->id, $r['numbers_and_names'], $r['words']], $result['defines']);
    }
}
