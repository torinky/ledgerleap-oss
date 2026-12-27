<?php

namespace Tests\Feature\Services\Search;

use App\Enums\FolderPermissionType;
use App\Enums\SearchScopeKind;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tag;
use App\Models\User;
use App\Services\Search\SearchScopeCandidateService;
use App\Services\Search\SearchScopeQuery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 検索範囲の一致モード（Issue #419）。
 *
 * `#urgent` が `Urgentcase` フォルダに当たっていた（2026-08-18 実測）。
 * 適用済みの絞り込みは完全一致にし、部分一致は検索オプションの切り替えでのみ戻る。
 * 候補の提示は部分一致のまま変えない（設計 §1 の「断片だけ思い出せる」前提）。
 */
class SearchScopeMatchModeTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private SearchScopeCandidateService $service;

    private Folder $root;

    private User $user;

    private Role $role;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->service = app(SearchScopeCandidateService::class);
        $this->root = Folder::factory()->create(['title' => 'ルート', 'parent_id' => null]);
        $this->user = User::factory()->create();
        $this->role = Role::create(['name' => 'reader-'.uniqid()]);
        $this->user->assignRole($this->role);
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

    private function define(Folder $folder, string $title, ?string $tagName = null): LedgerDefine
    {
        $define = LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'title' => $title,
            'column_define' => [
                ['id' => 0, 'name' => 'Name', 'type' => 'text', 'order' => 1, 'display_level' => 1],
            ],
        ]);

        if ($tagName !== null) {
            Tag::create([
                'name' => $tagName,
                'folder_id' => $folder->id,
                'ledger_define_id' => $define->id,
                'creator_id' => $this->user->id,
                'modifier_id' => $this->user->id,
            ]);
        }

        return $define;
    }

    #[Test]
    public function 完全一致ではタグ名の一部が同じフォルダに当たらない(): void
    {
        $tagged = $this->define($this->folder('作業'), 'AlphaLedger', 'urgent');
        $inNamedFolder = $this->define($this->folder('Urgentcase'), 'DeltaLedger');

        $resolved = $this->service->resolveDefineIds($this->user, 'urgent', false);

        $this->assertContains($tagged->id, $resolved);
        $this->assertNotContains($inNamedFolder->id, $resolved);
    }

    #[Test]
    public function 部分一致に切り替えると従来どおり両方に当たる(): void
    {
        $tagged = $this->define($this->folder('作業'), 'AlphaLedger', 'urgent');
        $inNamedFolder = $this->define($this->folder('Urgentcase'), 'DeltaLedger');

        $resolved = $this->service->resolveDefineIds($this->user, 'urgent', false, true);

        $this->assertContains($tagged->id, $resolved);
        $this->assertContains($inNamedFolder->id, $resolved);
    }

    #[Test]
    public function 完全一致では台帳定義名の一部一致に当たらない(): void
    {
        $folder = $this->folder('作業');
        $exact = $this->define($folder, '営業日報');
        $partial = $this->define($folder, '[DEMO] 営業日報');

        $resolved = $this->service->resolveDefineIds($this->user, '営業日報', false);

        $this->assertContains($exact->id, $resolved);
        $this->assertNotContains($partial->id, $resolved);
    }

    #[Test]
    public function 引用符で包めば空白を含む台帳定義名に当たる(): void
    {
        $folder = $this->folder('作業');
        $spaced = $this->define($folder, '[DEMO] 営業日報');

        $scope = SearchScopeQuery::parse('#"[DEMO] 営業日報"');
        $resolved = $this->service->resolveDefineIdsForQuery($this->user, $scope, false);

        $this->assertSame([$spaced->id], $resolved);
    }

    #[Test]
    public function 完全一致ではフォルダ名の一部一致に当たらない(): void
    {
        $exact = $this->define($this->folder('営業'), 'AlphaLedger');
        $partial = $this->define($this->folder('営業支援'), 'BetaLedger');

        $resolved = $this->service->resolveDefineIds($this->user, '営業', false);

        $this->assertContains($exact->id, $resolved);
        $this->assertNotContains($partial->id, $resolved);
    }

    #[Test]
    public function 候補の提示は完全一致でも部分一致のまま出る(): void
    {
        $folder = $this->folder('作業');
        $this->define($folder, '[DEMO] 営業日報');

        $groups = collect($this->service->candidateGroups($this->user, '営業日報'))
            ->keyBy(fn (array $group) => $group['kind']->value);

        $labels = collect($groups[SearchScopeKind::LedgerDefine->value]['items'] ?? [])
            ->map(fn ($candidate) => $candidate->label)
            ->all();

        $this->assertContains('[DEMO] 営業日報', $labels);
    }

    #[Test]
    public function 種類ごとの解除は完全一致でもトークンを見つける(): void
    {
        $this->define($this->folder('作業'), 'AlphaLedger', 'urgent');

        $matched = $this->service->tokensMatchingKind($this->user, ['urgent'], SearchScopeKind::Tag);

        $this->assertSame(['urgent'], $matched);
    }

    #[Test]
    public function 種類ごとの解除は完全一致では一部一致のトークンを拾わない(): void
    {
        $this->define($this->folder('作業'), 'AlphaLedger', 'urgent');

        $matched = $this->service->tokensMatchingKind($this->user, ['urge'], SearchScopeKind::Tag);

        $this->assertSame([], $matched);
    }
}
