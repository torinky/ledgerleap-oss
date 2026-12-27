<?php

namespace Tests\Feature\Import;

use App\Enums\FolderPermissionType;
use App\Enums\WorkflowStatus;
use App\Imports\LedgerImport;
use App\Jobs\Ledger\RunImportPreflightJob;
use App\Livewire\Ledger\V2\ImportDrawer;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Ledger\LedgerImportCheckCsv;
use App\Services\Ledger\LedgerImportCheckCsvWriter;
use App\Services\Ledger\LedgerImportPreflightStore;
use App\Services\Ledger\LedgerImportTargetSamples;
use App\Services\UserService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 取り込み前の「確認結果の CSV」の中身、受け取れる人、片付け（#633、IM-B06）。
 */
#[CoversClass(LedgerImportCheckCsv::class)]
#[CoversClass(LedgerImportCheckCsvWriter::class)]
class LedgerImportCheckCsvTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    protected bool $fakeQueue = false;

    private User $user;

    private Role $role;

    private LedgerDefine $ledgerDefine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->app[Kernel::class]->bootstrap();
        Storage::fake(LedgerImportCheckCsv::DISK);

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
        $folder = Folder::create([
            'title' => 'Check Csv Folder', 'tenant_id' => $this->getTenant()->id,
            'creator_id' => $this->user->id, 'modifier_id' => $this->user->id,
        ]);
        $this->ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->getTenant()->id,
            'folder_id' => $folder->id,
            'title' => '契約/台帳',
            'workflow_enabled' => true,
            'column_define' => [
                new ColumnDefine(0, '件名', 'text', 1, [], false, false, 1, '', [], 1, null),
                new ColumnDefine(1, '担当者', 'text', 2, [], false, false, 2, '', [], 1, null),
                // 既定の日付を自動で入れる列は、画面に出ない（ColumnDefine::isHidden()）。
                new ColumnDefine(2, '自動の日付', 'YMD', 3, ['default_offset' => '+1 day'], false, false, 3, '', [], 1, null),
            ],
        ]);

        $this->role = Role::findOrCreate('check-csv-role', 'web');
        foreach (['view_ledgers', 'create_ledgers', 'update_ledgers'] as $permission) {
            Permission::findOrCreate($permission, 'web');
            $this->role->givePermissionTo($permission);
        }
        $this->user->assignRole($this->role);
        RoleFolderPermission::create([
            'role_id' => $this->role->id, 'folder_id' => $folder->id,
            'permission' => FolderPermissionType::WRITE, 'modifier_id' => $this->user->id,
        ]);
        $this->grantTenantAccess($this->user, $this->getTenant());
        $this->flushPermissions();
    }

    private function flushPermissions(): void
    {
        $this->app->make(PermissionRegistrar::class)->forgetCachedPermissions();
        app(UserService::class)->flushAllUserPermissionsCache();
    }

    private function revoke(string $permission): void
    {
        $this->role->revokePermissionTo($permission);
        $this->flushPermissions();
        $this->actingAs(User::findOrFail($this->user->id));
    }

    /** @param  array<int, mixed>  $content */
    private function record(array $content, WorkflowStatus $status = WorkflowStatus::DRAFT): Ledger
    {
        return Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id, 'content' => $content, 'status' => $status]);
    }

    /** @param  list<list<string|int>>  $rows */
    private function csv(array $rows): string
    {
        $quote = fn (array $cells) => implode(',', array_map(fn ($cell) => '"'.str_replace('"', '""', (string) $cell).'"', $cells));

        return implode("\n", array_map($quote, [['[[[id]]]', '件名', '担当者', '自動の日付'], ...$rows]))."\n";
    }

    /** @param  list<list<string|int>>  $rows */
    private function check(array $rows): Testable
    {
        return Livewire::test(ImportDrawer::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('openModal')
            ->set('importFile', UploadedFile::fake()->createWithContent('import.csv', $this->csv($rows)))
            ->call('goToPreflightStep')
            ->assertSet('step', 2);
    }

    /** 変わるレコードが 1 件の確認。 */
    private function checkOne(): Testable
    {
        return $this->check([[$this->record([0 => '契約書', 1 => '佐藤', 2 => ''])->id, '契約書', '高橋', '']]);
    }

    private function path(string $checkId): string
    {
        return LedgerImportCheckCsv::DIRECTORY.'/'.$checkId.'.csv';
    }

    /** @return list<list<string>> 見出しを除いた行 */
    private function rows(TestResponse $response): array
    {
        $response->assertOk();
        $content = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, substr($content, 3));
        rewind($stream);
        $rows = [];
        while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
            $rows[] = $row;
        }
        $this->assertSame(['行番号', '種類', 'レコード ID', 'レコード名', '項目名', '前の値', '後の値', '理由'], array_shift($rows));

        return $rows;
    }

    #[Test]
    public function 全件を1項目1行で切らずに載せ_履歴には件数だけを残す(): void
    {
        $long = str_repeat('あ', 300);
        $formula = $this->record([0 => '=1+1', 1 => $long.'前', 2 => '']);
        $approved = $this->record([0 => '承認済み', 1 => '佐藤', 2 => ''], WorkflowStatus::APPROVED);
        $filled = $this->record([0 => '補填', 1 => '', 2 => ''], WorkflowStatus::APPROVED);
        $rows = [
            [$formula->id, '=2+2', $long.'後', ''],
            [$approved->id, '承認済み', '高橋', ''],
            [$filled->id, '補填', '田中', ''],
            ['abc', 'x', '', ''],
        ];
        // 画面の例の上限を超える件数にして、CSV には全件が入ることを見る。
        for ($i = 0; $i < LedgerImportTargetSamples::LIMIT; $i++) {
            $rows[] = [$this->record([0 => "件名{$i}", 1 => '佐藤', 2 => ''])->id, "件名{$i}", '高橋', ''];
        }

        $component = $this->check($rows)->assertSee(__('ledger.import_drawer.check_csv_button'));
        $response = $this->get($component->instance()->checkCsvUrl());
        $result = $this->rows($response);

        $this->assertSame(['2', '更新', (string) $formula->id, '=1+1', '件名', '=1+1', '=2+2', ''], $result[0]);
        $this->assertSame(['2', '更新', (string) $formula->id, '=1+1', '担当者', $long.'前', $long.'後', ''], $result[1]);
        $this->assertSame(['5', '取り込まない', 'abc', '', '', '', '', __('ledger.import_drawer.targets_rejected_invalid_id')], collect($result)->firstWhere(0, '5'));
        $this->assertSame(['3', '承認済みの値の書き換え', (string) $approved->id, '承認済み', '担当者', '佐藤', '高橋', ''], collect($result)->firstWhere(0, '3'));
        $this->assertSame(['4', '承認済みの空欄の補填', (string) $filled->id, '補填', '担当者', '', '田中', ''], collect($result)->firstWhere(0, '4'));
        $this->assertCount(LedgerImportTargetSamples::LIMIT + 4, array_unique(array_column($result, 0)));

        $activity = Activity::query()->where('event', 'import_check_downloaded')->sole();
        $this->assertSame([$this->user->id, $this->ledgerDefine->id], [$activity->causer_id, $activity->subject_id]);
        $this->assertSame(
            ['count' => LedgerImportTargetSamples::LIMIT + 4, 'ledger_define_id' => $this->ledgerDefine->id],
            collect($activity->properties)->only(['count', 'ledger_define_id'])->sortKeys()->all(),
        );
        $this->assertDoesNotMatchRegularExpression('/佐藤|高橋|契約/u', json_encode($activity->properties, JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function 画面に出さない列は項目名も値も載せず数だけを載せる(): void
    {
        $record = $this->record([0 => '件名', 1 => '佐藤', 2 => '2026-01-15']);

        $result = $this->rows($this->get($this->check([[$record->id, '件名', '佐藤', '2026-02-20']])->instance()->checkCsvUrl()));

        $this->assertSame([['2', '更新', (string) $record->id, '件名', '', '', '', __('ledger.import_drawer.targets_hidden_changes', ['count' => 1])]], $result);
    }

    #[Test]
    public function 台帳を読めない人のcsvには値も呼び名も入らない(): void
    {
        $this->revoke('view_ledgers');
        $record = $this->record([0 => '秘密の件名', 1 => '秘密の担当', 2 => '']);

        $result = $this->rows($this->get($this->check([[$record->id, '秘密の件名', '高橋', '']])->instance()->checkCsvUrl()));

        $this->assertSame([['2', '更新', (string) $record->id, '', '担当者', '', '', __('ledger.import_drawer.targets_unreadable')]], $result);
    }

    #[Test]
    public function 確認の後に権限を外された人は受け取れない(): void
    {
        $url = $this->checkOne()->instance()->checkCsvUrl();
        $this->get($url)->assertOk();

        $this->revoke('view_ledgers');
        $this->get($url)->assertForbidden();

        $this->role->givePermissionTo('view_ledgers');
        $this->revoke('update_ledgers');
        $this->get($url)->assertForbidden();

        $this->assertSame(1, Activity::query()->where('event', 'import_check_downloaded')->count());
    }

    #[Test]
    public function ほかの人と別のテナントでは受け取れない(): void
    {
        $component = $this->checkOne();
        $url = $component->instance()->checkCsvUrl();

        // 同じ権限を持つ別の人。
        $other = User::factory()->create();
        $other->assignRole($this->role);
        $this->grantTenantAccess($other, $this->getTenant());
        $this->flushPermissions();
        $this->actingAs($other)->get($url)->assertNotFound();

        // 本人でも、別のテナントの URL では見つからない。
        $otherTenant = Tenant::create(['id' => 'check-csv-other', 'name' => 'Other']);
        $this->grantTenantAccess($this->user, $otherTenant);
        $this->flushPermissions();
        $this->actingAs(User::findOrFail($this->user->id))->get(route('ledger.import-check.download', [
            'tenant' => $otherTenant->id,
            'ledgerDefineId' => $this->ledgerDefine->id,
            'checkId' => $component->get('completedCheckId'),
        ]))->assertNotFound();
    }

    #[Test]
    public function 選び直しと取り込みの開始と期限切れで受け取れなくなり_ファイルも消える(): void
    {
        $disk = Storage::disk(LedgerImportCheckCsv::DISK);

        $component = $this->checkOne();
        $oldId = $component->get('completedCheckId');
        $oldUrl = $component->instance()->checkCsvUrl();
        $disk->assertExists($this->path($oldId));
        $second = $this->record([0 => '別の件名', 1 => '佐藤', 2 => '']);
        $component->set('importFile', UploadedFile::fake()->createWithContent('import.csv', $this->csv([[$second->id, '別の件名', '鈴木', '']])));
        $disk->assertMissing($this->path($oldId));
        $this->get($oldUrl)->assertNotFound();

        $newId = $component->get('completedCheckId');
        $newUrl = $component->instance()->checkCsvUrl();
        $this->assertNotSame($oldId, $newId);
        $this->get($newUrl)->assertOk();
        $component->call('goToPreflightStep')->call('importExcelCSV')->assertHasNoErrors()->assertSet('step', 3);
        $disk->assertMissing($this->path($newId));
        $this->get($newUrl)->assertNotFound();

        // 画面を閉じたまま残った分は、期限で受け取れなくなり、片付けのコマンドが消す。
        $left = $this->checkOne();
        $leftId = $left->get('completedCheckId');
        Artisan::call('ledger:prune-import-checks');
        $disk->assertExists($this->path($leftId));
        $this->travel(LedgerImportPreflightStore::TTL_SECONDS + 1)->seconds();
        $this->get($left->instance()->checkCsvUrl())->assertNotFound();
        Artisan::call('ledger:prune-import-checks');
        $disk->assertMissing($this->path($leftId));
    }

    #[Test]
    public function 待つ間に捨てた確認は結果もファイルも残さない(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'check-csv');
        file_put_contents($path, $this->csv([['abc', 'x', '', '']]));
        $binding = LedgerImportPreflightStore::binding((string) $this->getTenant()->id, $this->ledgerDefine->id, $this->user->id, LedgerImport::MODE_UPDATE, hash_file('sha256', $path));
        $store = app(LedgerImportPreflightStore::class);
        $store->begin('discarded', $binding);
        app(LedgerImportCheckCsv::class)->discard('discarded', $binding);

        (new RunImportPreflightJob('discarded', $binding, $path))->handle($store);
        unlink($path);

        $this->assertNull($store->read('discarded', $binding));
        Storage::disk(LedgerImportCheckCsv::DISK)->assertMissing($this->path('discarded'));
    }
}
