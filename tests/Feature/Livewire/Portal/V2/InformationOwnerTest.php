<?php

namespace Tests\Feature\Livewire\Portal\V2;

use App\Enums\FolderPermissionType;
use App\Enums\WorkflowStatus;
use App\Exports\LedgerExport;
use App\Livewire\Ledger\V2\IndexManager;
use App\Livewire\LedgerDefine\V2\DefineEdit;
use App\Livewire\Portal\V2\InformationOwner;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Organization;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\ChangeContactService;
use App\Services\Ledger\ExportCacheService;
use App\Services\UserService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\FakesUnavailableEmbeddingService;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * マイポータルの「あなたが情報オーナーの範囲」（#662）と、台帳リストの「自分の」（#656）。
 * カードの件数、カードから開いた一覧、CSV 出力が、同じレコードになることを、レコードの ID で確かめる。
 */
class InformationOwnerTest extends TestCase
{
    use FakesUnavailableEmbeddingService;
    use RefreshDatabaseWithTenant;

    private const FEATURES = ['view_folders', 'update_folders', 'view_ledger_defines', 'update_ledger_defines', 'view_ledgers', 'view_auto_links'];

    private User $me;

    private User $other;

    private Role $role;

    private Folder $root;

    private Folder $readable;

    private Folder $managed;

    private Folder $hidden;

    /** @var array<string, LedgerDefine> */
    private array $defines = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeUnavailableEmbeddingService();
        $this->setUpRefreshDatabaseWithTenant();
        config(['ledgerleap.features.ledger_v2' => true]);
        $this->tenant = $this->getTenant();

        foreach (self::FEATURES as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $this->role = Role::findOrCreate('owner-role', 'web')->givePermissionTo(self::FEATURES);
        $this->me = User::factory()->create(['name' => '編集一郎'])->assignRole($this->role);
        $this->other = User::factory()->create(['name' => '佐藤次郎']);

        $this->root = $this->makeFolder('/', null);
        $this->readable = $this->makeFolder('報告書', $this->root);
        $this->managed = $this->makeFolder('設備点検', $this->root);
        $this->hidden = $this->makeFolder('人事', $this->root);
        $this->grant($this->role, $this->readable, FolderPermissionType::READ);
        $this->grant($this->role, $this->managed, FolderPermissionType::ADMIN);

        $this->defines = [
            'daily' => $this->makeDefine('日報', $this->readable),
            'patrol' => $this->makeDefine('安全パトロール表', $this->readable),
            'check' => $this->makeDefine('設備点検表', $this->managed),
            'monthly' => $this->makeDefine('月次点検表', $this->managed),
            'secret' => $this->makeDefine('評価シート', $this->hidden),
            'none' => $this->makeDefine('自分の無い台帳', $this->readable),
        ];
        $this->actingAs($this->me);
    }

    protected function getTablesToTruncate(): array
    {
        return ['folders', 'ledgers', 'ledger_defines', 'auto_links'];
    }

    private function makeFolder(string $title, ?Folder $parent): Folder
    {
        $folder = Folder::make(['title' => $title, 'tenant_id' => $this->tenant->id, 'creator_id' => $this->other->id, 'modifier_id' => $this->other->id]);
        $parent ? $folder->appendToNode($parent->refresh())->save() : $folder->saveAsRoot();

        return $folder;
    }

    private function makeDefine(string $title, Folder $folder, ?User $creator = null, bool $marked = false): LedgerDefine
    {
        return LedgerDefine::factory()->create([
            'title' => $title,
            'folder_id' => $folder->id,
            'creator_id' => ($creator ?? $this->other)->id,
            'modifier_id' => $this->other->id,
            'column_define' => [
                ['id' => 0, 'name' => '件名', 'type' => 'text', 'order' => 1, 'display_level' => 1],
                ['id' => 1, 'name' => '点検番号', 'type' => 'text', 'order' => 2, 'display_level' => 1, 'disclose_identity' => $marked],
            ],
        ]);
    }

    private function grant(Role $role, Folder $folder, FolderPermissionType $permission): void
    {
        RoleFolderPermission::create(['role_id' => $role->id, 'folder_id' => $folder->id, 'permission' => $permission, 'modifier_id' => $this->other->id]);
        $this->flush();
    }

    private function flush(): void
    {
        app(UserService::class)->flushAllUserPermissionsCache();
        app(UserService::class)->clearFolderPermissionCache();
    }

    private function makeRecord(string $define, User $creator, User $modifier, string $text = '通常', WorkflowStatus $status = WorkflowStatus::NONE): Ledger
    {
        return Ledger::factory()->create([
            'ledger_define_id' => $this->defines[$define]->id,
            'tenant_id' => $this->tenant->id,
            'content' => [0 => $text, 1 => Str::random(6)],
            'status' => $status,
            'creator_id' => $creator->id,
            'modifier_id' => $modifier->id,
        ]);
    }

    /** 台帳ごとに、自分の（作った、変えた、両方）と、ほかの人だけのレコードを混ぜる。 @return array<string, list<int>> 読める自分のレコードの ID */
    private function seedRecords(): array
    {
        $mine = [
            'daily' => [$this->makeRecord('daily', $this->me, $this->other)->id, $this->makeRecord('daily', $this->other, $this->me)->id, $this->makeRecord('daily', $this->me, $this->me)->id],
            'patrol' => [$this->makeRecord('patrol', $this->me, $this->me)->id],
            'check' => [$this->makeRecord('check', $this->me, $this->me)->id, $this->makeRecord('check', $this->other, $this->me)->id],
            'monthly' => [$this->makeRecord('monthly', $this->me, $this->other)->id, $this->makeRecord('monthly', $this->me, $this->me)->id, $this->makeRecord('monthly', $this->me, $this->me)->id, $this->makeRecord('monthly', $this->me, $this->me)->id],
        ];
        foreach (['daily', 'check', 'secret', 'none'] as $define) {
            $this->makeRecord($define, $this->other, $this->other);
        }
        // 読めない台帳: 作ったものが 2 件、直近で変えただけのものが 1 件。
        $this->makeRecord('secret', $this->me, $this->other, '見せない値');
        $this->makeRecord('secret', $this->me, $this->me, '見せない値');
        $this->makeRecord('secret', $this->other, $this->me, '見せない値');

        return $mine;
    }

    /** 数え終えたカード。遅れて出す設定は 1 回の描画で元に戻るので、開くたびに外す。 */
    private function card(?User $user = null)
    {
        return Livewire::withoutLazyLoading()->actingAs($user ?? $this->me)->test(InformationOwner::class);
    }

    /** カードのリンクの URL を、台帳リストで開く。 */
    private function openList(string $url, array $extra = [])
    {
        $path = parse_url($url, PHP_URL_PATH);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $params = preg_match('#/ledger-v2/define/(\d+)$#', $path, $m) ? ['defineId' => (int) $m[1]] : [];

        return Livewire::withQueryParams($extra + $query + ['pp' => 100, 'sh' => 'table'])->test(IndexManager::class, $params);
    }

    /** @return list<int> */
    private function listedIds($list): array
    {
        return collect($list->instance()->listPage->records->items())->pluck('id')->sort()->values()->all();
    }

    /** 一覧に出た台帳の CSV を、一覧が渡す条件で全部引く。 @return list<int> */
    private function exportedIds($list): array
    {
        $options = ExportCacheService::normalizeOptions($list->instance()->exportSearchOptions);

        return collect($list->instance()->listPage->defineCounts)->keys()->flatMap(fn (int $id) => (new LedgerExport(
            $id, $list->instance()->keywords, $list->instance()->filter, collect(LedgerDefine::find($id)->column_define),
            useSynonym: $options['use_synonym'], useTechnicalTerm: $options['use_technical_term'],
            filterStatus: $options['status'], period: $options['period'] ?? '', ownerId: $options['owner_id'] ?? null,
        ))->query()->pluck('id'))->sort()->values()->all();
    }

    #[Test]
    public function the_card_the_list_and_the_csv_hold_the_same_records(): void
    {
        $mine = $this->seedRecords();
        $all = collect($mine)->flatten()->sort()->values()->all();

        $card = $this->card();
        $card->assertSet('recordTotal', count($all))
            ->assertSet('unreadableTotal', 2)
            ->call('openList', 'records')
            // 読めなくなったレコードは、件数だけ。台帳の名前も値も出さない。
            ->assertDontSee('評価シート')->assertDontSee('見せない値')->assertDontSee('人事');
        $records = collect($card->instance()->listPage['sections'])->flatMap(fn (array $section) => $section['items']);
        $this->assertSame(count($all), $records->sum('count'));
        $this->assertCount(4, $records);

        $allUrl = route('ledgerV2.index', ['tenant' => $this->tenant->id, 'mine' => 1]);
        $card->assertSeeHtml('href="'.e($allUrl).'"');
        $list = $this->openList($allUrl);
        $this->assertSame($all, $this->listedIds($list));
        // 帯の対象の台帳の数も、全部から出していることを示す（外している台帳は無い）。
        $list->assertDontSeeHtml('data-ll-strip-excluded');
        $this->assertSame($list->viewData('railScope')['total'], $list->viewData('railScope')['included']);
        $this->assertSame($all, $this->exportedIds($list));

        foreach ($records as $row) {
            $key = array_search($row['id'], array_map(fn ($d) => $d->id, $this->defines), true);
            $expected = collect($mine[$key])->sort()->values()->all();
            $list = $this->openList($row['url']);
            $this->assertSame($expected, $this->listedIds($list), $row['name']);
            $this->assertSame($expected, $this->exportedIds($list), $row['name']);
            $this->assertSame($row['count'], count($expected));
        }
    }

    #[Test]
    public function the_list_and_the_csv_stay_the_same_when_other_conditions_remain(): void
    {
        $this->seedRecords();
        $draft = [
            $this->makeRecord('daily', $this->me, $this->me, '残業', WorkflowStatus::DRAFT)->id,
            $this->makeRecord('check', $this->other, $this->me, '残業', WorkflowStatus::DRAFT)->id,
        ];
        $this->makeRecord('check', $this->other, $this->other, '残業', WorkflowStatus::DRAFT);
        $this->makeRecord('secret', $this->me, $this->me, '残業', WorkflowStatus::DRAFT);
        sort($draft);
        $url = route('ledgerV2.index', ['tenant' => $this->tenant->id, 'mine' => 1]);

        $list = $this->openList($url, ['status' => WorkflowStatus::DRAFT->value]);
        $this->assertSame($draft, $this->listedIds($list));
        $this->assertSame($draft, $this->exportedIds($list));

        // 台帳を名指した道でも、残っている条件と重ねて絞る。
        $list = $this->openList(route('ledgerV2.byDefine', ['tenant' => $this->tenant->id, 'defineId' => $this->defines['check']->id, 'mine' => 1]), ['status' => WorkflowStatus::DRAFT->value]);
        $this->assertSame([$draft[1]], $this->listedIds($list));
        $this->assertSame([$draft[1]], $this->exportedIds($list));

        // 前の画面で条件を付けていても、カードの道は、自分のレコードだけの条件で開く。
        $this->assertCount(12, $this->listedIds($this->openList($url)));
    }

    #[Test]
    public function an_empty_selection_without_mine_is_still_empty(): void
    {
        $this->seedRecords();
        $list = Livewire::withQueryParams(['pp' => 100, 'sh' => 'table'])->test(IndexManager::class);
        $this->assertSame([], $list->instance()->listTargets['ids']);

        $this->assertCount(10, $this->listedIds($list->set('mine', true)));
        $this->assertSame([], $list->set('mine', false)->instance()->listTargets['ids']);
    }

    #[Test]
    public function people_without_any_range_get_no_card_and_a_single_kind_shows_only_that_kind(): void
    {
        $card = $this->card($this->other);
        $card->assertSeeHtml('情報オーナー: 範囲 defines')->assertDontSeeHtml('情報オーナー: 範囲 folders');

        $viewer = User::factory()->create();
        $this->card($viewer)
            ->assertDontSeeHtml('portal-owner')->assertDontSee(__('ledger.portal_v2.owner.title'));
        $this->assertStringContainsString('hidden', $this->card($viewer)->html());
    }

    #[Test]
    public function folders_count_only_explicit_management_and_list_the_same_managers_as_the_contacts(): void
    {
        $child = $this->makeFolder('第2工場', $this->managed);
        $org = Organization::factory()->create(['name' => '製造部']);
        $org->assignRole($this->role);
        $viaOrg = User::factory()->create(['name' => '組織三郎', 'email' => 'via-org@example.com']);
        $viaOrg->organizations()->attach($org->id, ['is_primary' => true]);
        // 管理の段でも、フォルダーを変える機能権限が無ければ、問い合わせ先に載らない。
        $weak = Role::findOrCreate('weak-admin', 'web');
        $weakUser = User::factory()->create(['name' => '機能なし'])->assignRole($weak);
        $this->grant($weak, $this->managed, FolderPermissionType::ADMIN);

        $service = app(ChangeContactService::class);
        $folders = Folder::query()->whereIn('id', [$this->readable->id, $this->managed->id, $child->id])->get()->toBase();
        $managers = $service->managers($folders);
        foreach ($folders as $folder) {
            $expected = $service->units($folder)[0]['holders']->filter(fn ($h) => $h->level === FolderPermissionType::ADMIN)->pluck('user.id')->sort()->values()->all();
            $this->assertSame($expected, $managers[$folder->id]->pluck('id')->sort()->values()->all(), $folder->title);
        }

        $card = $this->card()
            ->assertSet('folderTotal', 2)
            ->call('openPeople', $child->id)->assertSet('showPeople', true)
            ->assertSee('組織三郎')->assertDontSee('機能なし');
        // 管理していないフォルダーの ID を送っても開かない。
        $card->set('showPeople', false)->call('openPeople', $this->hidden->id)->assertSet('showPeople', false);

        $this->card($weakUser)->assertSet('folderTotal', 0);
        $admin = User::factory()->create()->assignRole(Role::findOrCreate(Role::SUPER_ADMIN, 'web'));
        $this->card($admin)->assertSet('folderTotal', 0);
    }

    #[Test]
    public function the_managers_of_unreadable_records_are_shown_without_the_place(): void
    {
        $this->seedRecords();
        $keeper = Role::findOrCreate('keeper', 'web')->givePermissionTo('update_folders');
        User::factory()->create(['name' => '人事花子', 'email' => 'keeper@example.com'])->assignRole($keeper);
        $this->grant($keeper, $this->hidden, FolderPermissionType::ADMIN);

        $this->card()
            ->call('openUnreadablePeople')
            ->assertSee('人事花子')->assertSeeHtml('mailto:keeper@example.com"')
            ->assertDontSee('評価シート')->assertDontSee('見せない値')->assertDontSeeHtml('/folder/'.$this->hidden->id);
    }

    #[Test]
    public function the_dialog_filters_sorts_and_pages(): void
    {
        foreach (range(1, 53) as $i) {
            $this->makeDefine('台帳'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), $i <= 2 ? $this->managed : $this->readable, $this->me);
        }

        $card = $this->card()->assertSet('defineTotal', 53)
            ->call('openList', 'defines')->assertSee('50/53件を表示')
            ->call('more')->assertSee('53/53件を表示')->assertDontSee('さらに50件を表示');
        // 親フォルダーの名前でも絞り込める。区切りの件数は、絞り込んだ後の数。
        $card->set('query', '設備点検')->assertSee('2/2件を表示');
        $this->assertSame([['設備点検', 2]], array_map(fn ($s) => [$s['name'], $s['count']], $card->instance()->listPage['sections']));
        $card->set('sort', 'name');
        $this->assertSame(['台帳01', '台帳02'], array_column($card->instance()->listPage['sections'][0]['items'], 'name'));
        $card->set('query', '無い名前')->assertSee(__('ledger.portal_v2.owner.list_empty'));
    }

    #[Test]
    public function a_marked_column_opens_that_column_in_the_settings(): void
    {
        $this->makeDefine('検査成績書', $this->managed, $this->me, marked: true);
        $readOnly = $this->makeDefine('月報', $this->readable, $this->me, marked: true);

        $card = $this->card()->assertSet('markTotal', 2)->call('openList', 'marks');
        $marks = collect($card->instance()->listPage['sections'])->flatMap(fn (array $section) => $section['items'])->pluck('url', 'name');
        $this->assertNull($marks[$readOnly->title.'の点検番号']);
        $this->assertStringEndsWith('?column=1', $marks['検査成績書の点検番号']);

        $define = LedgerDefine::query()->where('title', '検査成績書')->sole();
        Livewire::withQueryParams(['column' => '1'])->test(DefineEdit::class, ['ledgerDefineId' => $define->id])->assertSet('selectedId', 1);
        Livewire::withQueryParams(['column' => '99'])->test(DefineEdit::class, ['ledgerDefineId' => $define->id])->assertSet('selectedId', 0);
    }

    #[Test]
    public function the_number_of_queries_does_not_grow_with_folders_or_defines(): void
    {
        $count = function (): int {
            $this->flush();
            $this->actingAs($this->me->fresh());
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->card()->call('openList', 'folders');
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        foreach (range(1, 4) as $i) {
            $this->makeFolder('子'.$i, $this->managed);
            $this->defines['few'.$i] = $this->makeDefine('枠'.$i, $this->managed, $this->me, marked: true);
            $this->makeRecord('few'.$i, $this->me, $this->me);
        }
        // 1 回目は、権限の表など、量と関係の無い読み込みが混ざる。
        $count();
        $few = $count();
        foreach (range(5, 16) as $i) {
            $this->makeFolder('子'.$i, $this->managed);
            $this->defines['many'.$i] = $this->makeDefine('枠'.$i, $this->managed, $this->me, marked: true);
            $this->makeRecord('many'.$i, $this->me, $this->me);
        }

        $this->assertGreaterThan(10, $few);
        $this->assertSame($few, $count());
    }
}
