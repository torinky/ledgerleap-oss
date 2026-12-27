<?php

namespace Tests\Feature\Ledger;

use App\Enums\WorkflowStatus;
use App\Livewire\Ledger\LedgerHistoryManager;
use App\Models\Ledger;
use App\Models\LedgerDiff;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Group;
use Stancl\Tenancy\Tenancy;
use Tests\TestCase;
use Tests\Traits\DatabaseMigrationsOnce;

/**
 * DatabaseMigrationsOnce はワーカーDB名を意識せず既定接続に migrate:fresh を実行するため、
 * 並列実行では他ワーカーが共有する central DB を直接 DROP してしまう（Issue #420）。
 * 他の DatabaseMigrationsOnce 利用クラスと同様 database-migrations グループへ隔離する。
 */
#[Group('database-migrations')]
class LedgerHistoryListTest extends TestCase
{
    use DatabaseMigrationsOnce;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDatabaseMigrationsOnce();
    }

    protected function tearDown(): void
    {
        $this->tearDownDatabaseMigrationsOnce();
        parent::tearDown();
    }

    /**
     * 共有テナントを取得。DatabaseMigrationsOnce トレイトは
     * RefreshDatabaseWithTenant::getTenant() を提供しないため、ここで橋渡しする。
     */
    protected function getTenant(): Tenant
    {
        return static::$sharedTenantForMigrationsOnce;
    }

    /**
     * DatabaseMigrationsOnce のデフォルト truncate 対象には ledger_diffs が
     * 含まれていないため、本テストで作成する LedgerDiff::create() の残骸を
     * 確実にクリーンアップするために追加する。
     */
    protected function getTablesToTruncateForMigrationsOnce(): array
    {
        return [
            'ledger_diffs',
            'ledgers',
            'attached_files',
            'activity_log',
            'taggables',
            'tags',
        ];
    }

    /**
     * テナント隔離下で全ての履歴が取得できることを検証する
     */
    public function test_component_receives_all_diffs_within_tenant_context(): void
    {
        $this->actingAs(User::factory()->create());
        tenancy()->initialize($this->getTenant());

        $ledger = Ledger::factory()->create([
            'version' => 10, // 意図的に進める
            'status' => WorkflowStatus::DRAFT,
        ]);

        // 10件の履歴を作成
        for ($i = 1; $i <= 10; $i++) {
            LedgerDiff::create([
                'ledger_id' => $ledger->id,
                'ledger_define_id' => $ledger->ledger_define_id,
                'content' => [],
                'column_define' => [],
                'version' => $i,
                'status' => WorkflowStatus::DRAFT,
                'creator_id' => $ledger->creator_id,
                'modifier_id' => $ledger->modifier_id,
                'completed_inspector_role_ids' => [],
                'completed_approver_role_ids' => [],
            ]);
        }

        // コンポーネントをテスト
        Livewire::test(LedgerHistoryManager::class, ['ledgerId' => $ledger->id])
            ->assertViewHas('history', function ($history) {
                // 作成した10件が全て含まれているか
                return $history->count() === 10;
            });
    }

    /**
     * Livewire の初回描画時に tenant コンテキストが外れていても、
     * 台帳自身の tenant_id から履歴を復元できることを検証する
     */
    public function test_component_recovers_when_tenant_context_is_missing(): void
    {
        $this->actingAs(User::factory()->create());
        tenancy()->initialize($this->getTenant());

        $ledger = Ledger::factory()->create([
            'version' => 2,
            'status' => WorkflowStatus::DRAFT,
            'tenant_id' => $this->getTenant()->id,
        ]);

        $firstDiff = LedgerDiff::create([
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $ledger->ledger_define_id,
            'tenant_id' => $ledger->tenant_id,
            'content' => [],
            'column_define' => [],
            'version' => 1,
            'status' => WorkflowStatus::DRAFT,
            'creator_id' => $ledger->creator_id,
            'modifier_id' => $ledger->modifier_id,
            'completed_inspector_role_ids' => [],
            'completed_approver_role_ids' => [],
        ]);

        $secondDiff = LedgerDiff::create([
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $ledger->ledger_define_id,
            'tenant_id' => $ledger->tenant_id,
            'content' => [],
            'column_define' => [],
            'version' => 2,
            'status' => WorkflowStatus::DRAFT->value,
            'creator_id' => $ledger->creator_id,
            'modifier_id' => $ledger->modifier_id,
            'completed_inspector_role_ids' => [],
            'completed_approver_role_ids' => [],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 「テナントコンテキストなし」状態を再現するため、Tenancy singleton の状態を戻す。
        // `initialized` と `tenant` を直接書き換えると end() を通らず後片付けの経路がずれる（#164）。
        // tenancy()->end() で TenancyEnded を発火させて戻す。
        //
        // このアプリは bootstrapper を使っておらず（config/tenancy.php の bootstrappers は空、#624）、
        // DB 接続やキャッシュのタグはテナントごとに切り替わらない。end() が戻すのは singleton の状態だけである。
        //
        // テナントの再初期化は後続テストの RefreshDatabaseWithTenant::setUp() 内
        // resetTenantRuntimeState() に委ねる (getTenant() を直接呼ぶと中央テナント DB 接続が
        // 汚染されるため、ここでは呼ばない)。
        $tenancy = app(Tenancy::class);
        $tenancy->end();

        // tenant コンテキストが空でも、ledger の tenant_id から復元できることを確認する
        Livewire::test(LedgerHistoryManager::class, ['ledgerId' => $ledger->id])
            ->assertViewHas('history', function ($history) use ($firstDiff, $secondDiff) {
                return $history->count() === 2
                    && $history->contains('id', $firstDiff->id)
                    && $history->contains('id', $secondDiff->id);
            });
    }

    public function test_component_recovers_when_wrong_tenant_is_still_initialized(): void
    {
        $this->actingAs(User::factory()->create());
        tenancy()->initialize($this->getTenant());

        $ledger = Ledger::factory()->create([
            'version' => 2,
            'status' => WorkflowStatus::DRAFT,
            'tenant_id' => $this->getTenant()->id,
        ]);

        $firstDiff = LedgerDiff::create([
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $ledger->ledger_define_id,
            'tenant_id' => $ledger->tenant_id,
            'content' => [],
            'column_define' => [],
            'version' => 1,
            'status' => WorkflowStatus::DRAFT,
            'creator_id' => $ledger->creator_id,
            'modifier_id' => $ledger->modifier_id,
            'completed_inspector_role_ids' => [],
            'completed_approver_role_ids' => [],
        ]);

        $secondDiff = LedgerDiff::create([
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $ledger->ledger_define_id,
            'tenant_id' => $ledger->tenant_id,
            'content' => [],
            'column_define' => [],
            'version' => 2,
            'status' => WorkflowStatus::DRAFT,
            'creator_id' => $ledger->creator_id,
            'modifier_id' => $ledger->modifier_id,
            'completed_inspector_role_ids' => [],
            'completed_approver_role_ids' => [],
        ]);

        $foreignTenantId = 'tenant_history_foreign_'.uniqid();
        $foreignTenant = Tenant::factory()->create(['id' => $foreignTenantId]);
        tenancy()->initialize($foreignTenant);

        Livewire::test(LedgerHistoryManager::class, ['ledgerId' => $ledger->id])
            ->assertViewHas('history', function ($history) use ($firstDiff, $secondDiff) {
                return $history->count() === 2
                    && $history->contains('id', $firstDiff->id)
                    && $history->contains('id', $secondDiff->id);
            });
    }
}
