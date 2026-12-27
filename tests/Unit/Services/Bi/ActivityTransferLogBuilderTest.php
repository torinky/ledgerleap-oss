<?php

namespace Tests\Unit\Services\Bi;

use App\Models\ColumnDefine;
use App\Models\CustomActivity;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Services\Bi\ActivityTransferLogBuilder;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * IMP-06b: ActivityTransferLogBuilder のユニットテスト。
 *
 * 変更前後の値が列名をキーにした 1 つの content_changes フィールドへ入り、
 * 列名を個別のトップレベルフィールドへ展開しないことを検証する
 * （設計書 §4.13、§9.3「flattened 型の 1 フィールドへ入れる」）。
 */
class ActivityTransferLogBuilderTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
    }

    #[Test]
    public function build_decodes_content_changes_by_column_name_under_one_field(): void
    {
        $folder = Folder::factory()->create();

        $columnDefine = [
            new ColumnDefine(0, '取引先', 'text', 1, [], false, false, null, '', [], 1),
            new ColumnDefine(1, '金額', 'number', 2, [], false, false, null, '', [], 2),
        ];

        $define = LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'column_define' => $columnDefine,
        ]);

        $user = User::factory()->create();

        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $define->id,
            'creator_id' => $user->id,
            'content' => ['株式会社サンプル', '1000'],
        ]);

        $activity = CustomActivity::where('subject_type', Ledger::class)
            ->where('subject_id', $ledger->id)
            ->latest()
            ->first();

        $this->assertNotNull($activity, 'Activity should be recorded for ledger creation');

        $payload = app(ActivityTransferLogBuilder::class)->build($activity);

        $this->assertSame($folder->id, $payload['folder_id']);
        $this->assertSame($define->id, $payload['ledger_define_id']);
        $this->assertSame($define->title, $payload['define_title']);

        $this->assertIsArray($payload['content_changes']);
        $this->assertArrayHasKey('new', $payload['content_changes']);
        $this->assertSame('株式会社サンプル', $payload['content_changes']['new']['取引先']);
        $this->assertSame('1000', $payload['content_changes']['new']['金額']);

        // 列名がトップレベルのキーとして展開されていないこと（flattened 化の意図）
        $this->assertArrayNotHasKey('取引先', $payload);
        $this->assertArrayNotHasKey('金額', $payload);
    }

    #[Test]
    public function build_maps_columns_by_id_even_when_a_prior_column_was_deleted(): void
    {
        // 列 ID 1 が削除された状態を模す（現存する列は id=0 と id=2）。
        // インデックス→列の対応を「並べ替えて 0,1,2... と振り直す」実装だと、
        // id=2 の列（3 番目に定義された列）が誤って 2 番目の列として扱われる。
        $folder = Folder::factory()->create();

        $columnDefine = [
            new ColumnDefine(0, '取引先', 'text', 1, [], false, false, null, '', [], 1),
            new ColumnDefine(2, '金額', 'number', 2, [], false, false, null, '', [], 2),
        ];

        $define = LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'column_define' => $columnDefine,
        ]);

        $user = User::factory()->create();

        // normalizeByColumnDefine() が欠番（index=1）を空文字列で埋めた後の形を再現する。
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $define->id,
            'creator_id' => $user->id,
            'content' => ['株式会社サンプル', '', '1000'],
        ]);

        $activity = CustomActivity::where('subject_type', Ledger::class)
            ->where('subject_id', $ledger->id)
            ->latest()
            ->first();

        $this->assertNotNull($activity, 'Activity should be recorded for ledger creation');

        $payload = app(ActivityTransferLogBuilder::class)->build($activity);

        $this->assertSame('株式会社サンプル', $payload['content_changes']['new']['取引先']);
        $this->assertSame('1000', $payload['content_changes']['new']['金額'], 'id=2 の列の実データが欠番の空値に化けてはならない');
        $this->assertArrayNotHasKey('column_2', $payload['content_changes']['new'], '実在する列名（金額）へ正しくマッピングされること');
    }

    #[Test]
    public function build_returns_null_content_changes_for_non_ledger_subject(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create(['name' => 'Old Name']);

        $activity = CustomActivity::create([
            'log_name' => 'default',
            'description' => 'test',
            'subject_type' => User::class,
            'subject_id' => $other->id,
            'causer_id' => $user->id,
            'causer_type' => User::class,
            'properties' => [],
        ]);

        $payload = app(ActivityTransferLogBuilder::class)->build($activity);

        $this->assertNull($payload['content_changes']);
        $this->assertNull($payload['folder_id']);
        $this->assertSame(User::class, $payload['subject_type']);
    }
}
