<?php

namespace Tests\Feature\Livewire\LedgerDefine;

use App\Livewire\LedgerDefine\ModifyColumn;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\GrantsLedgerDefineEdit;
use Tests\Traits\RefreshDatabaseWithTenant;
use Tests\Unit\Services\ColumnNameSuggestionServiceTest;

/**
 * ADD-21 完了条件のうち、ModifyColumn の同名異型警告と保存継続を検証する。
 * 集計そのもの（type 一致・テナント横断・使用数順・秘密区分除外・応答の限定）は
 * {@see ColumnNameSuggestionServiceTest} で検証済み。
 */
class ModifyColumnNameSuggestionTest extends TestCase
{
    use GrantsLedgerDefineEdit;
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    protected User $user;

    protected Folder $folder;

    protected LedgerDefine $ledgerDefine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->tenant = $this->getTenant();
        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        // ArrayStore はプロセス内で共有されるため、前のテストの集計を持ち越さない
        // （ColumnNameSuggestionService は Cache::store() を既定で使う）。
        Cache::store()->flush();

        $this->folder = Folder::factory()->create([
            'tenant_id' => $this->tenant->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);
        $this->grantLedgerDefineEdit($this->user, $this->folder);

        $this->ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'folder_id' => $this->folder->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'title' => 'Initial Title',
            'column_define' => [
                new ColumnDefine((object) [
                    'id' => 0,
                    'name' => 'Column 1',
                    'type' => 'text',
                    'order' => 1,
                ]),
            ],
        ]);
    }

    #[Test]
    public function it_warns_about_a_name_already_used_by_another_type_but_still_allows_save()
    {
        // 別テナントの既存定義が「単価」を number 型で使っている
        $otherTenant = Tenant::factory()->create();
        $otherFolder = Folder::factory()->create([
            'tenant_id' => $otherTenant->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);
        LedgerDefine::factory()->create([
            'tenant_id' => $otherTenant->id,
            'folder_id' => $otherFolder->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'column_define' => [
                new ColumnDefine((object) [
                    'id' => 0,
                    'name' => '単価',
                    'type' => 'number',
                    'order' => 1,
                ]),
            ],
        ]);

        $component = Livewire::test(ModifyColumn::class, [
            'ledgerDefineId' => $this->ledgerDefine->id,
        ])
            ->set('columns.0.name', '単価')
            ->set('columns.0.type', 'text');

        $collisionTypes = $component->instance()->checkColumnNameTypeCollision(0);

        $this->assertNotEmpty($collisionTypes, '別形式（number）で使われていることを警告する');

        // 警告が出ても保存は止めない
        $component->call('saveColumn', 0)->assertHasNoErrors();

        $this->ledgerDefine->refresh();
        $this->assertSame('単価', (string) $this->ledgerDefine->column_define->get(0)->name);
    }

    #[Test]
    public function it_reports_no_collision_when_the_name_is_only_used_by_the_same_type()
    {
        $component = Livewire::test(ModifyColumn::class, [
            'ledgerDefineId' => $this->ledgerDefine->id,
        ])
            ->set('columns.0.name', 'Column 1')
            ->set('columns.0.type', 'text');

        $collisionTypes = $component->instance()->checkColumnNameTypeCollision(0);

        $this->assertSame([], $collisionTypes);
    }

    #[Test]
    public function it_returns_suggestions_matching_the_selected_type()
    {
        LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'folder_id' => $this->folder->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'column_define' => [
                new ColumnDefine((object) [
                    'id' => 0,
                    'name' => '担当者',
                    'type' => 'text',
                    'order' => 1,
                ]),
            ],
        ]);

        $component = Livewire::test(ModifyColumn::class, [
            'ledgerDefineId' => $this->ledgerDefine->id,
        ])
            ->set('columns.0.type', 'text')
            ->set('columns.0.name', '担当');

        $suggestions = $component->instance()->suggestColumnNames(0);

        $this->assertNotEmpty($suggestions);
        $this->assertSame('担当者', $suggestions[0]['name']);
        $this->assertSame('text', $suggestions[0]['type']);
    }
}
