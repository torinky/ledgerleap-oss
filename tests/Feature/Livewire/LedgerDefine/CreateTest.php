<?php

namespace Tests\Feature\Livewire\LedgerDefine;

use App\Enums\FolderPermissionType;
use App\Livewire\LedgerDefine\Create;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\UserService;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Livewire\LedgerDefine\Create テスト
 *
 * 台帳定義作成コンポーネントの mount・store を検証する。
 */
#[CoversClass(Create::class)]
class CreateTest extends TestCase
{
    protected bool $tenancy = true;

    protected User $user;

    protected Folder $folder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $this->folder = Folder::factory()->create([
            'tenant_id' => $this->tenant->id,
            'creator_id' => $this->user->id,
        ]);

        // 定義の作成は、作成の権限と置き場所への書き込みが要る（#561）
        Permission::findOrCreate('create_ledger_defines', 'web');
        $role = Role::findOrCreate('define-creator', 'web')->givePermissionTo('create_ledger_defines');
        $this->user->assignRole($role);
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $this->folder->id,
            'permission' => FolderPermissionType::WRITE->value,
            'modifier_id' => $this->user->id,
        ]);
        app(UserService::class)->flushAllUserPermissionsCache();

        config(['tenancy.central_domains' => ['127.0.0.1']]);
        if (! $this->tenant->domains()->where('domain', 'localhost')->exists()) {
            $this->tenant->domains()->create(['domain' => 'localhost']);
        }
    }

    // ================================================================
    // mount / render
    // ================================================================

    #[Test]
    public function component_renders_successfully(): void
    {
        Livewire::test(Create::class)
            ->assertStatus(200);
    }

    #[Test]
    public function mount_sets_parent_folder_id_from_query_param(): void
    {
        // CreateRequest::folderId() は input('folder_id') を参照するためクエリパラメータで渡す
        Livewire::withQueryParams(['folder_id' => $this->folder->id])
            ->test(Create::class)
            ->assertSet('parentFolderId', $this->folder->id);
    }

    #[Test]
    public function mount_sets_title_from_query_param(): void
    {
        Livewire::withQueryParams(['title' => 'テスト台帳定義'])
            ->test(Create::class)
            ->assertSet('title', 'テスト台帳定義');
    }

    #[Test]
    public function mount_with_no_params_renders_without_error(): void
    {
        Livewire::test(Create::class)
            ->assertStatus(200)
            ->assertHasNoErrors();
    }

    // ================================================================
    // store
    // ================================================================

    #[Test]
    public function store_creates_ledger_define_record(): void
    {
        $title = 'テスト台帳定義タイトル';

        Livewire::test(Create::class)
            ->set('title', $title)
            ->set('parentFolderId', $this->folder->id)
            ->call('store');

        $this->assertDatabaseHas('ledger_defines', [
            'title' => $title,
            'folder_id' => $this->folder->id,
            'creator_id' => $this->user->id,
        ]);
    }

    #[Test]
    public function store_redirects_to_edit_screen_with_tenant(): void
    {
        $title = 'Redirect Test '.uniqid();

        // route() に tenant を渡し忘れると UrlGenerationException で 500 になる
        $component = Livewire::test(Create::class)
            ->set('title', $title)
            ->set('parentFolderId', $this->folder->id)
            ->call('store')
            ->assertHasNoErrors();

        $define = LedgerDefine::where('title', $title)->firstOrFail();
        $expected = route('ledgerDefine.edit', [
            'tenant' => $this->tenant->id,
            'ledgerDefineId' => $define->id,
            'fromCreate' => true,
        ]);
        $this->assertSame($expected, $component->effects['redirect'] ?? null);
    }

    #[Test]
    public function store_sets_creator_and_modifier_to_current_user(): void
    {
        $title = 'Creator Test '.uniqid();
        Livewire::test(Create::class)
            ->set('title', $title)
            ->set('parentFolderId', $this->folder->id)
            ->call('store');

        $define = LedgerDefine::where('title', $title)->first();
        $this->assertNotNull($define);
        $this->assertEquals($this->user->id, $define->creator_id);
        $this->assertEquals($this->user->id, $define->modifier_id);
    }

    #[Test]
    public function store_initializes_empty_column_define(): void
    {
        $title = 'Empty Columns '.uniqid();
        Livewire::test(Create::class)
            ->set('title', $title)
            ->set('parentFolderId', $this->folder->id)
            ->call('store');

        $define = LedgerDefine::where('title', $title)->first();
        $this->assertNotNull($define);
        // column_define は Collection または空配列として返る
        $this->assertEmpty($define->column_define);
    }

    #[Test]
    public function store_saves_confidentiality_level_and_scopes(): void
    {
        $title = 'Confidentiality Test '.uniqid();

        Livewire::test(Create::class)
            ->set('title', $title)
            ->set('parentFolderId', $this->folder->id)
            ->set('confidentialityLevel', 'confidential')
            ->set('confidentialityScopes', [])
            ->call('store');

        $define = LedgerDefine::where('title', $title)->first();
        $this->assertNotNull($define);
        $this->assertEquals('confidential', $define->confidentiality_level);
        $this->assertEquals(['org_ids' => [], 'role_ids' => []], $define->confidentiality_scopes);
    }

    #[Test]
    public function store_validates_confidentiality_level(): void
    {
        Livewire::test(Create::class)
            ->set('title', 'Invalid Level')
            ->set('parentFolderId', $this->folder->id)
            ->set('confidentialityLevel', 'invalid-level')
            ->call('store')
            ->assertHasErrors(['confidentialityLevel' => 'in']);
    }
}
