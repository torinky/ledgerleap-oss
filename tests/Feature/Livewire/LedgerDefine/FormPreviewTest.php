<?php

namespace Tests\Feature\Livewire\LedgerDefine;

use App\Enums\WorkflowStatus;
use App\Livewire\LedgerDefine\V2\FormPreview;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\GrantsLedgerDefineEdit;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 入力画面のプレビュー（#542 X8）。保存しないこと、保存していない定義を映すこと、
 * 選べる記録を LedgerPolicy::view で絞ること、開ける人を定義の更新者に限ることを押さえる。
 */
class FormPreviewTest extends TestCase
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
                new ColumnDefine((object) ['id' => 0, 'name' => '点検者', 'type' => 'text', 'order' => 1, 'group' => 'G1', 'required' => true]),
                new ColumnDefine((object) ['id' => 1, 'name' => '備考', 'type' => 'text', 'order' => 2, 'group' => 'G1']),
            ],
        ]);
    }

    private function editor(bool $canViewLedgers = true): User
    {
        $user = User::factory()->create();
        $this->grantLedgerDefineEdit($user, $this->folder);
        if ($canViewLedgers) {
            Permission::findOrCreate('view_ledgers', 'web');
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $user->givePermissionTo('view_ledgers');
            app(UserService::class)->flushAllUserPermissionsCache();
        }
        $this->actingAs($user);

        return $user;
    }

    private function mountPreview()
    {
        return Livewire::test(FormPreview::class, ['ledgerDefineId' => $this->define->id]);
    }

    #[Test]
    public function 定義を更新できない人には開かない(): void
    {
        $this->actingAs(User::factory()->create());

        $this->mountPreview()->assertForbidden();
    }

    #[Test]
    public function 保存していない列を映し_定義は書き換えない(): void
    {
        $this->editor();
        $before = DB::table('ledger_defines')->where('id', $this->define->id)->value('column_define');

        $this->mountPreview()
            ->assertSee('点検者')
            ->call('applyDraft', [
                0 => ['id' => 0, 'name' => '点検者', 'type' => 'text', 'order' => 1, 'group' => 'G1'],
                7 => ['id' => 7, 'name' => '新しい列', 'type' => 'text', 'order' => 2, 'group' => 'G1'],
            ], '編集中の題')
            ->assertSee('新しい列')
            ->assertSee('編集中の題')
            ->assertDontSee('備考');

        $this->assertSame($before, DB::table('ledger_defines')->where('id', $this->define->id)->value('column_define'));
        $this->assertSame('備考', $this->define->fresh()->column_define[1]->name);
    }

    #[Test]
    public function 一覧と詳細の説明も保存前の値で映す(): void
    {
        $this->editor();

        $this->mountPreview()
            ->call('applyDraft', [0 => ['id' => 0, 'name' => 'A', 'type' => 'text', 'order' => 1]], null, null, '一覧の説明の文', '詳細の説明の文')
            ->assertSee('一覧と詳細の説明')
            ->assertSee('一覧の説明の文')
            ->assertSee('詳細の説明の文');
        $this->assertNotSame('一覧の説明の文', $this->define->fresh()->list_description);
    }

    #[Test]
    public function 型の無い列と数の超過は捨てる(): void
    {
        $this->editor();

        $this->mountPreview()
            ->call('applyDraft', [
                0 => ['id' => 0, 'name' => '有効', 'type' => 'text', 'order' => 1],
                1 => ['id' => 1, 'name' => '型が無い', 'type' => 'nonexistent', 'order' => 2],
                2 => 'not-an-array',
            ])
            ->assertSee('有効')
            ->assertDontSee('型が無い');
    }

    #[Test]
    public function 保存の入口はどれも何も書かない(): void
    {
        $this->editor();
        $ledgers = Ledger::count();
        $activities = Activity::count();

        $component = $this->mountPreview()->set('content.0', '山田');
        foreach (['store', 'saveDirectly', 'saveDraft', 'requestInspection', 'runConfirmedSave', 'continueFromConfirm'] as $method) {
            $component->call($method);
        }
        $component->call('openSaveConfirm', 'save');

        $this->assertSame($ledgers, Ledger::count());
        $this->assertSame($activities, Activity::count());
    }

    #[Test]
    public function 入力内容を確認は検証だけを行い_必須の誤りを返す(): void
    {
        $this->editor();
        $ledgers = Ledger::count();

        $this->mountPreview()
            ->call('tryValidate')
            ->assertSet('tried', true)
            ->assertSee('必須');

        $this->mountPreview()->set('content.0', '山田')->call('tryValidate')->assertSet('tried', true);
        $this->assertSame($ledgers, Ledger::count());
    }

    #[Test]
    public function 記録を選ぶと値を読むだけで書かない(): void
    {
        $this->editor();
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => '佐藤', 1 => 'メモ'],
            'status' => WorkflowStatus::NONE,
        ]);
        $updatedAt = DB::table('ledgers')->where('id', $ledger->id)->value('updated_at');
        $activities = Activity::count();

        $this->mountPreview()
            ->call('selectRecord', $ledger->id)
            ->assertSet('recordId', $ledger->id)
            ->assertSet('content.0', '佐藤')
            ->assertSet('content.1', 'メモ')
            ->call('tryValidate');

        $this->assertSame($updatedAt, DB::table('ledgers')->where('id', $ledger->id)->value('updated_at'));
        $this->assertSame(['佐藤', 'メモ'], array_values($ledger->fresh()->content));
        $this->assertSame($activities, Activity::count());
    }

    #[Test]
    public function 閲覧の権限が無い人には記録が候補に出ず_選べない(): void
    {
        $this->editor(canViewLedgers: false);
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => '非公開', 1 => ''],
            'status' => WorkflowStatus::NONE,
        ]);

        $this->mountPreview()
            ->assertDontSee('#'.$ledger->id)
            ->call('selectRecord', $ledger->id)
            ->assertSet('recordId', 0)
            ->assertSet('content.0', '');
    }

    #[Test]
    public function 別の台帳の記録は選べない(): void
    {
        $this->editor();
        $other = LedgerDefine::factory()->create([
            'tenant_id' => $this->getTenant()->id,
            'folder_id' => $this->folder->id,
            'column_define' => [new ColumnDefine((object) ['id' => 0, 'name' => 'X', 'type' => 'text', 'order' => 1])],
        ]);
        $foreign = Ledger::factory()->create(['ledger_define_id' => $other->id, 'content' => [0 => '別'], 'status' => WorkflowStatus::NONE]);

        $this->mountPreview()
            ->call('selectRecord', $foreign->id)
            ->assertSet('recordId', 0);
    }

    #[Test]
    public function 候補は新しく作った順で_閲覧できる記録だけを出す(): void
    {
        $this->editor();
        $first = Ledger::factory()->create(['ledger_define_id' => $this->define->id, 'content' => [0 => '古い', 1 => ''], 'status' => WorkflowStatus::NONE]);
        $second = Ledger::factory()->create(['ledger_define_id' => $this->define->id, 'content' => [0 => '新しい', 1 => ''], 'status' => WorkflowStatus::NONE]);
        // 更新日時の新しさでは並べない（数万件の台帳で全件の並べ替えになる）。古い方を更新し直しても、作った順のまま。
        DB::table('ledgers')->where('id', $first->id)->update(['updated_at' => now()->addDay()]);

        $this->mountPreview()
            ->assertSeeInOrder(['#'.$second->id, '#'.$first->id]);
    }

    #[Test]
    public function 列の並びは_order_に従い_自動で入る列は入力に出さず理由を知らせる(): void
    {
        $this->editor();
        // 列 ID の昇順（ブラウザを往復した形）で届いても、order の順（編集のツリーと同じ）に描く。
        $screen = $this->mountPreview()
            ->call('applyDraft', [
                0 => ['id' => 0, 'name' => '日付の列', 'type' => 'YMD', 'order' => 1, 'options' => ['default_offset' => '0d', 'overwrite_existing' => false]],
                1 => ['id' => 1, 'name' => '二番目の列', 'type' => 'text', 'order' => 3],
                2 => ['id' => 2, 'name' => '最初の列', 'type' => 'text', 'order' => 0],
            ])
            ->assertSeeHtml('data-ll-preview-auto')
            ->assertSee('日付の列（0d）');

        // 応答には、列 ID の昇順の下書き（スナップショット）も入る。描いた HTML だけで並びを見る。
        $html = $screen->html();
        $this->assertLessThan(strpos($html, '二番目の列'), strpos($html, '最初の列'));
    }

    #[Test]
    public function プレビューの添付は_見た目は実物と同じで_選ぶ操作は働かない(): void
    {
        $this->editor();
        $this->mountPreview()
            ->call('applyDraft', [0 => ['id' => 0, 'name' => '写真', 'type' => 'files', 'order' => 1]])
            ->assertSeeHtml('data-ll-files="0"')
            ->assertSeeHtml('preview: true');
    }

    #[Test]
    public function 単独の画面は最初の応答でフォームを描かず_定義を受けるか保存済みを選ぶと描く(): void
    {
        $this->editor();
        $screen = Livewire::test(FormPreview::class, ['ledgerDefineId' => $this->define->id, 'deferRender' => true])
            ->assertSeeHtml('data-ll-preview-shell')
            ->assertDontSeeHtml('data-ll-preview-band');

        $screen->call('showSaved')
            ->assertDontSeeHtml('data-ll-preview-shell')
            ->assertSeeHtml('data-ll-preview-band');

        Livewire::test(FormPreview::class, ['ledgerDefineId' => $this->define->id, 'deferRender' => true])
            ->call('applyDraft', [0 => ['id' => 0, 'name' => 'A', 'type' => 'text', 'order' => 1]])
            ->assertDontSeeHtml('data-ll-preview-shell')
            ->assertSeeHtml('data-ll-preview-band');
    }

    #[Test]
    public function 描くかどうかの印は画面から書き換えられない(): void
    {
        $this->editor();
        $this->expectException(CannotUpdateLockedPropertyException::class);
        $this->mountPreview()->set('deferRender', true);
    }

    #[Test]
    public function プレビューの_ur_lはフラグが入っていて定義を更新できる人だけが開ける(): void
    {
        $url = '/'.$this->getTenant()->id.'/ledgerDefine/'.$this->define->id.'/preview';
        $this->withoutVite();

        config(['ledgerleap.features.ledger_v2' => true]);
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();

        $this->editor();
        $this->get($url)->assertOk()->assertSeeLivewire(FormPreview::class);

        config(['ledgerleap.features.ledger_v2' => false]);
        $this->get($url)->assertNotFound();
    }
}
