<?php

namespace Tests\Unit\Mcp\Tools;

use App\Enums\FolderPermissionType;
use App\Helpers\ActivityLogFormatter;
use App\Mcp\Tools\GetActivityLogTool;
use App\Models\AttachedFile;
use App\Models\CustomActivity;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDeletion;
use App\Models\LedgerDiff;
use App\Models\Permission;
use App\Models\User;
use App\Services\Activity\ActivityContentVisibility;
use App\Services\Activity\ActivityRowScope;
use App\Services\UserService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

class GetActivityLogToolTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    private GetActivityLogTool $tool;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->tool = new GetActivityLogTool;

        // テストデータの準備
        // 既定の利用者は監査（ADR 5）。一覧と絞り込みの挙動を行の範囲と切り離して確かめるため。
        // 書けるフォルダで行を絞る決まりは actAsNonAuditor() に切り替えたテストで確かめる。
        $this->user = User::factory()->create();
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => ActivityRowScope::AUDIT_PERMISSION, 'guard_name' => 'web']));
        app(UserService::class)->flushAllUserPermissionsCache();

        // トークン作成
        $token = $this->user->createToken('test-token');
        putenv('MCP_AUTH_TOKEN='.$token->plainTextToken);
    }

    protected function tearDown(): void
    {
        putenv('MCP_AUTH_TOKEN=');
        parent::tearDown();
    }

    public function test_rejects_missing_token(): void
    {
        putenv('MCP_AUTH_TOKEN=');

        $response = $this->tool->handle(
            new Request([])
        );

        $this->assertTrue($response->isError());
    }

    public function test_returns_empty_activities_with_proper_translation(): void
    {
        // 既存のアクティビティログ（ユーザー作成等）は存在する可能性があるが、
        // 存在しないledger_idでフィルタすれば空になる
        $response = $this->tool->handle(
            new Request([
                'format' => 'summary',
                'ledger_id' => 999999, // 存在しないID
            ])
        );

        $this->assertFalse($response->isError());
        $content = json_decode($response->content(), true);

        $this->assertArrayHasKey('activities', $content);
        $this->assertArrayHasKey('__summary__', $content);
        $this->assertArrayHasKey('__display_fields__', $content);
        $this->assertCount(0, $content['activities']);
        $this->assertEquals(0, $content['total_count']);
    }

    public function test_returns_activities_with_raw_format(): void
    {
        // アクティビティログを作成
        activity()
            ->causedBy($this->user)
            ->log('test_action');

        $response = $this->tool->handle(
            new Request([
                'format' => 'raw',
                'limit' => 10,
            ])
        );

        $this->assertFalse($response->isError());
        $content = json_decode($response->content(), true);

        $this->assertArrayHasKey('activities', $content);
        $this->assertArrayHasKey('__summary__', $content);
        $this->assertArrayHasKey('__display_fields__', $content);
        $this->assertGreaterThan(0, count($content['activities']));
    }

    public function test_filters_by_ledger_id(): void
    {
        $folder = Folder::factory()->create();
        $ledgerDefine = LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
        ]);
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $ledgerDefine->id,
            'creator_id' => $this->user->id,
        ]);

        // 台帳に関連するアクティビティを作成
        activity()
            ->performedOn($ledger)
            ->causedBy($this->user)
            ->log('ledger_created');

        // 別の台帳のアクティビティも作成
        $anotherLedger = Ledger::factory()->create([
            'ledger_define_id' => $ledgerDefine->id,
            'creator_id' => $this->user->id,
        ]);
        activity()
            ->performedOn($anotherLedger)
            ->causedBy($this->user)
            ->log('ledger_created');

        $response = $this->tool->handle(
            new Request([
                'ledger_id' => $ledger->id,
            ])
        );

        $this->assertFalse($response->isError());
        $content = json_decode($response->content(), true);

        $this->assertGreaterThan(0, count($content['activities']));
        // 全てのアクティビティが指定した台帳のものであることを確認
        foreach ($content['activities'] as $activity) {
            if ($activity['subject_type'] === 'App\\Models\\Ledger') {
                $this->assertEquals($ledger->id, $activity['subject_id']);
            }
        }
    }

    public function test_filters_by_user_id(): void
    {
        $anotherUser = User::factory()->create();

        // 異なるユーザーによるアクティビティを作成
        activity()
            ->causedBy($this->user)
            ->log('user1_action');

        activity()
            ->causedBy($anotherUser)
            ->log('user2_action');

        $response = $this->tool->handle(
            new Request([
                'user_id' => $this->user->id,
            ])
        );

        $this->assertFalse($response->isError());
        $content = json_decode($response->content(), true);

        $this->assertGreaterThan(0, count($content['activities']));
        // 全てのアクティビティが指定したユーザーのものであることを確認
        foreach ($content['activities'] as $activity) {
            $this->assertEquals($this->user->id, $activity['causer_id']);
        }
    }

    public function test_respects_limit_parameter(): void
    {
        // 5件のアクティビティを作成
        for ($i = 0; $i < 5; $i++) {
            activity()
                ->causedBy($this->user)
                ->log("action_{$i}");
        }

        $response = $this->tool->handle(
            new Request([
                'limit' => 3,
            ])
        );

        $this->assertFalse($response->isError());
        $content = json_decode($response->content(), true);

        // limitパラメータが適用されて3件だけ返ることを確認
        $this->assertCount(3, $content['activities']);
        $this->assertEquals(3, $content['total_count']);
    }

    public function test_activity_includes_proper_fields(): void
    {
        activity()
            ->causedBy($this->user)
            ->log('test_action');

        $response = $this->tool->handle(
            new Request([
                'limit' => 1,  // 最新の1件だけ取得
            ])
        );

        $this->assertFalse($response->isError());
        $content = json_decode($response->content(), true);

        $this->assertGreaterThan(0, count($content['activities']));

        $activity = $content['activities'][0];
        $this->assertArrayHasKey('id', $activity);
        $this->assertArrayHasKey('event', $activity);
        $this->assertArrayHasKey('event_label', $activity);
        $this->assertArrayHasKey('causer_name', $activity);
        $this->assertArrayHasKey('created_at', $activity);
        $this->assertArrayHasKey('created_at_formatted', $activity);
        $this->assertArrayHasKey('changes', $activity);
        $this->assertArrayHasKey('comment', $activity);
    }

    public function test_uses_translation_keys_for_display_fields(): void
    {
        $response = $this->tool->handle(
            new Request([
                'format' => 'summary',
                'ledger_id' => 999999, // 存在しないIDでフィルタして空にする
            ])
        );

        $this->assertFalse($response->isError());
        $content = json_decode($response->content(), true);

        $this->assertArrayHasKey('__display_fields__', $content);
        $displayFields = $content['__display_fields__'];

        $this->assertIsArray($displayFields);
        $this->assertArrayHasKey('time', $displayFields);
        $this->assertArrayHasKey('causer', $displayFields);
        $this->assertArrayHasKey('operation', $displayFields);
        $this->assertArrayHasKey('changes', $displayFields);

        // 翻訳された値であることを確認
        foreach ($displayFields as $field => $label) {
            $this->assertIsString($label);
            $this->assertNotEmpty($label);
        }
    }

    public function test_filters_by_event_type(): void
    {
        // 異なるイベントタイプでアクティビティを作成
        activity()
            ->causedBy($this->user)
            ->event('created')
            ->log('test_created');

        activity()
            ->causedBy($this->user)
            ->event('updated')
            ->log('test_updated');

        $response = $this->tool->handle(
            new Request([
                'event_type' => 'created',
            ])
        );

        $this->assertFalse($response->isError());
        $content = json_decode($response->content(), true);

        $this->assertGreaterThan(0, count($content['activities']));
        // 全てのアクティビティが指定したイベントタイプであることを確認
        foreach ($content['activities'] as $activity) {
            $this->assertEquals('created', $activity['event']);
        }
    }

    public function test_filters_by_date_range(): void
    {
        // 昨日のアクティビティを作成
        $yesterday = now()->subDay();
        $yesterdayActivity = activity()
            ->causedBy($this->user)
            ->log('yesterday_action');

        // 手動で昨日の日時に更新
        CustomActivity::where('id', $yesterdayActivity->id)
            ->update(['created_at' => $yesterday]);

        // 今日のアクティビティを作成
        activity()
            ->causedBy($this->user)
            ->log('today_action');

        $response = $this->tool->handle(
            new Request([
                'start_date' => now()->startOfDay()->toDateString(),
                'end_date' => now()->endOfDay()->toDateString(),
            ])
        );

        $this->assertFalse($response->isError());
        $content = json_decode($response->content(), true);

        // 今日のアクティビティのみ取得されることを確認
        $this->assertGreaterThan(0, count($content['activities']));
        foreach ($content['activities'] as $activity) {
            $activityDate = Carbon::parse($activity['created_at'])->toDateString();
            $this->assertEquals(now()->toDateString(), $activityDate);
        }
    }

    /**
     * 監査でない利用者に切り替える。MCP の認証はこの利用者のトークンで行う。
     */
    private function actAsNonAuditor(): User
    {
        $user = User::factory()->create();
        putenv('MCP_AUTH_TOKEN='.$user->createToken('non-auditor')->plainTextToken);

        return $user;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function activities(array $params = ['limit' => 50]): array
    {
        return json_decode($this->tool->handle(new Request($params))->content(), true)['activities'];
    }

    /**
     * ADR 5（Issue #474）: 監査でない利用者は、書けるフォルダの行だけを受け取る。
     * 書けないフォルダの行は、行そのものが返らない（Issue #470 で伏せていた内容も含めて届かない）。
     */
    public function test_non_auditor_receives_only_rows_in_writable_folders(): void
    {
        $user = $this->actAsNonAuditor();
        $writableFolder = $this->grantTenantAccess($user, $this->getTenant(), FolderPermissionType::WRITE);
        $otherFolder = Folder::factory()->create();

        $writableLedger = Ledger::factory()->create([
            'ledger_define_id' => LedgerDefine::factory()->create(['folder_id' => $writableFolder->id])->id,
            'creator_id' => $user->id,
        ]);
        $otherLedger = Ledger::factory()->create([
            'ledger_define_id' => LedgerDefine::factory()->create(['folder_id' => $otherFolder->id])->id,
            'creator_id' => $user->id,
        ]);

        activity()->performedOn($writableLedger)->causedBy($user)
            ->withProperties(['comments' => 'VISIBLE-474'])->log('ledger_updated');
        activity()->performedOn($otherLedger)->causedBy($user)
            ->withProperties(['comments' => 'SECRET-474'])->log('ledger_updated');

        $raw = $this->tool->handle(new Request(['limit' => 50]))->content();
        $rows = collect(json_decode($raw, true)['activities'])->where('description', 'ledger_updated');

        $this->assertSame([$writableLedger->id], $rows->pluck('subject_id')->values()->all());
        $this->assertFalse($rows->first()['content_restricted']);
        $this->assertSame('VISIBLE-474', $rows->first()['comment']);
        $this->assertStringNotContainsString('SECRET-474', $raw);
    }

    /**
     * ADR 5: フォルダ、台帳定義、添付の行も、書けるフォルダで絞る。
     * 書き込み権限は子フォルダへ引き継がれるため、子フォルダの行も返る。
     */
    public function test_non_auditor_scope_covers_folder_define_and_attachment_rows(): void
    {
        $user = $this->actAsNonAuditor();
        $writableParent = $this->grantTenantAccess($user, $this->getTenant(), FolderPermissionType::WRITE);
        $childFolder = Folder::factory()->create(['parent_id' => $writableParent->id]);
        $otherFolder = Folder::factory()->create();

        $writableDefine = LedgerDefine::factory()->create(['folder_id' => $childFolder->id]);
        $otherDefine = LedgerDefine::factory()->create(['folder_id' => $otherFolder->id]);
        $writableFile = AttachedFile::factory()->create(['ledger_define_id' => $writableDefine->id]);
        $otherFile = AttachedFile::factory()->create(['ledger_define_id' => $otherDefine->id]);

        foreach ([$childFolder, $otherFolder, $writableDefine, $otherDefine, $writableFile, $otherFile] as $subject) {
            activity()->performedOn($subject)->causedBy($user)->log('scope_474');
        }

        $visible = collect($this->activities())
            ->where('description', 'scope_474')
            ->map(fn (array $row) => $row['subject_type'].'#'.$row['subject_id'])
            ->values()
            ->all();

        $this->assertEqualsCanonicalizing([
            Folder::class.'#'.$childFolder->id,
            LedgerDefine::class.'#'.$writableDefine->id,
            AttachedFile::class.'#'.$writableFile->id,
        ], $visible);
    }

    /**
     * ADR 5: フォルダ権限が無くても、点検者か承認者に割り当てられた台帳の行は返す。
     */
    public function test_assigned_inspector_receives_rows_of_assigned_ledger(): void
    {
        $user = $this->actAsNonAuditor();
        $this->grantTenantAccess($user, $this->getTenant(), FolderPermissionType::READ);
        $folder = Folder::factory()->create();
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => LedgerDefine::factory()->create(['folder_id' => $folder->id])->id,
        ]);
        $unassigned = Ledger::factory()->create([
            'ledger_define_id' => LedgerDefine::factory()->create(['folder_id' => $folder->id])->id,
        ]);
        DB::table('ledger_diffs')->where('ledger_id', $ledger->id)->update(['inspector_id' => $user->id]);
        if (! DB::table('ledger_diffs')->where('ledger_id', $ledger->id)->exists()) {
            LedgerDiff::factory()->create(['ledger_id' => $ledger->id, 'inspector_id' => $user->id]);
        }

        activity()->performedOn($ledger)->causedBy($user)->log('assigned_474');
        activity()->performedOn($unassigned)->causedBy($user)->log('assigned_474');

        $ids = collect($this->activities())->where('description', 'assigned_474')->pluck('subject_id')->all();

        $this->assertSame([$ledger->id], array_values($ids));
    }

    /**
     * ADR 5: 読めるだけ（READ）のフォルダの行は、監査でない利用者に返さない。
     */
    public function test_non_auditor_does_not_receive_rows_in_read_only_folders(): void
    {
        $user = $this->actAsNonAuditor();
        $readOnlyFolder = $this->grantTenantAccess($user, $this->getTenant(), FolderPermissionType::READ);
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => LedgerDefine::factory()->create(['folder_id' => $readOnlyFolder->id])->id,
            'creator_id' => $user->id,
        ]);
        activity()->performedOn($ledger)->causedBy($user)->log('ledger_updated');

        $this->assertNull(collect($this->activities())->firstWhere('description', 'ledger_updated'));
    }

    /**
     * ADR 5: 監査は書き込み権限が無くても、全ての行と内容を受け取る。
     */
    public function test_auditor_receives_all_rows_and_content_without_folder_permission(): void
    {
        $folder = Folder::factory()->create();
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => LedgerDefine::factory()->create(['folder_id' => $folder->id])->id,
            'creator_id' => $this->user->id,
        ]);
        activity()->performedOn($ledger)->causedBy($this->user)
            ->withProperties(['comments' => 'AUDIT-VISIBLE-474'])->log('ledger_updated');

        $row = collect($this->activities())->firstWhere('description', 'ledger_updated');

        $this->assertFalse($row['content_restricted']);
        $this->assertSame('AUDIT-VISIBLE-474', $row['comment']);
    }

    /**
     * Issue #470: アーカイブで物理削除された台帳も、墓標（ledger_deletions）から定義のフォルダを辿る。
     * 書けるフォルダの削除済み台帳は、行も内容も返る。辿れなければ行ごと返らない。
     */
    public function test_deleted_ledger_rows_follow_the_tombstone(): void
    {
        $user = $this->actAsNonAuditor();
        $writableFolder = $this->grantTenantAccess($user, $this->getTenant(), FolderPermissionType::WRITE);
        $define = LedgerDefine::factory()->create(['folder_id' => $writableFolder->id]);

        $archived = Ledger::factory()->create(['ledger_define_id' => $define->id, 'creator_id' => $user->id]);
        $orphan = Ledger::factory()->create(['ledger_define_id' => $define->id, 'creator_id' => $user->id]);

        activity()->performedOn($archived)->causedBy($user)
            ->withProperties(['comments' => 'ARCHIVED-VISIBLE-470'])->log('ledger_updated');
        activity()->performedOn($orphan)->causedBy($user)
            ->withProperties(['comments' => 'SECRET-ORPHAN-470'])->log('ledger_updated');

        LedgerDeletion::create([
            'ledger_id' => $archived->id,
            'ledger_define_id' => $define->id,
            'deleted_reason' => 'manual',
            'deleted_at' => now(),
        ]);
        // 墓標を残した削除と、残さない削除
        DB::table('ledgers')->whereIn('id', [$archived->id, $orphan->id])->delete();

        $raw = $this->tool->handle(new Request(['limit' => 50]))->content();
        $rows = collect(json_decode($raw, true)['activities'])->where('description', 'ledger_updated');

        $this->assertSame([$archived->id], $rows->pluck('subject_id')->values()->all());
        $this->assertSame('ARCHIVED-VISIBLE-470', $rows->first()['comment']);
        $this->assertStringNotContainsString('SECRET-ORPHAN-470', $raw);
    }

    /**
     * ADR 5: フォルダに属さない管理対象の変更は、対応する閲覧権限を持つ人にだけ返す。
     */
    public function test_structure_rows_require_the_matching_view_permission(): void
    {
        $user = $this->actAsNonAuditor();
        $this->grantTenantAccess($user, $this->getTenant(), FolderPermissionType::WRITE);
        $target = User::factory()->create();
        activity()->performedOn($target)->causedBy($user)->log('user_changed_474');

        $this->assertNull(collect($this->activities())->firstWhere('description', 'user_changed_474'));

        $user->givePermissionTo(Permission::firstOrCreate(['name' => 'view_users', 'guard_name' => 'web']));
        app(UserService::class)->flushAllUserPermissionsCache();
        // 1 回目の呼び出しで認証した利用者（権限を読み込み済み）が残るため、次のリクエストを模して捨てる。
        auth()->forgetGuards();

        $this->assertNotNull(collect($this->activities())->firstWhere('description', 'user_changed_474'));
    }

    /**
     * ADR 5: 検索記録は本人のものだけを返す。読めないフォルダを対象にした本人の検索は、検索語を伏せる（Issue #470）。
     */
    public function test_search_rows_are_limited_to_own_and_hide_terms_on_unreadable_folder(): void
    {
        $user = $this->actAsNonAuditor();
        $this->grantTenantAccess($user, $this->getTenant(), FolderPermissionType::WRITE);
        $unreadableFolder = Folder::factory()->create();

        activity()->causedBy($user)->event('searched')
            ->withProperties(['conditions' => ['f' => [$unreadableFolder->id]]])
            ->log('SECRET-SEARCH-470');
        activity()->causedBy(User::factory()->create())->event('searched')
            ->withProperties(['conditions' => ['f' => []]])
            ->log('OTHERS-SEARCH-474');

        $raw = $this->tool->handle(new Request(['limit' => 50, 'event_type' => 'searched']))->content();
        $rows = collect(json_decode($raw, true)['activities'])->where('event', 'searched');

        $this->assertCount(1, $rows);
        $this->assertTrue($rows->first()['content_restricted']);
        $this->assertNull($rows->first()['description']);
        $this->assertStringNotContainsString('SECRET-SEARCH-470', $raw);
        $this->assertStringNotContainsString('OTHERS-SEARCH-474', $raw);
    }

    /**
     * ADR 5: 伏せる行の添付ファイル名は、拡張子だけを残す。
     */
    public function test_masked_attached_file_name_keeps_only_extension(): void
    {
        $this->assertSame('***.pdf', ActivityLogFormatter::maskFilename('山田さん懲戒通知.pdf'));
        $this->assertSame('***', ActivityLogFormatter::maskFilename('拡張子なし'));
        $this->assertSame('***', ActivityLogFormatter::maskFilename(null));

        $file = AttachedFile::factory()->create(['filename' => '山田さん懲戒通知.pdf']);
        $activity = activity()->performedOn($file)->causedBy($this->user)->log('downloaded');
        $activity = CustomActivity::find($activity->id);

        $this->assertStringContainsString('***.pdf', ActivityLogFormatter::getSubjectDisplay($activity, true));
        $this->assertStringNotContainsString('懲戒', ActivityLogFormatter::getSubjectDisplay($activity, true));
        $this->assertStringContainsString('懲戒', ActivityLogFormatter::getSubjectDisplay($activity));
    }

    /**
     * Issue #470: 判定器は 1 リクエストの中で共有する。作り直すと内部の記録が効かず、
     * 画面の 1 行複数回の判定で問い合わせが増える。
     */
    public function test_content_visibility_is_shared_within_a_request(): void
    {
        $this->assertSame(
            app(ActivityContentVisibility::class),
            app(ActivityContentVisibility::class),
        );
    }
}
