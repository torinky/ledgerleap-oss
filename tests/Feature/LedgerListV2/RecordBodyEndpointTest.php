<?php

namespace Tests\Feature\LedgerListV2;

use App\Enums\FolderPermissionType;
use App\Enums\WorkflowStatus;
use App\Models\AttachedFile;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\RoleFolderPermission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 記録の本文の口（GET ledgerV2.recordBodies、#553 S1）。
 *
 * 閲覧できる記録の本文が返り、閲覧できない記録と別テナントの記録は `bodies` から外れる。
 * 表示レベルで絞らず（表示レベル 3 の長文も入る）、添付は x-ledger.attachment-list で描き
 * （入れ子の Livewire の印 wire:snapshot は無い）、直近の版で変わった列だけに data-ll-changed が付く。
 */
class RecordBodyEndpointTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    private User $user;

    private Folder $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();

        $this->user = User::factory()->create(['email' => 'rb.'.Str::random(8).'@example.com']);
        $root = Folder::factory()->create(['parent_id' => null]);
        $this->folder = Folder::factory()->create(['parent_id' => $root->id]);

        $this->allowTenantAccess($this->tenant);
        $this->actingAs($this->user);
        config(['ledgerleap.features.ledger_v2' => true]);
    }

    protected function getTablesToTruncate(): array
    {
        return ['folders', 'ledgers', 'ledger_defines', 'auto_links', 'personal_access_tokens'];
    }

    private function url(array $query = []): string
    {
        $base = route('ledgerV2.recordBodies', ['tenant' => $this->tenant->id]);

        return $query === [] ? $base : $base.'?'.http_build_query($query);
    }

    private function makeDefine(array $columns): LedgerDefine
    {
        return LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'workflow_enabled' => false,
            'column_define' => $columns,
        ]);
    }

    private function makeRecord(LedgerDefine $define, array $content, array $extra = []): Ledger
    {
        return Ledger::factory()->create(array_merge([
            'ledger_define_id' => $define->id,
            'content' => $content,
            'tenant_id' => $this->tenant->id,
            'status' => WorkflowStatus::NONE,
        ], $extra));
    }

    #[Test]
    public function a_viewable_record_body_is_returned_without_display_level_filtering(): void
    {
        Gate::before(fn ($user, $ability) => $ability === 'ledgerView' ? true : null);

        $define = $this->makeDefine([
            ['id' => 0, 'name' => '本文', 'type' => 'text', 'order' => 1, 'display_level' => 1, 'group' => '基本'],
            // 表示レベル 3 の長文。一覧の「概要」では絞られるが、本文では出る（§2.1）。
            ['id' => 1, 'name' => '商談内容', 'type' => 'textarea', 'order' => 2, 'display_level' => 3, 'group' => '基本'],
        ]);
        $record = $this->makeRecord($define, [0 => '識別の値', 1 => "長文の一行目\n長文の二行目"]);

        $response = $this->getJson($this->url(['ids' => [$record->id]]));

        $response->assertOk();
        $cacheControl = $response->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);

        $html = $response->json("bodies.{$record->id}.html");
        $this->assertNotNull($html);
        $record->refresh();
        $this->assertSame((int) $record->version, (int) $response->json("bodies.{$record->id}.version"));
        // 表示レベル 3 の長文が本文に入る。
        $this->assertStringContainsString('商談内容', $html);
        $this->assertStringContainsString('長文の一行目', $html);
        // 行の展開は、どのレコードの中身かを見出しに出す（読むドロワーの variant=reader は出さない。下の reader のテストを見る）。
        $this->assertMatchesRegularExpression('/ll-rb-title.*識別の値.*'.__('ledger.v2_record.contents_of').'/s', $html);
        // 通知の画面はスペースをまたぐので、横に開く合図にスペースを添える。
        $this->assertStringContainsString("columnId: null, tenantId: '".$record->tenant_id."'", $html);
    }

    #[Test]
    public function a_record_of_a_define_the_user_cannot_view_is_omitted(): void
    {
        Gate::before(fn ($user, $ability) => $ability === 'ledgerView' ? false : null);

        $define = $this->makeDefine([
            ['id' => 0, 'name' => '本文', 'type' => 'text', 'order' => 1, 'display_level' => 1],
        ]);
        $record = $this->makeRecord($define, [0 => '値']);

        $response = $this->getJson($this->url(['ids' => [$record->id]]));

        $response->assertOk();
        $this->assertSame([], $response->json('bodies'));
    }

    #[Test]
    public function a_record_of_another_tenant_is_omitted(): void
    {
        Gate::before(fn ($user, $ability) => $ability === 'ledgerView' ? true : null);

        $define = $this->makeDefine([
            ['id' => 0, 'name' => '本文', 'type' => 'text', 'order' => 1, 'display_level' => 1],
        ]);
        $own = $this->makeRecord($define, [0 => '自テナントの値']);

        $foreignId = null;
        $tenantB = Tenant::create(['id' => 'tenant-b-'.uniqid(), 'name' => 'B']);
        $tenantB->run(function () use (&$foreignId): void {
            $folderB = Folder::factory()->create(['parent_id' => null]);
            $defineB = LedgerDefine::factory()->create([
                'folder_id' => $folderB->id,
                'workflow_enabled' => false,
                'column_define' => [['id' => 0, 'name' => '本文', 'type' => 'text', 'order' => 1, 'display_level' => 1]],
            ]);
            $foreignId = Ledger::factory()->create([
                'ledger_define_id' => $defineB->id,
                'content' => [0 => '別テナントの値'],
                'status' => WorkflowStatus::NONE,
            ])->id;
        });

        $response = $this->getJson($this->url(['ids' => [$own->id, $foreignId]]));

        $response->assertOk();
        $bodies = $response->json('bodies');
        $this->assertArrayHasKey((string) $own->id, $bodies);
        $this->assertArrayNotHasKey((string) $foreignId, $bodies);
    }

    #[Test]
    public function more_than_50_ids_and_non_integer_ids_are_rejected(): void
    {
        Gate::before(fn ($user, $ability) => $ability === 'ledgerView' ? true : null);

        $this->getJson($this->url(['ids' => range(1, 51)]))->assertUnprocessable();
        $this->getJson($this->url(['ids' => ['abc']]))->assertUnprocessable();
    }

    #[Test]
    public function an_invalid_variant_is_rejected(): void
    {
        Gate::before(fn ($user, $ability) => $ability === 'ledgerView' ? true : null);

        $define = $this->makeDefine([
            ['id' => 0, 'name' => '本文', 'type' => 'text', 'order' => 1, 'display_level' => 1],
        ]);
        $record = $this->makeRecord($define, [0 => '値']);

        $this->getJson($this->url(['ids' => [$record->id], 'variant' => 'bogus']))->assertUnprocessable();
    }

    #[Test]
    public function an_attachment_column_renders_the_attachment_list_without_a_livewire_snapshot(): void
    {
        Gate::before(fn ($user, $ability) => $ability === 'ledgerView' ? true : null);

        $define = $this->makeDefine([
            ['id' => 0, 'name' => '写真', 'type' => 'files', 'order' => 1, 'display_level' => 2, 'group' => '添付'],
        ]);
        $record = $this->makeRecord($define, [0 => ['rb-hash-attachment' => 'invoice.pdf']]);

        AttachedFile::factory()->create([
            'ledger_id' => $record->id,
            'ledger_define_id' => $define->id,
            'column_id' => 0,
            'tenant_id' => $this->tenant->id,
            'filename' => 'rb-hash-attachment.pdf',
            'hashedbasename' => 'rb-hash-attachment',
            'original_mime_type' => 'application/pdf',
            'mime' => 'application/pdf',
            'status' => 'completed',
            'optimized' => false,
        ]);

        $html = $this->getJson($this->url(['ids' => [$record->id]]))->json("bodies.{$record->id}.html");

        $this->assertStringContainsString('attachment-list-', $html);
        $this->assertStringContainsString('invoice.pdf', $html);
        $this->assertStringNotContainsString('wire:snapshot', $html);
    }

    #[Test]
    public function only_columns_changed_since_the_previous_version_are_marked(): void
    {
        Gate::before(fn ($user, $ability) => $ability === 'ledgerView' ? true : null);

        $define = $this->makeDefine([
            ['id' => 0, 'name' => '本文', 'type' => 'text', 'order' => 1, 'display_level' => 1, 'group' => '基本'],
            ['id' => 1, 'name' => '数値', 'type' => 'text', 'order' => 2, 'display_level' => 1, 'group' => '基本'],
            ['id' => 2, 'name' => '備考', 'type' => 'text', 'order' => 3, 'display_level' => 1, 'group' => 'その他'],
        ]);

        // 版 2 の記録を作り、版 1（本文=旧い値、数値=10、備考=メモ）と版 2（本文=新しい値、数値=10、備考=空）の
        // 差分を張る。変わったのは本文（0）と備考（2）。備考は消して空になった。
        $record = $this->makeRecord($define, [0 => '新しい値', 1 => '10', 2 => ''], ['version' => 2]);

        $v1 = LedgerDiff::query()->create([
            'ledger_id' => $record->id,
            'ledger_define_id' => $define->id,
            'version' => 1,
            'modifier_id' => $this->user->id,
            'creator_id' => $this->user->id,
            'content' => [0 => '旧い値', 1 => '10', 2 => 'メモ'],
            'column_define' => $define->column_define,
            'completed_inspector_role_ids' => [],
            'completed_approver_role_ids' => [],
            'tenant_id' => $this->tenant->id,
        ]);

        $v2 = LedgerDiff::query()->create([
            'ledger_id' => $record->id,
            'ledger_define_id' => $define->id,
            'version' => 2,
            'modifier_id' => $this->user->id,
            'creator_id' => $this->user->id,
            'content' => [0 => '新しい値', 1 => '10', 2 => ''],
            'column_define' => $define->column_define,
            'completed_inspector_role_ids' => [],
            'completed_approver_role_ids' => [],
            'tenant_id' => $this->tenant->id,
        ]);
        $record->update(['latest_diff_id' => $v2->id]);

        $html = $this->getJson($this->url(['ids' => [$record->id]]))->json("bodies.{$record->id}.html");

        // 変わった列（本文・備考）だけに data-ll-changed が付き、変更前の文字が入る。
        $this->assertStringContainsString('data-ll-changed="0"', $html);
        $this->assertStringNotContainsString('data-ll-changed="1"', $html);
        $this->assertStringContainsString('data-ll-changed="2"', $html);
        $this->assertStringContainsString('旧い値', $html);
        $this->assertStringContainsString('メモ', $html);
        // 消して空になった備考も本文に出る（（空）の表示）。
        $this->assertStringContainsString(__('ledger.form_v2.confirm_empty'), $html);
    }

    #[Test]
    public function a_first_version_record_has_no_changed_marks(): void
    {
        Gate::before(fn ($user, $ability) => $ability === 'ledgerView' ? true : null);

        $define = $this->makeDefine([
            ['id' => 0, 'name' => '本文', 'type' => 'text', 'order' => 1, 'display_level' => 1, 'group' => '基本'],
        ]);
        $record = $this->makeRecord($define, [0 => '値'], ['version' => 1]);

        $html = $this->getJson($this->url(['ids' => [$record->id]]))->json("bodies.{$record->id}.html");

        $this->assertStringNotContainsString('data-ll-changed', $html);
    }

    #[Test]
    public function the_reader_variant_carries_the_marks_the_drawer_uses_and_the_summary_band(): void
    {
        Gate::before(fn ($user, $ability) => $ability === 'ledgerView' ? true : null);

        $define = $this->makeDefine([
            ['id' => 0, 'name' => '本文', 'type' => 'text', 'order' => 1, 'display_level' => 1, 'group' => '基本'],
            ['id' => 1, 'name' => '商談内容', 'type' => 'textarea', 'order' => 2, 'display_level' => 1, 'group' => '基本'],
        ]);
        $record = $this->makeRecord($define, [0 => '識別の値', 1 => "長文の一行目\n長文の二行目"]);

        $html = $this->getJson($this->url(['ids' => [$record->id], 'variant' => 'reader']))
            ->json("bodies.{$record->id}.html");

        // ドロワーの見出しに使う呼び名（§2.8）。
        $this->assertStringContainsString('data-ll-record-name=', $html);
        // 絞り込み（長文と添付）と、押した列の節へ送る合図が読む印。
        $this->assertStringContainsString('data-ll-field-id="1"', $html);
        $this->assertStringContainsString('data-ll-field-type="textarea"', $html);
        $this->assertStringContainsString('data-ll-field-empty="0"', $html);
        $this->assertStringContainsString('data-ll-record-section', $html);
        // 読むドロワーは要約の帯を出す（決定 J）。行の展開の見出しの帯と、直近の変更の帯は出さない。
        $this->assertStringContainsString('ll-record-summary', $html);
        $this->assertStringNotContainsString('data-ll-record-bar', $html);
        $this->assertStringNotContainsString('data-ll-recent', $html);
    }

    #[Test]
    public function the_reader_variant_returns_no_actions_for_a_define_without_workflow(): void
    {
        Gate::before(fn ($user, $ability) => $ability === 'ledgerView' ? true : null);

        $define = $this->makeDefine([['id' => 0, 'name' => '本文', 'type' => 'text', 'order' => 1, 'display_level' => 1, 'group' => '基本']]);
        $record = $this->makeRecord($define, [0 => 'x']);

        $this->getJson($this->url(['ids' => [$record->id], 'variant' => 'reader']))
            ->assertOk()
            ->assertJsonPath("bodies.{$record->id}.actions", []);
    }

    /** 点検待ちの記録を作り、点検者を $this->user にする。 */
    private function makePendingInspectionRecord(): Ledger
    {
        $define = $this->makeDefine([['id' => 0, 'name' => '本文', 'type' => 'text', 'order' => 1, 'display_level' => 1, 'group' => '基本']]);
        $define->forceFill(['workflow_enabled' => true])->save();
        $record = $this->makeRecord($define, [0 => 'x'], ['status' => WorkflowStatus::PENDING_INSPECTION]);
        $diff = LedgerDiff::factory()->create([
            'ledger_id' => $record->id,
            'ledger_define_id' => $define->id,
            'inspector_id' => $this->user->id,
            'status' => WorkflowStatus::PENDING_INSPECTION,
        ]);
        $record->forceFill(['latest_diff_id' => $diff->id])->save();

        return $record;
    }

    private function grantFolderPermission(User $user, FolderPermissionType $permission): void
    {
        $role = Role::findOrCreate('rb-'.Str::random(6), 'web');
        $user->assignRole($role);
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $this->folder->id,
            'permission' => $permission,
            'modifier_id' => $user->id,
        ]);
        app(UserService::class)->flushAllUserPermissionsCache();
    }

    #[Test]
    public function the_reader_variant_offers_return_to_the_assigned_inspector_with_the_folder_permission(): void
    {
        Gate::before(fn ($user, $ability) => $ability === 'ledgerView' ? true : null);
        $record = $this->makePendingInspectionRecord();
        $this->grantFolderPermission($this->user, FolderPermissionType::INSPECT);

        $this->getJson($this->url(['ids' => [$record->id], 'variant' => 'reader']))
            ->assertJsonPath("bodies.{$record->id}.actions", fn ($actions) => in_array('return', $actions, true));

        // 担当でない利用者には、戻すを出さない。
        $other = User::factory()->create(['email' => 'rb.other.'.Str::random(8).'@example.com']);
        $this->grantFolderPermission($other, FolderPermissionType::INSPECT);
        $this->actingAs($other);
        $this->getJson($this->url(['ids' => [$record->id], 'variant' => 'reader']))
            ->assertJsonPath("bodies.{$record->id}.actions", fn ($actions) => ! in_array('return', $actions, true));
    }

    #[Test]
    public function the_reader_variant_does_not_offer_return_without_the_folder_permission(): void
    {
        Gate::before(fn ($user, $ability) => $ability === 'ledgerView' ? true : null);
        $record = $this->makePendingInspectionRecord();

        // 担当（点検者）でも、フォルダーの点検の権限が無ければ、実行は断られる。断られるボタンは出さない。
        $this->getJson($this->url(['ids' => [$record->id], 'variant' => 'reader']))
            ->assertJsonPath("bodies.{$record->id}.actions", fn ($actions) => ! in_array('return', $actions, true));
    }

    #[Test]
    public function the_reader_variant_offers_claim_to_a_permitted_user_who_is_not_the_assignee(): void
    {
        Gate::before(fn ($user, $ability) => $ability === 'ledgerView' ? true : null);
        $record = $this->makePendingInspectionRecord();

        // 担当の点検者本人には、引き受けを出さない。
        $this->grantFolderPermission($this->user, FolderPermissionType::INSPECT);
        $this->getJson($this->url(['ids' => [$record->id], 'variant' => 'reader']))
            ->assertJsonPath("bodies.{$record->id}.actions", fn ($actions) => ! in_array('claim', $actions, true));

        // 点検の権限を持つ別の利用者には出す。権限が無ければ出さない。
        $other = User::factory()->create(['email' => 'rb.claim.'.Str::random(8).'@example.com']);
        $this->actingAs($other);
        $this->getJson($this->url(['ids' => [$record->id], 'variant' => 'reader']))
            ->assertJsonPath("bodies.{$record->id}.actions", fn ($actions) => ! in_array('claim', $actions, true));

        $this->grantFolderPermission($other, FolderPermissionType::INSPECT);
        $this->getJson($this->url(['ids' => [$record->id], 'variant' => 'reader']))
            ->assertJsonPath("bodies.{$record->id}.actions", fn ($actions) => in_array('claim', $actions, true));
    }

    #[Test]
    public function the_reader_variant_shows_a_toc_only_when_the_define_has_two_or_more_sections(): void
    {
        Gate::before(fn ($user, $ability) => $ability === 'ledgerView' ? true : null);

        $multi = $this->makeDefine([
            ['id' => 0, 'name' => '本文', 'type' => 'text', 'order' => 1, 'display_level' => 1, 'group' => '基本'],
            ['id' => 1, 'name' => '商談内容', 'type' => 'textarea', 'order' => 2, 'display_level' => 1, 'group' => '詳細'],
        ]);
        $record = $this->makeRecord($multi, [0 => 'a', 1 => 'b']);
        $html = $this->getJson($this->url(['ids' => [$record->id], 'variant' => 'reader']))
            ->json("bodies.{$record->id}.html");
        $this->assertStringContainsString('data-ll-readtoc', $html);
        $this->assertStringContainsString('data-ll-toc-section="1"', $html);

        $single = $this->makeDefine([
            ['id' => 0, 'name' => '本文', 'type' => 'text', 'order' => 1, 'display_level' => 1, 'group' => '基本'],
            ['id' => 1, 'name' => '商談内容', 'type' => 'textarea', 'order' => 2, 'display_level' => 1, 'group' => '基本'],
        ]);
        $record = $this->makeRecord($single, [0 => 'a', 1 => 'b']);
        $html = $this->getJson($this->url(['ids' => [$record->id], 'variant' => 'reader']))
            ->json("bodies.{$record->id}.html");
        $this->assertStringNotContainsString('data-ll-readtoc', $html);
    }
}
