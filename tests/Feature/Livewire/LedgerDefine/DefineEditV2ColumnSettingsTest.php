<?php

namespace Tests\Feature\Livewire\LedgerDefine;

use App\Livewire\LedgerDefine\V2\DefineEdit;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\GrantsLedgerDefineEdit;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 台帳定義の編集 v2 の X9（#573）: 列の種類ごとの設定（選択肢、添付の制約、例示文、数値、参考画像）が保存の 1 本に載り、
 * 保存の形（#565 の placeholder と options、#566 の choices）で書かれる。入力画面の出し分けは FormColumnLimitsTest、
 * 参考画像の配信の境界は ReferenceImageAccessTest。
 */
class DefineEditV2ColumnSettingsTest extends TestCase
{
    use GrantsLedgerDefineEdit;
    use RefreshDatabaseWithTenant;

    private LedgerDefine $define;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $creator = User::factory()->create();
        $folder = Folder::factory()->create(['tenant_id' => $this->getTenant()->id, 'creator_id' => $creator->id]);
        $this->define = LedgerDefine::factory()->create([
            'tenant_id' => $this->getTenant()->id,
            'folder_id' => $folder->id,
            'column_define' => [
                new ColumnDefine((object) ['id' => 0, 'name' => '区分', 'type' => 'select', 'order' => 1, 'options' => ['日常', '週次'], 'placeholder' => '']),
                new ColumnDefine((object) ['id' => 1, 'name' => '写真', 'type' => 'files', 'order' => 2]),
                new ColumnDefine((object) ['id' => 2, 'name' => '備考', 'type' => 'text', 'order' => 3]),
                new ColumnDefine((object) ['id' => 3, 'name' => '圧力', 'type' => 'number', 'order' => 4, 'options' => ['min' => 0, 'max' => 100, 'step' => 1, 'unit' => 'MPa']]),
            ],
        ]);
        $user = User::factory()->create();
        $this->grantLedgerDefineEdit($user, $folder);
        $this->actingAs($user);
    }

    private function screen()
    {
        return Livewire::test(DefineEdit::class, ['ledgerDefineId' => $this->define->id]);
    }

    #[Test]
    public function 選択肢の説明と廃止と追加と並べ替えが保存され_契約の_options_は廃止を除いた表示名になる(): void
    {
        $this->screen()
            ->assertSet('columns.0.choices.0.label', '日常')
            ->set('columns.0.choices.0.description', '毎朝')
            ->set('columns.0.choices.1.retired', true)
            ->call('addChoice', 0)
            ->set('columns.0.choices.2.label', '臨時')
            ->call('moveChoice', 0, 2, -1)
            ->call('save')
            ->assertHasNoErrors();

        $column = $this->define->fresh()->column_define[0];
        $this->assertSame(['日常', '臨時', '週次'], array_column($column->choices, 'label'));
        $this->assertSame(['日常', '臨時'], $column->options);
        $this->assertSame('毎朝', $column->choices[0]['description']);
        $this->assertTrue($column->choices[2]['retired']);
        $this->assertCount(3, array_unique(array_column($column->choices, 'id')), '新しい選択肢にも固有の値が振られる');
        $this->assertNotContains('', array_column($column->choices, 'id'));
    }

    #[Test]
    public function 選択肢の表示名が空か重なると保存できない_保存済みの選択肢は取り除けず廃止で表す(): void
    {
        $this->screen()->set('columns.0.choices.1.label', '日常')->call('save')->assertHasErrors(['columns.0.choices.1.label']);
        $this->screen()->call('addChoice', 0)->call('save')->assertHasErrors(['columns.0.choices.2.label']);

        $this->screen()->call('removeChoice', 0, 0)->assertCount('columns.0.choices', 2);
        $this->assertSame(['日常', '週次'], $this->define->fresh()->column_define[0]->options);
    }

    #[Test]
    public function 追加して取り除いた選択肢は残らず_古い_options_から作り直されない(): void
    {
        $this->screen()->call('addChoice', 0)->call('removeChoice', 0, 2)->call('save')->assertHasNoErrors();

        $this->assertSame(['日常', '週次'], array_column($this->define->fresh()->column_define[0]->choices, 'label'));
    }

    #[Test]
    public function 選択肢の表示名を変えると_固有の値は同じまま保存される(): void
    {
        $idBefore = $this->define->column_define[0]->choices[0]['id'];

        $this->screen()->set('columns.0.choices.0.label', '毎日')->call('save')->assertHasNoErrors();

        $choice = $this->define->fresh()->column_define[0]->choices[0];
        $this->assertSame('毎日', $choice['label']);
        $this->assertSame($idBefore, $choice['id']);
    }

    #[Test]
    public function 入力形式を選択以外に変えると選択肢は外れ_選択に変えると空の選択肢で始まる(): void
    {
        $this->screen()
            ->set('columns.0.type', 'text')
            ->assertSet('columns.0.choices', null)
            ->set('columns.2.type', 'chk')
            ->assertSet('columns.2.choices', []);
    }

    #[Test]
    public function 添付の制約と例示文が保存の形で書かれる(): void
    {
        $this->screen()
            ->set('columns.1.options.accept', 'image')
            ->set('columns.1.options.max_size_mb', '5')
            ->set('columns.1.options.max_files', '3')
            ->set('columns.2.placeholder', '例: 主射出機 No.3')
            ->call('save')
            ->assertHasNoErrors();

        $columns = $this->define->fresh()->column_define;
        $this->assertSame(['accept' => 'image', 'max_size_mb' => 5, 'max_files' => 3], collect($columns[1]->getInputType()->settings())->all());
        $this->assertSame('例: 主射出機 No.3', $columns[2]->placeholder);
        $this->assertSame('', $columns[0]->placeholder, '設定のない列は空のまま');
    }

    #[Test]
    public function 添付の制約は範囲を外れると保存できない(): void
    {
        $this->screen()->set('columns.1.options.accept', 'exe')->call('save')->assertHasErrors(['columns.1.options.accept']);
        $this->screen()->set('columns.1.options.max_size_mb', '0')->call('save')->assertHasErrors(['columns.1.options.max_size_mb']);
        $this->screen()->set('columns.1.options.max_size_mb', '99999')->call('save')->assertHasErrors(['columns.1.options.max_size_mb']);
        $this->screen()->set('columns.1.options.max_files', '0')->call('save')->assertHasErrors(['columns.1.options.max_files']);
        $this->screen()->set('columns.2.placeholder', str_repeat('あ', 256))->call('save')->assertHasErrors(['columns.2.placeholder']);
    }

    #[Test]
    public function 数値の設定は保存でき_最大値が最小値以下なら保存できない(): void
    {
        $this->screen()->set('columns.3.options.max', '200')->set('columns.3.options.unit', 'kPa')->call('save')->assertHasNoErrors();
        $this->assertSame(200.0, (float) $this->define->fresh()->column_define[3]->getInputType()->max);

        $this->screen()->set('columns.3.options.max', '-5')->call('save')->assertHasErrors(['columns.3.options.max']);
    }

    #[Test]
    public function 参考画像のタイトルとヒントを直して保存でき_外すと保存のあとにファイルが消える(): void
    {
        Storage::fake('public');
        $path = 'column_files/ledger_'.$this->define->id.'_column_2_abc12345_ref.png';
        Storage::disk('public')->put($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
        $columns = $this->define->column_define;
        $columns[2]->setFile(['name' => 'ref.png', 'path' => $path, 'title' => '', 'note' => '']);
        $this->define->update(['column_define' => $columns]);

        $this->screen()->set('columns.2.file.title', '圧力計の読み方')->set('columns.2.file.note', '緑の帯なら正常')->call('save')->assertHasNoErrors();
        $this->assertSame('圧力計の読み方', $this->define->fresh()->column_define[2]->file['title']);

        $this->screen()->call('clearReference', 2);
        Storage::disk('public')->assertExists($path); // 外しただけでは消さない

        $this->screen()->call('clearReference', 2)->call('save')->assertHasNoErrors();
        $this->assertEmpty($this->define->fresh()->column_define[2]->file);
        Storage::disk('public')->assertMissing($path);
    }

    #[Test]
    public function 参考画像のパスを別の定義やテナントのファイルへ書き換えても保存できない(): void
    {
        $other = Tenant::create(['id' => 'tenant-x-'.uniqid(), 'name' => 'X']);
        foreach (['column_files/ledger_999999_column_0_zz_secret.pdf', 'column_files/ledger_'.$this->define->id.'_column_0_../../other.pdf', 'tenants/'.$other->id.'/secret.png'] as $evil) {
            $this->screen()->set('columns.2.file.path', $evil)->call('save')->assertHasErrors(['columns.2.file.path']);
        }
        $this->assertEmpty($this->define->fresh()->column_define[2]->file);
    }

    #[Test]
    public function 参考画像を選んだ直後からタイトルとヒントの欄が出て_保存前の確認にも数えられ_保存で確定する(): void
    {
        Storage::fake('public');
        $png = UploadedFile::fake()->createWithContent('ref.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));

        $screen = $this->screen()
            ->set('columnUploadedFile.2', $png)
            ->assertSet('columns.2.file.pending', 'ref.png')
            ->assertSeeHtml('data-define="reference-title"')
            ->assertSeeHtml('data-define="reference-note"')
            ->assertSee(__('ledger.column.reference_file_title'))
            ->assertSee(__('ledger.column.reference_file_note'));

        $summary = $screen->instance()->confirmSummary([], false);
        $this->assertNotEmpty($summary['items'], 'アップロード待ちが「変更なし」になる');

        $screen->set('columns.2.file.title', '外観')->call('save')->assertHasNoErrors();
        $file = $this->define->fresh()->column_define[2]->file;
        $this->assertSame('外観', $file['title']);
        $this->assertSame('ref.png', $file['name']);
        $this->assertArrayNotHasKey('pending', $file);
        Storage::disk('public')->assertExists($file['path']);
    }

    #[Test]
    public function 形式と大きさの外れたファイルは選んだ時点で断り_印だけ書かれても保存の形に混ざらない(): void
    {
        Storage::fake('public');
        $this->screen()
            ->set('columnUploadedFile.2', UploadedFile::fake()->create('x.exe', 10))
            ->assertHasErrors(['columnUploadedFile.2'])
            ->assertSet('columns.2.file.pending', null);

        $this->screen()->set('columns.2.file.pending', 'forged.png')->call('save')->assertHasNoErrors();
        $this->assertArrayNotHasKey('pending', (array) $this->define->fresh()->column_define[2]->file);
    }

    #[Test]
    public function タブは_aria_のタブの作りで_狭い幅では下の切り替えになる(): void
    {
        $this->screen()
            ->assertSeeHtml('role="tablist"')
            ->assertSeeHtml('aria-controls="define-panel-settings"')
            ->assertSeeHtml('aria-labelledby="define-tab-columns"')
            ->assertSeeHtml('max-sm:order-[90]')
            ->assertSeeHtml('data-define="tab-hint"');
    }

    #[Test]
    public function 識別子は公開プロパティでも書き換えられない(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);

        $this->screen()->set('ledgerDefineId', 9999);
    }
}
