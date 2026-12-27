<?php

namespace Tests\Feature\Services;

use App\Enums\FolderPermissionType;
use App\Enums\WorkflowStatus;
use App\Http\Resources\LedgerResource;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Services\LedgerService;
use App\Services\WorkflowService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * MCP と REST が通る createLedger が、空の採番列を埋めること、
 * 作った記録を LedgerResource で返せること（2026-11-07 SC7 の欠陥 1 と 2）。
 */
class LedgerServiceCreateAutoNumberTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    private LedgerDefine $define;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $user = User::factory()->create();
        $this->actingAs($user);
        Permission::findOrCreate('create_ledgers', 'web');
        $user->givePermissionTo('create_ledgers');
        $folder = $this->grantTenantAccess($user, null, FolderPermissionType::WRITE);

        $this->define = LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'column_define' => [
                ['id' => 0, 'name' => '件名', 'type' => 'text', 'order' => 1],
                ['id' => 1, 'name' => '番号', 'type' => 'auto_number', 'order' => 2, 'options' => ['prefix' => 'DAILY-', 'digits' => 4], 'unique' => true],
                ['id' => 2, 'name' => '備考', 'type' => 'text', 'order' => 3],
            ],
        ]);
    }

    #[Test]
    public function an_empty_auto_number_column_gets_the_next_number(): void
    {
        $service = app(LedgerService::class);

        $first = $service->createLedger(['ledger_define_id' => $this->define->id, 'content' => [0 => 'A']]);
        $second = $service->createLedger(['ledger_define_id' => $this->define->id, 'content' => [0 => 'B', 1 => '']]);

        $this->assertSame('DAILY-0001', $first->fresh()->content[1]);
        $this->assertSame('DAILY-0002', $second->fresh()->content[1]);
    }

    #[Test]
    public function a_given_auto_number_is_kept(): void
    {
        $ledger = app(LedgerService::class)->createLedger(['ledger_define_id' => $this->define->id, 'content' => [0 => 'A', 1 => 'DAILY-0010']]);

        $this->assertSame('DAILY-0010', $ledger->fresh()->content[1]);
    }

    #[Test]
    public function the_created_ledger_serializes_with_its_define(): void
    {
        $ledger = app(LedgerService::class)->createLedger(['ledger_define_id' => $this->define->id, 'content' => [0 => 'A']]);

        $data = json_decode((new LedgerResource($ledger))->toJson(), true);

        $this->assertSame($ledger->id, $data['id']);
        $this->assertSame($this->define->id, $data['define']['id']);
    }

    /**
     * 列 ID が 0、1、3(chk)、5(files)、8 と飛ぶ台帳（#595）。
     */
    private function sparseDefine(): LedgerDefine
    {
        return LedgerDefine::factory()->create([
            'folder_id' => $this->define->folder_id,
            'column_define' => [
                ['id' => 0, 'name' => '件名', 'type' => 'text', 'order' => 1],
                ['id' => 1, 'name' => '顧客', 'type' => 'text', 'order' => 2],
                ['id' => 3, 'name' => '確認', 'type' => 'chk', 'order' => 3],
                ['id' => 5, 'name' => '添付', 'type' => 'files', 'order' => 4],
                ['id' => 8, 'name' => '備考', 'type' => 'text', 'order' => 5],
            ],
        ]);
    }

    #[Test]
    public function a_sparse_content_keeps_each_value_at_its_column_id(): void
    {
        $define = $this->sparseDefine();

        $ledger = app(LedgerService::class)->createLedger(['ledger_define_id' => $define->id, 'content' => [0 => 'A', 8 => 'Z']]);
        $content = $ledger->fresh()->content;

        $this->assertSame('A', $content[0]);
        $this->assertSame('', $content[1]);
        $this->assertSame('Z', $content[8]);
    }

    #[Test]
    public function empty_chk_and_files_columns_become_empty_arrays(): void
    {
        $define = $this->sparseDefine();

        $content = app(LedgerService::class)
            ->createLedger(['ledger_define_id' => $define->id, 'content' => [0 => 'A']])
            ->fresh()->content;

        $this->assertSame([], $content[3]);
        $this->assertSame([], $content[5]);
        $this->assertSame('', $content[8]);
    }

    #[Test]
    public function an_unknown_column_id_is_refused_and_no_ledger_is_made(): void
    {
        $define = $this->sparseDefine();
        $before = Ledger::count();

        try {
            app(LedgerService::class)->createLedger(['ledger_define_id' => $define->id, 'content' => [0 => 'A', 999999 => 'x']]);
            $this->fail('ValidationException was expected');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('999999', $e->errors()['content'][0]);
        }

        $this->assertSame($before, Ledger::count());
    }

    #[Test]
    public function save_draft_keeps_each_value_at_its_column_id(): void
    {
        $define = $this->sparseDefine();

        $result = app(WorkflowService::class)->saveDraft(null, $define->id, [0 => 'A', 8 => 'Z'], [], auth()->id());
        $content = $result['ledger']->fresh()->content;

        $this->assertSame('Z', $content[8]);
        $this->assertSame('', $content[1]);
        $this->assertSame('Z', $result['ledgerDiff']->fresh()->content[8]);
    }

    #[Test]
    public function save_edited_record_keeps_each_value_at_its_column_id(): void
    {
        Notification::fake();
        $define = $this->sparseDefine();
        $workflow = app(WorkflowService::class);
        $ledger = $workflow->saveDraft(null, $define->id, [0 => 'A'], [], auth()->id())['ledger'];
        $ledger->update(['status' => WorkflowStatus::PENDING_INSPECTION]);

        $result = $workflow->saveEditedRecord($ledger->fresh(), [0 => 'A', 8 => 'Z'], [], auth()->id(), null);
        $content = $result['ledger']->fresh()->content;

        $this->assertSame('Z', $content[8]);
        $this->assertSame('', $content[1]);
        $this->assertSame('Z', $result['ledgerDiff']->fresh()->content[8]);
    }

    #[Test]
    public function save_directly_keeps_each_value_at_its_column_id(): void
    {
        $define = $this->sparseDefine();

        $ledger = app(LedgerService::class)->saveDirectly(null, $define->id, [0 => 'A', 8 => 'Z'], [], auth()->id());

        $this->assertSame('Z', $ledger->fresh()->content[8]);
        $this->assertSame('', $ledger->fresh()->content[1]);
    }
}
