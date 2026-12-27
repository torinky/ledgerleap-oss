<?php

namespace Tests\Feature\Livewire\Ledger;

use App\Enums\FolderPermissionType;
use App\Livewire\Ledger\RecordsTable;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tag;
use App\Models\User;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 検索範囲に当たった名前を一覧のヘッダーで強調する(Issue #419 後続)。
 *
 * 強調の規則は絞り込みの規則と同じでなければならない。部分文字列で光らせると、
 * `#日報` が `[DEMO] 営業日報` を光らせ、名前で絞り込まれたように読める。
 * それは #419 で直した `#urgent` が `Urgentcase` に当たる状態と同じ誤解を生む。
 */
class ScopeNameHighlightTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private Folder $root;

    private User $user;

    private Role $role;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->root = Folder::factory()->create(['title' => 'ルート', 'parent_id' => null]);
        $this->user = User::factory()->create();
        $this->role = Role::create(['name' => 'reader-'.uniqid()]);
        $this->user->assignRole($this->role);
        $this->actingAs($this->user);
    }

    private function folder(string $title): Folder
    {
        $folder = Folder::factory()->create(['title' => $title, 'parent_id' => $this->root->id]);

        RoleFolderPermission::create([
            'role_id' => $this->role->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ,
            'modifier_id' => $this->user->id,
        ]);

        return $folder;
    }

    private function defineWithRecord(Folder $folder, string $title): LedgerDefine
    {
        $define = LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'title' => $title,
            'column_define' => [
                ['id' => 0, 'name' => 'Name', 'type' => 'text', 'order' => 1, 'display_level' => 1],
            ],
        ]);

        Ledger::factory()->create([
            'ledger_define_id' => $define->id,
            'content' => $define->normalizeByColumnDefine([0 => 'SagyouKeyword']),
        ]);

        return $define;
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function renderTable(Folder $folder, LedgerDefine $define, string $search, array $extra = []): string
    {
        // RecordsTable は #[Lazy] のため、素の test() ではプレースホルダしか描画されない
        Livewire::withoutLazyLoading();

        return Livewire::test(RecordsTable::class, array_merge([
            'search' => $search,
            'tags' => ['日報'],
            'selectedLedgerDefineIds' => [$define->id],
            'selectedFolderIds' => [$folder->id],
            'currentFolderId' => $folder->id,
            'tenantId' => tenant()->id,
        ], $extra))->html();
    }

    #[Test]
    public function 完全一致で当たったフォルダ名は名前全体が包まれる(): void
    {
        $folder = $this->folder('日報');
        $define = $this->defineWithRecord($folder, '[DEMO] 営業日報');
        Tag::create([
            'name' => '日次報告',
            'folder_id' => $folder->id,
            'ledger_define_id' => $define->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);

        $html = $this->renderTable($folder, $define, '#日報');

        $this->assertStringContainsString('<mark data-scope-hit', $html);
        $this->assertStringContainsString('>日報</mark>', $html);
    }

    #[Test]
    public function 完全一致では当たっていない台帳定義名とタグは包まれない(): void
    {
        // `#日報` はフォルダ「日報」にだけ当たる。台帳定義「[DEMO] 営業日報」と
        // タグ「日次報告」は名前では絞り込んでいないため光ってはならない。
        $folder = $this->folder('日報');
        $define = $this->defineWithRecord($folder, '[DEMO] 営業日報');
        Tag::create([
            'name' => '日次報告',
            'folder_id' => $folder->id,
            'ledger_define_id' => $define->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);

        $html = $this->renderTable($folder, $define, '#日報');

        $this->assertStringNotContainsString('営業<mark', $html);
        $this->assertStringNotContainsString('日次<mark', $html);
        // 名前そのものは今までどおり出ている
        $this->assertStringContainsString('営業日報', $html);
        $this->assertStringContainsString('日次報告', $html);
    }

    #[Test]
    public function 部分一致では台帳定義名の当たった部分が包まれる(): void
    {
        $folder = $this->folder('日報');
        $define = $this->defineWithRecord($folder, '[DEMO] 営業日報');

        $html = $this->renderTable($folder, $define, '#日報', ['useScopePartialMatch' => true]);

        $this->assertStringContainsString('営業<mark', $html);
    }

    #[Test]
    public function 検索範囲を指定していなければ何も包まれない(): void
    {
        $folder = $this->folder('日報');
        $define = $this->defineWithRecord($folder, '[DEMO] 営業日報');

        $html = $this->renderTable($folder, $define, '', ['tags' => []]);

        $this->assertStringNotContainsString('data-scope-hit', $html);
    }
}
