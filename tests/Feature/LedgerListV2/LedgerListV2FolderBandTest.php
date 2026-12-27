<?php

namespace Tests\Feature\LedgerListV2;

use App\Livewire\Ledger\V2\IndexManager as IndexManagerV2;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 階層の帯（モック sticky-bands）。連続する台帳のフォルダーが変わる所で、帯が入れ替わる。
 * 同じフォルダーが続くあいだは、帯は 1 つ。台帳の並びは変えない。
 */
class LedgerListV2FolderBandTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private Folder $root;

    private Folder $folderA;

    private Folder $folderB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        Livewire::withoutLazyLoading();

        $this->root = Folder::factory()->create(['parent_id' => null]);
        $this->folderA = Folder::factory()->create(['parent_id' => $this->root->id, 'title' => '全社共通']);
        $this->folderB = Folder::factory()->create(['parent_id' => $this->root->id, 'title' => '営業部']);

        $user = User::factory()->create();
        $this->actingAs($user);
        foreach (['view_ledger_defines', 'ledgerView', 'view_auto_links'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        $user->givePermissionTo(['view_ledger_defines', 'ledgerView', 'view_auto_links']);
    }

    protected function getTablesToTruncate(): array
    {
        return ['folders', 'ledgers', 'ledger_defines', 'tags', 'auto_links', 'personal_access_tokens'];
    }

    private function defineIn(Folder $folder): LedgerDefine
    {
        $define = LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'column_define' => [['id' => 0, 'name' => 'テキスト', 'type' => 'text', 'order' => 1, 'display_level' => 1]],
        ]);
        Ledger::factory()->create([
            'ledger_define_id' => $define->id,
            'content' => [0 => 'record'],
            'tenant_id' => $this->getTenant()->id,
        ]);

        return $define;
    }

    private function html(array $defines, Folder $current): string
    {
        return Livewire::withQueryParams([
            'cf' => $current->id,
            'l' => array_map(fn ($d) => $d->id, $defines),
            'sh' => 'table',
        ])->test(IndexManagerV2::class, ['shape' => 'table'])->html();
    }

    #[Test]
    public function ledgers_in_the_same_folder_share_one_band(): void
    {
        $one = $this->defineIn($this->folderA);
        $two = $this->defineIn($this->folderA);

        $html = $this->html([$one, $two], $this->folderA);

        $this->assertSame(1, substr_count($html, 'data-ll-folder-run="'));
        $this->assertSame(1, substr_count($html, 'data-ll-folderband'));
        $this->assertSame(2, substr_count($html, 'data-ledger-define-section="'));
        $this->assertStringContainsString('全社共通', $html);
    }

    #[Test]
    public function a_band_is_added_where_the_folder_changes(): void
    {
        $inA = $this->defineIn($this->folderA);
        $inB = $this->defineIn($this->folderB);

        $html = $this->html([$inA, $inB], $this->root);

        $this->assertSame(2, substr_count($html, 'data-ll-folder-run="'));
        $this->assertSame(2, substr_count($html, 'data-ll-folderband'));
        // 帯は、台帳の置かれたフォルダーの経路を出す（現在地と対象の帯とは別の部品）。
        $this->assertStringContainsString('全社共通', $html);
        $this->assertStringContainsString('営業部', $html);
        $this->assertStringContainsString('data-ll-folderstrip', $html);
    }

    #[Test]
    public function the_header_keeps_a_path_only_for_a_ledger_outside_the_current_folder(): void
    {
        $inA = $this->defineIn($this->folderA);

        $this->assertStringNotContainsString('data-ll-define-path', $this->html([$inA], $this->folderA));
        $this->assertStringContainsString('data-ll-define-path', $this->html([$inA], $this->root));
    }

    #[Test]
    public function the_compact_sticky_row_is_rendered_for_every_ledger(): void
    {
        $inA = $this->defineIn($this->folderA);

        $html = $this->html([$inA], $this->folderA);

        // 縮小した張り付き（モバイル、案 M1）。操作は ⋯ のメニューにある。
        $this->assertStringContainsString('data-ll-define-mini', $html);
        $this->assertStringContainsString('data-ll-mini-more', $html);
    }
}
