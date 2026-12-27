<?php

namespace Tests\Feature\Services\Ledger;

use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Services\Ledger\LedgerListQuery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 台帳リストの共有クエリ（#511）。旧一覧と新一覧が同じ範囲を引くための取り決めを固定する。
 */
class LedgerListQueryTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    /** @var array<int, int> */
    private array $defineIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $user = User::factory()->create();
        $root = Folder::factory()->create(['parent_id' => null]);
        $folder = Folder::factory()->create(['parent_id' => $root->id]);
        $this->defineIds = LedgerDefine::factory()->count(3)->create([
            'folder_id' => $folder->id,
            'creator_id' => $user->id,
            'modifier_id' => $user->id,
        ])->pluck('id')->all();
    }

    #[Test]
    public function selected_ids_are_used_when_present(): void
    {
        $result = app(LedgerListQuery::class)->resolveTargetDefineIds([$this->defineIds[0]], false, null);

        $this->assertSame([$this->defineIds[0]], array_map('intval', $result['ids']));
        $this->assertSame(LedgerListQuery::MODE_SELECTED, $result['mode']);
    }

    #[Test]
    public function nothing_selected_without_a_global_search_targets_nothing(): void
    {
        $result = app(LedgerListQuery::class)->resolveTargetDefineIds([], false, null);

        $this->assertSame([], $result['ids']);
        $this->assertSame(LedgerListQuery::MODE_UNSCOPED, $result['mode']);
    }

    #[Test]
    public function a_global_search_targets_every_define(): void
    {
        $result = app(LedgerListQuery::class)->resolveTargetDefineIds([], true, null);

        $this->assertEqualsCanonicalizing($this->defineIds, array_map('intval', $result['ids']));
        $this->assertSame(LedgerListQuery::MODE_GLOBAL, $result['mode']);
    }

    #[Test]
    public function scope_ids_narrow_the_target_and_an_empty_scope_means_no_hits(): void
    {
        $service = app(LedgerListQuery::class);

        $narrowed = $service->resolveTargetDefineIds([], true, [$this->defineIds[1]]);
        $this->assertSame([$this->defineIds[1]], array_map('intval', $narrowed['ids']));

        // null は「範囲の指定なし」、空配列は「該当 0 件」。意味が違う。
        $none = $service->resolveTargetDefineIds([], true, []);
        $this->assertSame([], $none['ids']);
    }
}
