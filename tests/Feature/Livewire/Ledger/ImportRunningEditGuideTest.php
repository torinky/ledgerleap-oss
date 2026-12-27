<?php

namespace Tests\Feature\Livewire\Ledger;

use App\Enums\FolderPermissionType;
use App\Enums\LedgerImportMode;
use App\Enums\LedgerImportStatus;
use App\Enums\WorkflowStatus;
use App\Livewire\Ledger\Import;
use App\Livewire\Ledger\RecordsTable;
use App\Livewire\Ledger\Show;
use App\Livewire\Ledger\WorkflowActionButtons;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerImportRun;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * #501 スプリント 3: CSV 取り込みの実行中は、編集ボタンと台帳リストが知らせる。
 * ボタンの見た目は案内であって統制ではない（保存の時点の判定はサーバ側。ModifyColumnEditConflictTest）。
 */
class ImportRunningEditGuideTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    protected User $user;

    protected User $importer;

    protected Folder $folder;

    protected LedgerDefine $define;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();
        tenancy()->initialize($this->tenant);
        Livewire::withoutLazyLoading();

        $this->user = User::factory()->create();
        $this->importer = User::factory()->create(['name' => '取り込んだ花子']);

        $role = Role::firstOrCreate(['name' => 'guide-editor', 'guard_name' => 'web']);
        foreach (['view_ledgers', 'update_ledgers', 'create_ledgers'] as $name) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
        }
        $this->user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->folder = Folder::factory()->create();
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $this->folder->id,
            'permission' => FolderPermissionType::WRITE,
            'modifier_id' => $this->user->id,
        ]);
        $this->define = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'folder_id' => $this->folder->id,
            'workflow_enabled' => false,
            'detail_description' => '',
        ]);

        $this->actingAs($this->user);
    }

    private function run_(?LedgerDefine $define = null, LedgerImportStatus $status = LedgerImportStatus::RUNNING): LedgerImportRun
    {
        return LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => ($define ?? $this->define)->id,
            'user_id' => $this->importer->id,
            'mode' => LedgerImportMode::OVERWRITE,
            'original_filename' => 'x.csv',
            'stored_path' => 'imports/csv/x.csv',
            'status' => $status,
            'started_at' => now(),
        ]);
    }

    private function ledgers(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            Ledger::factory()->create([
                'ledger_define_id' => $this->define->id,
                'status' => WorkflowStatus::NONE,
                'content' => ['行'.$i],
            ]);
        }
    }

    private function listHtml(): string
    {
        return Livewire::test(RecordsTable::class, [
            'selectedLedgerDefineIds' => [$this->define->id],
            'currentFolderId' => $this->folder->id,
            'tenantId' => $this->tenant->id,
        ])->html();
    }

    private function importQueries(callable $render): int
    {
        $count = 0;
        // 接続ごとのクエリログは接続の張り直しで途切れるため、全接続を聞く DB::listen で数える
        DB::listen(function ($query) use (&$count) {
            if (str_contains($query->sql, 'ledger_imports')) {
                $count++;
            }
        });
        $render();

        return $count;
    }

    #[Test]
    public function 一覧の編集ボタンは取り込みの実行中に警告の色とツールチップを出し_名前は出さない(): void
    {
        $this->ledgers(2);
        $run = $this->run_();

        $html = $this->listHtml();

        $this->assertStringContainsString(__('ledger.import_edit.running_tip', ['id' => $run->id]), $html);
        $this->assertStringContainsString('edit-link-import-running', $html);
        // 確認のダイアログは行ごとに持たない（レイアウトに 1 つ）
        $this->assertStringNotContainsString('import-edit-confirm-dialog', $html);
        $this->assertStringContainsString('open-import-edit-confirm', $html);
        $this->assertStringNotContainsString('取り込んだ花子', $html);
    }

    #[Test]
    public function 一覧の編集ボタンは取り込みが無ければ従来のリンクのまま(): void
    {
        $this->ledgers(2);
        $this->run_($this->define, LedgerImportStatus::COMPLETED);

        $html = $this->listHtml();

        $this->assertStringNotContainsString('edit-link-import-running', $html);
        $this->assertStringNotContainsString('open-import-edit-confirm', $html);
        $this->assertStringContainsString('/ledger/edit/', $html);
    }

    #[Test]
    public function 一覧の取り込みの問い合わせは行数に比例しない(): void
    {
        $this->run_();
        $this->ledgers(12);

        $html = '';
        $queries = $this->importQueries(function () use (&$html) {
            $html = $this->listHtml();
        });

        // 12 行すべてに編集ボタンが出ていて、それでも台帳定義ごとの引き（定数回）で済む
        $this->assertSame(12, substr_count($html, 'data-testid="edit-link-import-running"'));
        $this->assertGreaterThan(0, $queries);
        $this->assertLessThanOrEqual(2, $queries, '行ごとに ledger_imports を引いている');
    }

    #[Test]
    public function 詳細のワークフローの編集ボタンも取り込みの実行中は確認付きになる(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'status' => WorkflowStatus::NONE,
            'content' => ['x'],
        ]);
        $run = $this->run_();

        $component = Livewire::test(WorkflowActionButtons::class, ['ledgerRecord' => $ledger]);
        $html = $component->html();

        $this->assertStringContainsString('edit-link-import-running', $html);
        $this->assertStringContainsString(__('ledger.import_edit.running_tip', ['id' => $run->id]), $html);

        $run->update(['status' => LedgerImportStatus::COMPLETED]);
        $this->assertStringNotContainsString('edit-link-import-running', Livewire::test(WorkflowActionButtons::class, ['ledgerRecord' => $ledger])->html());
    }

    #[Test]
    public function 編集リンクの部品は今のリンク先とtargetをそのまま持つ(): void
    {
        $html = Blade::render('<x-ledger.edit-link href="/ledger/edit/9" target="ledgerEdit_3" :run-id="42">E</x-ledger.edit-link>');
        $this->assertStringContainsString('ledger\\/edit\\/9', $html);
        $this->assertStringContainsString('ledgerEdit_3', $html);
        $this->assertStringContainsString('btn-warning', $html);

        $plain = Blade::render('<x-ledger.edit-link href="/ledger/edit/9" target="ledgerEdit_3" color="btn-primary">E</x-ledger.edit-link>');
        $this->assertStringContainsString('href="/ledger/edit/9"', $plain);
        $this->assertStringContainsString('target="ledgerEdit_3"', $plain);
        $this->assertStringContainsString('btn-primary', $plain);
        $this->assertStringNotContainsString('btn-warning', $plain);
    }

    #[Test]
    public function 台帳リストの注意は説明が空の定義でも取り込みの実行中だけ出る(): void
    {
        $this->assertSame('', trim((string) $this->define->detail_description));
        $run = $this->run_();

        $html = Blade::render('<x-ledger.import-running-notice :run-id="$id" />', ['id' => $run->id]);
        $this->assertStringContainsString('ledger-import-running-notice', $html);
        $this->assertStringContainsString(__('ledger.import_edit.list_notice', ['id' => $run->id]), $html);

        $html = Blade::render('<x-ledger.import-running-notice :run-id="null" />');
        $this->assertStringNotContainsString('ledger-import-running-notice', $html);
    }

    #[Test]
    public function 台帳リストの定義のカードに注意が出て_説明が空でも出る(): void
    {
        $this->ledgers(1);
        $run = $this->run_();
        $html = $this->listHtml();

        $this->assertStringContainsString('ledger-import-running-notice', $html);
        $this->assertStringContainsString(__('ledger.import_edit.list_notice', ['id' => $run->id]), $html);
        $this->assertSame(1, substr_count($html, 'data-testid="ledger-import-running-notice"'));
    }

    #[Test]
    public function 確認のダイアログはレイアウトに1つだけで_編集ボタンは持たない(): void
    {
        $confirm = Blade::render('<x-ledger.import-edit-confirm />');
        $this->assertSame(1, substr_count($confirm, '<dialog'));

        $buttons = Blade::render('<x-ledger.edit-link href="/a" :run-id="1">A</x-ledger.edit-link><x-ledger.edit-link href="/b" :run-id="1">B</x-ledger.edit-link>');
        $this->assertStringNotContainsString('<dialog', $buttons);
        $this->assertSame(2, substr_count($buttons, 'open-import-edit-confirm'));

        foreach (['layouts.app', 'layouts.appWithDrawer'] as $layout) {
            $this->assertStringContainsString('<x-ledger.import-edit-confirm />', file_get_contents(resource_path('views/'.str_replace('.', '/', $layout).'.blade.php')));
        }
    }

    #[Test]
    public function 台帳リストの見出しに注意が入る(): void
    {
        $run = $this->run_();

        $this->ledgers(1);
        $ledger = Ledger::where('ledger_define_id', $this->define->id)->first();

        $html = Livewire::test(Show::class, ['ledgerId' => $ledger->id])->html();

        $this->assertStringContainsString(__('ledger.import_edit.list_notice', ['id' => $run->id]), $html);
    }

    #[Test]
    public function 取り込みのダイアログは実行の前に編集が止まることを知らせる(): void
    {
        $component = Livewire::test(Import::class, ['ledgerDefineId' => $this->define->id])->call('openModal');

        $component->assertSee(__('ledger.import_edit.import_page_notice'));
    }
}
