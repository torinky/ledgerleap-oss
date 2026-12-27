<?php

namespace Tests\Feature\Livewire\LedgerDefine;

use App\Enums\WorkflowStatus;
use App\Livewire\LedgerDefine\V2\DefineEdit;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\GrantsLedgerDefineEdit;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 台帳定義の編集 v2 の X6（#570）: 列の追加と削除、保存の 1 本化、保存前の確認の数、木の幅、書き込みの境界。
 */
class DefineEditV2SaveTest extends TestCase
{
    use GrantsLedgerDefineEdit;
    use RefreshDatabaseWithTenant;

    private LedgerDefine $define;

    private Folder $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $creator = User::factory()->create();
        $this->folder = Folder::factory()->create(['tenant_id' => $this->getTenant()->id, 'creator_id' => $creator->id]);
        $this->define = LedgerDefine::factory()->create([
            'tenant_id' => $this->getTenant()->id,
            'folder_id' => $this->folder->id,
            'workflow_enabled' => true,
            'column_define' => [
                new ColumnDefine((object) ['id' => 0, 'name' => 'A', 'type' => 'text', 'order' => 1, 'group' => 'G1']),
                new ColumnDefine((object) ['id' => 1, 'name' => 'B', 'type' => 'text', 'order' => 2, 'group' => 'G1']),
                new ColumnDefine((object) ['id' => 2, 'name' => 'C', 'type' => 'text', 'order' => 3, 'group' => 'G2']),
            ],
        ]);
    }

    private function editor(): User
    {
        $user = User::factory()->create();
        $this->grantLedgerDefineEdit($user, $this->folder);
        $this->actingAs($user);

        return $user;
    }

    private function screen()
    {
        return Livewire::test(DefineEdit::class, ['ledgerDefineId' => $this->define->id]);
    }

    #[Test]
    public function 列を追加すると_選んでいる列の直後_同じ区切りに入り_列_i_dは再利用しない(): void
    {
        $this->editor();

        $c = $this->screen()->call('addColumnAfter', 0);

        $c->assertSet('selectedId', 3)->assertSet('columns.3.group', 'G1')->assertSet('columns.3.name', '');
        $orders = collect($c->get('columns'))->sortBy('order')->keys()->values()->all();
        $this->assertSame([0, 3, 1, 2], $orders);
        $this->assertSame([1, 2, 3, 4], collect($c->get('columns'))->pluck('order')->sort()->values()->all());
    }

    #[Test]
    public function 名前が空の列は保存できない_保存すると追加した列が残る(): void
    {
        $this->editor();

        $this->screen()->call('addColumnAfter', 2)->call('save')->assertHasErrors(['columns.3.name']);
        $this->assertCount(3, $this->define->fresh()->column_define);

        $this->screen()->call('addColumnAfter', 2)->set('columns.3.name', 'D')->call('save')->assertHasNoErrors();
        $this->assertSame(['A', 'B', 'C', 'D'], collect($this->define->fresh()->column_define)->sortBy('order')->pluck('name')->all());
    }

    #[Test]
    public function 列を削除すると選択が隣へ移り_保存で消える_列_i_dは詰めない(): void
    {
        $this->editor();

        $this->screen()->set('selectedId', 1)->call('removeColumn', 1)->assertSet('selectedId', 2)->call('save');

        $saved = collect($this->define->fresh()->column_define)->keyBy('id');
        $this->assertSame([0, 2], $saved->keys()->sort()->values()->all());
        $this->assertSame(2, (int) $saved[2]->order);
    }

    #[Test]
    public function 保存前の確認は_削除した列と種類を変えた列を返し_値のある記録の数は別の往復で_1回の走査で数える(): void
    {
        $this->editor();
        Ledger::factory()->create(['ledger_define_id' => $this->define->id, 'content' => [0 => 'x', 1 => 'y', 2 => ''], 'status' => WorkflowStatus::NONE]);
        Ledger::factory()->create(['ledger_define_id' => $this->define->id, 'content' => [0 => 'x', 1 => '', 2 => ''], 'status' => WorkflowStatus::NONE]);

        $this->screen()->call('removeColumn', 0)->set('columns.1.type', 'number')
            ->call('confirmSummary')
            ->assertReturned(function (array $r) {
                $remove = collect($r['items'])->firstWhere('kind', 'remove');
                $type = collect($r['items'])->firstWhere('kind', 'type');

                return $remove['columnId'] === 0 && $type['columnId'] === 1 && ! array_key_exists('records', $remove);
            })
            ->call('countRecordsWithValue', [0, 1, 2, 99])
            ->assertReturned(fn (array $n) => $n === [0 => 2, 1 => 1, 2 => 0]);
    }

    #[Test]
    public function 保存前の確認は_内容の変更と並びの変更を分けて数える(): void
    {
        $this->editor();

        $this->screen()
            ->set('columns.1.hint', 'h')
            ->set('columns.2.order', 1)->set('columns.0.order', 2)->set('columns.1.order', 3)
            ->call('confirmSummary', [2], false)
            ->assertReturned(fn (array $r) => $r['content'] === 1 && $r['order'] === 1);
    }

    #[Test]
    public function ソート順位の変更は内容の変更として保存される(): void
    {
        $this->editor();

        $this->screen()->set('columns.0.sort_index', 1)
            ->call('confirmSummary')->assertReturned(fn (array $r) => $r['content'] === 1)
            ->call('save');

        $this->assertSame(1, (int) collect($this->define->fresh()->column_define)->firstWhere('id', 0)->sort_index);
    }

    #[Test]
    public function ワークフローを切ると_点検待ちと承認待ちの記録がなしに戻り_確認に件数が出て_列の変更も同じ保存で通る(): void
    {
        $this->editor();
        $a = Ledger::factory()->create(['ledger_define_id' => $this->define->id, 'status' => WorkflowStatus::PENDING_INSPECTION]);
        $b = Ledger::factory()->create(['ledger_define_id' => $this->define->id, 'status' => WorkflowStatus::PENDING_APPROVAL]);
        $c = Ledger::factory()->create(['ledger_define_id' => $this->define->id, 'status' => WorkflowStatus::APPROVED]);

        $this->screen()
            ->set('workflowEnabled', false)->set('columns.0.name', 'A2')
            ->call('confirmSummary')
            ->assertReturned(fn (array $r) => collect($r['items'])->firstWhere('kind', 'workflow_off')['records'] === 2)
            ->call('save');

        $this->assertFalse((bool) $this->define->fresh()->workflow_enabled);
        $this->assertSame('A2', collect($this->define->fresh()->column_define)->firstWhere('id', 0)->name);
        $this->assertSame(WorkflowStatus::NONE, $a->fresh()->status);
        $this->assertSame(WorkflowStatus::NONE, $b->fresh()->status);
        $this->assertSame(WorkflowStatus::APPROVED, $c->fresh()->status, '承認済みは戻さない');
    }

    #[Test]
    public function 検証に落ちた保存は_ワークフローも記録も変えない(): void
    {
        $this->editor();
        $a = Ledger::factory()->create(['ledger_define_id' => $this->define->id, 'status' => WorkflowStatus::PENDING_INSPECTION]);

        $this->screen()->set('workflowEnabled', false)->set('columns.0.name', '')->call('save')->assertHasErrors();

        $this->assertTrue((bool) $this->define->fresh()->workflow_enabled);
        $this->assertSame(WorkflowStatus::PENDING_INSPECTION, $a->fresh()->status);
    }

    #[Test]
    public function ワークフローを切らない保存は_点検待ちがあれば列を書かない(): void
    {
        $this->editor();
        Ledger::factory()->create(['ledger_define_id' => $this->define->id, 'status' => WorkflowStatus::PENDING_APPROVAL]);

        $this->screen()->set('columns.0.name', 'A2')->call('save');

        $this->assertSame('A', collect($this->define->fresh()->column_define)->firstWhere('id', 0)->name);
    }

    #[Test]
    public function 閲覧だけの利用者は_保存_追加_削除_幅の保存の操作を呼んでも変更できない(): void
    {
        $editor = $this->editor();
        $viewer = User::factory()->create();

        foreach ([['save', []], ['addColumnAfter', [0]], ['removeColumn', [0]], ['setTreeWidth', [400]], ['suggestColumnNames', [0, 'A']], ['countRecordsWithValue', [[0]]]] as [$method, $args]) {
            $this->actingAs($editor);
            $c = $this->screen();
            $this->actingAs($viewer);
            $c->call($method, ...$args)->assertForbidden();
        }

        $this->assertCount(3, $this->define->fresh()->column_define);
        $this->assertTrue((bool) $this->define->fresh()->workflow_enabled);
    }

    #[Test]
    public function 列名の候補と同名異型の警告は編集できる人にだけ返る(): void
    {
        $this->editor();

        $this->screen()
            ->call('suggestColumnNames', 0, 'A')->assertReturned(fn ($r) => is_array($r))
            ->call('checkColumnNameTypeCollision', 0, 'A')->assertReturned(fn ($r) => is_array($r));
    }

    #[Test]
    public function 木の幅は利用者ごとに保存され_範囲に丸められ_クライアントから直接は書き換えられない(): void
    {
        $user = $this->editor();

        $this->screen()->call('setTreeWidth', 5000)->assertSet('treeWidth', 720)
            ->call('setTreeWidth', 10)->assertSet('treeWidth', 280)
            ->call('setTreeWidth', 400)->assertSet('treeWidth', 400);
        $this->assertSame(400, $user->fresh()->ui_preferences['define_tree_width']);
        $this->screen()->assertSet('treeWidth', 400);

        $this->screen()->call('setTreeWidth', null)->assertSet('treeWidth', null);

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $this->screen()->set('treeWidth', 300);
    }

    #[Test]
    public function 木の幅のつまみは_分離記号の役割と値と最小の押せる範囲の部品を持つ(): void
    {
        $this->editor();

        $this->screen()
            ->assertSee('role="separator"', false)
            ->assertSee('data-define="tree-resize"', false)
            ->assertSee('ll-tree-resize', false);
    }

    #[Test]
    public function 画面を開いたあとに別の人が保存していたら_何も書かず記録も戻さない(): void
    {
        $this->editor();
        $this->define->forceFill(['workflow_enabled' => false])->save();
        $screen = $this->screen();
        // 別の管理者が、開いたあとにワークフローを有効にし、点検待ちの記録ができた
        $this->define->forceFill(['workflow_enabled' => true, 'updated_at' => now()->addMinute()])->save();
        $pending = Ledger::factory()->create(['ledger_define_id' => $this->define->id, 'status' => WorkflowStatus::PENDING_INSPECTION]);

        // 点検待ちがあるあいだも通る「台帳の設定だけ」の保存で、版の照合だけが止める
        $screen->set('title', 'Renamed')->call('save');

        $fresh = $this->define->fresh();
        $this->assertNotSame('Renamed', $fresh->title, '別の人が先に保存していたら、上書きしない');
        $this->assertTrue((bool) $fresh->workflow_enabled, '触れていない切替を書き戻さない');
        $this->assertSame(WorkflowStatus::PENDING_INSPECTION, $pending->fresh()->status);
    }

    #[Test]
    public function 切替に触れていない保存は_ワークフローを書かない(): void
    {
        $this->editor();
        $this->define->forceFill(['workflow_enabled' => false])->save();
        $pending = Ledger::factory()->create(['ledger_define_id' => $this->define->id, 'status' => WorkflowStatus::PENDING_INSPECTION]);
        $screen = $this->screen();
        // 版の印が変わらない形で、DB だけが有効になった（版の照合を通っても、切替を書き戻さないことを見る）
        DB::table('ledger_defines')->where('id', $this->define->id)->update(['workflow_enabled' => true]);

        $screen->set('title', 'Renamed')->call('save');

        $this->assertSame('Renamed', $this->define->fresh()->title);
        $this->assertTrue((bool) $this->define->fresh()->workflow_enabled);
        $this->assertSame(WorkflowStatus::PENDING_INSPECTION, $pending->fresh()->status);
    }

    #[Test]
    public function 定義の書き込みが落ちたら_記録は戻らない(): void
    {
        $this->editor();
        $a = Ledger::factory()->create(['ledger_define_id' => $this->define->id, 'status' => WorkflowStatus::PENDING_INSPECTION]);
        $screen = $this->screen()->set('workflowEnabled', false)->set('columns.0.name', 'A2');
        LedgerDefine::saving(fn () => throw new \RuntimeException('定義の書き込みの失敗'));

        try {
            $screen->call('save');
        } catch (\Throwable) {
            // 書き込みの失敗
        }

        $this->assertTrue((bool) $this->define->fresh()->workflow_enabled);
        $this->assertSame(WorkflowStatus::PENDING_INSPECTION, $a->fresh()->status, '定義が書けないうちは記録を戻さない');
    }

    #[Test]
    public function 保存が通ると_真を返し_誤りの一覧は空になる(): void
    {
        $this->editor();

        $c = $this->screen()->set('columns.0.name', 'A2')->call('save')->assertReturned(true);

        $this->assertSame([], $c->get('errorItems'));
        $this->assertSame('A2', collect($this->define->fresh()->column_define)->firstWhere('id', 0)->name);
    }

    #[Test]
    public function 検証に落ちた保存は_誤りを列と項目で一覧に持ち_直した項目だけ外れる(): void
    {
        $this->editor();

        $c = $this->screen()->set('columns.1.sort_index', 0)->set('columns.2.name', '')->call('save')->assertHasErrors();

        $items = collect($c->get('errorItems'));
        $this->assertSame('columns', $items->firstWhere('field', 'sort_index')['tab']);
        $this->assertSame(1, $items->firstWhere('field', 'sort_index')['id']);
        $this->assertSame(2, $items->firstWhere('field', 'name')['id']);
        $this->assertStringContainsString(__('ledger.define_v2.edit.field_name'), $items->firstWhere('field', 'name')['message'], '列の項目名で読める文にする');

        $c->set('columns.1.sort_index', 1);
        $left = collect($c->get('errorItems'));
        $this->assertNull($left->firstWhere('field', 'sort_index'), '直した項目の誤りは外れる');
        $this->assertNotNull($left->firstWhere('field', 'name'), '直していない項目の誤りは残る');
    }

    #[Test]
    public function 台帳の設定の誤りも_誤りの一覧に載る(): void
    {
        $this->editor();

        $items = collect($this->screen()->set('title', '')->call('save')->assertHasErrors(['title'])->get('errorItems'));

        $this->assertSame('settings', $items->firstWhere('field', 'title')['tab']);
        $this->assertNull($items->firstWhere('field', 'title')['id']);
    }

    #[Test]
    public function 画面は誤りの帯と保存バーのエラーの印_前の列と次の列_離れる確認の保存して戻るを持つ(): void
    {
        $this->editor();

        $html = $this->screen()->html();

        foreach (['data-define="error-band"', 'data-define="error-count"', 'data-define="prev-column"', 'data-define="next-column"', 'data-define="leave-save"', 'data-define="confirm-loss"', 'data-define="detail-pos"'] as $mark) {
            $this->assertStringContainsString($mark, $html);
        }
        $this->assertStringContainsString(__('ledger.save_and_return'), $html);
        $this->assertStringContainsString(__('ledger.define_v2.edit.confirm_loss_check'), $html);
        $this->assertStringContainsString('data-ll-required', $html, '表示名と入力形式のラベルに必須の印と左の帯');
        $this->assertSame(3, substr_count($html, 'data-define="field-name"'), '列ごとに 1 つ');
    }
}
