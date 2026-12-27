<?php

namespace Tests\Feature\Import;

use App\Enums\FolderPermissionType;
use App\Enums\WorkflowStatus;
use App\Imports\LedgerImport;
use App\Imports\LedgerImportPreflight;
use App\Livewire\Ledger\V2\ImportDrawer;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerImportRun;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\Ledger\LedgerImportCheckCsv;
use App\Services\Ledger\LedgerImportTargetSamples;
use App\Services\UserService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 取り込み前の確認で、変わるレコードと前後の値、取り込まない理由を示す（#633、IM-B06）。
 */
#[CoversClass(LedgerImportTargetSamples::class)]
#[CoversClass(LedgerImportPreflight::class)]
#[CoversClass(ImportDrawer::class)]
class LedgerImportTargetSamplesTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected bool $fakeQueue = false;

    private User $user;

    private Folder $folder;

    private LedgerDefine $ledgerDefine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        // 確認結果の CSV を、実際の置き場に残さない。
        Storage::fake(LedgerImportCheckCsv::DISK);
        $this->tenant = $this->getTenant();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
        $this->folder = Folder::create([
            'title' => 'Target Samples Folder',
            'tenant_id' => $this->tenant->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);
        $this->ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'folder_id' => $this->folder->id,
            'workflow_enabled' => true,
            'column_define' => [
                new ColumnDefine(0, '件名', 'text', 1, [], false, false, 1, '', [], 1, null),
                new ColumnDefine(1, '担当者', 'text', 2, [], false, false, 2, '', [], 1, null),
                new ColumnDefine(2, '備考', 'textarea', 3, [], false, false, 3, '', [], 3, null),
            ],
        ]);
    }

    /** @param  list<string>  $permissions */
    private function grant(array $permissions): void
    {
        $role = Role::findOrCreate('target-samples-role', 'web');
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
            $role->givePermissionTo($permission);
        }
        $this->user->assignRole($role);
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $this->folder->id,
            'permission' => FolderPermissionType::WRITE,
            'modifier_id' => $this->user->id,
        ]);
        $this->app->make(PermissionRegistrar::class)->forgetCachedPermissions();
        app(UserService::class)->flushAllUserPermissionsCache();
    }

    /** @param  array<int, mixed>  $content */
    private function record(array $content, WorkflowStatus $status = WorkflowStatus::DRAFT): Ledger
    {
        return Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => $content,
            'status' => $status,
        ]);
    }

    /** @param  list<list<string|int>>  $rows */
    private function csv(array $rows): string
    {
        $quote = fn (array $cells) => implode(',', array_map(fn ($cell) => '"'.str_replace('"', '""', (string) $cell).'"', $cells));

        return implode("\n", array_map($quote, [['[[[id]]]', '件名', '担当者', '備考'], ...$rows]))."\n";
    }

    private function check(array $rows): LedgerImportPreflight
    {
        $path = tempnam(sys_get_temp_dir(), 'targets');
        file_put_contents($path, $this->csv($rows));
        $preflight = new LedgerImportPreflight($this->ledgerDefine, LedgerImport::MODE_UPDATE, $this->user->id);
        Excel::import($preflight, $path, null, \Maatwebsite\Excel\Excel::CSV);
        unlink($path);

        return $preflight;
    }

    #[Test]
    public function 変更する行だけを入れ替えた2つのcsvを区別できる(): void
    {
        $this->grant(['view_ledgers', 'create_ledgers', 'update_ledgers']);
        $first = $this->record([0 => '契約書A', 1 => '佐藤', 2 => '']);
        $second = $this->record([0 => '契約書B', 1 => '鈴木', 2 => '']);

        $a = $this->check([[$first->id, '契約書A', '高橋', ''], [$second->id, '契約書B', '鈴木', '']]);
        $b = $this->check([[$first->id, '契約書A', '佐藤', ''], [$second->id, '契約書B', '高橋', '']]);

        // 件数だけでは区別できない。
        $this->assertSame($a->counts(), $b->counts());

        $this->assertSame([[
            'line' => 2, 'ledger_id' => $first->id, 'name' => '契約書A', 'readable' => true,
            'changes' => [['name' => '担当者', 'before' => '佐藤', 'after' => '高橋']],
            'more_changes' => 0, 'hidden_changes' => 0,
        ]], $a->targetSamples()['updated']);
        $this->assertSame([[
            'line' => 3, 'ledger_id' => $second->id, 'name' => '契約書B', 'readable' => true,
            'changes' => [['name' => '担当者', 'before' => '鈴木', 'after' => '高橋']],
            'more_changes' => 0, 'hidden_changes' => 0,
        ]], $b->targetSamples()['updated']);
    }

    #[Test]
    public function 確認画面が2つのcsvの違いを前後の値で示す(): void
    {
        $this->grant(['view_ledgers', 'create_ledgers', 'update_ledgers']);
        $first = $this->record([0 => '契約書A', 1 => '佐藤', 2 => '']);
        $second = $this->record([0 => '契約書B', 1 => '鈴木', 2 => '']);
        $open = fn (array $rows) => Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('openModal')
            ->set('importFile', UploadedFile::fake()->createWithContent('import.csv', $this->csv($rows)))
            ->call('goToPreflightStep')
            ->assertSet('step', 2);

        $open([[$first->id, '契約書A', '高橋', ''], [$second->id, '契約書B', '鈴木', '']])
            ->assertSee('佐藤 → 高橋')
            ->assertSee(__('ledger.import_drawer.targets_line', ['line' => 2]))
            ->assertDontSee('鈴木');
        $open([[$first->id, '契約書A', '佐藤', ''], [$second->id, '契約書B', '高橋', '']])
            ->assertSee('鈴木 → 高橋')
            ->assertSee(__('ledger.import_drawer.targets_line', ['line' => 3]))
            ->assertDontSee('佐藤');
    }

    #[Test]
    public function 承認済みは書き換えと補填を分け_取り込まない行は理由を持つ(): void
    {
        $this->grant(['view_ledgers', 'create_ledgers', 'update_ledgers']);
        $changed = $this->record([0 => '承認A', 1 => '佐藤', 2 => ''], WorkflowStatus::APPROVED);
        $filled = $this->record([0 => '承認B', 1 => '', 2 => ''], WorkflowStatus::APPROVED);

        $samples = $this->check([
            ['abc', 'x', '', ''],
            [$changed->id, '承認A', '高橋', ''],
            [999999999, 'y', '', ''],
            [$filled->id, '承認B', '田中', ''],
        ])->targetSamples();

        $this->assertSame([], $samples['updated']);
        $this->assertSame([3, '佐藤', '高橋'], [$samples['changed_approved'][0]['line'], $samples['changed_approved'][0]['changes'][0]['before'], $samples['changed_approved'][0]['changes'][0]['after']]);
        $this->assertSame([5, __('ledger.form_v2.confirm_empty'), '田中'], [$samples['filled_approved'][0]['line'], $samples['filled_approved'][0]['changes'][0]['before'], $samples['filled_approved'][0]['changes'][0]['after']]);
        $this->assertSame([
            ['line' => 2, 'id' => 'abc', 'reason' => LedgerImportTargetSamples::REASON_INVALID_ID],
            ['line' => 4, 'id' => '999999999', 'reason' => LedgerImportTargetSamples::REASON_NOT_IN_LEDGER],
        ], $samples['rejected']);
    }

    #[Test]
    public function 例の件数を絞り総数と分けて示す(): void
    {
        $this->grant(['view_ledgers', 'create_ledgers', 'update_ledgers']);
        $total = LedgerImportTargetSamples::LIMIT + 3;
        $rows = [];
        for ($i = 0; $i < $total; $i++) {
            $rows[] = [$this->record([0 => "件名{$i}", 1 => '佐藤', 2 => ''])->id, "件名{$i}", '高橋', ''];
        }

        $preflight = $this->check($rows);
        $this->assertSame($total, $preflight->counts()['updated']);
        $this->assertCount(LedgerImportTargetSamples::LIMIT, $preflight->targetSamples()['updated']);

        Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('openModal')
            ->set('importFile', UploadedFile::fake()->createWithContent('import.csv', $this->csv($rows)))
            ->call('goToPreflightStep')
            ->assertSee(__('ledger.import_drawer.targets_shown_partial', ['total' => $total, 'shown' => LedgerImportTargetSamples::LIMIT]));
    }

    #[Test]
    public function 長い値は変わる所の近くを切り出して前後を区別できる(): void
    {
        $this->grant(['view_ledgers', 'create_ledgers', 'update_ledgers']);
        $lead = str_repeat('あ', 300);
        $record = $this->record([0 => '件名', 1 => '', 2 => $lead.'変更前'.$lead]);

        $change = $this->check([[$record->id, '件名', '', $lead.'取込後'.$lead]])->targetSamples()['updated'][0]['changes'][0];

        $this->assertStringContainsString('変更前', $change['before']);
        $this->assertStringContainsString('取込後', $change['after']);
        $this->assertLessThanOrEqual(LedgerImportTargetSamples::VALUE_LENGTH + 2, mb_strlen($change['before']));
    }

    #[Test]
    public function 台帳を読めない利用者の例には値と呼び名が出ない(): void
    {
        // 作成と更新はできるが、台帳を見る権限（view_ledgers）が無い。
        $this->grant(['create_ledgers', 'update_ledgers']);
        $record = $this->record([0 => '秘密の件名', 1 => '秘密の担当', 2 => '']);
        $rows = [[$record->id, '秘密の件名', '高橋', '']];

        $sample = $this->check($rows)->targetSamples()['updated'][0];
        $this->assertFalse($sample['readable']);
        $this->assertNull($sample['name']);
        $this->assertSame([['name' => '担当者', 'before' => null, 'after' => null]], $sample['changes']);

        $component = Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('openModal')
            ->set('importFile', UploadedFile::fake()->createWithContent('import.csv', $this->csv($rows)))
            ->call('goToPreflightStep')
            ->assertSee(__('ledger.import_drawer.targets_unreadable'))
            ->assertDontSee('秘密の件名')
            ->assertDontSee('秘密の担当');
        // 画面に出さないだけでなく、クライアントへ渡る状態にも入れない。
        $this->assertStringNotContainsString('秘密の', json_encode($component->get('targetSamples'), JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function 画面に出さない列は項目名も値も出さず数だけを示す(): void
    {
        $this->grant(['view_ledgers', 'create_ledgers', 'update_ledgers']);
        // 既定の日付を自動で入れる列は、記録の本文にも入力にも出ない（ColumnDefine::isHidden()）。
        $this->ledgerDefine->column_define = [
            new ColumnDefine(0, '件名', 'text', 1, [], false, false, 1, '', [], 1, null),
            new ColumnDefine(1, '担当者', 'text', 2, [], false, false, 2, '', [], 1, null),
            new ColumnDefine(2, '備考', 'YMD', 3, ['default_offset' => '+1 day'], false, false, 3, '', [], 1, null),
        ];
        $this->ledgerDefine->save();
        $this->ledgerDefine = $this->ledgerDefine->fresh();
        $this->assertTrue($this->ledgerDefine->column_define[2]->isHidden());
        $record = $this->record([0 => '件名', 1 => '佐藤', 2 => '2026-01-15']);

        $sample = $this->check([[$record->id, '件名', '佐藤', '2026-02-20']])->targetSamples()['updated'][0];

        $this->assertSame([], $sample['changes']);
        $this->assertSame(1, $sample['hidden_changes']);
        $this->assertDoesNotMatchRegularExpression('/備考|2026/', json_encode($sample, JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function 例の値は取り込みの記録に残らない(): void
    {
        $this->grant(['view_ledgers', 'create_ledgers', 'update_ledgers']);
        $record = $this->record([0 => '件名', 1 => '元の担当', 2 => '']);

        $component = Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('openModal')
            ->set('importFile', UploadedFile::fake()->createWithContent('import.csv', $this->csv([[$record->id, '件名', '高橋', '']])))
            ->call('goToPreflightStep')
            ->assertSee('元の担当')
            ->call('importExcelCSV')
            ->assertHasNoErrors()
            ->assertSet('step', 3)
            ->assertSet('targetSamples', []);

        $run = LedgerImportRun::query()->findOrFail($component->get('currentRunId'));
        $this->assertStringNotContainsString('元の担当', json_encode($run->preflight, JSON_UNESCAPED_UNICODE));
    }
}
