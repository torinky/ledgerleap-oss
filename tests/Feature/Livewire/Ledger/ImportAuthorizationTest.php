<?php

namespace Tests\Feature\Livewire\Ledger;

use App\Enums\FolderPermissionType;
use App\Imports\LedgerImport;
use App\Livewire\Ledger\Import;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * CSV インポートの入口が、定義への権限を取り込みのモードごとに確かめることを検証する（#499）。
 */
#[CoversClass(Import::class)]
class ImportAuthorizationTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    /**
     * #498: LedgerImport は ShouldQueue + WithChunkReading のため、Excel::import() のチャンクの
     * ジョブはキュー経由で collection() を呼ぶ。既定の Queue::fake() だと実行されず 1 行も
     * 書かれないため、実キュー（QUEUE_CONNECTION=sync）で走らせる。RAG は .env.testing で無効。
     */
    protected bool $fakeQueue = false;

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

        $this->folder = Folder::create([
            'title' => 'Import Folder',
            'tenant_id' => $this->tenant->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);

        $this->ledgerDefine = LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'tenant_id' => $this->tenant->id,
        ]);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function grant(array $permissions, FolderPermissionType $folderPermission = FolderPermissionType::WRITE): void
    {
        $role = Role::findOrCreate('import-test-role', 'web');
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
            $role->givePermissionTo($permission);
        }
        $this->user->assignRole($role);

        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $this->folder->id,
            'permission' => $folderPermission,
            'modifier_id' => $this->user->id,
        ]);

        $this->app->make(PermissionRegistrar::class)->forgetCachedPermissions();
        app(UserService::class)->flushAllUserPermissionsCache();
    }

    private function csv(): UploadedFile
    {
        // 値の無い行は読み飛ばされるため、定義の列（ファクトリの test_field）に値を入れる。
        return UploadedFile::fake()->createWithContent('import.csv', "\"[[[id]]]\",\"test_field\"\n\"\",\"v\"\n");
    }

    #[Test]
    public function 権限の無い定義の取り込み画面は開けない(): void
    {
        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertForbidden();
    }

    #[Test]
    public function 読み取りだけのフォルダの定義へは取り込めない(): void
    {
        $this->grant(['create_ledgers', 'update_ledgers'], FolderPermissionType::READ);

        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertForbidden();
    }

    #[Test]
    public function 作成と更新の権限があれば上書きモードで取り込める(): void
    {
        $this->grant(['create_ledgers', 'update_ledgers']);

        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $this->csv())
            ->set('importMode', LedgerImport::MODE_UPDATE)
            ->call('importExcelCSV')
            ->assertOk();

        // 応答だけでなく、取り込みが実際に行を書いたことを見る。
        $this->assertSame(1, Ledger::where('ledger_define_id', $this->ledgerDefine->id)->count());
    }

    #[Test]
    public function 削除の権限が無ければ入れ替えモードで取り込めない(): void
    {
        $this->grant(['create_ledgers', 'update_ledgers']);
        $existing = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);

        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $this->csv())
            ->set('importMode', LedgerImport::MODE_DESTOROY)
            ->call('importExcelCSV')
            ->assertForbidden();

        $this->assertDatabaseHas('ledgers', ['id' => $existing->id]);
    }

    #[Test]
    public function 更新の権限が無ければ上書きモードで取り込めない(): void
    {
        $this->grant(['create_ledgers']);

        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $this->csv())
            ->set('importMode', LedgerImport::MODE_UPDATE)
            ->call('importExcelCSV')
            ->assertForbidden();
    }

    #[Test]
    public function 作成の権限だけなら新規モードだけを選べる(): void
    {
        $this->grant(['create_ledgers']);

        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertSet('importMode', LedgerImport::MODE_INSERT)
            ->assertSet('allowedModes', [
                LedgerImport::MODE_UPDATE => false,
                LedgerImport::MODE_DESTOROY => false,
                LedgerImport::MODE_INSERT => true,
            ]);
    }

    #[Test]
    public function ファイルを選んだ時点で取り込みの結果をまとめて示す(): void
    {
        $this->grant(['create_ledgers', 'update_ledgers']);
        $other = User::factory()->create();
        $mine = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);
        $csv = UploadedFile::fake()->createWithContent(
            'owner.csv',
            "\"[[[id]]]\",\"[[[creator_id]]]\",\"test_field\"\n\"{$mine->id}\",\"{$other->id}\",\"v\"\n\"\",\"\",\"n\"\n\"999999\",\"\",\"x\"\n"
        );

        // 取り込みを押す前、ファイルを選んだ時点で判断に要る件数がそろう。
        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $csv)
            ->assertSet('preflight.counts', fn (array $counts) => $counts['updated'] === 1
                && $counts['created'] === 1
                && $counts['revived'] === 0
                && $counts['rejected'] === 1
                && $counts['owner_changed'] === 1
                && $counts['archived'] === 0)
            ->assertSet('ownerChangeAcknowledged', false);

        $this->assertSame($this->user->id, $mine->fresh()->creator_id);
    }

    #[Test]
    public function 作成者を書き換えるcsvは確認するまで取り込まない(): void
    {
        $this->grant(['create_ledgers', 'update_ledgers']);
        $other = User::factory()->create();
        $mine = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);
        $csv = UploadedFile::fake()->createWithContent(
            'owner.csv',
            "\"[[[id]]]\",\"[[[creator_id]]]\",\"test_field\"\n\"{$mine->id}\",\"{$other->id}\",\"v\"\n"
        );

        $component = Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $csv)
            ->call('importExcelCSV')
            ->assertHasErrors('ownerChangeAcknowledged');
        $this->assertSame($this->user->id, $mine->fresh()->creator_id);

        $component->set('ownerChangeAcknowledged', true)
            ->call('importExcelCSV')
            ->assertHasNoErrors();
        $this->assertSame($other->id, $mine->fresh()->creator_id);
    }

    #[Test]
    public function モードを変えると確認は取り消される(): void
    {
        $this->grant(['create_ledgers', 'update_ledgers', 'delete_ledgers']);
        $other = User::factory()->create();
        $mine = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
        ]);
        $csv = UploadedFile::fake()->createWithContent(
            'owner.csv',
            "\"[[[id]]]\",\"[[[creator_id]]]\",\"test_field\"\n\"{$mine->id}\",\"{$other->id}\",\"v\"\n"
        );

        // #498 §2.6: 入れ替えモードも CSV の ID を読むため、CSV にある id は残り、アーカイブは 0 件になる。
        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $csv)
            ->set('ownerChangeAcknowledged', true)
            ->set('importMode', LedgerImport::MODE_DESTOROY)
            ->assertSet('ownerChangeAcknowledged', false)
            ->assertSet('preflight.counts.archived', 0)
            ->assertSet('preflight.counts.owner_changed', 1);
    }

    #[Test]
    public function 知らないモードは受け付けない(): void
    {
        $this->grant(['create_ledgers', 'update_ledgers', 'delete_ledgers']);

        Livewire::test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('importFile', $this->csv())
            ->set('importMode', 99)
            ->call('importExcelCSV')
            ->assertForbidden();
    }

    #[Test]
    public function 画面から使われていない取り込みのpostは受け付けない(): void
    {
        $this->grant(['create_ledgers', 'update_ledgers', 'delete_ledgers']);
        $existing = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);

        $this->assertFalse(Route::has('ledger.import'));
        $response = $this->post("/{$this->tenant->id}/ledger/import", [
            'ledger_define_id' => $this->ledgerDefine->id,
            'csv_file' => UploadedFile::fake()->createWithContent('import.csv', "\"[[[id]]]\",\"x\"\n\"{$existing->id}\",\"POSTED\"\n"),
        ]);

        $this->assertGreaterThanOrEqual(400, $response->getStatusCode());
        $this->assertStringNotContainsString('POSTED', (string) Ledger::find($existing->id)?->getRawOriginal('content'));
    }
}
