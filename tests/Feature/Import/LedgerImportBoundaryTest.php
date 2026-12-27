<?php

namespace Tests\Feature\Import;

use App\Enums\LedgerImportMode;
use App\Enums\LedgerImportStatus;
use App\Imports\LedgerImport;
use App\Imports\LedgerImportPreflight;
use App\Imports\LedgerImportTargets;
use App\Jobs\Ledger\FinalizeLedgerImportJob;
use App\Models\ColumnDefine;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerImportRun;
use App\Models\User;
use App\Services\Ledger\LedgerArchiveService;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\DatabaseMigrationsOnce;

/**
 * CSV インポートが、今のテナントの対象定義の外にあるレコードへ書かないことを確かめる（#499）。
 *
 * #498 スプリント 2 で LedgerImport は ShouldQueue + ToCollection（App\Services\Ledger\LedgerImportWriter
 * へ委譲）に変わった。QUEUE_CONNECTION=sync のため Excel::import() のチャンクのジョブはインプロセスで
 * 実行される。締めのジョブ（FinalizeLedgerImportJob）は本番では chain() で自動に続くが、
 * ここでは Excel::import() を直接呼ぶため、テストの import() ヘルパーで明示的に呼ぶ。
 */
#[CoversClass(LedgerImport::class)]
#[CoversClass(LedgerImportPreflight::class)]
#[Group('database-migrations')]
class LedgerImportBoundaryTest extends TestCase
{
    use DatabaseMigrationsOnce;

    protected bool $tenancy = true;

    /**
     * #498: LedgerImport は ShouldQueue + WithChunkReading のため、Excel::import() のチャンクの
     * ジョブはキュー経由で collection() を呼ぶ。既定の Queue::fake() だとそのジョブが実行されず
     * 1 行も書かれないため、このクラスでは実キュー（QUEUE_CONNECTION=sync）で走らせる。
     */
    protected bool $fakeQueue = false;

    protected User $user;

    protected LedgerDefine $ledgerDefine;

    protected LedgerDefine $otherDefine;

    protected function setUp(): void
    {
        parent::setUp();

        // Queue::fake() は #498 で LedgerImport が ShouldQueue + WithChunkReading になったため使えない。
        // fake queue は Excel のチャンク読み込みジョブ自体も飲み込み、Excel::import() が何も書かなくなる。
        // RAG は .env.testing で無効なため、外部サービスへは実際には飛ばない。
        $this->setUpDatabaseMigrationsOnce();
        $this->tenant = static::$sharedTenantForMigrationsOnce;

        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $columns = [new ColumnDefine(0, '氏名', 'text', 1, [], false, false, 1, '', [], 1, null)];
        $this->ledgerDefine = LedgerDefine::factory()->create(['tenant_id' => $this->tenant->id, 'column_define' => $columns]);
        $this->otherDefine = LedgerDefine::factory()->create(['tenant_id' => $this->tenant->id, 'column_define' => $columns]);
    }

    protected function getTablesToTruncateForMigrationsOnce(): array
    {
        return [
            'ledgers',
            'ledger_diffs',
            'ledger_deletions',
            'ledger_chunks',
            'attached_files',
            'activity_log',
            'taggables',
            'tags',
            'ledger_imports',
            'ledger_import_attachments',
        ];
    }

    protected function tearDown(): void
    {
        $this->tearDownDatabaseMigrationsOnce();
        parent::tearDown();
    }

    /**
     * @param  list<array{0: int|string, 1: string}>  $rows  [id, 氏名]
     */
    private function import(array $rows, int $mode = LedgerImport::MODE_UPDATE, ?LedgerDefine $define = null): LedgerImportRun
    {
        $define ??= $this->ledgerDefine;
        $lines = ['"[[[id]]]","氏名"'];
        foreach ($rows as [$id, $name]) {
            $lines[] = "\"{$id}\",\"{$name}\"";
        }
        $path = tempnam(sys_get_temp_dir(), 'import').'.csv';
        file_put_contents($path, implode("\n", $lines)."\n");

        $run = LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $define->id,
            'user_id' => $this->user->id,
            'mode' => LedgerImportMode::fromLegacyMode($mode),
            'original_filename' => 'import.csv',
            'stored_path' => $path,
            'status' => LedgerImportStatus::RUNNING,
        ]);

        $import = new LedgerImport($define, $mode, $run->id, $this->user->id);
        Excel::import($import, $path, null, \Maatwebsite\Excel\Excel::CSV);
        unlink($path);

        app()->call([new FinalizeLedgerImportJob($run->id), 'handle']);

        return $run->fresh();
    }

    private function content(int $id): ?string
    {
        return DB::table('ledgers')->where('id', $id)->value('content');
    }

    #[Test]
    public function 別テナントのレコードidは上書きしない(): void
    {
        $foreignId = DB::table('ledgers')->insertGetId([
            'tenant_id' => 'other-tenant',
            'ledger_define_id' => 99999,
            'creator_id' => 1,
            'modifier_id' => 1,
            'status' => 'none',
            'version' => 1,
            'content' => '["FOREIGN"]',
            'content_attached' => '[""]',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $run = $this->import([[$foreignId, 'CROSS']]);

        $row = DB::table('ledgers')->where('id', $foreignId)->first();
        $this->assertSame('["FOREIGN"]', $row->content);
        $this->assertSame(99999, (int) $row->ledger_define_id);
        $this->assertSame(1, $run->result['rejected'] ?? 0);
    }

    #[Test]
    public function 同じテナントの別定義のレコードidは上書きしない(): void
    {
        $victim = Ledger::factory()->create(['ledger_define_id' => $this->otherDefine->id, 'content' => [0 => 'VICTIM']]);

        $run = $this->import([[$victim->id, 'OVERWRITTEN']]);

        $this->assertStringContainsString('VICTIM', $this->content($victim->id));
        $this->assertSame($this->otherDefine->id, (int) DB::table('ledgers')->where('id', $victim->id)->value('ledger_define_id'));
        $this->assertSame(1, $run->result['rejected'] ?? 0);
    }

    #[Test]
    public function 既存行の読み出しは別定義と別テナントのidを渡されても返さない(): void
    {
        $own = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id, 'content' => [0 => '対象']]);
        $otherDefine = Ledger::factory()->create(['ledger_define_id' => $this->otherDefine->id, 'content' => [0 => '別定義']]);
        $otherTenant = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id, 'content' => [0 => '別テナント']]);
        DB::table('ledgers')->where('id', $otherTenant->id)->update(['tenant_id' => 'other-tenant']);

        // 主キーで引くので、境界は条件だけが守る（#633）。allows() を通さずに、直に渡す。
        $records = LedgerImportTargets::load($this->ledgerDefine)->loadExistingRecords(
            (string) $this->tenant->id, $this->ledgerDefine->id, [$own->id, $otherDefine->id, $otherTenant->id]
        );

        $this->assertSame([$own->id], array_keys($records));
        $this->assertSame('対象', $records[$own->id]->content[0]);
    }

    #[Test]
    public function 存在しないidは取り込まない(): void
    {
        $run = $this->import([[900000, 'GHOST']]);

        $this->assertNull($this->content(900000));
        $this->assertSame(1, $run->result['rejected'] ?? 0);
    }

    #[Test]
    public function 数字以外を含むidは取り込まない(): void
    {
        $mine = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id, 'content' => [0 => 'BEFORE']]);

        $run = $this->import([["{$mine->id}abc", 'AFTER']]);

        $this->assertStringContainsString('BEFORE', $this->content($mine->id));
        $this->assertSame(1, $run->result['rejected'] ?? 0);
    }

    #[Test]
    public function csvの過去の更新日時は取り込んだ値になる(): void
    {
        $mine = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);
        $path = tempnam(sys_get_temp_dir(), 'import').'.csv';
        file_put_contents($path, "\"[[[id]]]\",\"[[[updated_at]]]\",\"氏名\"\n\"{$mine->id}\",\"2020-01-01 00:00:00\",\"AFTER\"\n");

        $run = LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'user_id' => $this->user->id,
            'mode' => LedgerImportMode::OVERWRITE,
            'original_filename' => 'import.csv',
            'stored_path' => $path,
            'status' => LedgerImportStatus::RUNNING,
        ]);
        Excel::import(new LedgerImport($this->ledgerDefine, LedgerImport::MODE_UPDATE, $run->id, $this->user->id), $path, null, \Maatwebsite\Excel\Excel::CSV);
        unlink($path);

        // #498 §2.2: CSV の updated_at が読めて未来でなければ、その値を入れる。
        $this->assertSame('2020-01-01 00:00:00', DB::table('ledgers')->where('id', $mine->id)->value('updated_at'));
    }

    #[Test]
    public function 新規行には今のテナントが入る(): void
    {
        $this->import([['', 'NEW']]);

        $row = DB::table('ledgers')->where('ledger_define_id', $this->ledgerDefine->id)->first();
        $this->assertNotNull($row);
        $this->assertSame((string) $this->tenant->id, $row->tenant_id);
    }

    #[Test]
    public function 同じ定義のレコードidは上書きする(): void
    {
        $mine = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id, 'content' => [0 => 'BEFORE']]);

        $run = $this->import([[$mine->id, 'AFTER']]);

        $this->assertStringContainsString('AFTER', $this->content($mine->id));
        $this->assertSame((string) $this->tenant->id, DB::table('ledgers')->where('id', $mine->id)->value('tenant_id'));
        $this->assertSame(0, $run->result['rejected'] ?? 0);
    }

    #[Test]
    public function 同じ定義で削除済みのidは同じidで入れ直す(): void
    {
        $deleted = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id, 'content' => [0 => 'OLD']]);
        app(LedgerArchiveService::class)->archiveAndDelete($deleted, 'manual');

        $run = $this->import([[$deleted->id, 'REVIVED']]);

        $this->assertStringContainsString('REVIVED', $this->content($deleted->id));
        $this->assertSame(0, $run->result['rejected'] ?? 0);
        $this->assertSame(1, $run->result['revived'] ?? 0);
    }

    #[Test]
    public function 別定義で削除済みのidは入れ直さない(): void
    {
        $deleted = Ledger::factory()->create(['ledger_define_id' => $this->otherDefine->id, 'content' => [0 => 'OLD']]);
        app(LedgerArchiveService::class)->archiveAndDelete($deleted, 'manual');

        $run = $this->import([[$deleted->id, 'HIJACK']]);

        $this->assertNull($this->content($deleted->id));
        $this->assertSame(1, $run->result['rejected'] ?? 0);
    }

    /**
     * 作成者・更新者の列を持つ CSV を書く。
     *
     * @param  list<array{0: int|string, 1: int|string, 2: int|string}>  $rows  [id, creator_id, modifier_id]
     */
    private function ownerCsv(array $rows): string
    {
        $lines = ['"[[[id]]]","[[[creator_id]]]","[[[modifier_id]]]","氏名"'];
        foreach ($rows as [$id, $creator, $modifier]) {
            $lines[] = "\"{$id}\",\"{$creator}\",\"{$modifier}\",\"X\"";
        }
        $path = tempnam(sys_get_temp_dir(), 'owner').'.csv';
        file_put_contents($path, implode("\n", $lines)."\n");

        return $path;
    }

    private function runOwnerCsv(string $path, int $mode = LedgerImport::MODE_UPDATE): LedgerImportRun
    {
        $run = LedgerImportRun::create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'user_id' => $this->user->id,
            'mode' => LedgerImportMode::fromLegacyMode($mode),
            'original_filename' => 'owner.csv',
            'stored_path' => $path,
            'status' => LedgerImportStatus::RUNNING,
        ]);
        Excel::import(new LedgerImport($this->ledgerDefine, $mode, $run->id, $this->user->id), $path, null, \Maatwebsite\Excel\Excel::CSV);
        unlink($path);
        app()->call([new FinalizeLedgerImportJob($run->id), 'handle']);

        return $run->fresh();
    }

    #[Test]
    public function 作成者の書き換えを注意の活動記録に残す(): void
    {
        $other = User::factory()->create();
        $mine = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);
        $path = $this->ownerCsv([[$mine->id, $other->id, $this->user->id]]);

        $this->runOwnerCsv($path);

        $this->assertSame($other->id, (int) DB::table('ledgers')->where('id', $mine->id)->value('creator_id'));
        $activity = DB::table('activity_log')->where('event', 'import_owner_changed')->latest('id')->first();
        $this->assertNotNull($activity);
        $this->assertSame($this->user->id, (int) $activity->causer_id);
        $properties = json_decode($activity->properties, true);
        $this->assertSame('warning', $properties['severity']);
        $this->assertSame(1, $properties['count']);
    }

    #[Test]
    public function 作成者が変わらなければ注意の記録は残さない(): void
    {
        $mine = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);
        $path = $this->ownerCsv([[$mine->id, $this->user->id, '']]);

        $this->runOwnerCsv($path);

        $this->assertSame(0, DB::table('activity_log')->where('event', 'import_owner_changed')->count());
    }

    #[Test]
    public function 作成者欄が空欄なら既存の作成者を保つ(): void
    {
        $author = User::factory()->create();
        $mine = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $author->id,
            'modifier_id' => $author->id,
        ]);

        $this->import([[$mine->id, 'AFTER']]);

        $row = DB::table('ledgers')->where('id', $mine->id)->first();
        $this->assertSame($author->id, (int) $row->creator_id);
        $this->assertSame($this->user->id, (int) $row->modifier_id);
        $this->assertSame(0, DB::table('activity_log')->where('event', 'import_owner_changed')->count());
    }

    #[Test]
    public function 新規行はcsvの作成者を使い書き換えとして数えない(): void
    {
        $author = User::factory()->create();
        $path = $this->ownerCsv([['', $author->id, $author->id]]);

        $this->runOwnerCsv($path, LedgerImport::MODE_UPDATE);

        $row = DB::table('ledgers')->where('ledger_define_id', $this->ledgerDefine->id)->first();
        $this->assertSame($author->id, (int) $row->creator_id);
        $this->assertSame(0, DB::table('activity_log')->where('event', 'import_owner_changed')->count());
    }

    #[Test]
    public function 取り込み前の確認は書き換えを数えるだけで何も書かない(): void
    {
        $other = User::factory()->create();
        $mine = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);
        $foreign = Ledger::factory()->create(['ledger_define_id' => $this->otherDefine->id, 'creator_id' => $this->user->id]);
        $path = $this->ownerCsv([
            [$mine->id, $other->id, $other->id],
            [$foreign->id, $other->id, $other->id],
            ['', $other->id, $other->id],
        ]);

        $scan = new LedgerImportPreflight($this->ledgerDefine, LedgerImport::MODE_UPDATE);
        Excel::import($scan, $path, null, \Maatwebsite\Excel\Excel::CSV);
        unlink($path);

        $counts = $scan->counts();
        $this->assertSame(1, $counts['updated']);
        $this->assertSame(1, $counts['created']);
        $this->assertSame(0, $counts['revived']);
        $this->assertSame(1, $counts['rejected']);
        $this->assertSame(2, $counts['owner_changed']);
        $this->assertSame(0, $counts['archived']);
        $this->assertSame($this->user->id, (int) DB::table('ledgers')->where('id', $mine->id)->value('creator_id'));
    }

    #[Test]
    public function 取り込み前の確認は削除済みの入れ直しを更新と分けて数える(): void
    {
        $deleted = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);
        app(LedgerArchiveService::class)->archiveAndDelete($deleted, 'manual');
        $path = $this->ownerCsv([[$deleted->id, '', '']]);

        $scan = new LedgerImportPreflight($this->ledgerDefine, LedgerImport::MODE_UPDATE);
        Excel::import($scan, $path, null, \Maatwebsite\Excel\Excel::CSV);
        unlink($path);

        $this->assertSame(1, $scan->counts()['revived']);
        $this->assertSame(0, $scan->counts()['updated']);
    }

    #[Test]
    public function 取り込みを実行者つきで活動記録に残す(): void
    {
        $mine = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);

        $this->import([[$mine->id, 'AFTER'], ['', 'NEW'], [900000, 'GHOST']]);

        $activity = DB::table('activity_log')->where('event', 'imported')->latest('id')->first();
        $this->assertNotNull($activity);
        $this->assertSame($this->ledgerDefine->id, (int) $activity->subject_id);
        $properties = json_decode($activity->properties, true);
        $this->assertSame(1, $properties['updated']);
        $this->assertSame(1, $properties['created']);
        $this->assertSame(1, $properties['rejected']);
    }

    #[Test]
    public function 入れ替えモードはcsvにあるidを残しcsvに無いidだけをアーカイブする(): void
    {
        $kept = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id, 'content' => [0 => 'KEPT']]);
        $dropped = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id, 'content' => [0 => 'DROPPED']]);

        $run = $this->import([[$kept->id, 'KEPT-UPDATED']], LedgerImport::MODE_DESTOROY);

        $this->assertStringContainsString('KEPT-UPDATED', $this->content($kept->id));
        $this->assertDatabaseMissing('ledgers', ['id' => $dropped->id]);
        $this->assertDatabaseHas('ledger_deletions', ['ledger_id' => $dropped->id, 'deleted_reason' => 'import_replace']);
        $this->assertSame(1, $run->result['archived'] ?? null);
    }
}
