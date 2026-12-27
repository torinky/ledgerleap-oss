<?php

namespace Tests\Feature\Jobs;

use App\Jobs\Ledger\RegenerateLedgerSortValuesJob;
use App\Jobs\LedgerDefine\RenameChoiceValuesJob;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 選択肢の表示名の変更を、記録と版へ写す（#566 段階 3）。
 */
class RenameChoiceValuesJobTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private LedgerDefine $define;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->define = LedgerDefine::factory()->create([
            'column_define' => [
                ['id' => 0, 'name' => '件名', 'type' => 'text', 'order' => 1],
                ['id' => 1, 'name' => '区分', 'type' => 'select', 'order' => 2, 'options' => ['日常', '週次']],
                ['id' => 2, 'name' => '点検項目', 'type' => 'chk', 'order' => 3, 'options' => ['外観', '動作']],
            ],
        ]);
    }

    private function ledger(array $content): Ledger
    {
        return Ledger::factory()->create(['ledger_define_id' => $this->define->id, 'content' => $content]);
    }

    private function runJob(int $columnId, string $type, array $renames): void
    {
        Queue::fake([RegenerateLedgerSortValuesJob::class]);
        app()->call([new RenameChoiceValuesJob($this->define->id, $columnId, $type, $renames), 'handle']);
    }

    #[Test]
    public function records_and_versions_get_the_new_label_without_touching_their_timestamps(): void
    {
        $changed = $this->ledger(['A', '日常', ['外観']]);
        $other = $this->ledger(['B', '週次', ['動作']]);
        $diff = LedgerDiff::factory()->create(['ledger_id' => $changed->id, 'content' => ['A', '日常', ['外観']]]);
        DB::table('ledgers')->where('id', $changed->id)->update(['updated_at' => '2026-01-01 00:00:00']);
        $version = (int) DB::table('ledgers')->where('id', $changed->id)->value('version');

        $this->runJob(1, 'select', ['日常' => '毎日']);

        $this->assertSame('毎日', $changed->fresh()->content[1]);
        $this->assertSame('週次', $other->fresh()->content[1], '別の値は動かさない');
        $this->assertSame('毎日', $diff->fresh()->content[1]);
        $this->assertSame('2026-01-01 00:00:00', (string) DB::table('ledgers')->where('id', $changed->id)->value('updated_at'), '更新日時は動かさない');
        $this->assertSame($version, (int) DB::table('ledgers')->where('id', $changed->id)->value('version'), '版は上げない');
        Queue::assertPushed(RegenerateLedgerSortValuesJob::class);
    }

    #[Test]
    public function a_checkbox_column_is_rewritten_inside_its_list(): void
    {
        $ledger = $this->ledger(['A', '日常', ['外観', '動作']]);

        $this->runJob(2, 'chk', ['外観' => '見た目']);

        $this->assertSame(['見た目', '動作'], $ledger->fresh()->content[2]);
        $this->assertSame('日常', $ledger->fresh()->content[1]);
    }

    #[Test]
    public function the_change_is_recorded_in_the_activity_log_with_counts(): void
    {
        $this->ledger(['A', '日常', []]);
        $this->ledger(['B', '日常', []]);

        $this->runJob(1, 'select', ['日常' => '毎日']);

        $log = Activity::where('event', 'choice_renamed')->where('subject_id', $this->define->id)->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame(2, $log->properties['ledgers']);
        $this->assertSame(['日常' => '毎日'], $log->properties['renames']);
    }

    #[Test]
    public function saving_the_define_with_a_renamed_choice_queues_the_job_and_other_edits_do_not(): void
    {
        Queue::fake([RenameChoiceValuesJob::class, RegenerateLedgerSortValuesJob::class]);
        $define = LedgerDefine::factory()->create([
            'column_define' => [['id' => 0, 'name' => '区分', 'type' => 'select', 'order' => 1, 'options' => [], 'choices' => [
                ['id' => 'c1', 'label' => '日常', 'description' => '', 'retired' => false],
                ['id' => 'c2', 'label' => '週次', 'description' => '', 'retired' => false],
            ]]],
        ]);

        // 説明だけを直す: 積まない
        $define->column_define = [['id' => 0, 'name' => '区分', 'type' => 'select', 'order' => 1, 'choices' => [
            ['id' => 'c1', 'label' => '日常', 'description' => '説明', 'retired' => false],
            ['id' => 'c2', 'label' => '週次', 'description' => '', 'retired' => false],
        ]]];
        $define->save();
        Queue::assertNotPushed(RenameChoiceValuesJob::class);

        // 表示名を直す: 積む
        $define = $define->fresh();
        $define->column_define = [['id' => 0, 'name' => '区分', 'type' => 'select', 'order' => 1, 'choices' => [
            ['id' => 'c1', 'label' => '毎日', 'description' => '説明', 'retired' => false],
            ['id' => 'c2', 'label' => '週次', 'description' => '', 'retired' => false],
        ]]];
        $define->save();

        Queue::assertPushed(RenameChoiceValuesJob::class, fn ($job) => $job->ledgerDefineId === $define->id
            && $job->columnId === 0 && $job->columnType === 'select' && $job->renames === ['日常' => '毎日']);
    }
}
