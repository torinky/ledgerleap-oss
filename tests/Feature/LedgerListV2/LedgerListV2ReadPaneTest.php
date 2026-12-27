<?php

namespace Tests\Feature\LedgerListV2;

use App\Livewire\Ledger\V2\IndexManager as IndexManagerV2;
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
 * 記事の「全文」と読むドロワー（#514、#553 S2）。
 *
 * 全文はドロワーが口（GET ledgerV2.recordBodies、variant=reader）から取りに行く。一覧の部品は描き直さず、
 * サーバ（コンポーネント）はドロワーの状態を持たない。「全文」ボタンは合図（ll-open-reader）を送るだけである。
 * 閲覧できない記録を開けないことは口のテスト（RecordBodyEndpointTest）が受ける。
 * 開閉、前後の記録、絞り込み（長文と添付 / すべての項目）は画面側（Alpine）が行う。
 */
class LedgerListV2ReadPaneTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private User $user;

    private Folder $folder;

    private LedgerDefine $define;

    private Ledger $record;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        Livewire::withoutLazyLoading();

        $this->user = User::factory()->create(['email' => 'rp.'.Str::random(8).'@example.com']);
        $root = Folder::factory()->create(['parent_id' => null]);
        $this->folder = Folder::factory()->create(['parent_id' => $root->id]);
        $this->define = LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'column_define' => [
                ['id' => 0, 'name' => '作業記録', 'type' => 'textarea', 'order' => 1, 'display_level' => 1],
                ['id' => 1, 'name' => '添付', 'type' => 'files', 'order' => 2, 'display_level' => 2],
            ],
        ]);
        $this->record = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => "見出し\n本文の長い記録です。"],
            'tenant_id' => $this->getTenant()->id,
        ]);

        $this->actingAs($this->user);
        foreach (['view_ledger_defines', 'view_auto_links'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        $this->user->givePermissionTo(['view_ledger_defines', 'view_auto_links']);
    }

    protected function getTablesToTruncate(): array
    {
        return ['folders', 'ledgers', 'ledger_defines', 'auto_links', 'personal_access_tokens'];
    }

    private function renderPage()
    {
        return Livewire::withQueryParams([
            'f' => [$this->folder->id],
            'l' => [$this->define->id],
            'cf' => $this->folder->id,
        ])->test(IndexManagerV2::class, ['shape' => 'table']);
    }

    #[Test]
    public function the_article_cell_sends_the_open_signal_and_the_page_carries_the_reader_pane(): void
    {
        Gate::before(fn ($user, $ability) => $ability === 'ledgerView' ? true : null);

        $component = $this->renderPage();

        $component->assertStatus(200);

        // 記事セルの「全文」は、サーバへ開かせず、押した記録と列の合図を送る（#553 S2）。
        $component->assertSeeHtml('@click="$dispatch(\'ll-open-reader\', { ledgerId: '.$this->record->id.', columnId: 0 })"');
        // 一覧の部品を往復させる旧い入口は残っていない。
        $component->assertDontSeeHtml('wire:click="openReader(');
        // 読むドロワーの器がページにあり、本文は口から取る。
        $component->assertSeeHtml('id="ll-readpane"');
        $component->assertSeeHtml('data-ll-readpane-body');
        $component->assertSeeHtml('data-ll-reader-url="'.route('ledgerV2.recordBodies', ['tenant' => $this->getTenant()->id]).'"');
        // 前後の記録と絞り込みの 2 択。
        $component->assertSeeHtml('data-ll-readpane-prev');
        $component->assertSeeHtml('data-ll-readpane-full');
        // 一覧も通知の画面と同じく、承認と差し戻しの帯と実行の部品を持つ（出す操作は本文の取得先が権限で決める）。
        $component->assertSeeHtml('ll-reader-action');
        $component->assertSeeHtml('data-ll-readpane-related');
        $component->assertSeeHtml('data-ll-readpane-next');
        $component->assertSeeHtml('data-ll-readpane-filter');
        // 本文は初回の描画に含めない（節は口から取った HTML を差し込む）。
        $component->assertDontSeeHtml('data-ll-reader-list');
    }

    #[Test]
    public function opening_and_moving_the_reader_close_only_the_target_record_row(): void
    {
        Gate::before(fn ($user, $ability) => $ability === 'ledgerView' ? true : null);

        $component = $this->renderPage();

        // 開いたとき（openRecord）も前後送り（go）も、移った先の記録 1 件だけの展開を閉じる（決定 N）。
        $html = $component->html();
        $this->assertSame(2, substr_count($html, "new CustomEvent('ll-close-row', { detail: { id: "));
        // 表の側は、渡された 1 件だけを openIds から外す。全件は閉じない。
        $component->assertSeeHtml('@ll-close-row.window="closeRow($event.detail.id)"');
    }

    #[Test]
    public function the_component_holds_no_server_side_reader_state(): void
    {
        // ドロワーの状態は Alpine が持つ。開く操作と、それを描くサーバの状態は残っていない（§2.8）。
        $this->assertFalse(method_exists(IndexManagerV2::class, 'openReader'));

        foreach (['readerRecordId', 'readerOpenCount', 'readerColumnId'] as $property) {
            $this->assertFalse(property_exists(IndexManagerV2::class, $property), $property.' が残っている');
        }
    }
}
