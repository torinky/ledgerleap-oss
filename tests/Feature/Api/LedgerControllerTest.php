<?php

namespace Tests\Feature\Api;

use App\Enums\FolderPermissionType;
use App\Jobs\ProcessLedgerForRagJob;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 台帳作成 API テスト
 *
 * 全文検索は使用しないため RefreshDatabaseWithTenant で十分。
 * RAGジョブは Queue::fake() でモック化し、Embeddingコンテナへの接続を防ぐ。
 */
class LedgerControllerTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private User $writerUser;

    private User $viewerUser;

    private Folder $writeFolder;

    private LedgerDefine $ledgerDefine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        // RAGジョブはdispatchされることだけを確認する。
        // EmbeddingServiceの実行はこのテストの責務外（Embeddingコンテナ不要）。
        Queue::fake();

        // APIリクエストのテナント識別に必要な設定
        config(['tenancy.central_domains' => ['127.0.0.1']]);
        if (! $this->getTenant()->domains()->where('domain', 'localhost')->exists()) {
            $this->getTenant()->domains()->create(['domain' => 'localhost']);
        }

        $this->app->make(PermissionRegistrar::class)->forgetCachedPermissions();

        // 権限とロールを定義
        Permission::findOrCreate('view_ledgers', 'web');
        Permission::findOrCreate('create_ledgers', 'web');
        $writerRole = Role::findOrCreate('writer', 'web')->givePermissionTo(['view_ledgers', 'create_ledgers']);
        $viewerRole = Role::findOrCreate('viewer', 'web')->givePermissionTo(['view_ledgers', 'create_ledgers']);

        // ユーザーを作成
        $this->writerUser = User::factory()->create()->assignRole($writerRole);
        $this->viewerUser = User::factory()->create()->assignRole($viewerRole);

        // フォルダを作成
        $this->writeFolder = Folder::factory()->create(['title' => 'Writable Folder']);

        // フォルダ権限を割り当て
        RoleFolderPermission::create([
            'role_id' => $writerRole->id,
            'folder_id' => $this->writeFolder->id,
            'permission' => FolderPermissionType::WRITE,
            'creator_id' => $this->writerUser->id,
            'modifier_id' => $this->writerUser->id,
        ]);

        // 台帳定義を作成
        $this->ledgerDefine = LedgerDefine::factory()->create(['folder_id' => $this->writeFolder->id]);

        $this->app->make(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    #[Test]
    public function unauthenticated_user_cannot_create_ledger()
    {
        $response = $this->postJson(route('api.v1.ledgers.store'), []);
        $response->assertUnauthorized();
    }

    #[Test]
    public function it_returns_validation_error_if_required_fields_are_missing()
    {
        $this->actingAs($this->writerUser, 'sanctum');

        $response = $this->postJson(route('api.v1.ledgers.store'), []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['ledger_define_id', 'folder_id', 'content']);
    }

    #[Test]
    public function user_without_write_permission_cannot_create_ledger()
    {
        // viewerUser は create_ledgers を持つが、writeFolder への書き込み権限を持たない
        $this->actingAs($this->viewerUser, 'sanctum');

        $columnId = $this->ledgerDefine->column_define[0]->id;
        $data = [
            'ledger_define_id' => $this->ledgerDefine->id,
            'folder_id' => $this->writeFolder->id,
            'content' => [$columnId => 'Test Content'],
        ];

        $response = $this->postJson(route('api.v1.ledgers.store'), $data);

        $response->assertStatus(403);
    }

    #[Test]
    public function user_without_create_ledgers_cannot_create_ledger_even_in_a_writable_folder(): void
    {
        Role::findByName('writer', 'web')->revokePermissionTo('create_ledgers');
        $this->actingAs($this->writerUser->fresh(), 'sanctum');

        $this->postJson(route('api.v1.ledgers.store'), [
            'ledger_define_id' => $this->ledgerDefine->id,
            'folder_id' => $this->writeFolder->id,
            'content' => [0 => 'Test Content'],
            'tags' => ['leak-tag'],
        ])->assertForbidden();

        $this->assertDatabaseMissing('ledgers', ['ledger_define_id' => $this->ledgerDefine->id]);
        $this->assertDatabaseMissing('tags', ['name' => 'leak-tag']);
    }

    #[Test]
    public function user_with_write_permission_can_create_ledger_with_tags()
    {
        $this->actingAs($this->writerUser, 'sanctum');

        // 実際のカラムIDを取得してテストデータを作成（ID=0の場合を考慮）
        $columnId1 = $this->ledgerDefine->column_define[0]->id; // 0

        $data = [
            'ledger_define_id' => $this->ledgerDefine->id,
            'folder_id' => $this->writeFolder->id,
            'content' => [$columnId1 => 'Test Content'], // [0 => 'Test Content']
            'tags' => ['new-tag', 'another-tag'],
        ];

        $response = $this->postJson(route('api.v1.ledgers.store'), $data);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'define' => [
                        'id',
                        'name',
                        'description',
                    ],
                    'content',
                    'folder' => [
                        'id',
                        'name',
                        'path',
                    ],
                    'tags' => [
                        '*' => [
                            'id',
                            'name',
                        ],
                    ],
                    'updated_at',
                ],
            ]);

        // contentがキーバリュー形式（連想配列）であることを確認
        $responseData = $response->json('data');
        if (! empty($responseData['content'])) {
            $this->assertIsArray($responseData['content']);
            // キーが数値でないことを確認（文字列キーのはず）
            $this->assertFalse(is_int(array_key_first($responseData['content'])));
        }

        $this->assertDatabaseHas('ledgers', [
            'ledger_define_id' => $this->ledgerDefine->id,
        ]);

        // Tagの作成はLedgerService内で行われるため、ここではDBに存在することを確認
        $this->assertDatabaseHas('tags', ['name' => 'new-tag', 'ledger_define_id' => $this->ledgerDefine->id]);
        $this->assertDatabaseHas('tags', ['name' => 'another-tag', 'ledger_define_id' => $this->ledgerDefine->id]);

        // RAGが有効な場合、台帳作成時にRAGジョブがdispatchされることを確認
        if (config('rag.enabled')) {
            Queue::assertPushed(ProcessLedgerForRagJob::class);
        }
    }

    #[Test]
    public function store_rejects_an_unknown_column_id_with_422_naming_it_and_creates_nothing(): void
    {
        $this->actingAs($this->writerUser, 'sanctum');
        $before = Ledger::count();

        $response = $this->postJson(route('api.v1.ledgers.store'), [
            'ledger_define_id' => $this->ledgerDefine->id,
            'folder_id' => $this->writeFolder->id,
            'content' => [0 => 'A', 999999 => 'x'],
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors(['content']);
        $this->assertStringContainsString('999999', $response->json('errors.content.0'));
        $this->assertSame($before, Ledger::count());
    }

    #[Test]
    public function store_rejects_ledger_define_in_unwritable_folder()
    {
        $this->actingAs($this->writerUser, 'sanctum');

        // 同じテナント内だが writerUser に権限の無いフォルダの定義。
        // 認可は folder_id に対してだけ行われるため、修正前はこの定義でも作成できてしまう（Issue #467）。
        $unwritableFolder = Folder::factory()->create(['title' => 'Unwritable Folder']);
        $unwritableDefine = LedgerDefine::factory()->create(['folder_id' => $unwritableFolder->id]);

        $response = $this->postJson(route('api.v1.ledgers.store'), [
            'ledger_define_id' => $unwritableDefine->id,
            'folder_id' => $this->writeFolder->id, // 書き込み権限のあるフォルダを渡す
            'content' => [$unwritableDefine->column_define[0]->id => 'Injected'],
            'tags' => ['leak-tag'],
        ]);

        $response->assertStatus(403);

        $this->assertDatabaseMissing('ledgers', ['ledger_define_id' => $unwritableDefine->id]);
        $this->assertDatabaseMissing('tags', ['name' => 'leak-tag']);
    }

    #[Test]
    public function store_returns_not_found_for_ledger_define_in_other_tenant()
    {
        $this->actingAs($this->writerUser, 'sanctum');

        $otherTenant = Tenant::create();
        $otherFolder = $otherTenant->run(fn () => Folder::factory()->create());
        $otherDefine = $otherTenant->run(fn () => LedgerDefine::factory()->create(['folder_id' => $otherFolder->id]));

        $response = $this->postJson(route('api.v1.ledgers.store'), [
            'ledger_define_id' => $otherDefine->id,
            'folder_id' => $this->writeFolder->id,
            'content' => [0 => 'Injected'],
        ]);

        // テナント境界はサービス層の検証ではなく、テナント初期化中の TenantScope が作る
        // （他テナントの定義は見つからず 404）。フォルダ単位の書き込み権限の検証は
        // store_rejects_ledger_define_in_unwritable_folder が担う。
        $response->assertStatus(404);

        $this->assertDatabaseMissing('ledgers', ['ledger_define_id' => $otherDefine->id]);
    }

    // 検索関連のテストはSearchApiTestに移動済みのため削除
}
