<?php

namespace Tests\Feature\LedgerListV2;

use App\Livewire\Ledger\V2\IndexManager as IndexManagerV2;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 台帳リスト再設計 S5（#514）: 台帳ヘッダの CSV エクスポートとインポート（§1.2 の .dh-act）。
 *
 * 旧一覧（components/ledgerDefine/header.blade.php）と同じ出し分けを新一覧の台帳ヘッダで行う。
 * エクスポートは閲覧権限（ledgerView）、インポートは作成権限（ledgerCreate）で出し分け、
 * 権限が無いときは既存のツールチップを付けた無効なボタンを出す。
 */
class LedgerListV2HeaderCsvTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private Folder $folder;

    private LedgerDefine $define;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        Livewire::withoutLazyLoading();

        $tenant = $this->getTenant();
        $this->user = User::factory()->create();
        $root = Folder::factory()->create(['parent_id' => null]);
        $this->folder = Folder::factory()->create(['parent_id' => $root->id]);
        $this->define = LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'column_define' => [
                ['id' => 0, 'name' => 'テキスト', 'type' => 'text', 'order' => 1, 'display_level' => 1],
            ],
        ]);

        $this->actingAs($this->user);
        foreach (['view_ledger_defines', 'view_auto_links'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        $this->user->givePermissionTo(['view_ledger_defines', 'view_auto_links']);

        Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => 'record one'],
            'tenant_id' => $tenant->id,
        ]);
    }

    protected function getTablesToTruncate(): array
    {
        return ['folders', 'ledgers', 'ledger_defines', 'tags', 'auto_links', 'personal_access_tokens'];
    }

    private function renderPage(): Testable
    {
        return Livewire::withQueryParams([
            'f' => [$this->folder->id], 'l' => [$this->define->id], 'cf' => $this->folder->id, 'sh' => 'table',
        ])->test(IndexManagerV2::class, ['shape' => 'table']);
    }

    #[Test]
    public function export_and_import_components_render_with_their_permissions(): void
    {
        Gate::before(fn ($user, $ability) => in_array($ability, ['ledgerView', 'ledgerCreate'], true) ? true : null);

        $component = $this->renderPage();
        // エクスポートは閲覧権限があれば、共有の Export コンポーネントを描く。
        $component->assertSeeLivewire('ledger.export');
        // インポートは作成権限があれば、共有の Import コンポーネントを描く。
        $component->assertSeeLivewire('ledger.v2.import-drawer');

        // 権限があるので、無効なフォールバックは出さない。
        $html = $component->html();
        $this->assertStringNotContainsString('data-tip="'.__('ledger.not_allow_view').'"', $html);
        $this->assertStringNotContainsString('data-tip="'.__('ledger.not_allow_create').'"', $html);
    }

    #[Test]
    public function export_shows_disabled_fallback_without_view_permission(): void
    {
        Gate::before(fn ($user, $ability) => match ($ability) {
            'ledgerView' => false,
            'ledgerCreate' => true,
            default => null,
        });

        $component = $this->renderPage();
        // 閲覧権限が無いので、エクスポートは無効なボタンとツールチップになる。
        $component->assertDontSeeLivewire('ledger.export');
        $html = $component->html();
        $this->assertStringContainsString('data-tip="'.__('ledger.not_allow_view').'"', $html);
        $this->assertStringContainsString(__('ledger.export_csv'), $html);
        // 作成権限はあるので、インポートはコンポーネントを描く。
        $component->assertSeeLivewire('ledger.v2.import-drawer');
    }

    #[Test]
    public function import_shows_disabled_fallback_without_create_permission(): void
    {
        Gate::before(fn ($user, $ability) => match ($ability) {
            'ledgerView' => true,
            'ledgerCreate' => false,
            default => null,
        });

        $component = $this->renderPage();
        // 作成権限が無いので、インポートは無効なボタンとツールチップになる。
        $component->assertDontSeeLivewire('ledger.v2.import-drawer');
        $html = $component->html();
        $this->assertStringContainsString('data-tip="'.__('ledger.not_allow_create').'"', $html);
        $this->assertStringContainsString(__('ledger.import_entry.button'), $html);
        // 閲覧権限はあるので、エクスポートはコンポーネントを描く。
        $component->assertSeeLivewire('ledger.export');
    }
}
