<?php

namespace Tests\Feature\Livewire\Common;

use App\Enums\ActivityChannel;
use App\Helpers\ActivityLogFormatter;
use App\Livewire\Common\ActivityHistoryDisplay;
use App\Models\AttachedFile;
use App\Models\CustomActivity;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\Activity\ActivityContentVisibility;
use App\Services\Activity\ActivityRowScope;
use App\Services\ActivityChannelContext;
use App\Services\Ledger\SearchHistoryService;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class ActivityHistoryDisplayTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected bool $tenancy = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        fake()->unique(true); // Reset Faker's unique state

        // 既存のログをクリア
        CustomActivity::query()->delete();

        // 権限を作成。ADR 5（Issue #474）以降、view_activity_logs は監査の権限であり、
        // 持つ人は全行と内容を見る（auditUser）。adminUser はこれを持たない管理者として、
        // 行が書けるフォルダに絞られることを確かめるために使う。
        Permission::firstOrCreate(['name' => 'viewAny']);
        Permission::firstOrCreate(['name' => 'view_activity_logs']);

        // ユーザーの作成
        $this->adminUser = User::factory()->create(['email' => 'admin_'.uniqid().'@example.com']);
        $this->adminUser->givePermissionTo('viewAny');

        $this->generalUser = User::factory()->create(['email' => 'general_'.uniqid().'@example.com']);

        // ADR 5（Issue #474）: 一覧と絞り込みの挙動は、行の範囲と切り離して監査の利用者で確かめる。
        // 書けるフォルダで行を絞る決まりは、監査でない adminUser と generalUser で確かめる。
        $this->auditUser = User::factory()->create(['email' => 'audit_'.uniqid().'@example.com']);
        $this->auditUser->givePermissionTo(
            Permission::firstOrCreate(['name' => ActivityRowScope::AUDIT_PERMISSION, 'guard_name' => 'web'])
        );

        app(UserService::class)->flushAllUserPermissionsCache();

        // テストデータの階層構造を作成
        $this->folderA = Folder::factory()->create(['title' => 'Folder A']);
        $this->folderB = Folder::factory()->create(['title' => 'Folder B', 'parent_id' => $this->folderA->id]);
        $this->defineC = LedgerDefine::factory()->create(['title' => 'LedgerDefine C', 'folder_id' => $this->folderB->id]);
        $this->ledgerD = Ledger::factory()->create(['ledger_define_id' => $this->defineC->id]);
        $this->folderE = Folder::factory()->create(['title' => 'Folder E']);

        // ADD-11b: 参照時のテナント権限判定が入ったため、テストユーザーにテナントへの
        // アクセス権を持たせる。TenantAccessService はロール経由のフォルダ権限から
        // テナントを導出するので、検証対象とは無関係な独立フォルダへ READ を与える。
        // これで「テナントには入れるが、個々のフォルダは読めない」という
        // 2 層可視性の検証に必要な状態になる。
        $this->membershipFolder = Folder::factory()->create(['title' => 'Membership Folder']);
        $this->grantReadPermission($this->adminUser, $this->membershipFolder);
        $this->grantReadPermission($this->auditUser, $this->membershipFolder);

        // テスト用アクティビティの記録 (後で参照できるようにプロパティに保存)
        $this->activityA = activity()->causedBy($this->adminUser)->performedOn($this->folderA)->log('created');
        $this->activityB = activity()->causedBy($this->generalUser)->performedOn($this->folderB)->log('updated');
        $this->activityC = activity()->causedBy($this->adminUser)->performedOn($this->defineC)->log('created');
        $this->activityD = activity()->causedBy($this->generalUser)->performedOn($this->ledgerD)->log('approved');
        $this->activityE = activity()->causedBy($this->adminUser)->performedOn($this->folderE)->log('created');
    }

    #[Test]
    public function shows_permission_error_for_guest()
    {
        Livewire::test(ActivityHistoryDisplay::class)
            ->assertViewIs('livewire.common.activity-history-display-no-permission');
    }

    /**
     * ADR 5（Issue #474）: 監査でない利用者は、書けるフォルダの行だけを見る。
     * 権限の無いフォルダの行は、機能権限（view_activity_logs）があっても見えない。
     */
    #[Test]
    public function non_auditor_sees_only_rows_in_writable_folders()
    {
        $this->grantWritePermission($this->generalUser, $this->folderE);
        $this->actingAs($this->generalUser);

        $ids = Livewire::test(ActivityHistoryDisplay::class)
            ->assertViewIs('livewire.common.activity-history-display')
            ->instance()->getActivitiesQuery()->pluck('id')->all();

        $this->assertContains($this->activityE->id, $ids);
        $this->assertNotContains($this->activityA->id, $ids);
        $this->assertNotContains($this->activityD->id, $ids);
    }

    #[Test]
    public function renders_successfully_for_user_with_permission()
    {
        $this->actingAs($this->auditUser);

        // ledger.activity.title は権限なし表示のブレードにしか存在しない。
        // 以前はこの assertSee が「活動履歴の閲覧権限がありません。」に部分一致して
        // 通っており、権限ありの表示を検証できていなかった。実際に表の見出しが
        // 出ていることを確かめる。
        $component = Livewire::test(ActivityHistoryDisplay::class)
            ->assertViewIs('livewire.common.activity-history-display')
            ->assertSee(__('ledger.activity.column.causer'))
            ->assertDontSee(__('ledger.activity.no_permission'))
            ->assertOk();

        $labels = collect($component->instance()->descriptionOptions)->pluck('label');

        $this->assertContains(__('ledger.activity.filter.description.created'), $labels->all());
    }

    #[Test]
    public function translates_change_attribute_labels_in_table_content()
    {
        $payload = [
            'event' => 'updated',
            'properties' => [
                'attributes' => [
                    'content' => '{"1":"new value"}',
                ],
                'old' => [
                    'content' => '{"1":"old value"}',
                ],
            ],
        ];

        $changes = ActivityLogFormatter::formatChanges($payload);

        $this->assertStringContainsString(__('ledger.activity.changes.attribute_label.content'), $changes->toHtml());
    }

    #[Test]
    public function displays_all_explicitly_created_activities_in_global_mode()
    {
        $this->actingAs($this->auditUser);

        $component = Livewire::test(ActivityHistoryDisplay::class);
        $allIds = $component->instance()->getActivitiesQuery()->pluck('id');

        $this->assertContains($this->activityA->id, $allIds);
        $this->assertContains($this->activityB->id, $allIds);
        $this->assertContains($this->activityC->id, $allIds);
        $this->assertContains($this->activityD->id, $allIds);
        $this->assertContains($this->activityE->id, $allIds);
    }

    #[Test]
    public function shows_activities_for_a_folder_and_its_descendants()
    {
        $this->actingAs($this->auditUser);

        Livewire::test(ActivityHistoryDisplay::class, [
            'resourceType' => 'Folder',
            'resourceId' => $this->folderA->id,
        ])->assertViewHas('activities', function ($activities) {
            $ids = $activities->pluck('id');
            $this->assertContains($this->activityA->id, $ids);
            $this->assertContains($this->activityB->id, $ids);
            $this->assertContains($this->activityC->id, $ids);
            $this->assertContains($this->activityD->id, $ids);
            $this->assertNotContains($this->activityE->id, $ids);

            return true;
        });
    }

    #[Test]
    public function shows_activities_for_a_ledger_define_and_its_records()
    {
        $this->actingAs($this->auditUser);

        Livewire::test(ActivityHistoryDisplay::class, [
            'resourceType' => 'LedgerDefine',
            'resourceId' => $this->defineC->id,
        ])->assertViewHas('activities', function ($activities) {
            $ids = $activities->pluck('id');
            $this->assertContains($this->activityC->id, $ids);
            $this->assertContains($this->activityD->id, $ids);
            $this->assertNotContains($this->activityA->id, $ids);
            $this->assertNotContains($this->activityB->id, $ids);

            return true;
        });
    }

    #[Test]
    public function shows_activities_for_a_ledger_with_related_resources()
    {
        $this->actingAs($this->auditUser);

        Livewire::test(ActivityHistoryDisplay::class, [
            'resourceType' => 'Ledger',
            'resourceId' => $this->ledgerD->id,
            'includeRelatedResources' => true,
        ])->assertViewHas('activities', function ($activities) {
            $ids = $activities->pluck('id');
            $this->assertContains($this->activityD->id, $ids);
            $this->assertContains($this->activityC->id, $ids);
            $this->assertContains($this->activityB->id, $ids);

            return true;
        });
    }

    #[Test]
    public function shows_activities_for_a_ledger_without_related_resources()
    {
        $this->actingAs($this->auditUser);

        Livewire::test(ActivityHistoryDisplay::class, [
            'resourceType' => 'Ledger',
            'resourceId' => $this->ledgerD->id,
            'includeRelatedResources' => false,
        ])->assertViewHas('activities', function ($activities) {
            $ids = $activities->pluck('id');
            $this->assertContains($this->activityD->id, $ids);
            $this->assertNotContains($this->activityC->id, $ids);
            $this->assertNotContains($this->activityB->id, $ids);

            return true;
        });
    }

    #[Test]
    public function filters_activities_by_causer()
    {
        $this->actingAs($this->auditUser);

        Livewire::test(ActivityHistoryDisplay::class)
            ->set('filterByUserId', [$this->generalUser->id])
            ->assertViewHas('activities', function ($activities) {
                // generalUserによるログは2件のはず
                $this->assertTrue($activities->every(fn ($act) => $act->causer_id === $this->generalUser->id));

                return true;
            });
    }

    #[Test]
    public function filters_activities_by_event()
    {
        $this->actingAs($this->auditUser);

        Livewire::test(ActivityHistoryDisplay::class)
            ->set('filterByEvent', ['created'])
            ->assertViewHas('activities', function ($activities) {
                // createdイベントを持つログのみが表示される
                $this->assertTrue($activities->every(fn ($act) => $act->event === 'created'));
                $this->assertNotContains($this->activityB->id, $activities->pluck('id')); // updated event

                return true;
            });
    }

    /**
     * 複数選択の結合規則: 同一フィールド内は OR、フィールド間は AND。
     *
     * 単一選択から複数選択へ変えた際に whereIn ではなく where を重ねると、
     * 同一フィールドの 2 値目が前の値を打ち消すか AND になって 0 件になる。
     * この 2 ケースはどちらも「絞り込んだら消えた」という形で現れるため、
     * 件数ではなく「両方の値が結果に含まれること」で検証する。
     */
    #[Test]
    public function multi_select_filters_or_within_a_field_and_and_across_fields(): void
    {
        $this->actingAs($this->auditUser);

        // setUp の activityA/B は log() で description を設定しており event は入らないため、
        // event 軸の検証用に event を明示した行をこのテスト内で作る。
        $adminCreated = activity()->causedBy($this->adminUser)->event('created')->log('multi_a');
        $generalUpdated = activity()->causedBy($this->generalUser)->event('updated')->log('multi_b');

        // ページ 1 のスライスではなくクエリ自体を検証する。
        // view の activities は 10 件ページングされるため、条件を広げるほど古い行が
        // 押し出され、WHERE が正しくても assertContains が落ちる。
        $orIds = Livewire::test(ActivityHistoryDisplay::class)
            ->set('filterByEvent', ['created', 'updated'])
            ->instance()
            ->getActivitiesQuery()
            ->pluck('id');

        $this->assertContains($adminCreated->id, $orIds, 'created が OR 結合されていない');
        $this->assertContains($generalUpdated->id, $orIds, 'updated が OR 結合されていない');

        // フィールド間 AND: event は両方許すが causer を admin に絞ると general 側は落ちる
        $andRows = Livewire::test(ActivityHistoryDisplay::class)
            ->set('filterByEvent', ['created', 'updated'])
            ->set('filterByUserId', [$this->adminUser->id])
            ->instance()
            ->getActivitiesQuery()
            ->get();

        $this->assertContains($adminCreated->id, $andRows->pluck('id'));
        $this->assertNotContains(
            $generalUpdated->id,
            $andRows->pluck('id'),
            'フィールド間が AND で結合されていない'
        );
    }

    /**
     * 連動フィルタ: 他のフィルタを設定すると、残りのフィルタの選択肢もその範囲へ絞られる。
     *
     * 併せて 2 点を検証する。
     * 1. 自分自身のフィルタは選択肢の算出から外れること。外すのを忘れると 1 つ選んだ時点で
     *    候補がその値だけになり、2 つ目を選べなくなる（絞り込みの自己閉塞）。
     * 2. 選択済みの値は候補から落ちないこと。落ちるとチップのラベルが解決できず解除もできない。
     */
    #[Test]
    public function filter_options_narrow_to_the_currently_filtered_range(): void
    {
        $this->actingAs($this->auditUser);

        activity()->causedBy($this->adminUser)->event('created')->log('cascade_admin');
        activity()->causedBy($this->generalUser)->event('updated')->log('cascade_general');

        // 実行者を admin に絞ると、説明の候補から general 側のものが消える
        $component = Livewire::test(ActivityHistoryDisplay::class)
            ->set('filterByUserId', [$this->adminUser->id]);

        $descriptions = collect($component->instance()->descriptionOptions)->pluck('description');
        $this->assertContains('cascade_admin', $descriptions);
        $this->assertNotContains('cascade_general', $descriptions, '他フィルタに連動して選択肢が絞られていない');

        // 自己閉塞の検証: 説明を 1 つ選んでも、説明の候補は 1 件に潰れない
        $component->set('filterByDescription', ['cascade_admin']);
        $stillSelectable = collect($component->instance()->descriptionOptions)->pluck('description');
        $this->assertGreaterThan(
            1,
            $stillSelectable->count(),
            '自分自身のフィルタが選択肢の算出から外れておらず、2 つ目を選べない'
        );

        // 選択済みの値は候補に残る
        $this->assertContains('cascade_admin', $stillSelectable);
    }

    /**
     * 選択肢がテナント境界と対象リソースを尊重すること。
     *
     * ADD-11a は getActivitiesQuery() にテナント条件を入れたが、選択肢の構築は
     * 素の CustomActivity のままだったため、他テナントの description が候補に出ていた。
     */
    #[Test]
    public function filter_options_respect_the_tenant_boundary(): void
    {
        $this->actingAs($this->auditUser);

        $otherTenant = Tenant::factory()->create(['id' => 'other-opt-'.uniqid()]);
        tenancy()->initialize($otherTenant);
        activity()->causedBy($this->adminUser)->log('other_tenant_description');
        tenancy()->initialize($this->getTenant());

        $component = Livewire::test(ActivityHistoryDisplay::class);

        $descriptions = collect($component->instance()->descriptionOptions)->pluck('description');
        $this->assertNotContains(
            'other_tenant_description',
            $descriptions,
            '選択肢が他テナントの値を含んでいる'
        );
    }

    /**
     * 説明の絞り込みが部分一致ではなく完全一致であること。
     *
     * 単一選択時代は like '%...%' だったため、ある description が別の description の
     * 部分文字列である場合に意図しない行まで拾っていた。
     */
    #[Test]
    public function description_filter_matches_exactly_not_partially(): void
    {
        $this->actingAs($this->auditUser);

        $exact = activity()->causedBy($this->adminUser)->log('レコード更新');
        $superstring = activity()->causedBy($this->adminUser)->log('レコード更新の取り消し');

        Livewire::test(ActivityHistoryDisplay::class)
            ->set('filterByDescription', ['レコード更新'])
            ->assertViewHas('activities', function ($activities) use ($exact, $superstring) {
                $ids = $activities->pluck('id');
                $this->assertContains($exact->id, $ids);
                $this->assertNotContains($superstring->id, $ids, '部分一致で余計な行を拾っている');

                return true;
            });
    }

    #[Test]
    public function filters_activities_by_date_range()
    {
        $this->actingAs($this->auditUser);

        $futureActivity = activity()->causedBy($this->adminUser)->performedOn($this->folderA)
            ->createdAt(now()->addDay())
            ->log('future_event');

        Livewire::test(ActivityHistoryDisplay::class)
            ->set('filterStartDate', now()->addDay()->toDateString())
            ->set('filterEndDate', now()->addDay()->toDateString())
            ->assertViewHas('activities', function ($activities) use ($futureActivity) {
                $this->assertContains($futureActivity->id, $activities->pluck('id'));
                $this->assertCount(1, $activities);

                return true;
            });
    }

    #[Test]
    public function resets_filters()
    {
        $this->actingAs($this->auditUser);

        $component = Livewire::test(ActivityHistoryDisplay::class)
            ->set('filterByUserId', [$this->generalUser->id])
            ->call('resetFilters');

        $component->assertSet('filterByUserId', []);

        $allIds = $component->instance()->getActivitiesQuery()->pluck('id');
        $this->assertContains($this->activityA->id, $allIds);
        $this->assertContains($this->activityB->id, $allIds);
    }

    #[Test]
    public function hides_columns_as_specified()
    {
        $this->actingAs($this->auditUser);

        Livewire::test(ActivityHistoryDisplay::class, ['hiddenColumns' => ['subject']])
            ->assertViewHas('headers', function ($headers) {
                $keys = collect($headers)->pluck('key');

                return ! $keys->contains('subject');
            });
    }

    #[Test]
    public function resets_page_when_filter_is_updated()
    {
        $this->actingAs($this->auditUser);

        // ページ2が存在するよう、合計11件以上のアクティビティを作成する（setUp の5件 + 6件追加）
        for ($i = 0; $i < 6; $i++) {
            activity()->causedBy($this->adminUser)->performedOn($this->folderA)->log('updated');
        }

        // Livewire v3 の paginators はコンポーネント内部のプロパティで管理される。
        // withQueryParams は初回レンダリング前に paginators が未登録のため activity_page を
        // queryString に反映できない。set() で直接 paginators 配列を操作する。
        Livewire::test(ActivityHistoryDisplay::class)
            ->call('gotoPage', 2, 'activity_page')
            ->assertViewHas('activities', fn ($activities) => $activities->currentPage() === 2)
            ->set('filterByEvent', ['created'])
            ->assertViewHas('activities', fn ($activities) => $activities->currentPage() === 1);
    }

    // ─────────────────────────────────────────────
    // ADD-11a: 経路（channel）の絞り込み軸
    // ─────────────────────────────────────────────

    /**
     * 指定した経路（channel）で activity を記録する。
     * テスト実行中は ActivityChannelContext がデフォルトで console を返すため、
     * web/api/mcp を記録したい場合は明示的に上書きする必要がある。
     */
    private function createActivityWithChannel(ActivityChannel $channel): CustomActivity
    {
        $context = app(ActivityChannelContext::class);
        $context->set($channel);
        try {
            return activity()->causedBy($this->adminUser)->performedOn($this->folderA)->log('created');
        } finally {
            $context->set(ActivityChannel::Console);
        }
    }

    #[Test]
    public function filters_activities_by_channel(): void
    {
        $this->actingAs($this->auditUser);

        $mcpActivity = $this->createActivityWithChannel(ActivityChannel::Mcp);

        Livewire::test(ActivityHistoryDisplay::class)
            ->set('filterByChannel', ActivityChannel::Mcp->value)
            ->assertViewHas('activities', function ($activities) use ($mcpActivity) {
                $ids = $activities->pluck('id');
                $this->assertContains($mcpActivity->id, $ids);
                // setUp の5件はいずれも console 経路（テスト実行はCLI）のため含まれない
                $this->assertNotContains($this->activityA->id, $ids);
                $this->assertNotContains($this->activityB->id, $ids);
                $this->assertNotContains($this->activityC->id, $ids);
                $this->assertNotContains($this->activityD->id, $ids);
                $this->assertNotContains($this->activityE->id, $ids);

                return true;
            });
    }

    #[Test]
    public function filters_activities_by_channel_web(): void
    {
        $this->actingAs($this->auditUser);

        $webActivity = $this->createActivityWithChannel(ActivityChannel::Web);
        $mcpActivity = $this->createActivityWithChannel(ActivityChannel::Mcp);

        Livewire::test(ActivityHistoryDisplay::class)
            ->set('filterByChannel', ActivityChannel::Web->value)
            ->assertViewHas('activities', function ($activities) use ($webActivity, $mcpActivity) {
                $ids = $activities->pluck('id');
                $this->assertContains($webActivity->id, $ids);
                $this->assertNotContains($mcpActivity->id, $ids);

                return true;
            });
    }

    #[Test]
    public function channel_filter_resets_page_when_updated(): void
    {
        $this->actingAs($this->auditUser);

        for ($i = 0; $i < 10; $i++) {
            $this->createActivityWithChannel(ActivityChannel::Mcp);
        }

        Livewire::test(ActivityHistoryDisplay::class)
            ->call('gotoPage', 2, 'activity_page')
            ->assertViewHas('activities', fn ($activities) => $activities->currentPage() === 2)
            ->set('filterByChannel', ActivityChannel::Mcp->value)
            ->assertViewHas('activities', fn ($activities) => $activities->currentPage() === 1);
    }

    // ─────────────────────────────────────────────
    // ADD-11a: テナント境界の明示的固定
    // ─────────────────────────────────────────────

    /**
     * CustomActivity は BelongsToTenant であり TenantScope は tenancy()->initialized の
     * ときだけ絞り込む。この画面は通知のセントラルルート（/notifications）から
     * {tenant} パスパラメータ無しで呼ばれるため、初回 GET はミドルウェアでテナントが
     * 復元されても、Livewire の /livewire/update はそのミドルウェアを通らず
     * tenancy が未初期化になりうる。初回マウントと、tenancy が未初期化な状態での
     * フィルタ操作の両方で他テナントの activity が混入しないことを確認する。
     */
    #[Test]
    public function excludes_other_tenants_activity_on_initial_render_and_on_interaction_without_ambient_tenancy(): void
    {
        $this->actingAs($this->auditUser);

        // 他テナント側にアクティビティを作成する
        $otherTenant = Tenant::factory()->create(['id' => 'other-tenant-'.uniqid()]);
        tenancy()->initialize($otherTenant);
        $otherActivity = activity()->causedBy($this->adminUser)->log('other_tenant_created');

        // 自テナント（setUp の共有テナント）へ戻す
        tenancy()->initialize($this->getTenant());

        // 初回マウント: tenancy が初期化された状態（実運用の初回GETに相当）
        $component = Livewire::test(ActivityHistoryDisplay::class);

        $initialIds = $component->instance()->getActivitiesQuery()->pluck('id');
        $this->assertNotContains($otherActivity->id, $initialIds);
        $this->assertContains($this->activityA->id, $initialIds);

        // フィルタ操作: 実運用では /livewire/update が RestoreTenantContextForCentralRoutes
        // を通らず tenancy が未初期化になる。その状態を明示的に再現したうえで操作する。
        tenancy()->end();

        try {
            $component->set('filterByChannel', '')
                ->assertViewHas('activities', function ($activities) use ($otherActivity) {
                    $ids = $activities->pluck('id');
                    $this->assertNotContains($otherActivity->id, $ids);

                    return true;
                });
        } finally {
            // RefreshDatabaseWithTenant::tearDown() がロールバックにテナント接続を使うため復元する
            tenancy()->initialize($this->getTenant());
        }
    }

    // ------------------------------------------------------------------
    // ADD-11b: 2 層可視性（メタデータと内容の分離）
    // ------------------------------------------------------------------

    /**
     * 指定フォルダに READ 権限を与える。
     *
     * TenantAccessService と WritableFolderRepository はどちらもキャッシュを持つため、
     * テスト中に権限を足したときは明示的に落とす。
     */
    private function grantWritePermission(User $user, Folder $folder): void
    {
        $role = Role::create(['name' => 'writer_'.uniqid()]);
        $user->assignRole($role);

        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => 'write',
            'modifier_id' => $user->id,
        ]);

        app(TenantAccessService::class)->clearAllCache();
        app(UserService::class)->flushAllUserPermissionsCache();
        $user->unsetRelation('roles');
    }

    private function grantReadPermission(User $user, Folder $folder): void
    {
        $role = Role::create(['name' => 'reader_'.uniqid()]);
        $user->assignRole($role);

        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => 'read',
            'modifier_id' => $user->id,
        ]);

        app(TenantAccessService::class)->clearAllCache();
        app(WritableFolderRepository::class)->clearAllCache($user);
        app(UserService::class)->flushAllUserPermissionsCache();
        $user->unsetRelation('roles');
    }

    /**
     * 台帳レコードの変更内容は、そのフォルダに READ 権限があれば見える。
     */
    #[Test]
    public function ledger_change_content_is_visible_with_read_permission(): void
    {
        $this->grantReadPermission($this->adminUser, $this->folderB);
        $this->actingAs($this->adminUser);

        $activity = $this->ledgerActivityWithChanges();

        $component = Livewire::test(ActivityHistoryDisplay::class, [
            'resourceId' => $this->ledgerD->id,
            'resourceType' => 'Ledger',
        ]);

        $this->assertTrue($component->instance()->canViewContent($activity));
        $component->assertDontSee(__('ledger.activity.restricted_content'));
    }

    /**
     * ADR 5（Issue #474）: 書けないフォルダの台帳の行は、監査でなければ行ごと見えない。
     * view_activity_logs を持つ adminUser でも同じ（ADD-11b の「行は機能権限で全て見せる」を置き換えた）。
     */
    #[Test]
    public function ledger_row_in_unwritable_folder_is_hidden_from_non_auditor(): void
    {
        $this->actingAs($this->adminUser);

        $activity = $this->ledgerActivityWithChanges();

        $ids = Livewire::test(ActivityHistoryDisplay::class, [
            'resourceId' => $this->ledgerD->id,
            'resourceType' => 'Ledger',
        ])->instance()->getActivitiesQuery()->pluck('id')->all();

        $this->assertNotContains($activity->id, $ids);
    }

    /**
     * ADR 5: 監査は書き込み権限が無くても、行と変更内容を見る。
     */
    #[Test]
    public function auditor_sees_row_and_change_content_without_folder_permission(): void
    {
        $this->actingAs($this->auditUser);

        $activity = $this->ledgerActivityWithChanges();

        $component = Livewire::test(ActivityHistoryDisplay::class, [
            'resourceId' => $this->ledgerD->id,
            'resourceType' => 'Ledger',
        ]);

        $this->assertContains($activity->id, $component->instance()->getActivitiesQuery()->pluck('id')->all());
        $this->assertTrue($component->instance()->canViewContent($activity));
        $component->assertDontSee(__('ledger.activity.restricted_content'));
    }

    /**
     * 添付ファイルの記録も台帳レコードの中身として扱い、フォルダ READ 権限で絞る。
     */
    #[Test]
    public function attached_file_activity_is_gated_by_the_owning_folder(): void
    {
        $this->actingAs($this->adminUser);

        $file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledgerD->id,
            'ledger_define_id' => $this->defineC->id,
        ]);
        $activity = activity()->causedBy($this->adminUser)->performedOn($file)->log('downloaded');
        $activity = CustomActivity::find($activity->id);

        $visibility = app(ActivityContentVisibility::class);

        $this->assertFalse($visibility->canView($activity, $this->adminUser));

        $this->grantReadPermission($this->adminUser, $this->folderB);

        // 判定器は 1 リクエストの中で共有する（scoped。Issue #470）。権限の変更は次のリクエストで効くため、
        // ここでは共有インスタンスを捨てて次のリクエストを模す。
        app()->forgetScopedInstances();

        $this->assertTrue(
            app(ActivityContentVisibility::class)->canView($activity, $this->adminUser->fresh())
        );
    }

    /**
     * 構造の変更は常に見せる。
     *
     * フォルダ、台帳定義、ユーザー、ロール、組織、権限の変更は台帳レコードの中身ではない。
     * かつ活動履歴が唯一の確認手段であり、伏せると組織から確認する手立てが無くなる
     * （2026-08-01 のユーザー合意。実測で Filament の各リソースは変更履歴を持たない）。
     */
    #[Test]
    public function structural_changes_are_always_visible(): void
    {
        $this->actingAs($this->adminUser);

        $visibility = app(ActivityContentVisibility::class);

        // READ 権限を 1 つも与えていない状態で確認する
        foreach ([$this->activityA, $this->activityB, $this->activityC] as $logged) {
            $activity = CustomActivity::find($logged->id);
            $this->assertTrue(
                $visibility->canView($activity, $this->adminUser),
                'フォルダ・台帳定義の変更は常に見せる: activity '.$activity->id
            );
        }

        $userActivity = activity()
            ->causedBy($this->adminUser)
            ->performedOn($this->generalUser)
            ->log('user_updated');

        $this->assertTrue(
            $visibility->canView(CustomActivity::find($userActivity->id), $this->adminUser)
        );
    }

    /**
     * 全体表示モードでも変更内容の列は描画する。
     *
     * 設計書 §3.3 は気づく段で差分を出さないとしていたが、実測で 200 行中 189 行に
     * 実データがあり、列を消すと /notifications で情報が後退した。2026-08-01 に撤回した。
     */
    #[Test]
    public function changes_column_is_rendered_in_overview_mode(): void
    {
        $this->actingAs($this->adminUser);

        Livewire::test(ActivityHistoryDisplay::class)
            ->assertViewHas('headers', function (array $headers) {
                $this->assertContains('changes', array_column($headers, 'key'));

                return true;
            });
    }

    // ------------------------------------------------------------------
    // ADD-11b: 検索記録の検索語
    // ------------------------------------------------------------------

    /**
     * 読めないフォルダを対象にした検索の検索語は、説明フィルタの選択肢に出さない。
     *
     * 検索語は description に含まれ、行の列には出ないが distinct 値として選択肢に並ぶ。
     */
    #[Test]
    public function search_terms_for_unreadable_folders_are_hidden_from_filter_options(): void
    {
        $this->actingAs($this->adminUser);

        $label = $this->recordSearch($this->folderA, '機密案件の見積');

        $options = Livewire::test(ActivityHistoryDisplay::class)
            ->instance()
            ->descriptionOptions
            ->pluck('description')
            ->all();

        $this->assertNotContains($label, $options);
    }

    /**
     * 読めるフォルダを対象にした検索の検索語は選択肢に出す。
     */
    #[Test]
    public function search_terms_for_readable_folders_stay_in_filter_options(): void
    {
        $this->grantReadPermission($this->adminUser, $this->folderA);
        $this->actingAs($this->adminUser);

        $label = $this->recordSearch($this->folderA, '通常案件の見積');

        $options = Livewire::test(ActivityHistoryDisplay::class)
            ->instance()
            ->descriptionOptions
            ->pluck('description')
            ->all();

        $this->assertContains($label, $options);
    }

    /**
     * 複数フォルダを跨ぐ検索は、すべて読める場合にだけ見せる。
     *
     * 一部しか読めない状態で検索語を見せると、読めない側を指した語が漏れる。
     */
    #[Test]
    public function cross_folder_search_requires_read_permission_on_every_folder(): void
    {
        $this->grantReadPermission($this->adminUser, $this->folderE);
        $this->actingAs($this->adminUser);

        $activity = $this->recordSearchActivity([$this->folderE->id, $this->folderA->id], '横断検索');

        $this->assertFalse(
            app(ActivityContentVisibility::class)->canView($activity, $this->adminUser)
        );
    }

    /**
     * 検索記録を 1 件作り、その description（検索語を含むラベル）を返す。
     */
    private function recordSearch(Folder $folder, string $query): string
    {
        return $this->recordSearchActivity([$folder->id], $query)->description;
    }

    /**
     * 検索記録を 1 件作って返す。
     */
    private function recordSearchActivity(array $folderIds, string $query): CustomActivity
    {
        $activity = activity()
            ->causedBy($this->adminUser)
            ->withProperties([
                'conditions' => ['q' => $query, 'f' => $folderIds],
                'result_count' => 3,
            ])
            ->log(SearchHistoryService::EVENT_SEARCHED);

        $activity->forceFill([
            'event' => SearchHistoryService::EVENT_SEARCHED,
            'description' => $query.' / '.Folder::whereIn('id', $folderIds)->pluck('title')->implode(', '),
        ])->save();

        return CustomActivity::find($activity->id);
    }

    /**
     * 変更内容を持つ台帳レコードの活動を 1 件作って返す。
     */
    private function ledgerActivityWithChanges(): CustomActivity
    {
        $activity = activity()
            ->causedBy($this->adminUser)
            ->performedOn($this->ledgerD)
            ->log('updated');

        $activity->forceFill([
            'event' => 'updated',
            'attribute_changes' => [
                'attributes' => ['content' => '{"1":"新しい値"}'],
                'old' => ['content' => '{"1":"古い値"}'],
            ],
        ])->save();

        return CustomActivity::find($activity->id);
    }
}
