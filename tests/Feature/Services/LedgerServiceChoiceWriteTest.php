<?php

namespace Tests\Feature\Services;

use App\Enums\FolderPermissionType;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Services\LedgerService;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * MCP と REST が通る LedgerService の書き込みが、選択肢にない値を拒むこと（#566 段階 2）。
 * 記録が今持っている廃止した選択肢は、触らない限り保てる。
 */
class LedgerServiceChoiceWriteTest extends TestCase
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
                ['id' => 1, 'name' => '区分', 'type' => 'select', 'order' => 2, 'options' => [], 'choices' => [
                    ['id' => 'c1', 'label' => '日常', 'description' => '', 'retired' => false],
                    ['id' => 'c2', 'label' => '旧区分', 'description' => '', 'retired' => true],
                ]],
            ],
        ]);
    }

    #[Test]
    public function creating_with_a_value_that_is_not_a_choice_is_refused_and_nothing_is_saved(): void
    {
        $this->expectException(ValidationException::class);
        try {
            app(LedgerService::class)->createLedger(['ledger_define_id' => $this->define->id, 'content' => ['A', '毎日']]);
        } finally {
            $this->assertSame(0, Ledger::where('ledger_define_id', $this->define->id)->count());
        }
    }

    #[Test]
    public function creating_with_a_choice_saves(): void
    {
        $ledger = app(LedgerService::class)->createLedger(['ledger_define_id' => $this->define->id, 'content' => ['A', '日常']]);

        $this->assertSame('日常', $ledger->fresh()->content[1]);
    }

    #[Test]
    public function a_patch_to_a_retired_choice_is_refused_but_a_patch_that_leaves_the_kept_value_is_not(): void
    {
        $ledger = Ledger::factory()->create(['ledger_define_id' => $this->define->id, 'content' => ['A', '旧区分']]);
        $service = app(LedgerService::class);

        // 触らない値（件名だけの更新）は、廃止した選択肢を持っていても通る
        $preview = $service->previewLedgerUpdateForApi($ledger, ['content_patch' => [0 => 'B']]);
        $this->assertSame('旧区分', $preview['new_content'][1]);

        // 同じ値を書き直しても通る
        $service->previewLedgerUpdateForApi($ledger, ['content_patch' => [1 => '旧区分']]);

        // 別の列の記録へ、廃止した選択肢を新しく書くのは拒む
        $other = Ledger::factory()->create(['ledger_define_id' => $this->define->id, 'content' => ['A', '日常']]);
        $this->expectException(ValidationException::class);
        $service->previewLedgerUpdateForApi($other, ['content_patch' => [1 => '旧区分']]);
    }
}
