<?php

namespace Tests\Feature\Livewire\LedgerDefine;

use App\Enums\WorkflowStatus;
use App\Livewire\LedgerDefine\ModifyColumn;
use App\Livewire\LedgerDefine\V2\DefineEdit;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Services\ColumnDisclosureMarkService;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;
use Tests\Traits\GrantsLedgerDefineEdit;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 列の「権限が無くても見せる」印（#660、ADR 10 §4）。付けられる型、付けられる人、確認と警告の記録、複製で残ること。
 */
class DefineEditV2DisclosureMarkTest extends TestCase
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
            'column_define' => [
                new ColumnDefine((object) ['id' => 0, 'name' => '管理番号', 'type' => 'auto_number', 'order' => 1, 'options' => ['prefix' => '', 'digits' => 3, 'revision' => '']]),
                new ColumnDefine((object) ['id' => 1, 'name' => '件名', 'type' => 'text', 'order' => 2]),
                new ColumnDefine((object) ['id' => 2, 'name' => '備考', 'type' => 'textarea', 'order' => 3]),
                new ColumnDefine((object) ['id' => 3, 'name' => '担当', 'type' => 'user_name', 'order' => 4]),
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

    private function saved(): LedgerDefine
    {
        return LedgerDefine::query()->findOrFail($this->define->id);
    }

    #[Test]
    public function 初期値は偽で_画面にも偽で載る(): void
    {
        $this->editor();

        foreach ($this->saved()->column_define as $column) {
            $this->assertFalse($column->disclose_identity);
        }
        $this->screen()->assertSet('columns.0.disclose_identity', false);
    }

    #[Test]
    public function 付けた列だけが保存され_付けない列は偽のまま残る(): void
    {
        $this->editor();

        $this->screen()
            ->set('columns.0.disclose_identity', true)
            ->set('columns.3.disclose_identity', true)
            ->call('save')
            ->assertHasNoErrors();

        $marks = $this->saved()->column_define->mapWithKeys(fn ($c) => [$c->id => $c->disclose_identity])->all();
        $this->assertSame([0 => true, 1 => false, 2 => false, 3 => true], $marks);
    }

    #[Test]
    public function 長文の列には付けられない_保存でも断る(): void
    {
        $this->editor();

        $c = $this->screen()->set('columns.2.disclose_identity', true);
        // 付けた直後に、サーバーが外す
        $c->assertSet('columns.2.disclose_identity', false);

        // 公開の columns を書き換えて保存に持ち込んでも断る
        $c->set('columns.2.type', 'textarea');
        $columns = $c->get('columns');
        $columns[2]['disclose_identity'] = true;
        $c->set('columns', $columns)->call('save')->assertHasErrors(['columns.2.disclose_identity']);

        $this->assertFalse($this->saved()->column_define->firstWhere('id', 2)->disclose_identity);
        $this->assertSame(0, Activity::query()->where('event', ColumnDisclosureMarkService::EVENT_ENABLED)->count());
    }

    #[Test]
    public function 付けられない型へ変えると印は外れる(): void
    {
        $this->editor();

        $this->screen()
            ->set('columns.1.disclose_identity', true)
            ->set('columns.1.type', 'textarea')
            ->assertSet('columns.1.disclose_identity', false);
    }

    #[Test]
    public function 付けた保存と外した保存が_警告で記録される(): void
    {
        $user = $this->editor();

        $this->screen()->set('columns.0.disclose_identity', true)->call('save')->assertHasNoErrors();

        $on = Activity::query()->where('event', ColumnDisclosureMarkService::EVENT_ENABLED)->latest('id')->first();
        $this->assertNotNull($on);
        $this->assertSame('warning', $on->properties['severity']);
        $this->assertSame($user->id, $on->causer_id);
        $this->assertSame($this->define->id, $on->subject_id);
        $this->assertSame([['id' => 0, 'name' => '管理番号']], $on->properties['columns']);

        $this->screen()->set('columns.0.disclose_identity', false)->call('save')->assertHasNoErrors();

        $off = Activity::query()->where('event', ColumnDisclosureMarkService::EVENT_DISABLED)->latest('id')->first();
        $this->assertNotNull($off);
        $this->assertSame('warning', $off->properties['severity']);
        $this->assertSame([['id' => 0, 'name' => '管理番号']], $off->properties['columns']);
    }

    #[Test]
    public function 変えない保存は_記録を増やさない(): void
    {
        $this->editor();
        $this->screen()->set('columns.0.disclose_identity', true)->call('save');
        $before = Activity::query()->whereIn('event', [ColumnDisclosureMarkService::EVENT_ENABLED, ColumnDisclosureMarkService::EVENT_DISABLED])->count();

        $this->screen()->set('title', '別の題')->call('save')->assertHasNoErrors();

        $this->assertSame($before, Activity::query()->whereIn('event', [ColumnDisclosureMarkService::EVENT_ENABLED, ColumnDisclosureMarkService::EVENT_DISABLED])->count());
    }

    #[Test]
    public function 付けた列を削除した保存は_外したと記録される(): void
    {
        $this->editor();
        $this->screen()->set('columns.1.disclose_identity', true)->call('save');

        $this->screen()->call('removeColumn', 1)->call('save')->assertHasNoErrors();

        $off = Activity::query()->where('event', ColumnDisclosureMarkService::EVENT_DISABLED)->latest('id')->first();
        $this->assertSame([['id' => 1, 'name' => '件名']], $off?->properties['columns']);
    }

    #[Test]
    public function 確認の文面に_付ける列と外す列と秘密区分が出る(): void
    {
        $this->editor();
        $this->define->update(['confidentiality_level' => 'confidential']);

        $summary = $this->screen()->set('columns.0.disclose_identity', true)->call('confirmSummary')->effects['returns'][0] ?? null;

        $this->assertSame(['管理番号'], $summary['disclosure']['enabled']);
        $this->assertSame([], $summary['disclosure']['disabled']);
        $this->assertNotEmpty($summary['disclosure']['level']);
    }

    #[Test]
    public function 変えていなければ確認に印の項目は出ない(): void
    {
        $this->editor();

        $summary = $this->screen()->call('confirmSummary')->effects['returns'][0] ?? null;

        $this->assertNull($summary['disclosure']);
    }

    #[Test]
    public function 定義を変えられない人は付けられない_往復ごとに判定する(): void
    {
        $this->editor();
        $c = $this->screen();

        // 開いたあとで権限を失った人（Livewire の更新は middleware を通らない）
        $this->actingAs(User::factory()->create());

        $c->set('columns.0.disclose_identity', true)->assertStatus(403);
        $this->assertFalse($this->saved()->column_define->firstWhere('id', 0)->disclose_identity);
    }

    #[Test]
    public function 定義を変えられない人は画面を開けない(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(DefineEdit::class, ['ledgerDefineId' => $this->define->id])->assertForbidden();
    }

    #[Test]
    public function 列を複製しても印は残り_保存で付けた記録になる(): void
    {
        $this->editor();
        $this->screen()->set('columns.0.disclose_identity', true)->call('save');

        $c = $this->screen()->call('duplicateColumn', 0);
        $c->assertSet('columns.4.disclose_identity', true)->call('save')->assertHasNoErrors();

        $this->assertTrue($this->saved()->column_define->firstWhere('id', 4)->disclose_identity);
        $last = Activity::query()->where('event', ColumnDisclosureMarkService::EVENT_ENABLED)->latest('id')->first();
        $this->assertSame(4, $last->properties['columns'][0]['id']);
    }

    #[Test]
    public function 保存した列の配列に印が載り_読み直しても落ちない(): void
    {
        $column = new ColumnDefine((object) ['id' => 0, 'name' => 'X', 'type' => 'text', 'order' => 1, 'disclose_identity' => true]);

        $this->assertTrue($column->toArray()['disclose_identity']);
        $this->assertTrue((new ColumnDefine($column->toArray()))->disclose_identity);
        $this->assertTrue(json_decode(json_encode($column), true)['disclose_identity']);
        $this->assertTrue(ColumnDefine::normalizeArrayOrCollection([$column])[0]['disclose_identity']);
    }

    #[Test]
    public function 付けられない型の保存値は_読み込みで無視する(): void
    {
        $column = new ColumnDefine((object) ['id' => 0, 'name' => 'X', 'type' => 'textarea', 'order' => 1, 'disclose_identity' => true]);

        $this->assertFalse($column->disclose_identity);
        $this->assertSame(['auto_number', 'text', 'user_name'], ColumnDefine::DISCLOSABLE_TYPES);
    }

    #[Test]
    public function 旧の編集画面からは_印を付け外しできない(): void
    {
        $this->editor();
        $this->define->update(['column_define' => [
            new ColumnDefine((object) ['id' => 0, 'name' => '管理番号', 'type' => 'auto_number', 'order' => 1, 'options' => ['prefix' => '', 'digits' => 3, 'revision' => ''], 'disclose_identity' => true]),
            new ColumnDefine((object) ['id' => 1, 'name' => '件名', 'type' => 'text', 'order' => 2]),
        ]]);

        // 付けていない列へ付けようとし、付いている列を外そうとして保存する（公開プロパティを書き換えた往復）
        Livewire::test(ModifyColumn::class, ['ledgerDefineId' => $this->define->id])
            ->set('columns.1.disclose_identity', true)
            ->set('columns.0.disclose_identity', false)
            ->call('save');

        $marks = $this->saved()->column_define->mapWithKeys(fn ($c) => [$c->id => $c->disclose_identity])->all();
        $this->assertSame([0 => true, 1 => false], $marks, '旧の画面は保存済みの値に戻す');

        Livewire::test(ModifyColumn::class, ['ledgerDefineId' => $this->define->id])
            ->set('columns.1.disclose_identity', true)
            ->call('saveColumn', 1);
        $this->assertFalse($this->saved()->column_define->firstWhere('id', 1)->disclose_identity);
        $this->assertSame(0, Activity::query()->where('event', ColumnDisclosureMarkService::EVENT_ENABLED)->count());
    }

    #[Test]
    public function 付けられない型の印は_鍵が届かない保存でも残らない(): void
    {
        $this->editor();
        // 保存済みの JSON に、付けられない型の列の印が残っている（過去の書き込みや別の経路の名残）
        \DB::table('ledger_defines')->where('id', $this->define->id)->update(['column_define' => json_encode([
            ['id' => 0, 'name' => '備考', 'type' => 'textarea', 'order' => 1, 'disclose_identity' => true, 'required' => false, 'unique' => false, 'display_level' => 3, 'group' => null],
        ])]);

        $define = LedgerDefine::query()->findOrFail($this->define->id);
        $this->assertFalse($define->column_define[0]->disclose_identity, '読み込みで落とす');

        // 鍵を持たない列として保存すると、元の値が写される経路。保存の窓口で落とす
        $define->column_define = [['id' => 0, 'name' => '備考', 'type' => 'textarea', 'order' => 1]];
        $define->save();

        $raw = json_decode(\DB::table('ledger_defines')->where('id', $this->define->id)->value('column_define'), true);
        $this->assertFalse((bool) ($raw[0]['disclose_identity'] ?? false));
    }

    #[Test]
    public function 点検待ちで列がロックされた保存は_印を変えない(): void
    {
        $this->editor();
        $this->define->forceFill(['workflow_enabled' => true])->save();
        Ledger::factory()->create(['ledger_define_id' => $this->define->id, 'status' => WorkflowStatus::PENDING_INSPECTION]);

        $this->screen()->set('columns.0.disclose_identity', true)->call('save');

        $this->assertFalse($this->saved()->column_define->firstWhere('id', 0)->disclose_identity);
        $this->assertSame(0, Activity::query()->where('event', ColumnDisclosureMarkService::EVENT_ENABLED)->count());
    }
}
