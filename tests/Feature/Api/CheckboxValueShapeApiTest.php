<?php

namespace Tests\Feature\Api;

use App\Enums\FolderPermissionType;
use App\Http\Resources\Api\V1\LedgerDetailMcpResource;
use App\Http\Resources\Api\V1\LedgerResource;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\RoleFolderPermission;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * チェックボックスの値は並びと対応表の 2 つの形で保存されうる。
 * REST と MCP の読み取りは、どちらの形でも選ばれた表示名の並びを返す（#594）。
 */
class CheckboxValueShapeApiTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private User $user;

    private LedgerDefine $define;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        Queue::fake();

        config(['tenancy.central_domains' => ['127.0.0.1']]);
        if (! $this->getTenant()->domains()->where('domain', 'localhost')->exists()) {
            $this->getTenant()->domains()->create(['domain' => 'localhost']);
        }

        $this->app->make(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::findOrCreate('view_ledgers', 'web');
        $role = Role::findOrCreate('writer', 'web')->givePermissionTo(['view_ledgers']);
        $this->user = User::factory()->create()->assignRole($role);

        $folder = Folder::factory()->create(['title' => 'API Folder']);
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $folder->id,
            'permission' => FolderPermissionType::READ,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);

        $this->define = LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'workflow_enabled' => false,
            'column_define' => [
                ['id' => 0, 'name' => '件名', 'type' => 'text', 'order' => 1],
                ['id' => 1, 'name' => '点検項目', 'type' => 'chk', 'order' => 2, 'options' => ['外観', '動作', '清掃']],
            ],
        ]);

        $this->app->make(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** 保存時の正規化を通さず、旧フォームが書いた形のまま保存する（入れ子の配列は AsColumnArrayJson の直列化の形）。 */
    private function ledgerStoredAs(array $stored): Ledger
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'content' => ['点検', []],
        ]);
        DB::table('ledgers')->where('id', $ledger->id)->update([
            'content' => json_encode(['点検', '___serialized___'.serialize($stored)], JSON_UNESCAPED_UNICODE),
        ]);

        return Ledger::query()->findOrFail($ledger->id);
    }

    /** @return array<string, array{0: array<int|string, mixed>}> */
    public static function shapes(): array
    {
        return [
            'list' => [['外観', '清掃']],
            'map' => [['外観' => true, '動作' => false, '清掃' => true]],
            'map from prefill link' => [['外観' => '1', '動作' => '0', '清掃' => '1']],
        ];
    }

    #[Test]
    #[DataProvider('shapes')]
    public function the_detail_returns_the_selected_labels_for_either_shape(array $stored): void
    {
        $ledger = $this->ledgerStoredAs($stored);

        $this->actingAs($this->user, 'sanctum');
        $response = $this->getJson(route('api.v1.ledgers.show', $ledger));

        $response->assertOk()
            ->assertJsonPath('data.content.件名', '点検')
            ->assertJsonPath('data.content.点検項目', ['外観', '清掃'])
            ->assertJsonPath('data.content_by_column_id.0', '点検')
            ->assertJsonPath('data.content_by_column_id.1', ['外観', '清掃']);
    }

    #[Test]
    public function the_detail_leaves_an_unchecked_cell_empty(): void
    {
        $ledger = $this->ledgerStoredAs(['外観' => false]);

        $this->actingAs($this->user, 'sanctum');
        $response = $this->getJson(route('api.v1.ledgers.show', $ledger));

        $response->assertOk()
            ->assertJsonPath('data.content.点検項目', [])
            ->assertJsonPath('data.content_by_column_id.1', []);
    }

    #[Test]
    #[DataProvider('shapes')]
    public function the_list_returns_the_selected_labels_for_either_shape(array $stored): void
    {
        $ledger = $this->ledgerStoredAs($stored)->load('define.folder.ancestors');

        $content = (new LedgerResource($ledger))->resolve()['content'];

        $this->assertSame('点検', $content['件名']);
        $this->assertSame(['外観', '清掃'], $content['点検項目']);
    }

    #[Test]
    #[DataProvider('shapes')]
    public function the_mcp_detail_returns_the_selected_labels_for_either_shape(array $stored): void
    {
        $ledger = $this->ledgerStoredAs($stored)->load('define.folder.ancestors');

        $data = (new LedgerDetailMcpResource($ledger))->resolve();

        $this->assertSame(['外観', '清掃'], $data['content']['点検項目']);
        $this->assertSame(['外観', '清掃'], $data['content_by_column_id'][1]);
    }
}
