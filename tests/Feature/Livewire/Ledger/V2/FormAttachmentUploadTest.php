<?php

namespace Tests\Feature\Livewire\Ledger\V2;

use App\Enums\FolderPermissionType;
use App\Livewire\Ledger\V2\FormCreate;
use App\Models\AttachedFile;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 新しく付ける添付の流れの証拠（#548、PM-E03、E08、E10）。
 *
 * 一時ファイルへのアップロード、付けたばかりの添付を外す、保存での `AttachedFile` の記録を、v2 の作成画面で通す。
 * 外のサービス（Tika、OCR、VLM）へ出る処理は、`Bus::fake()` で止める。
 */
class FormAttachmentUploadTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    protected User $user;

    protected LedgerDefine $define;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();
        $this->allowTenantAccess($this->tenant);
        Storage::fake('public');
        Bus::fake();

        foreach (['view_ledgers', 'create_ledgers'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $role = Role::findOrCreate('form-attachment-upload', 'web');
        $role->givePermissionTo(['view_ledgers', 'create_ledgers']);
        $this->user = User::factory()->create();
        $this->user->assignRole($role);
        $this->actingAs($this->user);

        $folder = Folder::create(['title' => 'E03', 'tenant_id' => $this->tenant->id, 'creator_id' => $this->user->id, 'modifier_id' => $this->user->id]);
        RoleFolderPermission::create([
            'role_id' => $role->id, 'folder_id' => $folder->id,
            'permission' => FolderPermissionType::WRITE, 'modifier_id' => $this->user->id,
        ]);

        $this->define = LedgerDefine::create([
            'tenant_id' => $this->tenant->id, 'folder_id' => $folder->id, 'title' => 'E03 添付',
            'creator_id' => $this->user->id, 'modifier_id' => $this->user->id,
            'column_define' => [
                new ColumnDefine((object) ['id' => 0, 'name' => '設備名', 'type' => 'text', 'order' => 1, 'required' => true, 'unique' => false, 'options' => [], 'group' => '対象', 'file' => null, 'sort_index' => null]),
                new ColumnDefine((object) ['id' => 1, 'name' => '写真', 'type' => 'files', 'order' => 2, 'required' => false, 'unique' => false, 'options' => [], 'group' => '対象', 'file' => null, 'sort_index' => null]),
            ],
        ]);
        DB::table('ledger_defines')->where('id', $this->define->id)->update(['workflow_enabled' => 0]);
    }

    private function photo(string $name = '擦れ跡.jpg'): UploadedFile
    {
        return UploadedFile::fake()->image($name);
    }

    #[Test]
    public function an_uploaded_file_waits_as_a_temporary_file_and_nothing_is_recorded_yet(): void
    {
        $component = Livewire::test(FormCreate::class, ['ledgerDefineId' => $this->define->id])
            ->set('content.1', [$this->photo()]);

        $held = $component->get('content.1');
        $this->assertCount(1, $held);
        $this->assertInstanceOf(TemporaryUploadedFile::class, $held[0]);
        $this->assertSame(0, AttachedFile::count(), '保存するまで、添付の記録は作らない');
        $this->assertSame([], Storage::disk('public')->allFiles(), '保存するまで、本保存の場所へは置かない');
    }

    #[Test]
    public function removing_a_just_attached_file_leaves_no_record_and_no_stored_file(): void
    {
        $component = Livewire::test(FormCreate::class, ['ledgerDefineId' => $this->define->id])
            ->set('content.0', '点検機')
            ->set('content.1', [$this->photo()]);

        $name = $component->get('content.1')[0]->getFilename();
        $component->call('_removeUpload', 'content.1', $name)->call('handleNewFileRemoval', 1)
            ->call('saveDirectly')->assertHasNoErrors();

        $this->assertSame(0, AttachedFile::count());
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame(1, Ledger::where('ledger_define_id', $this->define->id)->count(), '添付なしでも、記録は保存できる');
    }

    #[Test]
    public function saving_stores_the_file_and_records_it_against_the_new_ledger(): void
    {
        Livewire::test(FormCreate::class, ['ledgerDefineId' => $this->define->id])
            ->set('content.0', '点検機')
            ->set('content.1', [$this->photo('擦れ跡.jpg')])
            ->call('saveDirectly')->assertHasNoErrors();

        $ledger = Ledger::where('ledger_define_id', $this->define->id)->firstOrFail();
        $file = AttachedFile::firstOrFail();

        $this->assertSame($ledger->id, (int) $file->ledger_id);
        $this->assertSame(1, (int) $file->column_id);
        $this->assertSame('擦れ跡.jpg', $file->filename);
        $this->assertSame($this->user->id, (int) $file->creator_id);
        $this->assertSame('擦れ跡.jpg', $ledger->content[1][$file->hashedbasename], '記録の内容は、名前の対応を持つ');
        Storage::disk('public')->assertExists($file->path);
    }
}
