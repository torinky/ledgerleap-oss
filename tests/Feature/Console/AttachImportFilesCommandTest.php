<?php

namespace Tests\Feature\Console;

use App\Console\Commands\Ledger\AttachImportFilesCommand;
use App\Enums\AttachedFileStatus;
use App\Enums\LedgerDiffChangeSource;
use App\Enums\LedgerImportAttachmentStatus;
use App\Enums\LedgerImportMode;
use App\Enums\LedgerImportStatus;
use App\Enums\WorkflowStatus;
use App\Helpers\AttachedFilePathHelper;
use App\Jobs\Ledger\ProcessAttachedFile;
use App\Models\AttachedFile;
use App\Models\ColumnDefine;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\LedgerImportAttachment;
use App\Models\LedgerImportRun;
use App\Models\User;
use App\Notifications\GenericNotification;
use App\Services\Ledger\AttachmentStoreService;
use App\Services\Ledger\ExportCacheService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * `ledger-import:attach-files` コマンドの契約を確かめる（#498 §3 スプリント 4c、§4 テスト計画）。
 *
 * 添付待ち（ledger_import_attachments の pending / missing / duplicate）を、管理者がサーバに置いた
 * フォルダのファイル名で突き合わせて添付にする。状態、更新日時、作成者、更新者は変えず、
 * 版を 1 回の実行につき 1 レコード 1 つだけ作る（メモ §12.6）。
 */
#[CoversClass(AttachImportFilesCommand::class)]
class AttachImportFilesCommandTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected User $importer;

    protected LedgerDefine $ledgerDefine;

    protected LedgerImportRun $run;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->app[Kernel::class]->bootstrap();
        $this->tenant = $this->getTenant();

        Storage::fake('public');
        Storage::fake('local');
        Bus::fake();

        $this->importer = User::factory()->create();

        $this->ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'workflow_enabled' => false,
            'column_define' => [
                new ColumnDefine(0, '氏名', 'text', 1, [], false, false, 1, '', [], 1, null),
                new ColumnDefine(1, '添付', 'files', 1, [], false, false, 1, '', [], 1, null),
            ],
        ]);

        $this->run = $this->makeRun();
    }

    private function makeRun(array $overrides = []): LedgerImportRun
    {
        return LedgerImportRun::create(array_merge([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'user_id' => $this->importer->id,
            'mode' => LedgerImportMode::OVERWRITE,
            'original_filename' => 'attach.csv',
            'stored_path' => 'imports/csv/dummy.csv',
            'status' => LedgerImportStatus::COMPLETED,
            'finished_at' => now(),
        ], $overrides));
    }

    private function folder(?LedgerImportRun $run = null): string
    {
        return 'imports/attach/'.$this->tenant->id.'/'.($run ?? $this->run)->id;
    }

    private function putFile(string $name, string $bytes = 'file-bytes', ?LedgerImportRun $run = null): void
    {
        Storage::disk('local')->put($this->folder($run).'/'.$name, $bytes);
    }

    private function makeLedger(array $overrides = []): Ledger
    {
        return Ledger::factory()->create(array_merge([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'ROW', 1 => []],
            'status' => WorkflowStatus::NONE,
            'version' => 1,
            'updated_at' => '2026-01-02 03:04:05',
        ], $overrides));
    }

    private function makePending(Ledger $ledger, string $filename, array $overrides = []): LedgerImportAttachment
    {
        return LedgerImportAttachment::create(array_merge([
            'tenant_id' => $this->tenant->id,
            'ledger_import_id' => $this->run->id,
            'ledger_id' => $ledger->id,
            'column_id' => 1,
            'filename' => $filename,
            'status' => LedgerImportAttachmentStatus::PENDING,
            'attached_file_id' => 0,
            'source_attached_file_id' => 0,
            'hashedbasename' => '',
        ], $overrides));
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function runCommand(array $options = [], ?LedgerImportRun $run = null, ?string $tenantId = null): array
    {
        $exit = Artisan::call('ledger-import:attach-files', array_merge([
            'tenant' => $tenantId ?? (string) $this->tenant->id,
            'import' => (string) ($run ?? $this->run)->id,
            '--by' => 'test-operator',
        ], $options));

        return [$exit, Artisan::output()];
    }

    /**
     * 同じ台帳定義に、保管領域に実体を持つ AttachedFile を作る（付け直しの複製元）。
     */
    private function makeSourceAttachedFile(): AttachedFile
    {
        $sourceLedger = $this->makeLedger();

        $source = AttachedFile::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'ledger_id' => $sourceLedger->id,
            'column_id' => 1,
            'filename' => '元の資料.pdf',
            'size' => strlen('original-bytes'),
            'processing_finalized_at' => now(),
            'finalized_source' => 'tika',
            'status' => AttachedFileStatus::FINALIZED_BY_TIKA->value,
        ]);

        $path = AttachedFilePathHelper::getAttachmentPath($this->ledgerDefine->id, $source->hashedbasename);
        Storage::disk('public')->put($path, 'original-bytes');
        $source->update(['path' => $path]);

        return $source->fresh();
    }

    #[Test]
    public function フォルダのファイル名で突き合わせて添付を作りcontentを書き換える(): void
    {
        $ledger = $this->makeLedger();
        $pending = $this->makePending($ledger, '報告書.pdf');
        $this->putFile('報告書.pdf', 'report-bytes');

        [$exit, $output] = $this->runCommand();

        $this->assertSame(0, $exit, $output);

        $pending->refresh();
        $this->assertSame(LedgerImportAttachmentStatus::ATTACHED, $pending->status);
        $this->assertGreaterThan(0, $pending->attached_file_id);

        $attached = AttachedFile::findOrFail($pending->attached_file_id);
        $this->assertSame($ledger->id, (int) $attached->ledger_id);
        $this->assertSame($this->ledgerDefine->id, (int) $attached->ledger_define_id);
        $this->assertSame(1, (int) $attached->column_id);
        $this->assertSame('報告書.pdf', $attached->filename);
        // 添付の作成者は取り込みの実行者（--by は利用者 ID ではない）
        $this->assertSame($this->importer->id, (int) $attached->creator_id);
        Storage::disk('public')->assertExists($attached->path);
        $this->assertSame('report-bytes', Storage::disk('public')->get($attached->path));

        $ledger->refresh();
        // content には添付を作った後の正規のハッシュ名だけが入る。添付待ちのファイル名そのものは入らない。
        $this->assertSame([$attached->hashedbasename => '報告書.pdf'], $ledger->content[1]);
        $this->assertArrayHasKey($attached->hashedbasename, $ledger->content_attached[1]);

        Bus::assertBatched(fn ($batch) => $batch->jobs->contains(
            fn ($job) => $job instanceof ProcessAttachedFile && $job->attachedFile->id === $attached->id
        ));
    }

    #[Test]
    public function 同じファイル名を複数の行が指すときは行ごとに複製して添付する(): void
    {
        $ledgerA = $this->makeLedger();
        $ledgerB = $this->makeLedger();
        $this->makePending($ledgerA, 'shared.pdf');
        $this->makePending($ledgerB, 'shared.pdf');
        $this->putFile('shared.pdf', 'shared-bytes');

        [$exit, $output] = $this->runCommand();
        $this->assertSame(0, $exit, $output);

        $fileA = AttachedFile::where('ledger_id', $ledgerA->id)->firstOrFail();
        $fileB = AttachedFile::where('ledger_id', $ledgerB->id)->firstOrFail();
        $this->assertNotSame($fileA->hashedbasename, $fileB->hashedbasename);
        $this->assertNotSame($fileA->path, $fileB->path);
        $this->assertSame('shared-bytes', Storage::disk('public')->get($fileA->path));
        $this->assertSame('shared-bytes', Storage::disk('public')->get($fileB->path));
    }

    #[Test]
    public function 付け直しの控えは複製元から添付を作り直す(): void
    {
        $source = $this->makeSourceAttachedFile();
        $ledger = $this->makeLedger(['content' => [0 => 'ROW', 1 => ['new-hash.pdf' => '元の資料.pdf']]]);
        $control = $this->makePending($ledger, '元の資料.pdf', [
            'source_attached_file_id' => $source->id,
            'hashedbasename' => 'new-hash.pdf',
        ]);

        [$exit, $output] = $this->runCommand();
        $this->assertSame(0, $exit, $output);

        $control->refresh();
        $this->assertSame(LedgerImportAttachmentStatus::ATTACHED, $control->status);
        $new = AttachedFile::findOrFail($control->attached_file_id);
        $this->assertSame('new-hash.pdf', $new->hashedbasename);
        $this->assertNotSame($source->path, $new->path);
        $this->assertSame('original-bytes', Storage::disk('public')->get($new->path));
        // 付け直しはフォルダを読まない。
        $this->assertSame($this->importer->id, (int) $new->creator_id);
    }

    #[Test]
    public function 複製元が消えていれば付け直しの控えをmissingにする(): void
    {
        $source = $this->makeSourceAttachedFile();
        $ledger = $this->makeLedger(['content' => [0 => 'ROW', 1 => ['new-hash.pdf' => '元の資料.pdf']]]);
        $control = $this->makePending($ledger, '元の資料.pdf', [
            'source_attached_file_id' => $source->id,
            'hashedbasename' => 'new-hash.pdf',
        ]);
        $source->forceDelete();

        [$exit, $output] = $this->runCommand();
        $this->assertSame(0, $exit, $output);

        $this->assertSame(LedgerImportAttachmentStatus::MISSING, $control->fresh()->status);
        $this->assertSame(0, AttachedFile::where('ledger_id', $ledger->id)->count());
        $this->assertSame(0, LedgerDiff::where('ledger_id', $ledger->id)->count());
    }

    #[Test]
    public function 見つからないファイルはmissingにして一覧で返し再実行で拾う(): void
    {
        $ledger = $this->makeLedger();
        $pending = $this->makePending($ledger, 'later.pdf');

        [$exit, $output] = $this->runCommand();
        $this->assertSame(0, $exit, $output);
        $this->assertSame(LedgerImportAttachmentStatus::MISSING, $pending->fresh()->status);
        $this->assertStringContainsString('later.pdf', $output);

        // 管理者がファイルを置いてもう一度走らせる。
        $this->putFile('later.pdf', 'late-bytes');
        [$exit, $output] = $this->runCommand();
        $this->assertSame(0, $exit, $output);

        $pending->refresh();
        $this->assertSame(LedgerImportAttachmentStatus::ATTACHED, $pending->status);
        $this->assertSame('late-bytes', Storage::disk('public')->get(AttachedFile::findOrFail($pending->attached_file_id)->path));
    }

    #[Test]
    public function 正規化で同じ名前になるファイルが2つあればその名前の行をduplicateにする(): void
    {
        // プロジェクト配下（macOS では大文字小文字を区別しないファイルシステム）では名前だけ違う 2 ファイルを
        // 作れないため、このテストだけ大文字小文字を区別するシステムの一時領域を置き場にする。
        $root = sys_get_temp_dir().'/attach-import-files-'.uniqid();
        Storage::set('local', Storage::createLocalDriver(['root' => $root]));

        $ledger = $this->makeLedger();
        $pending = $this->makePending($ledger, 'Report.pdf');
        $this->putFile('report.pdf', 'lower');
        $this->putFile('REPORT.PDF', 'upper');
        $this->assertCount(2, Storage::disk('local')->files($this->folder()), '前提: 名前だけ違う 2 ファイルが並ぶこと');

        [$exit, $output] = $this->runCommand();
        $this->assertSame(0, $exit, $output);

        $this->assertSame(LedgerImportAttachmentStatus::DUPLICATE, $pending->fresh()->status);
        $this->assertSame(0, AttachedFile::where('ledger_id', $ledger->id)->count());
        $this->assertSame([], $ledger->fresh()->content[1]);

        File::deleteDirectory($root);
    }

    #[Test]
    public function 分解形のファイル名でも結合形で書かれた名前に一致する(): void
    {
        $nfc = '報告ガ.pdf';
        $nfd = \Normalizer::normalize($nfc, \Normalizer::FORM_D);
        $this->assertNotSame($nfc, $nfd);

        $ledger = $this->makeLedger();
        $pending = $this->makePending($ledger, $nfc);
        $this->putFile($nfd, 'nfd-bytes');

        [$exit, $output] = $this->runCommand();
        $this->assertSame(0, $exit, $output);

        $pending->refresh();
        $this->assertSame(LedgerImportAttachmentStatus::ATTACHED, $pending->status);
        $this->assertSame('nfd-bytes', Storage::disk('public')->get(AttachedFile::findOrFail($pending->attached_file_id)->path));
    }

    #[Test]
    public function dry_runは何も書かない(): void
    {
        Notification::fake();
        $ledger = $this->makeLedger();
        $found = $this->makePending($ledger, 'found.pdf');
        $absent = $this->makePending($ledger, 'absent.pdf');
        $this->putFile('found.pdf');
        $beforeContent = $ledger->fresh()->content;
        $activityBefore = Activity::count();

        $cache = \Mockery::mock(ExportCacheService::class);
        $cache->shouldNotReceive('clearByLedgerDefineId');
        $this->app->instance(ExportCacheService::class, $cache);

        [$exit, $output] = $this->runCommand(['--dry-run' => true]);
        $this->assertSame(0, $exit, $output);

        $this->assertStringContainsString('found.pdf', $output);
        $this->assertStringContainsString('absent.pdf', $output);
        $this->assertSame(LedgerImportAttachmentStatus::PENDING, $found->fresh()->status);
        $this->assertSame(LedgerImportAttachmentStatus::PENDING, $absent->fresh()->status);
        $this->assertSame(0, AttachedFile::count());
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame($beforeContent, $ledger->fresh()->content);
        $this->assertSame(1, (int) $ledger->fresh()->version);
        $this->assertSame(0, LedgerDiff::where('ledger_id', $ledger->id)->where('change_source', LedgerDiffChangeSource::IMPORT_ATTACH->value)->count());
        $this->assertSame($activityBefore, Activity::count());
        Notification::assertNothingSent();
        Bus::assertNothingBatched();
    }

    #[Test]
    public function 画面で先に同じ名前を添付した行は複製せずattachedにして既存の添付を指す(): void
    {
        $ledger = $this->makeLedger(['content' => [0 => 'ROW', 1 => ['screen-hash.pdf' => '報告ガ.pdf']]]);
        $screen = AttachedFile::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'ledger_id' => $ledger->id,
            'column_id' => 1,
            'filename' => '報告ガ.pdf',
            'hashedbasename' => 'screen-hash.pdf',
        ]);
        // CSV の名前は分解形、大文字小文字も違う。
        $csvName = \Normalizer::normalize('報告ガ.PDF', \Normalizer::FORM_D);
        $pending = $this->makePending($ledger, $csvName);
        $this->putFile($csvName, 'must-not-be-copied');

        [$exit, $output] = $this->runCommand();
        $this->assertSame(0, $exit, $output);

        $pending->refresh();
        $this->assertSame(LedgerImportAttachmentStatus::ATTACHED, $pending->status);
        $this->assertSame($screen->id, (int) $pending->attached_file_id);
        $this->assertSame(1, AttachedFile::where('ledger_id', $ledger->id)->count());
        $this->assertSame(['screen-hash.pdf' => '報告ガ.pdf'], $ledger->fresh()->content[1]);
        // 内容が変わらないので版も作らない。
        $this->assertSame(1, (int) $ledger->fresh()->version);
        Bus::assertNothingBatched();
    }

    #[Test]
    public function cancelledは対象にしない(): void
    {
        $ledger = $this->makeLedger();
        $cancelled = $this->makePending($ledger, 'withdrawn.pdf', ['status' => LedgerImportAttachmentStatus::CANCELLED]);
        $attached = $this->makePending($ledger, 'done.pdf', ['status' => LedgerImportAttachmentStatus::ATTACHED]);
        $this->putFile('withdrawn.pdf');
        $this->putFile('done.pdf');

        [$exit, $output] = $this->runCommand();
        $this->assertSame(0, $exit, $output);

        $this->assertSame(LedgerImportAttachmentStatus::CANCELLED, $cancelled->fresh()->status);
        $this->assertSame(LedgerImportAttachmentStatus::ATTACHED, $attached->fresh()->status);
        $this->assertSame(0, AttachedFile::count());
        $this->assertSame(0, LedgerDiff::where('ledger_id', $ledger->id)->count());
    }

    #[Test]
    public function 版は1回の実行で1レコードにつき1つで状態と更新日時と作成者と更新者を変えない(): void
    {
        $creator = User::factory()->create();
        $modifier = User::factory()->create();
        $ledger = $this->makeLedger([
            'status' => WorkflowStatus::PENDING_APPROVAL,
            'creator_id' => $creator->id,
            'modifier_id' => $modifier->id,
        ]);
        $this->makePending($ledger, 'one.pdf');
        $this->makePending($ledger, 'two.pdf');
        $this->putFile('one.pdf');
        $this->putFile('two.pdf');
        $before = $ledger->fresh();

        [$exit, $output] = $this->runCommand();
        $this->assertSame(0, $exit, $output);

        $after = $ledger->fresh();
        $diffs = LedgerDiff::where('ledger_id', $ledger->id)->where('change_source', LedgerDiffChangeSource::IMPORT_ATTACH->value)->get();
        $this->assertCount(1, $diffs);
        $diff = $diffs->first();
        $this->assertSame($this->run->id, (int) $diff->ledger_import_id);
        $this->assertSame(0, (int) $diff->import_row);
        $this->assertSame($diff->id, (int) $after->latest_diff_id);
        $this->assertSame((int) $before->version + 1, (int) $after->version);
        $this->assertSame((int) $after->version, (int) $diff->version);
        $this->assertCount(2, $after->content[1]);
        $this->assertCount(2, $diff->content[1]);

        $this->assertSame(WorkflowStatus::PENDING_APPROVAL, $after->status);
        $this->assertSame(WorkflowStatus::PENDING_APPROVAL, $diff->status);
        $this->assertSame($before->updated_at->toDateTimeString(), $after->updated_at->toDateTimeString());
        $this->assertSame((int) $creator->id, (int) $after->creator_id);
        $this->assertSame((int) $modifier->id, (int) $after->modifier_id);
    }

    #[Test]
    public function 別のテナントの引数や存在しない取り込みは見つからない扱いにする(): void
    {
        $ledger = $this->makeLedger();
        $pending = $this->makePending($ledger, 'a.pdf');
        $this->putFile('a.pdf');

        [$exit, $output] = $this->runCommand(run: $this->run, tenantId: 'no-such-tenant');
        $this->assertSame(1, $exit);
        $this->assertSame(LedgerImportAttachmentStatus::PENDING, $pending->fresh()->status);

        $exit = Artisan::call('ledger-import:attach-files', ['tenant' => (string) $this->tenant->id, 'import' => '99999999', '--by' => 'op']);
        $this->assertSame(1, $exit);
        $this->assertSame(0, AttachedFile::count());
    }

    #[Test]
    public function 別の取り込みのフォルダは読まない(): void
    {
        $otherRun = $this->makeRun();
        $ledger = $this->makeLedger();
        $pending = $this->makePending($ledger, 'only-in-other.pdf');
        $this->putFile('only-in-other.pdf', 'other', $otherRun);
        // 親フォルダ直下にも置く（パスを組み間違えると拾える場所）。
        Storage::disk('local')->put('imports/attach/'.$this->tenant->id.'/only-in-other.pdf', 'parent');

        [$exit, $output] = $this->runCommand();
        $this->assertSame(0, $exit, $output);

        $this->assertSame(LedgerImportAttachmentStatus::MISSING, $pending->fresh()->status);
        $this->assertSame(0, AttachedFile::count());
    }

    #[Test]
    public function by指定が無ければ実行しない(): void
    {
        $ledger = $this->makeLedger();
        $this->makePending($ledger, 'a.pdf');
        $this->putFile('a.pdf');

        $exit = Artisan::call('ledger-import:attach-files', ['tenant' => (string) $this->tenant->id, 'import' => (string) $this->run->id]);

        $this->assertSame(1, $exit);
        $this->assertSame(0, AttachedFile::count());
    }

    #[Test]
    public function サブフォルダは読まず件数を出す(): void
    {
        $ledger = $this->makeLedger();
        $pending = $this->makePending($ledger, 'nested.pdf');
        $this->putFile('sub1/nested.pdf');
        $this->putFile('sub2/other.pdf');

        [$exit, $output] = $this->runCommand();
        $this->assertSame(0, $exit, $output);

        $this->assertSame(LedgerImportAttachmentStatus::MISSING, $pending->fresh()->status);
        $this->assertMatchesRegularExpression('/サブフォルダ.*2/u', $output);
    }

    #[Test]
    public function 取り込みの後に消えたレコードは状態を変えずに飛ばして件数を出す(): void
    {
        $gone = $this->makeLedger();
        $alive = $this->makeLedger();
        $goneRow = $this->makePending($gone, 'gone.pdf');
        $aliveRow = $this->makePending($alive, 'alive.pdf');
        $this->putFile('gone.pdf');
        $this->putFile('alive.pdf');
        $gone->delete();

        [$exit, $output] = $this->runCommand();
        $this->assertSame(0, $exit, $output);

        $this->assertSame(LedgerImportAttachmentStatus::PENDING, $goneRow->fresh()->status);
        $this->assertSame(LedgerImportAttachmentStatus::ATTACHED, $aliveRow->fresh()->status);
        $this->assertSame(0, AttachedFile::where('ledger_id', $gone->id)->count());
        $this->assertMatchesRegularExpression('/消えた.*1/u', $output);
    }

    #[Test]
    public function 通知が取り込みの実行者に届く(): void
    {
        Notification::fake();
        $ledger = $this->makeLedger();
        $this->makePending($ledger, 'a.pdf');
        $this->putFile('a.pdf');

        [$exit, $output] = $this->runCommand();
        $this->assertSame(0, $exit, $output);

        Notification::assertSentTo($this->importer, GenericNotification::class);
        Notification::assertCount(1);
    }

    #[Test]
    public function 実行を活動記録に残し定義ごとにエクスポートのキャッシュを1回破棄する(): void
    {
        $ledgerA = $this->makeLedger();
        $ledgerB = $this->makeLedger();
        $this->makePending($ledgerA, 'a.pdf');
        $this->makePending($ledgerB, 'b.pdf');
        $this->makePending($ledgerB, 'c.pdf');
        $this->putFile('a.pdf');
        $this->putFile('b.pdf');

        // ledgers の保存でもキャッシュは破棄されるため、データを作った後から数える。
        $cache = \Mockery::mock(ExportCacheService::class);
        $cache->shouldReceive('clearByLedgerDefineId')->once()->with($this->ledgerDefine->id);
        $this->app->instance(ExportCacheService::class, $cache);

        [$exit, $output] = $this->runCommand(['--by' => 'ops@example.test']);
        $this->assertSame(0, $exit, $output);

        $activity = Activity::query()->where('event', 'import_attach_files')->latest('id')->first();
        $this->assertNotNull($activity);
        $this->assertSame('ops@example.test', $activity->properties->get('operator'));
        $this->assertSame($this->run->id, $activity->properties->get('ledger_import_id'));
        $this->assertSame(2, $activity->properties->get('attached'));
        $this->assertSame(1, $activity->properties->get('missing'));
    }

    #[Test]
    public function 同じレコードへ繰り返し実行しても版が増え続けversionと最新の版が一致する(): void
    {
        $ledger = $this->makeLedger(['status' => WorkflowStatus::PENDING_APPROVAL]);
        foreach (['a.pdf', 'b.pdf', 'c.pdf'] as $name) {
            $this->makePending($ledger, $name);
        }
        $before = $ledger->fresh();

        // 1 回目は a だけ、2 回目は b を足し、3 回目で c を足す（直前の版は Mroonga の零値の日時を返す）。
        foreach (['a.pdf', 'b.pdf', 'c.pdf'] as $name) {
            $this->putFile($name);
            [$exit, $output] = $this->runCommand();
            $this->assertSame(0, $exit, $output);
        }

        $after = $ledger->fresh();
        $diffs = LedgerDiff::where('ledger_id', $ledger->id)
            ->where('change_source', LedgerDiffChangeSource::IMPORT_ATTACH->value)
            ->orderBy('id')->get();
        $this->assertCount(3, $diffs);
        $this->assertSame((int) $before->version + 3, (int) $after->version);
        $this->assertSame($diffs->last()->id, (int) $after->latest_diff_id);
        $this->assertSame((int) $after->version, (int) $diffs->last()->version);
        $this->assertCount(3, $after->content[1]);
        $this->assertSame(WorkflowStatus::PENDING_APPROVAL, $after->status);
        $this->assertSame($before->updated_at->toDateTimeString(), $after->updated_at->toDateTimeString());
    }

    #[Test]
    public function シンボリックリンクは無視して件数を出し処理を続ける(): void
    {
        $ledger = $this->makeLedger();
        $linked = $this->makePending($ledger, 'linked.pdf');
        $real = $this->makePending($ledger, 'real.pdf');
        $this->putFile('real.pdf', 'real-bytes');

        $directory = Storage::disk('local')->path($this->folder());
        $outside = sys_get_temp_dir().'/attach-outside-'.uniqid().'.pdf';
        file_put_contents($outside, 'outside-bytes');
        if (! @symlink($outside, $directory.'/linked.pdf') || ! @symlink(sys_get_temp_dir(), $directory.'/linkdir')) {
            @unlink($outside);
            $this->markTestSkipped('この環境ではシンボリックリンクを作れない。');
        }

        [$exit, $output] = $this->runCommand();
        @unlink($outside);
        $this->assertSame(0, $exit, $output);

        $this->assertSame(LedgerImportAttachmentStatus::ATTACHED, $real->fresh()->status);
        // リンクの先は読まない。
        $this->assertSame(LedgerImportAttachmentStatus::MISSING, $linked->fresh()->status);
        $this->assertSame(1, AttachedFile::where('ledger_id', $ledger->id)->count());
        $this->assertMatchesRegularExpression('/シンボリックリンク 2件/u', $output);
    }

    #[Test]
    public function dry_runは同じレコードの同じ名前の2行目を先に添付済みとして数える(): void
    {
        $ledger = $this->makeLedger();
        $this->makePending($ledger, 'twice.pdf');
        $this->makePending($ledger, 'Twice.pdf');
        $this->putFile('twice.pdf');

        [$exit, $output] = $this->runCommand(['--dry-run' => true]);
        $this->assertSame(0, $exit, $output);

        $this->assertStringContainsString('添付できる見込み: 1件', $output);
        $this->assertStringContainsString('画面で先に添付済み: 1件', $output);
    }

    /**
     * 指定のレコードの版の作成だけ失敗させる（ledger_diffs の INSERT 直前に例外）。
     *
     * @param  int|null  $failLedgerId  参照渡し。null に戻すと以後は失敗させない（リスナーは外せないため）
     */
    private function failDiffCreationFor(?int &$failLedgerId): void
    {
        LedgerDiff::creating(function (LedgerDiff $diff) use (&$failLedgerId) {
            if ($failLedgerId !== null && (int) $diff->ledger_id === $failLedgerId) {
                throw new \RuntimeException('版の作成に失敗（テスト）');
            }
        });
    }

    #[Test]
    public function 版の作成に失敗したら作った添付とファイルを消して行はpendingのまま失敗で終える(): void
    {
        $ledger = $this->makeLedger();
        $pending = $this->makePending($ledger, 'a.pdf');
        $this->putFile('a.pdf');
        $failId = $ledger->id;
        $this->failDiffCreationFor($failId);

        try {
            [$exit, $output] = $this->runCommand();
        } finally {
            $failId = null;
        }

        $this->assertSame(1, $exit, $output);
        $this->assertSame(LedgerImportAttachmentStatus::PENDING, $pending->fresh()->status);
        $this->assertSame(0, AttachedFile::withTrashed()->where('ledger_id', $ledger->id)->count());
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame(1, (int) $ledger->fresh()->version);
        Bus::assertNothingBatched();
    }

    #[Test]
    public function 途中のレコードで失敗しても前のレコードの結果とキャッシュ破棄と活動記録と通知が残る(): void
    {
        Notification::fake();
        $first = $this->makeLedger();
        $second = $this->makeLedger();
        $firstRow = $this->makePending($first, 'a.pdf');
        $secondRow = $this->makePending($second, 'b.pdf');
        $this->putFile('a.pdf');
        $this->putFile('b.pdf');

        $cache = \Mockery::mock(ExportCacheService::class);
        $cache->shouldReceive('clearByLedgerDefineId')->once()->with($this->ledgerDefine->id);
        $this->app->instance(ExportCacheService::class, $cache);

        $failId = $second->id;
        $this->failDiffCreationFor($failId);
        try {
            [$exit, $output] = $this->runCommand();
        } finally {
            $failId = null;
        }

        $this->assertSame(1, $exit, $output);
        $this->assertSame(LedgerImportAttachmentStatus::ATTACHED, $firstRow->fresh()->status);
        $this->assertSame(2, (int) $first->fresh()->version);
        $this->assertSame(1, LedgerDiff::where('ledger_id', $first->id)->where('change_source', LedgerDiffChangeSource::IMPORT_ATTACH->value)->count());
        $this->assertSame(LedgerImportAttachmentStatus::PENDING, $secondRow->fresh()->status);
        $this->assertSame(0, AttachedFile::where('ledger_id', $second->id)->count());

        $activity = Activity::query()->where('event', 'import_attach_files')->latest('id')->first();
        $this->assertNotNull($activity);
        $this->assertSame(1, $activity->properties->get('attached'));
        $this->assertStringContainsString('版の作成に失敗', (string) $activity->properties->get('failure'));
        Notification::assertSentTo($this->importer, GenericNotification::class);
    }

    #[Test]
    public function レコードの保存後に控えの更新が失敗しても作った添付は消さず再実行で片付く(): void
    {
        $ledger = $this->makeLedger();
        $pending = $this->makePending($ledger, 'a.pdf');
        $this->putFile('a.pdf');

        $fail = true;
        LedgerImportAttachment::saving(function (LedgerImportAttachment $row) use (&$fail) {
            if ($fail && $row->status === LedgerImportAttachmentStatus::ATTACHED) {
                throw new \RuntimeException('控えの更新に失敗（テスト）');
            }
        });

        try {
            [$exit, $output] = $this->runCommand();
        } finally {
            $fail = false;
        }

        $this->assertSame(1, $exit, $output);
        // レコードは保存済みで content が添付を指している。添付とファイルを消してはいけない。
        $file = AttachedFile::where('ledger_id', $ledger->id)->sole();
        $this->assertArrayHasKey($file->hashedbasename, $ledger->fresh()->content[1]);
        $this->assertTrue(Storage::disk('public')->exists($file->path));
        $this->assertSame(LedgerImportAttachmentStatus::PENDING, $pending->fresh()->status);

        // 再実行は content の同じ名前を見て片付け、二重に付けない。
        [$exit, $output] = $this->runCommand();
        $this->assertSame(0, $exit, $output);
        $this->assertSame(LedgerImportAttachmentStatus::ATTACHED, $pending->fresh()->status);
        $this->assertSame($file->id, (int) $pending->fresh()->attached_file_id);
        $this->assertSame(1, AttachedFile::where('ledger_id', $ledger->id)->count());
    }

    #[Test]
    public function 抽出の投入が失敗しても添付は残り成功で終える(): void
    {
        $this->partialMock(AttachmentStoreService::class, function ($mock) {
            $mock->shouldReceive('dispatchProcessing')->andThrow(new \RuntimeException('キューに積めない（テスト）'));
        });
        $ledger = $this->makeLedger();
        $pending = $this->makePending($ledger, 'a.pdf');
        $this->putFile('a.pdf');

        [$exit, $output] = $this->runCommand();

        $this->assertSame(0, $exit, $output);
        $this->assertSame(LedgerImportAttachmentStatus::ATTACHED, $pending->fresh()->status);
        $file = AttachedFile::where('ledger_id', $ledger->id)->sole();
        $this->assertArrayHasKey($file->hashedbasename, $ledger->fresh()->content[1]);
        $this->assertTrue(Storage::disk('public')->exists($file->path));
    }
}
