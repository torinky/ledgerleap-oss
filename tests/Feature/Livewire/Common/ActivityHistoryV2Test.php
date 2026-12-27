<?php

namespace Tests\Feature\Livewire\Common;

use App\Livewire\Common\ActivityHistoryDisplay;
use App\Livewire\Common\ActivityHistoryV2;
use App\Models\CustomActivity;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\Activity\ActivityRowScope;
use App\Services\TenantAccessService;
use App\Services\UserService;
use App\Support\ActivityChangeSummary;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 活動履歴 v2（#667、#659）。旧と同じ行を 3 つの呼び出し先で返すこと、内部の項目名を出さないこと、
 * 0 件の理由、「自分の」、見えない行の件数と情報オーナーを確かめる。
 */
class ActivityHistoryV2Test extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected bool $tenancy = true;

    private User $auditor;

    private User $writer;

    private User $outsider;

    private Folder $folder;

    private LedgerDefine $define;

    private Ledger $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        CustomActivity::query()->delete();

        Permission::firstOrCreate(['name' => 'viewAny']);
        $this->auditor = User::factory()->create();
        $this->auditor->givePermissionTo(Permission::firstOrCreate(['name' => ActivityRowScope::AUDIT_PERMISSION, 'guard_name' => 'web']));
        $this->writer = User::factory()->create();
        $this->outsider = User::factory()->create();

        $this->folder = Folder::factory()->create(['title' => 'F']);
        $this->define = LedgerDefine::factory()->create(['title' => 'D', 'folder_id' => $this->folder->id]);
        $this->ledger = Ledger::factory()->create(['ledger_define_id' => $this->define->id, 'creator_id' => $this->writer->id, 'modifier_id' => $this->writer->id]);

        $membership = Folder::factory()->create(['title' => 'M']);
        foreach ([$this->auditor, $this->writer, $this->outsider] as $user) {
            $this->grant($user, $membership, 'read');
        }
        $this->grant($this->writer, $this->folder, 'write');
        app(UserService::class)->flushAllUserPermissionsCache();

        activity()->causedBy($this->writer)->performedOn($this->folder)->log('created');
        activity()->causedBy($this->writer)->performedOn($this->define)->log('created');
        $this->log($this->ledger, 'updated', ['name' => 'B', 'activity_score' => 9, 'composite_score' => 3, 'ledger_define_id' => 5], ['name' => 'A']);
    }

    private function grant(User $user, Folder $folder, string $permission): void
    {
        $role = Role::create(['name' => 'r_'.uniqid()]);
        $user->assignRole($role);
        RoleFolderPermission::create(['role_id' => $role->id, 'folder_id' => $folder->id, 'permission' => $permission, 'modifier_id' => $user->id]);
        app(TenantAccessService::class)->clearAllCache();
        app(WritableFolderRepository::class)->clearAllCache($user);
        app(UserService::class)->flushAllUserPermissionsCache();
        $user->unsetRelation('roles');
    }

    private function log($subject, string $event, array $new, array $old = []): CustomActivity
    {
        $activity = activity()->causedBy($this->writer)->performedOn($subject)->log($event);
        $activity->forceFill(['event' => $event, 'attribute_changes' => ['attributes' => $new, 'old' => $old]])->save();

        return CustomActivity::find($activity->id);
    }

    /** @return array<string, array<string, mixed>> 3 つの呼び出し先の引数 */
    private function callers(): array
    {
        return [
            'detail tab' => ['resourceId' => $this->ledger->id, 'resourceType' => 'Ledger', 'includeRelatedResources' => true, 'hiddenColumns' => ['subject']],
            'list dialog' => ['resourceId' => $this->define->id, 'resourceType' => 'LedgerDefine', 'includeRelatedResources' => true],
            'notifications' => [],
        ];
    }

    #[Test]
    public function returns_the_same_rows_as_the_old_component_in_all_three_callers(): void
    {
        foreach ([$this->auditor, $this->writer, $this->outsider] as $user) {
            $this->actingAs($user);
            foreach ($this->callers() as $name => $args) {
                $old = Livewire::test(ActivityHistoryDisplay::class, $args)->instance()->getActivitiesQuery()->pluck('id')->all();
                $new = Livewire::test(ActivityHistoryV2::class, $args)->instance()->getActivitiesQuery()->pluck('id')->all();
                $this->assertSame($old, $new, "{$name} / user {$user->id}");
            }
        }
    }

    #[Test]
    public function does_not_show_internal_field_names_or_values(): void
    {
        $this->actingAs($this->auditor);

        Livewire::test(ActivityHistoryV2::class, $this->callers()['detail tab'])
            ->assertSee('名前')
            ->assertDontSee('activity_score')
            ->assertDontSee('composite_score')
            ->assertDontSee('ledger_define_id');

        $items = ActivityChangeSummary::items($this->log($this->ledger, 'updated', ['activity_score' => 1, 'default_sort_value' => 2]));
        $this->assertSame([], $items);
    }

    #[Test]
    public function content_values_are_never_listed_only_that_they_changed(): void
    {
        $this->actingAs($this->auditor);
        $activity = $this->log($this->ledger, 'updated', ['content' => '{"1":"秘密の値"}'], ['content' => '{"1":"古い"}']);

        $items = ActivityChangeSummary::items($activity);
        $this->assertSame('opaque', $items[0]['kind']);
        Livewire::test(ActivityHistoryV2::class, $this->callers()['detail tab'])->assertDontSee('秘密の値');
    }

    #[Test]
    public function a_user_who_cannot_write_gets_the_count_but_no_rows_or_contents(): void
    {
        $this->actingAs($this->writer);
        $expected = Livewire::test(ActivityHistoryV2::class, $this->callers()['detail tab'])->instance()->getActivitiesQuery()->count();
        $this->assertGreaterThan(0, $expected);

        $this->actingAs($this->outsider);
        Livewire::test(ActivityHistoryV2::class, $this->callers()['detail tab'])
            ->assertSeeHtml('data-ll-activity-hidden')
            ->assertSee(__('ledger.activity_v2.hidden_count', ['count' => $expected]));
    }

    #[Test]
    public function hidden_rows_and_contents_are_not_sent_to_a_user_who_cannot_write(): void
    {
        $this->actingAs($this->outsider);
        $this->log($this->ledger, 'updated', ['name' => '見せてはならない題'], ['name' => '前の題']);

        $html = Livewire::test(ActivityHistoryV2::class, $this->callers()['detail tab'])->html();

        $this->assertStringNotContainsString('見せてはならない題', $html);
        $this->assertStringNotContainsString('data-ll-activity-row=', $html);
        $this->assertStringContainsString('data-ll-owner-unit="record"', $html);
        $this->assertStringContainsString($this->writer->name, $html);
    }

    #[Test]
    public function hidden_count_matches_what_a_writer_sees_in_the_same_scope(): void
    {
        $this->actingAs($this->writer);
        $writerTotal = Livewire::test(ActivityHistoryV2::class, $this->callers()['list dialog'])->instance()->getActivitiesQuery()->count();

        $this->actingAs($this->outsider);
        $outsider = Livewire::test(ActivityHistoryV2::class, $this->callers()['list dialog']);
        $this->assertSame($writerTotal, $outsider->instance()->hiddenCount($this->outsider));
        $this->assertSame(0, $outsider->instance()->getActivitiesQuery()->count());
    }

    #[Test]
    public function an_auditor_sees_no_hidden_notice(): void
    {
        $this->actingAs($this->auditor);

        $component = Livewire::test(ActivityHistoryV2::class, $this->callers()['list dialog']);
        $this->assertSame(0, $component->instance()->hiddenCount($this->auditor));
        $component->assertDontSee('data-ll-activity-hidden', false);
    }

    #[Test]
    public function zero_rows_say_why(): void
    {
        // 履歴が無い
        $this->actingAs($this->auditor);
        CustomActivity::query()->delete();
        Livewire::test(ActivityHistoryV2::class, $this->callers()['detail tab'])
            ->assertSeeHtml('data-ll-activity-empty="none"');

        // 権限で見えない
        $this->log($this->ledger, 'updated', ['name' => 'x']);
        $this->actingAs($this->outsider);
        Livewire::test(ActivityHistoryV2::class, $this->callers()['detail tab'])
            ->assertSeeHtml('data-ll-activity-viewer')
            ->assertSee(__('ledger.activity_v2.viewer_title'));

        // 条件で 0 件
        $this->actingAs($this->auditor);
        Livewire::test(ActivityHistoryV2::class, $this->callers()['detail tab'])
            ->set('filterByEvent', ['deleted'])
            ->assertSeeHtml('data-ll-activity-empty="filtered"')
            ->assertSee(__('ledger.activity_v2.empty_filtered'));
    }

    #[Test]
    public function mine_uses_the_ledger_list_definition_of_owned(): void
    {
        $other = Ledger::factory()->create(['ledger_define_id' => $this->define->id, 'creator_id' => $this->outsider->id, 'modifier_id' => $this->outsider->id]);
        $mineByEdit = Ledger::factory()->create(['ledger_define_id' => $this->define->id, 'creator_id' => $this->outsider->id, 'modifier_id' => $this->writer->id]);
        $this->log($other, 'updated', ['name' => 'o']);
        $this->log($mineByEdit, 'updated', ['name' => 'm']);
        $this->actingAs($this->writer);

        $ids = Livewire::test(ActivityHistoryV2::class)->set('mine', true)->instance()->getActivitiesQuery()
            ->where('subject_type', Ledger::class)->pluck('subject_id')->all();

        $expected = Ledger::query()->ownedBy($this->writer->id)->pluck('id')->all();
        $this->assertSame([], array_values(array_diff(array_unique($ids), $expected)));
        $this->assertNotContains($other->id, $ids);
        $this->assertContains($mineByEdit->id, $ids);
    }

    #[Test]
    public function load_more_adds_rows_and_the_limit_cannot_be_set_by_the_client(): void
    {
        $this->actingAs($this->auditor);
        for ($i = 0; $i < 12; $i++) {
            $this->log($this->ledger, 'updated', ['name' => 'n'.$i], ['name' => 'p'.$i]);
        }

        $c = Livewire::test(ActivityHistoryV2::class, $this->callers()['detail tab'])->set('pageSize', 10);
        $c->assertSeeHtml('data-ll-activity-more')->call('loadMore');
        $this->assertSame(20, $c->get('limit'));

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $c->set('limit', 100000);
    }

    #[Test]
    public function other_peoples_searches_and_managed_objects_are_not_counted_as_hidden(): void
    {
        $this->actingAs($this->outsider);
        $before = Livewire::test(ActivityHistoryV2::class)->instance()->hiddenCount($this->outsider);

        activity()->causedBy($this->writer)->event('searched')->log('他人の検索');
        activity()->causedBy($this->writer)->performedOn($this->writer)->log('updated');
        activity()->causedBy($this->writer)->performedOn(Role::create(['name' => 'x_'.uniqid()]))->log('created');

        $this->assertSame($before, Livewire::test(ActivityHistoryV2::class)->instance()->hiddenCount($this->outsider));
    }

    #[Test]
    public function the_target_cannot_be_rewritten_from_the_client(): void
    {
        $this->actingAs($this->outsider);
        $other = Ledger::factory()->create(['ledger_define_id' => $this->define->id]);
        $c = Livewire::test(ActivityHistoryV2::class, $this->callers()['detail tab']);

        foreach ([['resourceId', $other->id], ['resourceType', 'Folder'], ['includeRelatedResources', false], ['hiddenColumns', []]] as [$prop, $value]) {
            try {
                $c->set($prop, $value);
                $this->fail("{$prop} was writable");
            } catch (CannotUpdateLockedPropertyException) {
                $this->assertTrue(true);
            }
        }
    }

    #[Test]
    public function rows_follow_the_mock_columns_tags_and_marks(): void
    {
        $this->actingAs($this->auditor);
        $this->log($this->ledger, 'updated', ['name' => 'B', 'description' => 'd', 'title' => 't'], ['name' => 'A', 'description' => 'x', 'title' => 's']);

        // 記録の詳細: 親の行（フォルダー、台帳定義）にだけ札が付く。3 項目以上の行は「詳細」を持つ
        $html = Livewire::test(ActivityHistoryV2::class, $this->callers()['detail tab'])->html();
        $this->assertStringContainsString('data-m="活動: 対象の札"', $html);
        $this->assertStringContainsString(__('ledger.activity_v2.tag_parent', ['kind' => __('ledger.activity_v2.target_define')]), $html);
        $this->assertStringContainsString('data-m="活動: 詳細を開く"', $html);
        $this->assertStringContainsString('data-m="活動: このレコードだけ"', $html);
        $this->assertStringContainsString('data-m="活動: 列の見出し"', $html);

        // 台帳定義のダイアログ: 台帳定義の行に札は付かない
        $dialog = Livewire::test(ActivityHistoryV2::class, $this->callers()['list dialog'])->html();
        $this->assertStringNotContainsString(__('ledger.activity_v2.tag_parent', ['kind' => __('ledger.activity_v2.target_define')]), $dialog);
        $this->assertStringNotContainsString('data-m="活動: このレコードだけ"', $dialog);
    }

    #[Test]
    public function only_this_record_removes_parent_rows_and_kind_filter_narrows(): void
    {
        $this->actingAs($this->auditor);
        $c = Livewire::test(ActivityHistoryV2::class, $this->callers()['detail tab']);
        $all = $c->instance()->getActivitiesQuery()->count();
        $c->call('toggleOnlyThis');
        $only = $c->instance()->getActivitiesQuery()->count();
        $this->assertLessThan($all, $only);
        $this->assertSame(0, $c->instance()->getActivitiesQuery()->where('subject_type', '!=', Ledger::class)->count());

        $kind = Livewire::test(ActivityHistoryV2::class)->set('filterByKind', 'folder')->instance()->getActivitiesQuery();
        $this->assertGreaterThan(0, (clone $kind)->count());
        $this->assertSame(0, (clone $kind)->where('subject_type', '!=', Folder::class)->count());
    }

    #[Test]
    public function a_condition_chip_drops_only_its_own_condition(): void
    {
        $this->actingAs($this->auditor);
        $c = Livewire::test(ActivityHistoryV2::class)->set('filterByEvent', ['updated'])->set('filterByKind', 'record');
        $this->assertCount(2, $c->instance()->conditionChips());
        $c->call('dropCondition', 'ops');
        $this->assertSame([], $c->get('filterByEvent'));
        $this->assertSame('record', $c->get('filterByKind'));
        $c->assertSeeHtml('data-m="活動: 条件のチップ"');
    }

    #[Test]
    public function the_page_size_is_clamped_to_the_choices(): void
    {
        $this->actingAs($this->auditor);
        $c = Livewire::test(ActivityHistoryV2::class)->set('pageSize', 999)->call('loadMore'); // 選択肢外は 25 に戻る（25 + 25）
        $this->assertSame(50, $c->get('limit'));
    }

    #[Test]
    public function deleted_records_and_archived_defines_get_state_tags_and_no_link(): void
    {
        $this->actingAs($this->auditor);
        $ghost = Ledger::factory()->create(['ledger_define_id' => $this->define->id]);
        $this->log($ghost, 'deleted', []);
        $ghostId = $ghost->id;
        Ledger::query()->whereKey($ghostId)->forceDelete();

        $archived = LedgerDefine::factory()->create(['title' => 'OLD', 'folder_id' => $this->folder->id]);
        $this->log($archived, 'deleted', []);
        $archived->delete();

        $html = Livewire::test(ActivityHistoryV2::class)->html();
        $this->assertStringContainsString(__('ledger.activity_v2.tag_tomb'), $html);
        $this->assertStringContainsString(__('ledger.activity_v2.tomb_note'), $html);
        $this->assertStringContainsString('data-m="活動: 削除したレコードの行"', $html);
        $this->assertStringContainsString(__('ledger.activity_v2.tag_arch'), $html);
        $this->assertStringContainsString('data-m="活動: アーカイブ済みの行"', $html);
    }

    #[Test]
    public function an_auditor_cannot_open_targets_they_cannot_read_but_a_writer_can(): void
    {
        // 監査担当は全行を見るが、対象を開けるのは読める行だけ。F（フォルダー、台帳定義、記録）は読めない
        $this->actingAs($this->auditor);
        $html = Livewire::test(ActivityHistoryV2::class)->html();
        $this->assertStringContainsString('data-ll-activity-unopenable', $html);
        $this->assertStringContainsString(__('ledger.activity_v2.unopenable'), $html);
        $this->assertStringNotContainsString(route('ledger.show', ['tenant' => tenant()->id, 'ledgerId' => $this->ledger->id]), $html);

        // 台帳を見る機能の権限も要る（LedgerDefinePolicy::ledgerView と同じ）
        $this->writer->givePermissionTo(Permission::firstOrCreate(['name' => 'view_ledgers', 'guard_name' => 'web']));
        app(UserService::class)->flushAllUserPermissionsCache();
        $this->writer->unsetRelation('roles')->unsetRelation('permissions');
        $this->actingAs($this->writer);
        $html = Livewire::test(ActivityHistoryV2::class)->html();
        $this->assertStringNotContainsString('data-ll-activity-unopenable', $html);
        $this->assertStringContainsString(route('ledger.show', ['tenant' => tenant()->id, 'ledgerId' => $this->ledger->id]), $html);
    }

    #[Test]
    public function a_permission_row_shows_the_japanese_name_and_never_the_internal_name(): void
    {
        $known = \App\Models\Permission::firstOrCreate(['name' => 'view_folders', 'guard_name' => 'web']);
        $unknown = \App\Models\Permission::firstOrCreate(['name' => 'zz_untranslated_perm', 'guard_name' => 'web']);
        $a = $this->log($known, 'updated', ['description' => 'x']);
        $b = $this->log($unknown, 'updated', ['description' => 'x']);

        $this->actingAs($this->auditor);
        $component = Livewire::test(ActivityHistoryV2::class)->instance();
        $targetOf = new \ReflectionMethod($component, 'targetOf');

        // 対象の欄（変更内容の値ではない）に、日本語名が出る。訳が無い名前は内部名を出さず、種別の名前に落とす
        $this->assertSame(__('permission.name.view_folders'), $targetOf->invoke($component, $a->fresh(), 'other', true)[0]);
        $this->assertSame(__('ledger.activity.model_name.permission'), $targetOf->invoke($component, $b->fresh(), 'other', true)[0]);
    }

    /**
     * #684: 条件が無いときは、件数と 2 つの選択肢を 1 本の集計で出す。旧の 3 本（count、distinct event、distinct causer_id）と同じ値になる。
     * 利用者は監査、書ける人、書けない人。実行者が複数、対象なしの検索記録、実行者のいない行を足して比べる。
     */
    #[Test]
    public function the_single_summary_gives_the_same_total_and_options_as_the_three_queries(): void
    {
        activity()->causedBy($this->outsider)->performedOn($this->define)->log('deleted');
        $searched = activity()->causedBy($this->outsider)->log('searched');
        $searched->forceFill(['event' => 'searched'])->save();
        $anonymous = activity()->performedOn($this->folder)->log('updated');
        $anonymous->forceFill(['event' => null])->save();

        $three = function (ActivityHistoryV2 $c) {
            $call = fn (string $m, array $a = []) => (new \ReflectionMethod($c, $m))->invoke($c, ...$a);

            return [
                'total' => $c->getActivitiesQuery()->count(),
                'events' => $call('distinctFilterValues', ['event', 'event'])->all(),
                'causers' => $call('causerOptions')->pluck('id')->all(),
            ];
        };

        foreach ([$this->auditor, $this->writer, $this->outsider] as $user) {
            $this->actingAs($user);
            foreach ($this->callers() as $name => $args) {
                $component = Livewire::test(ActivityHistoryV2::class, $args);
                $expected = $three($component->instance());

                $this->assertSame($expected['total'], $component->viewData('total'), "total {$name} / user {$user->id}");
                $this->assertSame($expected['events'], $component->instance()->eventOptions->pluck('value')->all(), "events {$name} / user {$user->id}");
                $this->assertSame($expected['causers'], $component->instance()->userOptions->pluck('id')->all(), "causers {$name} / user {$user->id}");
            }
        }
    }

    #[Test]
    public function the_summary_runs_one_row_scope_query_and_a_condition_falls_back_to_the_three(): void
    {
        $this->actingAs($this->writer);
        $count = function (callable $fn): array {
            \DB::flushQueryLog();
            \DB::enableQueryLog();
            $fn();
            $sql = array_column(\DB::getQueryLog(), 'query');
            \DB::disableQueryLog();

            return [
                'distinct' => count(array_filter($sql, fn ($q) => str_starts_with($q, 'select distinct `event`') || str_starts_with($q, 'select distinct `causer_id`'))),
                'grouped' => count(array_filter($sql, fn ($q) => str_contains($q, 'group by `event`, `causer_id`'))),
            ];
        };

        $this->assertSame(['distinct' => 0, 'grouped' => 1], $count(fn () => Livewire::test(ActivityHistoryV2::class)));
        // 初回の描画は条件なしなので、先に部品を作ってから、条件を付けた再描画だけを数える。
        $filtered = Livewire::test(ActivityHistoryV2::class);
        $this->assertSame(['distinct' => 2, 'grouped' => 0], $count(fn () => $filtered->set('filterByEvent', ['updated'])));
        $mine = Livewire::test(ActivityHistoryV2::class);
        $this->assertSame(['distinct' => 2, 'grouped' => 0], $count(fn () => $mine->set('mine', true)));
    }
}
