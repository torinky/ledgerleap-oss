<?php

namespace Tests\Feature\LedgerListV2;

use App\Livewire\Ledger\V2\IndexManager as IndexManagerV2;
use App\Models\AttachedFile;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 台帳リスト再設計 S5（#514）: 新一覧のページ送りと 1 ページの件数。
 * 送りは Livewire の往復で効き、条件が変わると 1 ページ目へ戻り、件数カードは確定の合図を受ける。
 */
class LedgerListV2PagingTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private Folder $folder;

    private LedgerDefine $define;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        Livewire::withoutLazyLoading();

        $tenant = $this->getTenant();
        $user = User::factory()->create(['email' => 'pg.'.Str::random(8).'@example.com']);
        $root = Folder::factory()->create(['parent_id' => null]);
        $this->folder = Folder::factory()->create(['parent_id' => $root->id]);
        $this->define = LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'column_define' => [
                ['id' => 0, 'name' => 'テキスト', 'type' => 'text', 'order' => 1, 'display_level' => 1],
            ],
        ]);

        $this->actingAs($user);
        foreach (['view_ledger_defines', 'ledgerView', 'view_auto_links'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        $user->givePermissionTo(['view_ledger_defines', 'ledgerView', 'view_auto_links']);

        foreach (range(1, 23) as $i) {
            Ledger::factory()->create([
                'ledger_define_id' => $this->define->id,
                'content' => [0 => ($i <= 13 ? 'common-term ' : 'other ').$i],
                'tenant_id' => $tenant->id,
            ]);
        }
    }

    protected function getTablesToTruncate(): array
    {
        return ['folders', 'ledgers', 'ledger_defines', 'auto_links', 'personal_access_tokens'];
    }

    /** @return array<int, int> */
    private function shownIds(string $html): array
    {
        preg_match_all('/id="ledger-row-(\d+)"/', $html, $m);

        return array_values(array_unique(array_map('intval', $m[1])));
    }

    private function v2(array $extra = [])
    {
        $params = $extra + ['f' => [$this->folder->id], 'l' => [$this->define->id], 'cf' => $this->folder->id, 'pp' => 10, 'sh' => 'table'];

        return Livewire::withQueryParams($params)->test(IndexManagerV2::class, ['shape' => 'table']);
    }

    #[Test]
    public function the_pager_shows_the_range_and_moves_between_pages(): void
    {
        $component = $this->v2();
        $first = $this->shownIds($component->html());

        $component->assertSeeHtml('data-ll-pager')
            ->assertSee('23件中1〜10件目')
            ->assertSeeHtml('aria-label="'.__('ledger.pager.page', ['page' => 3]).'"');
        $this->assertCount(10, $first);

        $component->call('nextPage', 'page');
        $second = $this->shownIds($component->html());

        $this->assertCount(10, $second);
        $this->assertEmpty(array_intersect($first, $second), '2 ページ目に 1 ページ目の記録が出ている');
        $component->assertSee(__('ledger.pager.range', ['total' => 23, 'from' => 11, 'to' => 20]));

        $component->call('gotoPage', 3, 'page');
        $this->assertCount(3, $this->shownIds($component->html()));
    }

    #[Test]
    public function the_page_from_the_url_is_kept_on_the_first_render(): void
    {
        $this->v2(['page' => 2])
            ->assertSee(__('ledger.pager.range', ['total' => 23, 'from' => 11, 'to' => 20]));
    }

    #[Test]
    public function changing_the_page_size_returns_to_the_first_page(): void
    {
        $component = $this->v2();
        $component->call('gotoPage', 2, 'page');

        $component->set('perPage', 25);

        $this->assertSame(1, $component->instance()->getPage());
        $this->assertCount(23, $this->shownIds($component->html()));
        $component->assertDontSeeHtml('aria-label="'.__('ledger.pager.next').'"');
    }

    #[Test]
    public function changing_the_conditions_returns_to_the_first_page_and_recounts(): void
    {
        $component = $this->v2();
        $component->call('gotoPage', 2, 'page');

        $component->set('search', 'common-term');

        $this->assertSame(1, $component->instance()->getPage());
        $component->assertSet('totalRecords', 13)
            ->assertSee(__('ledger.pager.range', ['total' => 13, 'from' => 1, 'to' => 10]));
    }

    #[Test]
    public function the_count_card_receives_the_settled_signal_on_every_render(): void
    {
        $component = $this->v2();
        $component->assertDispatched('ledger-records-count-settled', total: 23);

        // ページ送りでは条件が変わらないので数え直さず、既知の件数で確定を返す。
        $component->call('nextPage', 'page')
            ->assertDispatched('ledger-records-count-settled', total: 23)
            ->assertSet('totalRecordsLoaded', true);
    }

    #[Test]
    public function the_count_is_reused_until_a_record_is_stored(): void
    {
        $component = $this->v2();
        Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => 'added later'],
            'tenant_id' => $this->getTenant()->id,
        ]);

        // 条件は同じなので数え直さない。保存の合図で数え直す。
        $component->call('nextPage', 'page')->assertSet('totalRecords', 23);
        $component->dispatch('ledgerStored')->assertSet('totalRecords', 24);
    }

    #[Test]
    public function a_count_written_by_the_client_is_not_trusted(): void
    {
        $component = $this->v2();

        $component->set('totalRecords', 1000000000)->call('nextPage', 'page');

        $component->assertSet('totalRecords', 23)
            ->assertSee('23件中11〜20件目')
            ->assertDontSeeHtml('aria-label="'.__('ledger.pager.page', ['page' => 4]).'"');
    }

    #[Test]
    public function an_unknown_page_size_falls_back_to_the_default(): void
    {
        $this->v2(['pp' => 7])->assertSet('perPage', 100);
        $this->v2()->set('perPage', 0)->assertSet('perPage', 100);
        $this->v2()->set('perPage', -5)->assertSet('perPage', 100);
    }

    #[Test]
    public function a_page_beyond_the_last_shows_the_first_page(): void
    {
        $component = $this->v2(['page' => 9]);

        $this->assertSame(1, $component->instance()->getPage());
        $this->assertCount(10, $this->shownIds($component->html()));
        $component->assertSee('23件中1〜10件目');
    }

    #[Test]
    public function a_page_beyond_the_last_still_delivers_the_search_scope_facets(): void
    {
        $component = $this->v2(['page' => 9, 'q' => 'common-term']);

        $this->assertSame(1, $component->instance()->getPage());
        $component->assertSet('totalRecords', 13)
            ->assertSet('listCountSignature', fn ($signature) => $signature !== '');
        $this->assertNotEmpty($component->get('scopeFacets'), '範囲外のページからの取り直しでファセットが届いていない');
    }

    #[Test]
    public function folding_a_define_keeps_the_current_page(): void
    {
        // たたむのは見た目だけで、件数とページの区切りを変えない（決定 11）。
        $component = $this->v2(['page' => 2]);

        $component->call('setFold', $this->define->id, true);

        $this->assertSame(2, $component->instance()->getPage());
        $component->assertSet('totalRecords', 23)->assertSee('23件中11〜20件目');
    }

    #[Test]
    public function the_file_inspector_selection_highlights_the_record(): void
    {
        $component = $this->v2();
        $ledger = Ledger::query()->findOrFail($this->shownIds($component->html())[0]);
        $file = AttachedFile::factory()->create([
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $this->define->id,
            'column_id' => 0,
            'tenant_id' => $this->getTenant()->id,
        ]);

        $component->assertSeeHtml('file-inspector-ledger-v2-drawer');

        $component->dispatch('file-inspector-selection-changed', selectedFileId: $file->id, selectedColumnId: null, isOpen: true)
            ->assertSet('selectedFileId', $file->id)
            ->assertSet('selectedLedgerId', $ledger->id)
            ->assertSet('selectedColumnId', 0)
            ->assertDispatched('file-inspector-selection-applied', selectedFileId: $file->id, selectedLedgerId: $ledger->id, selectedColumnId: 0, isOpen: true);
        // 選択では描き直さない（強調は画面側）。次に描き直したときはサーバが同じ強調を出す。
        $component->call('$refresh');
        $this->assertMatchesRegularExpression('/id="ledger-row-'.$ledger->id.'"[^>]*class="[^"]*ring-2 ring-primary\/40/s', $component->html());

        // 選択を外す。存在しない添付は記録に結び付かない。
        $component->dispatch('file-inspector-selection-changed', selectedFileId: null, selectedColumnId: null, isOpen: false)
            ->assertSet('selectedLedgerId', null)
            ->assertDispatched('file-inspector-selection-applied', selectedFileId: null, selectedLedgerId: null, selectedColumnId: null, isOpen: false);
        $component->dispatch('file-inspector-selection-changed', selectedFileId: 999999, selectedColumnId: null, isOpen: true)
            ->assertSet('selectedLedgerId', null);
    }

    #[Test]
    public function the_selected_record_is_highlighted_in_the_card_shape(): void
    {
        $component = Livewire::withQueryParams(['f' => [$this->folder->id], 'l' => [$this->define->id], 'cf' => $this->folder->id, 'pp' => 10, 'sh' => 'card'])
            ->test(IndexManagerV2::class, ['shape' => 'card']);
        preg_match('/id="ledger-card-(\d+)"/', $component->html(), $m);
        $ledgerId = (int) $m[1];
        $file = AttachedFile::factory()->create([
            'ledger_id' => $ledgerId, 'ledger_define_id' => $this->define->id, 'column_id' => 0, 'tenant_id' => $this->getTenant()->id,
        ]);

        $component->dispatch('file-inspector-selection-changed', selectedFileId: $file->id, selectedColumnId: null, isOpen: true)->call('$refresh');

        $this->assertMatchesRegularExpression('/<article class="[^"]*ring-2 ring-primary\/40[^"]*"\s+wire:key="ll-card-'.$ledgerId.'"/', $component->html());
    }

    #[Test]
    public function the_duplicate_link_is_shown_only_to_users_who_can_create_records(): void
    {
        // 権限が無ければ出さない（詳細画面と同じ条件）。
        $this->v2()->assertDontSeeHtml('data-ll-duplicate');

        Gate::before(fn ($user, $ability) => $ability === 'ledgerCreate' ? true : null);
        $component = $this->v2();
        $ledgerId = $this->shownIds($component->html())[0];

        $component->assertSeeHtml('data-ll-duplicate')
            ->assertSeeHtml(route('ledger.duplicate', ['tenant' => $this->getTenant()->id, 'ledgerId' => $ledgerId]));
        Livewire::withQueryParams(['f' => [$this->folder->id], 'l' => [$this->define->id], 'cf' => $this->folder->id, 'pp' => 10, 'sh' => 'card'])
            ->test(IndexManagerV2::class, ['shape' => 'card'])
            ->assertSeeHtml('data-ll-duplicate');
    }
}
