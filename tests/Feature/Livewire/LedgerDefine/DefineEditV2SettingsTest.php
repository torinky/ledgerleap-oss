<?php

namespace Tests\Feature\Livewire\LedgerDefine;

use App\Enums\WorkflowStatus;
use App\Livewire\LedgerDefine\V2\DefineEdit;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;
use Tests\Traits\GrantsLedgerDefineEdit;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 台帳定義の編集 v2 の X7（#571）: 台帳の設定のタブ（台帳名、所属するフォルダー、秘密区分、公開範囲、ワークフロー、説明 3 種）が
 * 列と同じ 1 つの保存（DefineEdit::save）に載り、書き込みの境界を越えない。
 * 秘密区分を下げる保存の確認と注意の行は ConfidentialityLoweringTest の v2 の節。
 */
class DefineEditV2SettingsTest extends TestCase
{
    use GrantsLedgerDefineEdit;
    use RefreshDatabaseWithTenant;

    private LedgerDefine $define;

    private Folder $folder;

    private Folder $readOnlyFolder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $creator = User::factory()->create();
        $tenantId = $this->getTenant()->id;
        $this->folder = Folder::factory()->create(['tenant_id' => $tenantId, 'creator_id' => $creator->id, 'title' => 'Writable']);
        $this->readOnlyFolder = Folder::factory()->create(['tenant_id' => $tenantId, 'creator_id' => $creator->id, 'title' => 'ReadOnly']);
        $this->define = LedgerDefine::factory()->create([
            'tenant_id' => $tenantId,
            'folder_id' => $this->folder->id,
            'title' => 'Before',
            'workflow_enabled' => false,
            'column_define' => [
                new ColumnDefine((object) ['id' => 0, 'name' => 'A', 'type' => 'text', 'order' => 1]),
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
    public function 台帳の設定は列と同じ保存で書かれ_活動履歴は1件になる(): void
    {
        $this->editor();
        $before = Activity::query()->where('subject_type', LedgerDefine::class)->where('subject_id', $this->define->id)->count();

        $this->screen()
            ->set('title', 'After')
            ->set('createDescription', "## 点検の前に\n止める")
            ->set('listDescription', '一覧')
            ->set('detailDescription', '詳細')
            ->set('workflowEnabled', true)
            ->set('columns.0.name', 'A2')
            ->call('save')
            ->assertHasNoErrors();

        $fresh = $this->define->fresh();
        $this->assertSame('After', $fresh->title);
        $this->assertSame("## 点検の前に\n止める", $fresh->create_description);
        $this->assertSame('一覧', $fresh->list_description);
        $this->assertSame('詳細', $fresh->detail_description);
        $this->assertTrue((bool) $fresh->workflow_enabled);
        $this->assertSame('A2', $fresh->column_define[0]->name);
        $after = Activity::query()->where('subject_type', LedgerDefine::class)->where('subject_id', $this->define->id)->count();
        $this->assertSame($before + 1, $after, '設定と列は 1 回の書き込み');
    }

    #[Test]
    public function 台帳名が空の保存は何も書かない(): void
    {
        $this->editor();

        $this->screen()->set('title', '')->set('columns.0.name', 'A2')->call('save')->assertHasErrors(['title']);

        $this->assertSame('Before', $this->define->fresh()->title);
        $this->assertSame('A', $this->define->fresh()->column_define[0]->name);
    }

    #[Test]
    public function 所属するフォルダーの候補は書き込めるフォルダーだけ_選べない行は無効で残る(): void
    {
        $this->editor();

        $options = $this->screen()->instance()->folderIdNameMap;

        $this->assertFalse($options[$this->folder->id]['disabled']);
        $this->assertTrue(! isset($options[$this->readOnlyFolder->id]) || $options[$this->readOnlyFolder->id]['disabled']);
    }

    #[Test]
    public function 書き込めないフォルダーへは移せない(): void
    {
        $this->editor();

        $this->screen()->set('parentFolderId', $this->readOnlyFolder->id)->call('save')->assertHasErrors(['parentFolderId']);

        $this->assertSame($this->folder->id, $this->define->fresh()->folder_id);
    }

    #[Test]
    public function 第2のテナントのフォルダーへは移せない(): void
    {
        $this->editor();
        $tenantB = Tenant::create(['id' => 'tenant-b-'.uniqid(), 'name' => 'B']);
        $folderB = $tenantB->run(fn () => Folder::factory()->create(['title' => 'B folder']));

        $this->screen()->set('parentFolderId', $folderB->id)->call('save');

        $this->assertSame($this->folder->id, $this->define->fresh()->folder_id);
    }

    #[Test]
    public function 点検待ちがあっても_列に触れない保存は台帳の設定を書く(): void
    {
        $this->editor();
        $this->define->forceFill(['workflow_enabled' => true])->save();
        Ledger::factory()->create(['tenant_id' => $this->getTenant()->id, 'ledger_define_id' => $this->define->id, 'status' => WorkflowStatus::PENDING_INSPECTION]);

        $this->screen()->set('title', 'Renamed while pending')->call('save')->assertHasNoErrors();

        $this->assertSame('Renamed while pending', $this->define->fresh()->title);
    }

    #[Test]
    public function 点検待ちがあるあいだ_列を変える保存は台帳の設定も書かない(): void
    {
        $this->editor();
        $this->define->forceFill(['workflow_enabled' => true])->save();
        Ledger::factory()->create(['tenant_id' => $this->getTenant()->id, 'ledger_define_id' => $this->define->id, 'status' => WorkflowStatus::PENDING_INSPECTION]);

        $this->screen()->set('title', 'Blocked')->set('columns.0.name', 'A2')->call('save');

        $fresh = $this->define->fresh();
        $this->assertSame('Before', $fresh->title);
        $this->assertSame('A', $fresh->column_define[0]->name);
    }

    #[Test]
    public function 保存前の確認は変えた設定の項目を数える(): void
    {
        $this->editor();

        $summary = $this->screen()->set('title', 'After')->set('listDescription', 'x')->instance()->confirmSummary();

        $fields = array_column(array_filter($summary['items'], fn ($i) => $i['kind'] === 'setting'), 'field');
        $this->assertEqualsCanonicalizing(['title', 'list_description'], $fields);
        $this->assertSame(2, $summary['content']);
        $this->assertNull($summary['lowering']);
    }

    #[Test]
    public function 閲覧だけの利用者は台帳の設定を書けない(): void
    {
        $this->editor();
        $component = $this->screen();
        $this->actingAs(User::factory()->create());

        try {
            $component->set('title', 'Hacked')->call('save');
        } catch (\Throwable $e) {
            // 403
        }

        $this->assertSame('Before', $this->define->fresh()->title);
    }

    #[Test]
    public function 識別子と列の印は_クライアントから書き換えられない(): void
    {
        $this->editor();

        foreach (['ledgerDefineId' => 999, 'columnsHash' => 'x'] as $prop => $value) {
            try {
                $this->screen()->set($prop, $value);
                $this->fail($prop.' は書き換えられてはならない');
            } catch (CannotUpdateLockedPropertyException) {
                $this->assertTrue(true);
            }
        }
    }

    #[Test]
    public function 確認とプレビューはnative_dialogで囲い込み_未保存の離脱を止める(): void
    {
        $this->editor();

        $html = $this->screen()->html();
        // 3 つの確認とプレビューのシートは showModal で開く <dialog>（背後の inert、最前面だけが Esc を受ける、戻り先）。
        foreach (['define-v2-preview', 'define-v2-confirm', 'define-v2-lowering', 'define-v2-leave', 'define-v2-delete'] as $id) {
            $this->assertStringContainsString('<dialog', $html);
            $this->assertStringContainsString('id="'.$id.'"', $html);
        }
        // 台帳の削除の確認（DF-A08）と、Livewire の秘密区分を下げる警告（ll-lowering、N1）も同じ作りで、合わせて 6。
        $this->assertSame(6, substr_count($html, '$el.showModal()'));
        // 手作りの暗幕と、window の Esc で閉じる処理（外側を奪う）は残さない。
        $this->assertStringNotContainsString('@keydown.escape.window="if (pv)', $html);
        $this->assertStringNotContainsString('z-[95]', $html);
        // 未保存の変更を持つ間は beforeunload で止め、一覧へ戻るは確認を挟む。
        $this->assertStringContainsString('@beforeunload.window', $html);
        $this->assertStringContainsString('leaveOpen = true', $html);
    }

    #[Test]
    public function 画面は台帳の設定のタブと保存バーを1つだけ持つ(): void
    {
        $this->editor();

        $this->screen()
            ->assertSeeHtml('data-define="tab-settings"')
            ->assertSeeHtml('data-define="settings"')
            ->assertDontSeeHtml('data-define="workflow"');
        $html = $this->screen()->html();
        $this->assertSame(1, substr_count($html, 'data-define="save"'));
    }
}
