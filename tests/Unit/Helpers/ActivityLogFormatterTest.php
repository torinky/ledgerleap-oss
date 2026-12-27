<?php

namespace Tests\Unit\Helpers;

use App\Helpers\ActivityLogFormatter;
use App\Models\AttachedFile;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class ActivityLogFormatterTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        // AttachedFile::factory()->create() → Ledger生成 → LedgerObserver → ProcessLedgerForRagJob
        // Queue::fake() でジョブを実際には実行させず Embeddingコンテナへの接続を防ぐ。
        Queue::fake();
    }

    #[Test]
    public function it_returns_correct_subject_name_for_attached_file()
    {
        $file = AttachedFile::factory()->create([
            'filename' => 'test_document.pdf',
            'hashedbasename' => 'hash123.pdf',
        ]);

        // Setup Ledger content to return original_filename
        $ledger = $file->ledger;
        $ledger->content = [
            'col_1' => [
                'hash123.pdf' => 'Original Document.pdf',
            ],
        ];
        $ledger->save();

        // Reload file to ensure accessor works
        $file->refresh();

        // Create an activity
        $activity = activity()
            ->performedOn($file)
            ->log('test');

        $name = ActivityLogFormatter::getSubjectNameForDisplay($activity);

        $this->assertEquals('添付ファイル: [ Original Document.pdf ] ', $name);
    }

    #[Test]
    public function it_returns_filename_subject_name_for_attached_file_if_original_filename_is_null()
    {
        $file = AttachedFile::factory()->create([
            'filename' => 'test_document.pdf',
            'hashedbasename' => 'hash456.pdf',
        ]);

        // Ensure Ledger content does NOT have the filename
        $ledger = $file->ledger;
        $ledger->content = [];
        $ledger->save();
        $file->refresh();

        // Create an activity
        $activity = activity()
            ->performedOn($file)
            ->log('test');

        $name = ActivityLogFormatter::getSubjectNameForDisplay($activity);

        $this->assertEquals('添付ファイル: [ test_document.pdf ] ', $name);
    }

    #[Test]
    public function it_returns_formatted_description_for_file_operations()
    {
        $user = User::factory()->create();
        $file = AttachedFile::factory()->create([
            'hashedbasename' => 'hash789.pdf',
        ]);

        $ledger = $file->ledger;
        $ledger->content = [
            'col_1' => [
                'hash789.pdf' => 'TestFile.pdf',
            ],
        ];
        $ledger->save();
        $file->refresh();

        $activity = activity()
            ->performedOn($file)
            ->causedBy($user)
            ->event('downloaded')
            ->log('Downloaded file');

        $description = ActivityLogFormatter::getOperationDescription($activity);

        $this->assertEquals(__('ledger.activity.event.downloaded', ['resource' => 'TestFile.pdf']), $description);
    }

    #[Test]
    public function it_returns_file_name_display_and_inspector_link_for_attached_file_subject()
    {
        $file = AttachedFile::factory()->create([
            'filename' => 'test_document.pdf',
            'hashedbasename' => 'hash123.pdf',
        ]);

        $file->refresh();

        $activity = activity()
            ->performedOn($file)
            ->log('test');

        $this->assertSame('添付ファイル: test_document.pdf', ActivityLogFormatter::getSubjectDisplay($activity));
        $this->assertSame(
            route('ledger.show', ['tenant' => tenant()->id, 'ledgerId' => $file->ledger->id, 'file' => $file->id]),
            ActivityLogFormatter::getSubjectDetailLink($activity)
        );
    }

    #[Test]
    public function it_uses_the_subject_tenant_when_the_live_tenant_context_is_missing()
    {
        $file = AttachedFile::factory()->create([
            'filename' => 'tenant_fallback.pdf',
            'hashedbasename' => 'hash-fallback.pdf',
        ]);

        $activity = activity()
            ->performedOn($file)
            ->log('test');

        $currentTenant = tenant();
        tenancy()->end();

        try {
            $this->assertSame(
                route('ledger.show', ['tenant' => $file->tenant_id, 'ledgerId' => $file->ledger->id, 'file' => $file->id]),
                ActivityLogFormatter::getSubjectDetailLink($activity)
            );
        } finally {
            if ($currentTenant) {
                tenancy()->initialize($currentTenant);
            }
        }
    }

    #[Test]
    public function it_translates_attached_file_subject_display_in_fallback_path()
    {
        $activity = new Activity;
        $activity->subject_type = AttachedFile::class;
        $activity->subject_id = 18;
        $activity->setRelation('subject', new class
        {
            public int $id = 18;
        });

        $display = ActivityLogFormatter::getSubjectDisplay($activity);

        $this->assertSame(__('ledger.activity.model_name.attached_file').': 18', $display);
    }

    #[Test]
    public function it_translates_content_attached_attribute_label_in_changes()
    {
        $payload = [
            'event' => 'updated',
            'properties' => [
                'attributes' => [
                    'content_attached' => '{"1":"new value"}',
                ],
                'old' => [
                    'content_attached' => '{"1":"old value"}',
                ],
            ],
        ];

        $changes = ActivityLogFormatter::formatChanges($payload);

        $this->assertStringContainsString(__('ledger.activity.changes.attribute_label.content_attached'), $changes->toHtml());
    }

    #[Test]
    public function it_formats_changes_for_a_real_persisted_activity_record()
    {
        // 合成配列ではなく、実モデルの save() を経由して実際に Activity を生成・永続化した上で
        // formatChanges() を通す。spatie/laravel-activitylog v5 では変更差分の保存先が
        // properties から attribute_changes 列に変わっており、合成配列を使うテストでは
        // この回帰(空文字が返る)を検出できないため、実データで確認する。
        $organization = Organization::factory()->create(['name' => 'Old Org Name']);
        $organization->name = 'New Org Name';
        $organization->save();

        $activity = Activity::query()
            ->where('subject_type', Organization::class)
            ->where('subject_id', $organization->id)
            ->where('event', 'updated')
            ->latest('id')
            ->firstOrFail();

        $changes = ActivityLogFormatter::formatChanges($activity);

        $this->assertStringContainsString('Old Org Name', (string) $changes);
        $this->assertStringContainsString('New Org Name', (string) $changes);
    }

    #[Test]
    public function it_handles_various_file_events()
    {
        $user = User::factory()->create();
        $file = AttachedFile::factory()->create(['hashedbasename' => 'hash_events.pdf']);

        $ledger = $file->ledger;
        $ledger->content = [
            'col_1' => [
                'hash_events.pdf' => 'EventFile.pdf',
            ],
        ];
        $ledger->save();
        $file->refresh();

        $events = [
            'downloaded',
            'downloaded_original',
            'downloaded_ocr_pdf',
            'viewed_thumbnail',
            'downloaded_vlm',
        ];

        foreach ($events as $event) {
            $activity = activity()
                ->performedOn($file)
                ->causedBy($user)
                ->event($event)
                ->log($event);

            $description = ActivityLogFormatter::getOperationDescription($activity);
            $this->assertEquals(__('ledger.activity.event.'.$event, ['resource' => 'EventFile.pdf']), $description);
        }
    }

    #[Test]
    public function it_describes_a_role_attached_to_a_user()
    {
        $user = User::factory()->create(['name' => 'テストユーザー']);
        $role = Role::firstOrCreate(['name' => 'Editor', 'guard_name' => 'web']);

        $activity = activity()
            ->performedOn($user)
            ->event('attached')
            ->withProperties([
                'relation_name' => 'roles',
                'related_model_type' => Role::class,
                'related_model_ids' => [$role->id],
            ])
            ->log('attached');

        $description = ActivityLogFormatter::getOperationDescription($activity);

        $expected = __('ledger.activity.event.user_roles_attached', [
            'resource' => ActivityLogFormatter::getSubjectNameForDisplay($activity),
            'related_entity' => 'Editor',
        ]);
        $this->assertEquals($expected, $description);
    }

    #[Test]
    public function it_describes_a_role_detached_from_an_organization()
    {
        $organization = Organization::create(['name' => 'テスト組織', 'org_id' => bin2hex(random_bytes(8))]);
        $role = Role::firstOrCreate(['name' => 'OrgRole', 'guard_name' => 'web']);

        $activity = activity()
            ->performedOn($organization)
            ->event('detached')
            ->withProperties([
                'relation_name' => 'roles',
                'related_model_type' => Role::class,
                'related_model_ids' => [$role->id],
            ])
            ->log('detached');

        $description = ActivityLogFormatter::getOperationDescription($activity);

        $expected = __('ledger.activity.event.organization_roles_detached', [
            'resource' => ActivityLogFormatter::getSubjectNameForDisplay($activity),
            'related_entity' => 'OrgRole',
        ]);
        $this->assertEquals($expected, $description);
    }

    #[Test]
    public function it_describes_a_permission_attached_to_a_user()
    {
        $user = User::factory()->create(['name' => 'テストユーザー']);
        $permission = Permission::firstOrCreate(['name' => 'test-permission', 'guard_name' => 'web']);

        $activity = activity()
            ->performedOn($user)
            ->event('attached')
            ->withProperties([
                'relation_name' => 'permissions',
                'related_model_type' => Permission::class,
                'related_model_ids' => [$permission->id],
            ])
            ->log('attached');

        $description = ActivityLogFormatter::getOperationDescription($activity);

        $expected = __('ledger.activity.event.user_permissions_attached', [
            'resource' => ActivityLogFormatter::getSubjectNameForDisplay($activity),
            'related_entity' => 'test-permission',
        ]);
        $this->assertEquals($expected, $description);
    }

    #[Test]
    public function it_describes_a_permission_detached_from_a_user()
    {
        $user = User::factory()->create(['name' => 'テストユーザー']);
        $permission = Permission::firstOrCreate(['name' => 'test-permission-2', 'guard_name' => 'web']);

        $activity = activity()
            ->performedOn($user)
            ->event('detached')
            ->withProperties([
                'relation_name' => 'permissions',
                'related_model_type' => Permission::class,
                'related_model_ids' => [$permission->id],
            ])
            ->log('detached');

        $description = ActivityLogFormatter::getOperationDescription($activity);

        $expected = __('ledger.activity.event.user_permissions_detached', [
            'resource' => ActivityLogFormatter::getSubjectNameForDisplay($activity),
            'related_entity' => 'test-permission-2',
        ]);
        $this->assertEquals($expected, $description);
    }

    #[Test]
    public function it_describes_a_permission_attached_to_a_role()
    {
        $role = Role::firstOrCreate(['name' => 'RoleWithPermission', 'guard_name' => 'web']);
        $permission = Permission::firstOrCreate(['name' => 'role-test-permission', 'guard_name' => 'web']);

        $activity = activity()
            ->performedOn($role)
            ->event('attached')
            ->withProperties([
                'relation_name' => 'permissions',
                'related_model_type' => Permission::class,
                'related_model_ids' => [$permission->id],
            ])
            ->log('attached');

        $description = ActivityLogFormatter::getOperationDescription($activity);

        $expected = __('ledger.activity.event.role_permissions_attached', [
            'resource' => ActivityLogFormatter::getSubjectNameForDisplay($activity),
            'related_entity' => 'role-test-permission',
        ]);
        $this->assertEquals($expected, $description);
    }

    #[Test]
    public function it_describes_a_permission_detached_from_a_role()
    {
        $role = Role::firstOrCreate(['name' => 'RoleDetached', 'guard_name' => 'web']);
        $permission = Permission::firstOrCreate(['name' => 'role-test-permission-2', 'guard_name' => 'web']);

        $activity = activity()
            ->performedOn($role)
            ->event('detached')
            ->withProperties([
                'relation_name' => 'permissions',
                'related_model_type' => Permission::class,
                'related_model_ids' => [$permission->id],
            ])
            ->log('detached');

        $description = ActivityLogFormatter::getOperationDescription($activity);

        $expected = __('ledger.activity.event.role_permissions_detached', [
            'resource' => ActivityLogFormatter::getSubjectNameForDisplay($activity),
            'related_entity' => 'role-test-permission-2',
        ]);
        $this->assertEquals($expected, $description);
    }

    #[Test]
    public function it_returns_comment_from_activity_with_properties()
    {
        $activity = activity()
            ->withProperties(['comments' => '承認済み'])
            ->log('test');

        $this->assertSame('承認済み', ActivityLogFormatter::formatComment($activity));
    }

    #[Test]
    public function it_returns_empty_string_when_activity_has_no_properties()
    {
        $activity = activity()->log('test');

        $this->assertSame('', ActivityLogFormatter::formatComment($activity));
    }

    #[Test]
    public function it_returns_comment_from_array_payload()
    {
        $payload = [
            'properties' => ['comments' => '差し戻し理由: 内容不備'],
        ];

        $this->assertSame('差し戻し理由: 内容不備', ActivityLogFormatter::formatComment($payload));
    }

    #[Test]
    public function it_returns_empty_string_from_array_payload_without_comments()
    {
        $payload = [
            'properties' => ['other' => 'value'],
        ];

        $this->assertSame('', ActivityLogFormatter::formatComment($payload));
    }

    #[Test]
    public function it_returns_empty_string_from_array_payload_without_properties()
    {
        $payload = [];

        $this->assertSame('', ActivityLogFormatter::formatComment($payload));
    }

    #[Test]
    public function it_describes_a_permission_with_the_japanese_name_when_one_exists()
    {
        $user = User::factory()->create(['name' => 'テストユーザー']);
        $permission = Permission::firstOrCreate(['name' => 'view_folders', 'guard_name' => 'web']);

        $activity = activity()->performedOn($user)->event('attached')
            ->withProperties(['relation_name' => 'permissions', 'related_model_type' => Permission::class, 'related_model_ids' => [$permission->id]])
            ->log('attached');

        $description = ActivityLogFormatter::getOperationDescription($activity);

        $this->assertStringContainsString(__('permission.name.view_folders'), $description);
        $this->assertStringNotContainsString('view_folders', $description);
    }
}
