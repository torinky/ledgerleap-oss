<?php

namespace Tests\Feature\Livewire\Ledger\V2;

use App\Enums\FolderPermissionType;
use App\Livewire\Ledger\V2\FormCreate;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 台帳フォーム v2 に出る、列の例示文と添付の制約（#565）。
 * 設定のある列にだけ文を出し、設定の無い列は今までどおり何も足さない。検査は保存の入口で効く。
 */
class FormColumnLimitsTest extends TestCase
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
        $role = Role::findOrCreate('form-column-limits', 'web');
        $role->givePermissionTo(['view_ledgers', 'create_ledgers']);
        $this->user = User::factory()->create();
        $this->user->assignRole($role);
        $this->actingAs($this->user);

        $folder = Folder::create(['title' => 'P3a', 'tenant_id' => $this->tenant->id, 'creator_id' => $this->user->id, 'modifier_id' => $this->user->id]);
        RoleFolderPermission::create([
            'role_id' => $role->id, 'folder_id' => $folder->id,
            'permission' => FolderPermissionType::WRITE, 'modifier_id' => $this->user->id,
        ]);

        $column = fn (array $c) => new ColumnDefine((object) array_merge(['required' => false, 'unique' => false, 'options' => [], 'group' => '点検', 'file' => null, 'sort_index' => null], $c));
        $this->define = LedgerDefine::create([
            'tenant_id' => $this->tenant->id, 'folder_id' => $folder->id, 'title' => 'P3a 点検',
            'creator_id' => $this->user->id, 'modifier_id' => $this->user->id,
            'column_define' => [
                $column(['id' => 0, 'name' => '設備名', 'type' => 'text', 'order' => 1, 'placeholder' => '例: 主射出機 No.3']),
                $column(['id' => 1, 'name' => '担当', 'type' => 'text', 'order' => 2]),
                $column(['id' => 2, 'name' => '写真', 'type' => 'files', 'order' => 3, 'options' => ['accept' => 'image', 'max_size_mb' => 1, 'max_files' => 2]]),
                $column(['id' => 3, 'name' => '図面', 'type' => 'files', 'order' => 4]),
            ],
        ]);
        DB::table('ledger_defines')->where('id', $this->define->id)->update(['workflow_enabled' => 0]);
    }

    #[Test]
    public function the_text_input_shows_the_placeholder_only_for_the_column_that_has_one(): void
    {
        $html = Livewire::test(FormCreate::class, ['ledgerDefineId' => $this->define->id])->html();

        $this->assertSame(1, substr_count($html, 'placeholder="例: 主射出機 No.3"'));
        $this->assertDoesNotMatchRegularExpression('/id="ll-in-1"[^>]*placeholder=/s', $html, '例示文の無い列には placeholder を付けない');
    }

    #[Test]
    public function the_files_column_shows_its_constraints_and_the_other_shows_none(): void
    {
        $html = Livewire::test(FormCreate::class, ['ledgerDefineId' => $this->define->id])->html();

        $this->assertSame(1, substr_count($html, 'data-ll-files-limit'));
        $this->assertStringContainsString('画像（JPG、PNG）。1つ1MBまで、2件まで', $html);
        $this->assertStringContainsString('id="ll-files-limit-2"', $html);
        $this->assertStringNotContainsString('id="ll-files-limit-3"', $html);
    }

    #[Test]
    public function saving_a_file_of_another_kind_is_refused_with_the_reason(): void
    {
        Livewire::test(FormCreate::class, ['ledgerDefineId' => $this->define->id])
            ->set('content.0', '点検機')
            ->set('content.2', [UploadedFile::fake()->create('図.pdf', 10, 'application/pdf')])
            ->call('saveDirectly')
            ->assertHasErrors(['content.2']);

        $this->assertSame(0, DB::table('attached_files')->count());
    }

    #[Test]
    public function saving_more_files_than_the_limit_is_refused(): void
    {
        Livewire::test(FormCreate::class, ['ledgerDefineId' => $this->define->id])
            ->set('content.0', '点検機')
            ->set('content.2', [UploadedFile::fake()->image('a.png'), UploadedFile::fake()->image('b.png'), UploadedFile::fake()->image('c.png')])
            ->call('saveDirectly')
            ->assertHasErrors(['content.2']);
    }

    #[Test]
    public function a_file_that_fits_the_limits_saves_and_the_unrestricted_column_takes_any_kind(): void
    {
        Livewire::test(FormCreate::class, ['ledgerDefineId' => $this->define->id])
            ->set('content.0', '点検機')
            ->set('content.2', [UploadedFile::fake()->image('a.png')])
            ->set('content.3', [UploadedFile::fake()->create('図面.pdf', 10, 'application/pdf')])
            ->call('saveDirectly')
            ->assertHasNoErrors();

        $this->assertSame(2, DB::table('attached_files')->count());
    }
}
