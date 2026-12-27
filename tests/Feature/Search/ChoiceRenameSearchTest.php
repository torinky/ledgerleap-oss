<?php

namespace Tests\Feature\Search;

use App\Jobs\Ledger\RegenerateLedgerSortValuesJob;
use App\Jobs\LedgerDefine\RenameChoiceValuesJob;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Services\Search\MroongaQuery;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\DatabaseMigrationsOnce;

/**
 * 選択肢の語での全文検索が、定義の変更の前後で同じ記録を返す（#566 P3b の受け入れ条件）。
 *
 * 記録は表示名を持つ。表示名を直すと定義の保存（LedgerDefineObserver）が RenameChoiceValuesJob を積み、
 * ジョブが記録の値を書き換える。その結果、新しい語で同じ記録が見つかり、古い語では見つからなくなる。
 * 検索は台帳リストのキーワード検索と同じ MroongaQuery::whereAnyTerm を使う。
 */
#[Group('database-migrations')]
class ChoiceRenameSearchTest extends TestCase
{
    use DatabaseMigrationsOnce;

    protected bool $tenancy = true;

    private LedgerDefine $define;

    /** @var array<string, int> */
    private array $ids = [];

    protected function getTablesToTruncateForMigrationsOnce(): array
    {
        return ['ledgers', 'ledger_diffs', 'activity_log', 'ledger_defines'];
    }

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->setUpDatabaseMigrationsOnce();
        $this->tenant = static::$sharedTenantForMigrationsOnce;

        $this->define = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'column_define' => $this->columns('日常', '週次', ''),
        ]);

        foreach (['a' => ['記録A', '日常'], 'b' => ['記録B', '日常'], 'c' => ['記録C', '週次']] as $key => [$title, $choice]) {
            $this->ids[$key] = Ledger::factory()->create([
                'tenant_id' => $this->tenant->id,
                'ledger_define_id' => $this->define->id,
                'content' => [0 => $title, 1 => $choice],
            ])->id;
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownDatabaseMigrationsOnce();
        parent::tearDown();
    }

    private function columns(string $label1, string $label2, string $description): array
    {
        return [
            ['id' => 0, 'name' => '件名', 'type' => 'text', 'order' => 1],
            ['id' => 1, 'name' => '区分', 'type' => 'select', 'order' => 2, 'options' => [], 'choices' => [
                ['id' => 'c1', 'label' => $label1, 'description' => $description, 'retired' => false],
                ['id' => 'c2', 'label' => $label2, 'description' => '', 'retired' => false],
            ]],
        ];
    }

    /** @return array<int> */
    private function search(string $term): array
    {
        $query = Ledger::query()->where('ledger_define_id', $this->define->id);
        MroongaQuery::whereAnyTerm($query, [$term], Ledger::FULLTEXT_INDEX_COLUMNS);

        return $query->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
    }

    private function saveColumns(array $columns): void
    {
        $define = $this->define->fresh();
        $define->column_define = $columns;
        $define->save();
        $this->define = $define->fresh();
    }

    private function runQueuedRenames(): void
    {
        $jobs = Queue::pushed(RenameChoiceValuesJob::class);
        foreach ($jobs as $job) {
            app()->call([$job, 'handle']);
        }
        Queue::fake([RegenerateLedgerSortValuesJob::class]);
    }

    #[Test]
    public function renaming_a_choice_label_moves_the_same_records_to_the_new_word(): void
    {
        $before = [$this->ids['a'], $this->ids['b']];
        sort($before);
        $this->assertSame($before, $this->search('日常'), '前提: 古い語で 2 件');

        $this->saveColumns($this->columns('毎日', '週次', ''));
        Queue::assertPushed(RenameChoiceValuesJob::class);
        $this->runQueuedRenames();

        $this->assertSame($before, $this->search('毎日'), '新しい語で同じ記録が返る');
        $this->assertSame([], $this->search('日常'), '古い語では見つからない');
        $this->assertSame([$this->ids['c']], $this->search('週次'), '触っていない選択肢の検索は変わらない');
    }

    #[Test]
    public function an_edit_that_does_not_rename_a_choice_leaves_the_search_unchanged(): void
    {
        $before = $this->search('日常');

        // 説明を足す。表示名は同じ
        $this->saveColumns($this->columns('日常', '週次', '毎日の点検'));
        Queue::assertNotPushed(RenameChoiceValuesJob::class);

        // 別の選択肢を廃止にする
        $columns = $this->columns('日常', '週次', '毎日の点検');
        $columns[1]['choices'][1]['retired'] = true;
        $this->saveColumns($columns);
        Queue::assertNotPushed(RenameChoiceValuesJob::class);

        $this->assertSame($before, $this->search('日常'));
        $this->assertSame([$this->ids['c']], $this->search('週次'), '廃止しても記録の値は保たれる');
    }
}
