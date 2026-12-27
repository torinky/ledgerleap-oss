<?php

namespace Tests\Feature\Services;

use App\Enums\LedgerImportMode;
use App\Enums\LedgerImportStatus;
use App\Enums\WorkflowStatus;
use App\Exceptions\LedgerEditConflictException;
use App\Exceptions\LedgerImportInProgressException;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\LedgerImportRun;
use App\Models\User;
use App\Services\LedgerService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * #502 スプリント 2: MCP と REST が共有する更新の入口（updateLedgerForApi、
 * previewLedgerUpdateForApi）が、読んだ時点の latest_diff_id と比べ、
 * 違えば何も書かずに LedgerEditConflictException を投げる。
 */
class LedgerApiEditConflictGuardTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private LedgerService $ledgerService;

    private LedgerDefine $define;

    private User $user;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        tenancy()->initialize($this->getTenant());

        $this->ledgerService = app(LedgerService::class);

        $folder = Folder::factory()->create();
        $this->define = LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'workflow_enabled' => false,
            'column_define' => [['id' => 0, 'name' => 'テキスト', 'type' => 'text', 'order' => 1, 'required' => false]],
        ]);

        $this->user = User::factory()->create();
        $this->other = User::factory()->create();
    }

    private function diffCount(Ledger $ledger): int
    {
        return LedgerDiff::where('ledger_id', $ledger->id)->count();
    }

    #[Test]
    public function update_ledger_for_api_writes_when_the_expected_diff_id_matches(): void
    {
        $ledger = $this->ledgerService->saveDirectly(null, $this->define->id, [0 => 'v1'], [], $this->user->id);
        $base = (int) $ledger->latest_diff_id;

        $updated = $this->ledgerService->updateLedgerForApi(
            $this->user,
            Ledger::find($ledger->id),
            ['content_patch' => [0 => 'v2']],
            $base,
        );

        $this->assertSame('v2', $updated->content[0]);
        $this->assertSame(2, $this->diffCount($ledger));
    }

    #[Test]
    public function update_ledger_for_api_throws_and_writes_nothing_when_the_diff_id_moved(): void
    {
        $ledger = $this->ledgerService->saveDirectly(null, $this->define->id, [0 => 'v1'], [], $this->user->id);
        $base = (int) $ledger->latest_diff_id;
        // 別の利用者が先に保存した
        $moved = $this->ledgerService->saveDirectly($ledger->id, $this->define->id, [0 => 'theirs'], [], $this->other->id);
        $current = (int) Ledger::find($ledger->id)->latest_diff_id;

        try {
            $this->ledgerService->updateLedgerForApi(
                $this->user,
                Ledger::find($ledger->id),
                ['content_patch' => [0 => 'mine']],
                $base,
            );
            $this->fail('LedgerEditConflictException was not thrown.');
        } catch (LedgerEditConflictException $e) {
            $this->assertSame($base, $e->expectedDiffId);
            $this->assertSame($current, $e->actualDiffId);
            $this->assertSame((int) $moved->latest_diff_id, $e->currentDiff?->id);
            $this->assertSame($this->other->id, $e->currentDiff?->modifier_id);
        }

        $fresh = Ledger::find($ledger->id);
        $this->assertSame('theirs', $fresh->content[0]);
        $this->assertSame($current, (int) $fresh->latest_diff_id);
        $this->assertSame(2, $this->diffCount($ledger));
    }

    #[Test]
    public function update_ledger_for_api_does_not_check_when_the_expected_diff_id_is_omitted(): void
    {
        $ledger = $this->ledgerService->saveDirectly(null, $this->define->id, [0 => 'v1'], [], $this->user->id);
        $this->ledgerService->saveDirectly($ledger->id, $this->define->id, [0 => 'theirs'], [], $this->other->id);

        $updated = $this->ledgerService->updateLedgerForApi(
            $this->user,
            Ledger::find($ledger->id),
            ['content_patch' => [0 => 'mine']],
        );

        $this->assertSame('mine', $updated->content[0]);
        $this->assertSame(3, $this->diffCount($ledger));
    }

    #[Test]
    public function update_ledger_for_api_accepts_zero_for_a_ledger_without_a_version(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'status' => WorkflowStatus::NONE,
            'content' => [0 => 'v1'],
            'content_attached' => [],
        ]);
        $this->assertNull($ledger->latest_diff_id);

        $updated = $this->ledgerService->updateLedgerForApi(
            $this->user,
            Ledger::find($ledger->id),
            ['content_patch' => [0 => 'v2']],
            0,
        );

        $this->assertSame('v2', $updated->content[0]);
        $this->assertSame(1, $this->diffCount($ledger));
    }

    #[Test]
    public function preview_ledger_update_for_api_returns_the_plan_when_the_expected_diff_id_matches(): void
    {
        $ledger = $this->ledgerService->saveDirectly(null, $this->define->id, [0 => 'v1'], [], $this->user->id);
        $base = (int) $ledger->latest_diff_id;

        $preview = $this->ledgerService->previewLedgerUpdateForApi(
            Ledger::find($ledger->id),
            ['content_patch' => [0 => 'v2']],
            $base,
        );

        $this->assertSame('v2', $preview['new_content'][0]);
        $this->assertCount(1, $preview['changed_columns']);
        // dry_run は何も書かない
        $this->assertSame('v1', Ledger::find($ledger->id)->content[0]);
        $this->assertSame(1, $this->diffCount($ledger));
    }

    #[Test]
    public function preview_ledger_update_for_api_throws_and_writes_nothing_when_the_diff_id_moved(): void
    {
        $ledger = $this->ledgerService->saveDirectly(null, $this->define->id, [0 => 'v1'], [], $this->user->id);
        $base = (int) $ledger->latest_diff_id;
        $this->ledgerService->saveDirectly($ledger->id, $this->define->id, [0 => 'theirs'], [], $this->other->id);
        $current = (int) Ledger::find($ledger->id)->latest_diff_id;

        try {
            $this->ledgerService->previewLedgerUpdateForApi(
                Ledger::find($ledger->id),
                ['content_patch' => [0 => 'mine']],
                $base,
            );
            $this->fail('LedgerEditConflictException was not thrown.');
        } catch (LedgerEditConflictException $e) {
            $this->assertSame($base, $e->expectedDiffId);
            $this->assertSame($current, $e->actualDiffId);
        }

        $this->assertSame('theirs', Ledger::find($ledger->id)->content[0]);
        $this->assertSame(2, $this->diffCount($ledger));
    }

    #[Test]
    public function preview_ledger_update_for_api_does_not_check_when_the_expected_diff_id_is_omitted(): void
    {
        $ledger = $this->ledgerService->saveDirectly(null, $this->define->id, [0 => 'v1'], [], $this->user->id);
        $this->ledgerService->saveDirectly($ledger->id, $this->define->id, [0 => 'theirs'], [], $this->other->id);

        $preview = $this->ledgerService->previewLedgerUpdateForApi(
            Ledger::find($ledger->id),
            ['content_patch' => [0 => 'mine']],
        );

        $this->assertSame('mine', $preview['new_content'][0]);
        $this->assertSame(2, $this->diffCount($ledger));
    }

    #[Test]
    public function preview_ledger_update_for_api_accepts_zero_for_a_ledger_without_a_version(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'status' => WorkflowStatus::NONE,
            'content' => [0 => 'v1'],
            'content_attached' => [],
        ]);

        $preview = $this->ledgerService->previewLedgerUpdateForApi(
            Ledger::find($ledger->id),
            ['content_patch' => [0 => 'v2']],
            0,
        );

        $this->assertSame('v2', $preview['new_content'][0]);
        $this->assertSame(0, $this->diffCount($ledger));
    }

    #[Test]
    public function update_ledger_for_api_compares_the_database_row_not_the_passed_model(): void
    {
        $ledger = $this->ledgerService->saveDirectly(null, $this->define->id, [0 => 'v1'], [], $this->user->id);
        // 呼び出し元が持つ写し。ここから DB が進んでも、この値は古いまま残る
        $stale = Ledger::find($ledger->id);
        $base = (int) $stale->latest_diff_id;

        $this->ledgerService->saveDirectly($ledger->id, $this->define->id, [0 => 'theirs'], [], $this->other->id);
        $current = (int) Ledger::find($ledger->id)->latest_diff_id;
        $this->assertNotSame($base, $current);
        $this->assertSame($base, (int) $stale->latest_diff_id, 'the in-memory copy must stay stale');

        try {
            $this->ledgerService->updateLedgerForApi(
                $this->user,
                $stale,
                ['content_patch' => [0 => 'mine']],
                $base,
            );
            $this->fail('LedgerEditConflictException was not thrown.');
        } catch (LedgerEditConflictException $e) {
            $this->assertSame($base, $e->expectedDiffId);
            $this->assertSame($current, $e->actualDiffId);
        }

        $fresh = Ledger::find($ledger->id);
        $this->assertSame('theirs', $fresh->content[0]);
        $this->assertSame($current, (int) $fresh->latest_diff_id);
        $this->assertSame(2, $this->diffCount($ledger));
    }

    #[Test]
    public function preview_ledger_update_for_api_compares_the_database_row_not_the_passed_model(): void
    {
        $ledger = $this->ledgerService->saveDirectly(null, $this->define->id, [0 => 'v1'], [], $this->user->id);
        $stale = Ledger::find($ledger->id);
        $base = (int) $stale->latest_diff_id;

        $this->ledgerService->saveDirectly($ledger->id, $this->define->id, [0 => 'theirs'], [], $this->other->id);
        $current = (int) Ledger::find($ledger->id)->latest_diff_id;

        try {
            $this->ledgerService->previewLedgerUpdateForApi(
                $stale,
                ['content_patch' => [0 => 'mine']],
                $base,
            );
            $this->fail('LedgerEditConflictException was not thrown.');
        } catch (LedgerEditConflictException $e) {
            $this->assertSame($base, $e->expectedDiffId);
            $this->assertSame($current, $e->actualDiffId);
        }

        $this->assertSame('theirs', Ledger::find($ledger->id)->content[0]);
        $this->assertSame(2, $this->diffCount($ledger));
    }

    #[Test]
    public function the_write_side_guard_rechecks_the_expected_version_before_writing(): void
    {
        $ledger = $this->ledgerService->saveDirectly(null, $this->define->id, [0 => 'v1'], [], $this->user->id);
        $base = (int) $ledger->latest_diff_id;
        $ledgerId = (int) $ledger->id;
        $stale = Ledger::find($ledgerId);

        // 入口の照合が終わったあと、書き込み側の照合の直前に版が進んだ状況を作る。
        // 2 回目の Ledger の取得が、saveDirectly がトランザクション内で行う findOrFail である。
        $seen = 0;
        Ledger::retrieved(function (Ledger $model) use (&$seen, $ledgerId, $base): void {
            if ((int) $model->getKey() !== $ledgerId) {
                return;
            }

            $seen++;
            if ($seen === 2) {
                $model->latest_diff_id = $base + 1;
            }
        });

        try {
            $this->ledgerService->updateLedgerForApi(
                $this->user,
                $stale,
                ['content_patch' => [0 => 'mine']],
                $base,
            );
            $this->fail('LedgerEditConflictException was not thrown.');
        } catch (LedgerEditConflictException $e) {
            $this->assertSame($base, $e->expectedDiffId);
            $this->assertSame($base + 1, $e->actualDiffId);
        }

        // 書き込み側で止まるので何も書かない
        $this->assertSame('v1', Ledger::find($ledgerId)->content[0]);
        $this->assertSame(1, $this->diffCount($ledger));

        // 期待値を渡さなければ同じ状況でも書き込み側は照合しない（従来の挙動）
        $this->ledgerService->updateLedgerForApi(
            $this->user,
            Ledger::find($ledgerId),
            ['content_patch' => [0 => 'mine']],
        );

        $this->assertSame('mine', Ledger::find($ledgerId)->content[0]);
        $this->assertSame(2, $this->diffCount($ledger));
    }

    #[Test]
    public function the_import_refusal_wins_over_a_stale_diff_id(): void
    {
        $ledger = $this->ledgerService->saveDirectly(null, $this->define->id, [0 => 'v1'], [], $this->user->id);
        $base = (int) $ledger->latest_diff_id;
        // 版が進んだうえで、取り込みが実行中になる
        $this->ledgerService->saveDirectly($ledger->id, $this->define->id, [0 => 'theirs'], [], $this->other->id);
        $run = LedgerImportRun::create([
            'tenant_id' => $ledger->tenant_id,
            'ledger_define_id' => $this->define->id,
            'user_id' => $this->user->id,
            'mode' => LedgerImportMode::OVERWRITE,
            'original_filename' => 'x.csv',
            'stored_path' => 'imports/csv/x.csv',
            'status' => LedgerImportStatus::QUEUED,
        ]);

        $calls = [
            'updateLedgerForApi' => fn () => $this->ledgerService->updateLedgerForApi(
                $this->user,
                Ledger::find($ledger->id),
                ['content_patch' => [0 => 'mine']],
                $base,
            ),
            'previewLedgerUpdateForApi' => fn () => $this->ledgerService->previewLedgerUpdateForApi(
                Ledger::find($ledger->id),
                ['content_patch' => [0 => 'mine']],
                $base,
            ),
        ];

        foreach ($calls as $method => $call) {
            try {
                $call();
                $this->fail("{$method} did not refuse.");
            } catch (LedgerImportInProgressException $e) {
                $this->assertSame($run->id, $e->ledgerImportId, $method);
            }
        }

        $this->assertSame('theirs', Ledger::find($ledger->id)->content[0]);
        $this->assertSame(2, $this->diffCount($ledger));
    }
}
