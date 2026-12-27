<?php

namespace Tests\Feature\LedgerListV2;

use App\Enums\WorkflowStatus;
use App\Livewire\Ledger\V2\IndexManager as IndexManagerV2;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Services\Ledger\RecordDisplayName;
use App\Services\Ledger\RecordName;
use Illuminate\Support\Collection;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 台帳リスト再設計 S5（#514）: 識別番号の出し分け（記録の呼び名、モック v15 モバイル）。
 * 識別番号の列（auto_number）の値、無ければ識別番号でない最初の文字列系の列、無ければ台帳名 + の記録。
 * 呼び名は本文と同じ可視性に従う（閲覧できない記録では出さない、隠した列の値を復活させない）。
 */
class RecordDisplayNameTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private Folder $folder;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        Livewire::withoutLazyLoading();

        $this->user = User::factory()->create();
        $root = Folder::factory()->create(['parent_id' => null]);
        $this->folder = Folder::factory()->create(['parent_id' => $root->id]);
        $this->actingAs($this->user);
        foreach (['view_ledger_defines', 'ledgerView', 'view_auto_links'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        $this->user->givePermissionTo(['view_ledger_defines', 'ledgerView', 'view_auto_links']);
    }

    protected function getTablesToTruncate(): array
    {
        return ['folders', 'ledgers', 'ledger_defines', 'auto_links', 'personal_access_tokens'];
    }

    private function defineWith(array $columns, string $title = '受注管理台帳'): LedgerDefine
    {
        return LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'title' => $title,
            'column_define' => $columns,
        ]);
    }

    private function record(LedgerDefine $define, array $content): Ledger
    {
        return Ledger::factory()->create([
            'ledger_define_id' => $define->id,
            'content' => $content,
            'tenant_id' => $this->getTenant()->id,
        ]);
    }

    /** 表示中の列（表示レベル 3、非表示なし）を、記録の define から作る。 */
    private function columns(Ledger $record): Collection
    {
        return collect($record->define->column_define)->sortBy('order')->values();
    }

    #[Test]
    public function it_prefers_the_identifier_column(): void
    {
        $define = $this->defineWith([
            ['id' => 0, 'name' => '件名', 'type' => 'text', 'order' => 1, 'display_level' => 1],
            ['id' => 1, 'name' => '受注番号', 'type' => 'auto_number', 'order' => 2, 'display_level' => 1],
        ]);
        $record = $this->record($define, [0 => '件名の文字', 1 => 'ORDER-2026-0001']);

        $this->assertSame('ORDER-2026-0001', app(RecordDisplayName::class)->forRecord($record, $this->columns($record), '受注管理台帳'));
    }

    #[Test]
    public function it_falls_back_to_the_first_text_column_when_the_identifier_is_empty(): void
    {
        $define = $this->defineWith([
            ['id' => 0, 'name' => '件名', 'type' => 'text', 'order' => 1, 'display_level' => 1],
            ['id' => 1, 'name' => '受注番号', 'type' => 'auto_number', 'order' => 2, 'display_level' => 1],
        ]);
        // 識別番号の列はあるが空の記録。最初の文字の項目を呼び名にする。
        $record = $this->record($define, [0 => '件名の文字']);

        $this->assertSame('件名の文字', app(RecordDisplayName::class)->forRecord($record, $this->columns($record), '受注管理台帳'));
    }

    #[Test]
    public function it_uses_the_user_name_column_when_it_is_the_first_text_column(): void
    {
        $define = $this->defineWith([
            ['id' => 0, 'name' => '担当', 'type' => 'user_name', 'order' => 1, 'display_level' => 1],
            ['id' => 1, 'name' => '件名', 'type' => 'text', 'order' => 2, 'display_level' => 1],
        ], '作業報告台帳');
        $record = $this->record($define, [0 => '田中太郎', 1 => '点検の記録']);

        $this->assertSame('田中太郎', app(RecordDisplayName::class)->forRecord($record, $this->columns($record), '作業報告台帳'));
    }

    #[Test]
    public function it_falls_back_to_the_define_name(): void
    {
        $define = $this->defineWith([
            ['id' => 0, 'name' => '数量', 'type' => 'number', 'order' => 1, 'display_level' => 1],
        ], '在庫台帳');
        $record = $this->record($define, [0 => 5]);

        $this->assertSame(
            __('ledger.v2_grid.record_name', ['define' => '在庫台帳', 'id' => $record->id]),
            app(RecordDisplayName::class)->forRecord($record, $this->columns($record), '在庫台帳')
        );
        $this->assertSame('在庫台帳 #'.$record->id, app(RecordDisplayName::class)->forRecord($record, $this->columns($record), '在庫台帳'));
    }

    #[Test]
    public function describe_returns_the_unnamed_mark_define_title_and_record_id(): void
    {
        $define = $this->defineWith([
            ['id' => 0, 'name' => '数量', 'type' => 'number', 'order' => 1, 'display_level' => 1],
        ], '在庫台帳');
        $record = $this->record($define, [0 => 5]);

        $name = app(RecordDisplayName::class)->describe($record, $this->columns($record), '在庫台帳');

        $this->assertTrue($name->isUnnamed());
        $this->assertNull($name->label);
        $this->assertSame('在庫台帳', $name->defineTitle);
        $this->assertSame((int) $record->id, $name->recordId);
        $this->assertSame('在庫台帳 #'.$record->id, $name->tabTitle());
    }

    #[Test]
    public function a_named_record_has_a_tab_title_that_starts_with_the_name(): void
    {
        $define = $this->defineWith([
            ['id' => 0, 'name' => '受注番号', 'type' => 'auto_number', 'order' => 1, 'display_level' => 1],
        ], '受注管理台帳');
        $record = $this->record($define, [0 => 'ORDER-1']);

        $name = app(RecordDisplayName::class)->describe($record, $this->columns($record), '受注管理台帳');

        $this->assertFalse($name->isUnnamed());
        $this->assertSame('ORDER-1', $name->text());
        $this->assertSame('ORDER-1 - 受注管理台帳', $name->tabTitle());
    }

    #[Test]
    public function the_card_of_an_unnamed_record_shows_only_the_record_id_without_the_define_title(): void
    {
        $define = $this->defineWith([
            ['id' => 0, 'name' => '数量', 'type' => 'number', 'order' => 1, 'display_level' => 1],
        ], '在庫台帳');
        $define->update(['workflow_enabled' => true]);
        $record = $this->record($define, [0 => 5]);
        Ledger::query()->whereKey($record->id)->update(['status' => WorkflowStatus::DRAFT->value]);
        $record->refresh();
        $columns = $this->columns($record);

        $html = (string) $this->blade(
            '<x-ledger-v2.record-card :ledgerRecord="$record" :columns="$columns" :canView="true" defineTitle="在庫台帳" :currentTenantId="$tenant" />',
            ['record' => $record, 'columns' => $columns, 'tenant' => $this->getTenant()->id]
        );

        // 先頭の呼び名の所には # の絵とレコード ID だけが出て、台帳名は重ならない。
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $span = (new \DOMXPath($dom))->query('//span[@data-ll-record-name]')->item(0);
        $this->assertNotNull($span);
        $nameText = preg_replace('/\s+/u', ' ', trim($span->textContent));
        $this->assertSame(__('ledger.v2_grid.record_id').$record->id, $nameText);
    }

    #[Test]
    public function the_record_name_component_shows_define_title_once_in_full_mode_and_never_in_id_mode(): void
    {
        $name = new RecordName(null, '在庫台帳', 4821);

        $this->blade('<x-ledger-v2.record-name :name="$name" mode="full" />', ['name' => $name])
            ->assertSeeInOrder(['在庫台帳', __('ledger.v2_grid.record_id'), '4821']);
        $this->assertSame(1, substr_count((string) $this->blade('<x-ledger-v2.record-name :name="$name" mode="full" />', ['name' => $name]), '在庫台帳'));
        $this->blade('<x-ledger-v2.record-name :name="$name" mode="id" />', ['name' => $name])
            ->assertDontSee('在庫台帳')
            ->assertSee('4821');
    }

    #[Test]
    public function a_hidden_column_is_not_used_as_the_display_name(): void
    {
        $define = $this->defineWith([
            ['id' => 0, 'name' => '件名', 'type' => 'text', 'order' => 1, 'display_level' => 1],
            ['id' => 1, 'name' => '数量', 'type' => 'number', 'order' => 2, 'display_level' => 1],
        ]);
        $record = $this->record($define, [0 => '件名の文字', 1 => 5]);

        // 件名の列を隠した状態。表示中の列だけを渡すと、件名は呼び名に復活しない。
        $visible = $this->columns($record)->reject(fn ($c) => (int) $c->id === 0)->values();

        $this->assertSame(
            __('ledger.v2_grid.record_name', ['define' => '受注管理台帳', 'id' => $record->id]),
            app(RecordDisplayName::class)->forRecord($record, $visible, '受注管理台帳')
        );
    }

    #[Test]
    public function the_card_shows_the_display_name_from_the_eager_loaded_define(): void
    {
        $define = $this->defineWith([
            ['id' => 0, 'name' => '受注番号', 'type' => 'auto_number', 'order' => 1, 'display_level' => 1],
        ], '受注管理台帳');
        $this->record($define, [0 => 'ORDER-2026-0009']);

        Livewire::withQueryParams([
            'f' => [$this->folder->id], 'l' => [$define->id], 'cf' => $this->folder->id, 'sh' => 'card',
        ])->test(IndexManagerV2::class, ['shape' => 'card'])
            ->assertSeeHtml('data-ll-record-name')
            ->assertSee('ORDER-2026-0009');
    }

    #[Test]
    public function the_card_hides_the_display_name_without_view_permission(): void
    {
        // 本文のセルは閲覧権限が無ければ「権限なし」になる。呼び名も同じゲートを通り、値を出さない。
        $define = $this->defineWith([
            ['id' => 0, 'name' => '受注番号', 'type' => 'auto_number', 'order' => 1, 'display_level' => 1],
        ]);
        // record-badges は状態を読むため、この試験の関心の外で状態を持たせる。
        $define->update(['workflow_enabled' => true]);
        $record = $this->record($define, [0 => 'ORDER-SECRET-1']);
        Ledger::query()->whereKey($record->id)->update(['status' => WorkflowStatus::DRAFT->value]);
        $record->refresh();
        $columns = $this->columns($record);

        $this->blade(
            '<x-ledger-v2.record-card :ledgerRecord="$record" :columns="$columns" :canView="false" defineTitle="受注管理台帳" :currentTenantId="$tenant" />',
            ['record' => $record, 'columns' => $columns, 'tenant' => $this->getTenant()->id]
        )
            ->assertDontSee('ORDER-SECRET-1')
            ->assertDontSeeHtml('data-ll-record-name');
    }
}
