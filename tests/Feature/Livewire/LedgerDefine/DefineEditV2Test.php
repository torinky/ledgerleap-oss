<?php

namespace Tests\Feature\Livewire\LedgerDefine;

use App\Enums\WorkflowStatus;
use App\Livewire\LedgerDefine\V2\DefineEdit;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Services\UserService;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\GrantsLedgerDefineEdit;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 台帳定義の編集 v2（#542 X4）の判定。開ける人と、保存の往復に載った構造が保存されること。
 */
class DefineEditV2Test extends TestCase
{
    use GrantsLedgerDefineEdit;
    use RefreshDatabaseWithTenant;

    private LedgerDefine $define;

    private Folder $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $tenant = $this->getTenant();
        $creator = User::factory()->create();
        $this->folder = Folder::factory()->create(['tenant_id' => $tenant->id, 'creator_id' => $creator->id]);
        $this->define = LedgerDefine::factory()->create([
            'tenant_id' => $tenant->id,
            'folder_id' => $this->folder->id,
            'column_define' => [
                new ColumnDefine((object) ['id' => 0, 'name' => 'A', 'type' => 'text', 'order' => 1, 'group' => 'G1']),
                new ColumnDefine((object) ['id' => 1, 'name' => 'B', 'type' => 'text', 'order' => 2, 'group' => 'G1']),
                new ColumnDefine((object) ['id' => 2, 'name' => 'C', 'type' => 'text', 'order' => 3, 'group' => 'G2']),
            ],
        ]);
    }

    #[Test]
    public function 編集の権限が無い人には開かない(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(DefineEdit::class, ['ledgerDefineId' => $this->define->id])->assertForbidden();
    }

    #[Test]
    public function 画面の構造の変更は保存の往復で保存される(): void
    {
        $user = User::factory()->create();
        $this->grantLedgerDefineEdit($user, $this->folder);
        $this->actingAs($user);

        Livewire::test(DefineEdit::class, ['ledgerDefineId' => $this->define->id])
            ->assertOk()
            ->set('columns.2.order', 1)->set('columns.0.order', 2)->set('columns.1.order', 3)
            ->set('columns.1.group', 'G9')
            ->call('confirmSummary')
            ->assertReturned(fn (array $r) => collect($r['items'])->contains('kind', 'order'))
            ->call('save');

        $saved = collect($this->define->fresh()->column_define)->keyBy('id');
        $this->assertSame(1, (int) $saved[2]->order);
        $this->assertSame('G9', $saved[1]->group);
    }

    private function editorActing(): User
    {
        $user = User::factory()->create();
        $this->grantLedgerDefineEdit($user, $this->folder);
        $this->actingAs($user);

        return $user;
    }

    #[Test]
    public function 並べ替えと区切りの移動は列_i_dを振り直さず_記録の_contentに触れない(): void
    {
        $this->editorActing();
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => 'a', 1 => 'b', 2 => 'c'],
            'status' => WorkflowStatus::NONE,
        ]);

        Livewire::test(DefineEdit::class, ['ledgerDefineId' => $this->define->id])
            ->set('columns.2.order', 1)->set('columns.0.order', 2)->set('columns.1.order', 3)
            ->set('columns.0.group', 'G2')
            ->call('save');

        $saved = collect($this->define->fresh()->column_define)->keyBy('id');
        $this->assertSame([0, 1, 2], $saved->keys()->sort()->values()->all(), '列 ID が振り直されていない');
        $this->assertSame('A', $saved[0]->name);
        $this->assertSame(2, (int) $saved[0]->order);
        $this->assertSame('G2', $saved[0]->group);
        $this->assertSame(['a', 'b', 'c'], array_values($ledger->fresh()->content), '記録の content は列 ID のまま');
    }

    #[Test]
    public function 点検待ちと承認待ちがあるあいだは_数が出て_並びは保存されない(): void
    {
        $this->editorActing();
        Ledger::factory()->create(['ledger_define_id' => $this->define->id, 'status' => WorkflowStatus::PENDING_INSPECTION]);
        Ledger::factory()->count(2)->create(['ledger_define_id' => $this->define->id, 'status' => WorkflowStatus::PENDING_APPROVAL]);

        Livewire::test(DefineEdit::class, ['ledgerDefineId' => $this->define->id])
            ->assertSet('pendingInspection', 1)
            ->assertSet('pendingApproval', 2)
            ->assertSee('data-define="locked"', false)
            ->set('columns.2.order', 1)->set('columns.0.order', 3)
            ->call('save');

        $saved = collect($this->define->fresh()->column_define)->keyBy('id');
        $this->assertSame(1, (int) $saved[0]->order, '止めている間は並びが変わらない');
    }

    #[Test]
    public function 止める数はクライアントから書き換えられない(): void
    {
        $this->editorActing();
        Ledger::factory()->create(['ledger_define_id' => $this->define->id, 'status' => WorkflowStatus::PENDING_APPROVAL]);

        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test(DefineEdit::class, ['ledgerDefineId' => $this->define->id])->set('pendingApproval', 0);
    }

    #[Test]
    public function 木は_apg_の_tree_で_ドラッグの代わりの操作と読み上げを持つ(): void
    {
        $this->editorActing();

        Livewire::test(DefineEdit::class, ['ledgerDefineId' => $this->define->id])
            ->assertSee('role="tree"', false)
            ->assertSee('aria-level="1"', false)
            ->assertSee('aria-level="2"', false)
            ->assertSee('aria-live="polite"', false)
            ->assertSee('aria-keyshortcuts="Space"', false)
            ->assertDontSee('Alt+ArrowUp', false)
            ->assertSee(__('ledger.define_v2.edit.grab_hint'))
            ->assertSee(__('ledger.define_v2.edit.grab_hint_menu'))
            // 木は Tab の停止が 1 つ（roving tabindex）。行は :tabindex の束縛で、行内のボタンは tabindex="-1"。
            ->assertSee(':tabindex="isStop(', false)
            ->assertSee('data-define="menu-btn"', false)
            ->assertDontSee('role="treeitem" aria-level="2" tabindex="0"', false)
            ->assertSee('ll-drag', false)
            ->assertSee('data-define="unique-mark"', false)
            ->assertSee(__('ledger.define_v2.edit.column_id'))
            ->assertSee(__('ledger.define_v2.edit.drag_handle'));
    }

    #[Test]
    public function 保存前の確認は_動かした列だけを並びの数に数え_押し出された列の番号の差は数えない(): void
    {
        $this->editorActing();

        // 列 2 を先頭へ動かすと、列 0 と 1 の order も 1 つずつ繰り下がる。
        Livewire::test(DefineEdit::class, ['ledgerDefineId' => $this->define->id])
            ->set('columns.2.order', 1)->set('columns.0.order', 2)->set('columns.1.order', 3)
            ->call('confirmSummary', [2], false)
            ->assertReturned(function (array $r) {
                $order = collect($r['items'])->firstWhere('kind', 'order');

                return $order !== null && $order['moved'] === 1 && collect($r['items'])->doesntContain('kind', 'edit');
            });
    }

    #[Test]
    public function 保存前の確認は_重複を許さないの変更を内容の変更に数える(): void
    {
        $this->editorActing();

        Livewire::test(DefineEdit::class, ['ledgerDefineId' => $this->define->id])
            ->set('columns.1.unique', true)
            ->call('confirmSummary')
            ->assertReturned(fn (array $r) => collect($r['items'])->contains('kind', 'edit'));
    }

    #[Test]
    public function 保存前の確認には_閲覧できる人にだけ既存の_cs_v出力の部品が載る(): void
    {
        $user = User::factory()->create();
        $this->grantLedgerDefineEdit($user, $this->folder);
        Permission::findOrCreate('view_ledgers', 'web');
        $user->givePermissionTo('view_ledgers');
        app(UserService::class)->flushAllUserPermissionsCache();
        $this->actingAs($user);

        $html = Livewire::test(DefineEdit::class, ['ledgerDefineId' => $this->define->id])->html();

        // 列を消すときだけ見せる（箱は常にあり、表示は画面の側が summary の remove で決める）
        $this->assertStringContainsString("summary.some((i) => i.kind === 'remove')", $html);
        $this->assertStringContainsString('data-define="confirm-export"', $html);
        $this->assertStringContainsString(__('ledger.define_v2.edit.confirm_export_hint'), $html);
        $this->assertStringContainsString('ledger.export', $html);
        $this->assertStringContainsString(__('ledger.export_csv'), $html);
    }

    #[Test]
    public function 閲覧できない人には出力の部品を載せず_一覧と同じ無効のボタンを出す(): void
    {
        $user = User::factory()->create();
        $this->grantLedgerDefineEdit($user, $this->folder);
        $this->actingAs($user);

        $html = Livewire::test(DefineEdit::class, ['ledgerDefineId' => $this->define->id])->assertOk()->html();

        $this->assertStringContainsString('data-define="confirm-export"', $html);
        $this->assertStringContainsString(__('ledger.not_allow_view'), $html);
        $this->assertStringNotContainsString('wire:name="ledger.export"', $html);
        $this->assertStringNotContainsString(__('ledger.define_v2.edit.confirm_export_hint'), $html);
    }

    #[Test]
    public function 列を元に戻すと_保存した値に戻り_並びと区切りは今のまま残る(): void
    {
        $this->editorActing();

        Livewire::test(DefineEdit::class, ['ledgerDefineId' => $this->define->id])
            ->set('columns.1.name', 'B改')->set('columns.1.required', true)->set('columns.1.hint', '変えた')->set('columns.1.type', 'select')
            ->set('columns.1.order', 9)->set('columns.1.group', 'G9')
            ->call('revertColumn', 1)
            ->assertSet('columns.1.name', 'B')
            ->assertSet('columns.1.type', 'text')
            ->assertSet('columns.1.required', false)
            ->assertSet('columns.1.hint', '')
            ->assertSet('columns.1.order', 9)
            ->assertSet('columns.1.group', 'G9')
            ->assertSet('columns.0.name', 'A');
    }

    #[Test]
    public function 保存した定義に無い列では何もしない(): void
    {
        $this->editorActing();

        $c = Livewire::test(DefineEdit::class, ['ledgerDefineId' => $this->define->id]);
        $c->call('addColumnAfter', 2);
        $c->set('columns.3.name', '新しい')
            ->call('revertColumn', 3)
            ->assertSet('columns.3.name', '新しい');
        $this->assertNotNull($c->get('columns.3'));
    }

    #[Test]
    public function 点検待ちがあるあいだは元に戻さない(): void
    {
        $this->editorActing();
        Ledger::factory()->create(['ledger_define_id' => $this->define->id, 'status' => WorkflowStatus::PENDING_INSPECTION]);

        Livewire::test(DefineEdit::class, ['ledgerDefineId' => $this->define->id])
            ->set('columns.1.name', 'B改')
            ->call('revertColumn', 1)
            ->assertSet('columns.1.name', 'B改');
    }

    #[Test]
    public function 権限の無い人は元に戻せない(): void
    {
        $this->editorActing();
        $c = Livewire::test(DefineEdit::class, ['ledgerDefineId' => $this->define->id])->set('columns.1.name', 'B改');

        $this->actingAs(User::factory()->create());
        $c->call('revertColumn', 1)->assertForbidden();
    }

    #[Test]
    public function 木のメニューと詳細に元に戻すの項目がある(): void
    {
        $this->editorActing();

        $html = Livewire::test(DefineEdit::class, ['ledgerDefineId' => $this->define->id])->html();

        $this->assertStringContainsString('data-define="revert-column"', $html);
        $this->assertStringContainsString('data-define="revert-column-detail"', $html);
        $this->assertStringContainsString(__('ledger.define_v2.edit.revert_column'), $html);
    }

    #[Test]
    public function 列を複製すると設定を写した列が元のすぐ下に新しい列_i_dで出る(): void
    {
        $this->editorActing();

        $c = Livewire::test(DefineEdit::class, ['ledgerDefineId' => $this->define->id]);
        $c->set('columns.1.required', true)->set('columns.1.hint', 'ヒント');
        $c->call('duplicateColumn', 1)->assertReturned(3);

        $this->assertSame('B'.__('ledger.define_v2.create.copy_suffix'), $c->get('columns.3.name'));
        $this->assertTrue($c->get('columns.3.required'));
        $this->assertSame('ヒント', $c->get('columns.3.hint'));
        $this->assertSame('G1', $c->get('columns.3.group'));
        $this->assertSame([], $c->get('columns.3.file'));
        // 元の列 B（order 2）のすぐ下（3）に入り、あとの列は 1 つずつ下がる。
        $this->assertSame(3, (int) $c->get('columns.3.order'));
        $this->assertSame(4, (int) $c->get('columns.2.order'));
        // 保存するまで確定しない。
        $this->assertCount(3, $this->define->fresh()->column_define);
    }

    #[Test]
    public function 選択肢のある列を複製すると廃止していない選択肢を新しい選択肢として写す(): void
    {
        $this->editorActing();
        $c = Livewire::test(DefineEdit::class, ['ledgerDefineId' => $this->define->id]);
        $c->set('columns.0.type', 'select')
            ->call('addChoice', 0)->set('columns.0.choices.0.label', '甲')
            ->call('addChoice', 0)->set('columns.0.choices.1.label', '乙')->set('columns.0.choices.1.retired', true);
        $c->call('duplicateColumn', 0)->assertReturned(3);

        $choices = $c->get('columns.3.choices');
        $this->assertCount(1, $choices);
        $this->assertSame('甲', $choices[0]['label']);
        $this->assertSame('', (string) $choices[0]['id']);
        $this->assertSame(['甲'], array_values($c->get('columns.3.options')));
    }

    #[Test]
    public function 点検待ちがあるあいだは列を複製しない(): void
    {
        $this->editorActing();
        Ledger::factory()->create(['ledger_define_id' => $this->define->id, 'status' => WorkflowStatus::PENDING_INSPECTION]);

        $c = Livewire::test(DefineEdit::class, ['ledgerDefineId' => $this->define->id]);
        $c->call('duplicateColumn', 1)->assertReturned(-1);
        $this->assertNull($c->get('columns.3'));
    }

    #[Test]
    public function 見出しに機密区分と版の行と新しいタブのボタンがあり_木の下の帯に追加の入口がある(): void
    {
        $this->editorActing();
        $this->define->update(['confidentiality_level' => 'confidential']);

        $html = Livewire::test(DefineEdit::class, ['ledgerDefineId' => $this->define->id])->html();

        $this->assertMatchesRegularExpression('/data-define="head-meta".*data-define="meta"/s', $html);
        $this->assertStringContainsString(__('ledger.confidentiality.level.confidential'), $html);
        $this->assertMatchesRegularExpression('/class="ll-conf ll-conf--confidential"[^>]*data-define="head-conf"/', $html);
        $this->assertStringNotContainsString('rotate-2', $html, '浮く判子は見出しに置かない（375px で定義名に重なる）');
        $this->assertStringContainsString('data-define="head-preview-new-tab"', $html);
        $this->assertStringContainsString('data-define="tree-footer"', $html);
        $this->assertStringContainsString('data-define="add-group"', $html);
        $this->assertStringContainsString(__('ledger.define_v2.edit.add_group'), $html);
        $this->assertStringContainsString('data-define="duplicate-column"', $html);
        $this->assertSame(1, substr_count($html, 'data-define="meta"'), '版の行は見出しに 1 つだけ（設定のタブには置かない）');
    }

    #[Test]
    public function 入力形式の印は全部の形式にそろう(): void
    {
        $this->assertSame(
            array_keys(ColumnDefine::typeLabels()),
            array_keys(DefineEdit::TYPE_ICONS)
        );
    }
}
