<?php

namespace Tests\Feature\Console;

use App\Enums\FolderPermissionType;
use App\Enums\LedgerImportAttachmentStatus;
use App\Enums\LedgerImportMode;
use App\Enums\LedgerImportStatus;
use App\Livewire\Ledger\Import;
use App\Livewire\Ledger\ModifyColumn;
use App\Models\AttachedFile;
use App\Models\ColumnDefine;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerImportAttachment;
use App\Models\LedgerImportRun;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 画面の編集・取り込みの画面と、`ledger-import:attach-files` が交互に入る場面（#498 スプリント 4c）。
 *
 * 編集画面を開いたままコマンドが添付を足しても、保存で content から落ちないこと、
 * 進行中の取り込みがある定義ではコマンドが止まること、取り込みの画面の件数が今の残りになることを確かめる。
 */
class AttachImportFilesInterleavedTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected User $user;

    protected LedgerDefine $ledgerDefine;

    protected LedgerImportRun $run;

    protected Ledger $ledger;

    protected string $existingHash = 'existing-hash.jpg';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->app[Kernel::class]->bootstrap();
        $this->tenant = $this->getTenant();

        Storage::fake('public');
        Storage::fake('local');
        Bus::fake();

        $this->user = User::factory()->create();

        $this->ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'workflow_enabled' => false,
            'column_define' => [
                new ColumnDefine(0, '氏名', 'text', 1, [], false, false, 1, '', [], 1, null),
                new ColumnDefine(1, '添付', 'files', 1, [], false, false, 1, '', [], 1, null),
            ],
        ]);
        $this->grant();

        $this->run = $this->makeRun();

        $this->ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'ROW', 1 => [$this->existingHash => 'existing.jpg']],
            'content_attached' => [0 => [], 1 => [$this->existingHash => ['meta' => ['content' => '']]]],
        ]);
        AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'hashedbasename' => $this->existingHash,
            'filename' => 'existing.jpg',
            'column_id' => 1,
        ]);
    }

    private function grant(): void
    {
        $role = Role::findOrCreate('interleaved-role', 'web');
        foreach (['view_ledgers', 'create_ledgers', 'update_ledgers', 'delete_ledgers'] as $permission) {
            Permission::findOrCreate($permission, 'web');
            $role->givePermissionTo($permission);
        }
        $this->user->assignRole($role);
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $this->ledgerDefine->folder_id,
            'permission' => FolderPermissionType::WRITE,
            'modifier_id' => $this->user->id,
        ]);
        $this->app->make(PermissionRegistrar::class)->forgetCachedPermissions();
        app(UserService::class)->flushAllUserPermissionsCache();
    }

    private function makeRun(array $overrides = []): LedgerImportRun
    {
        return LedgerImportRun::create(array_merge([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'user_id' => $this->user->id,
            'mode' => LedgerImportMode::OVERWRITE,
            'original_filename' => 'a.csv',
            'stored_path' => 'imports/csv/dummy.csv',
            'status' => LedgerImportStatus::COMPLETED,
            'result' => ['created' => 0, 'updated' => 1, 'unchanged' => 0, 'rejected' => 0, 'attachment_pending' => 1],
            'finished_at' => now(),
        ], $overrides));
    }

    private function makePending(string $filename = 'cmd.pdf'): LedgerImportAttachment
    {
        return LedgerImportAttachment::create([
            'tenant_id' => $this->tenant->id,
            'ledger_import_id' => $this->run->id,
            'ledger_id' => $this->ledger->id,
            'column_id' => 1,
            'filename' => $filename,
            'status' => LedgerImportAttachmentStatus::PENDING,
            'attached_file_id' => 0,
        ]);
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function runCommand(array $options = []): array
    {
        Storage::disk('local')->put('imports/attach/'.$this->tenant->id.'/'.$this->run->id.'/cmd.pdf', 'cmd-bytes');
        $exit = Artisan::call('ledger-import:attach-files', array_merge([
            'tenant' => (string) $this->tenant->id,
            'import' => (string) $this->run->id,
            '--by' => 'test-operator',
        ], $options));

        return [$exit, Artisan::output()];
    }

    /**
     * 編集画面を mount した時点の添付の列の値（コマンドが足した添付を含まない）。
     *
     * @return array<string, string>
     */
    private function staleScreenContent(): array
    {
        return [$this->existingHash => 'existing.jpg'];
    }

    private function cmdHash(): string
    {
        return (string) AttachedFile::where('ledger_id', $this->ledger->id)->where('filename', 'cmd.pdf')->value('hashedbasename');
    }

    private function assertContentMatchesAttached(array $expectedNames): void
    {
        $ledger = $this->ledger->fresh();
        $this->assertEqualsCanonicalizing($expectedNames, array_values($ledger->content[1]));
        $this->assertEqualsCanonicalizing(array_keys($ledger->content[1]), array_keys($ledger->content_attached[1]));
    }

    #[Test]
    public function 編集画面を開いたままコマンドが添付し添付の列を触らずに保存しても残る(): void
    {
        $this->makePending();
        $component = Livewire::actingAs($this->user)->test(ModifyColumn::class, ['ledgerId' => $this->ledger->id]);

        [$exit, $output] = $this->runCommand();
        $this->assertSame(0, $exit, $output);

        // ブラウザの画面は mount 時点の値を持ったまま送るため、古い値をそのまま置く。
        $component->set('content.1', $this->staleScreenContent())->call('saveDirectly')
            // コマンドも版を作るため、古い画面の保存は #501 の衝突になる。上書きを選んだ保存でも添付は DB の最新から組む。
            ->assertSet('showEditConflict', true)
            ->call('overrideConflict');

        $this->assertNotSame('', $this->cmdHash());
        $this->assertContentMatchesAttached(['existing.jpg', 'cmd.pdf']);
        $this->assertSame($this->cmdHash(), array_search('cmd.pdf', $this->ledger->fresh()->content[1], true));
    }

    #[Test]
    public function 編集画面を開いたままコマンドが添付し同じ列にファイルを足して保存すると両方が残る(): void
    {
        $this->makePending();
        $component = Livewire::actingAs($this->user)->test(ModifyColumn::class, ['ledgerId' => $this->ledger->id]);

        [$exit, $output] = $this->runCommand();
        $this->assertSame(0, $exit, $output);

        $component->set('content.1', [UploadedFile::fake()->image('added.jpg')])->call('saveDirectly')
            // コマンドも版を作るため、古い画面の保存は #501 の衝突になる。上書きを選んだ保存でも添付は DB の最新から組む。
            ->assertSet('showEditConflict', true)
            ->call('overrideConflict');

        $this->assertContentMatchesAttached(['existing.jpg', 'cmd.pdf', 'added.jpg']);
    }

    #[Test]
    public function 編集画面を開いたままコマンドが添付し既存を削除して保存すると削除したものだけ消える(): void
    {
        $this->makePending();
        $component = Livewire::actingAs($this->user)->test(ModifyColumn::class, ['ledgerId' => $this->ledger->id]);

        [$exit, $output] = $this->runCommand();
        $this->assertSame(0, $exit, $output);

        $component->set('content.1', $this->staleScreenContent())->call('handleFileRemoval', 1, $this->existingHash)->call('saveDirectly')
            // コマンドも版を作るため、古い画面の保存は #501 の衝突になる。上書きを選んだ保存でも添付は DB の最新から組む。
            ->assertSet('showEditConflict', true)
            ->call('overrideConflict');

        $this->assertContentMatchesAttached(['cmd.pdf']);
        $this->assertSoftDeleted('attached_files', ['hashedbasename' => $this->existingHash, 'ledger_id' => $this->ledger->id]);
    }

    #[Test]
    public function 同じ定義に進行中の取り込みがあるとコマンドは止まり何も書かない(): void
    {
        $pending = $this->makePending();
        $this->makeRun(['status' => LedgerImportStatus::RUNNING, 'result' => null]);
        $before = $this->ledger->fresh();

        foreach ([[], ['--dry-run' => true]] as $options) {
            [$exit, $output] = $this->runCommand($options);
            $this->assertSame(1, $exit, $output);
            $this->assertStringContainsString('進行中', $output);
        }

        $this->assertSame(LedgerImportAttachmentStatus::PENDING, $pending->fresh()->status);
        $this->assertSame(0, AttachedFile::where('filename', 'cmd.pdf')->count());
        $this->assertSame($before->content, $this->ledger->fresh()->content);
        $this->assertSame((int) $before->version, (int) $this->ledger->fresh()->version);
    }

    #[Test]
    public function コマンドで片付けると取り込みの画面の添付待ちの件数が残りに減る(): void
    {
        $this->makePending();
        $this->makePending('never-placed.pdf');
        $this->actingAs($this->user);

        $remaining = fn (int $n) => __('ledger.import_attach.remaining', ['count' => $n]);

        Livewire::withQueryParams(['openImportRun' => $this->run->id])
            ->test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertSee($remaining(2));

        [$exit, $output] = $this->runCommand();
        $this->assertSame(0, $exit, $output);

        $dialog = Livewire::withQueryParams(['openImportRun' => $this->run->id])
            ->test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertSee($remaining(1))
            ->assertDontSee($remaining(2));
        $dialog->call('switchTab', 'history')->assertSee($remaining(1));

        // 残りも片付くと「すべて」の文言になる。
        Storage::disk('local')->put('imports/attach/'.$this->tenant->id.'/'.$this->run->id.'/never-placed.pdf', 'x');
        Artisan::call('ledger-import:attach-files', ['tenant' => (string) $this->tenant->id, 'import' => (string) $this->run->id, '--by' => 'op']);

        Livewire::withQueryParams(['openImportRun' => $this->run->id])
            ->test(Import::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertSee(__('ledger.import_attach.all_attached'));
    }

    #[Test]
    public function 画面が古い添付の列の値を持ったまま保存しても保存は_d_bの最新の添付を元にする(): void
    {
        $this->makePending();
        $instance = Livewire::actingAs($this->user)->test(ModifyColumn::class, ['ledgerId' => $this->ledger->id])->instance();

        [$exit, $output] = $this->runCommand();
        $this->assertSame(0, $exit, $output);

        // Livewire の呼び出しは毎回 content を再構成するため、ブラウザが送る古い値はこの形でしか再現できない。
        $instance->content[1] = $this->staleScreenContent();
        $instance->saveDirectly();
        $this->assertTrue($instance->showEditConflict, 'コマンドの版があるため、古い画面の保存は衝突になる（#501）');
        $instance->overrideConflict();

        $this->assertContentMatchesAttached(['existing.jpg', 'cmd.pdf']);
    }

    #[Test]
    public function 進行中の取り込みで止まるときは取った鍵を離す(): void
    {
        $this->makePending();
        $this->makeRun(['status' => LedgerImportStatus::QUEUED, 'result' => null]);

        [$exit] = $this->runCommand();
        $this->assertSame(1, $exit);

        // 鍵を取ってから確かめる順序のため、止めた後に鍵が残っていてはいけない。
        $lock = Cache::lock('ledger-import:'.$this->ledgerDefine->id, 10);
        $this->assertTrue($lock->get(), '止めた後も鍵が残っている');
        $lock->release();
    }

    #[Test]
    public function 鍵を別の処理が持っているときはコマンドは書かずに止まる(): void
    {
        $pending = $this->makePending();
        $lock = Cache::lock('ledger-import:'.$this->ledgerDefine->id, 60);
        $this->assertTrue($lock->get());

        try {
            [$exit, $output] = $this->runCommand();
        } finally {
            $lock->release();
        }

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('少し待って', $output);
        $this->assertSame(LedgerImportAttachmentStatus::PENDING, $pending->fresh()->status);
        $this->assertSame(0, AttachedFile::where('filename', 'cmd.pdf')->count());
    }

    #[Test]
    public function 画面が古い値を持ったまま新しいファイルを足して保存してもコマンドの添付が残る(): void
    {
        $this->makePending();
        // 先にファイルを足す。この時点の content は、コマンドが添付する前の既存の添付と新しいファイルを持つ。
        $component = Livewire::actingAs($this->user)->test(ModifyColumn::class, ['ledgerId' => $this->ledger->id])
            ->set('content.1', [UploadedFile::fake()->image('added.jpg')]);
        $instance = $component->instance();

        [$exit, $output] = $this->runCommand();
        $this->assertSame(0, $exit, $output);

        $instance->saveDirectly();
        $this->assertTrue($instance->showEditConflict, 'コマンドの版があるため、古い画面の保存は衝突になる（#501）');
        $instance->overrideConflict();

        $this->assertContentMatchesAttached(['existing.jpg', 'cmd.pdf', 'added.jpg']);
    }

    #[Test]
    public function 画面が古い値を持ったまま既存を削除指定して保存してもコマンドの添付が残る(): void
    {
        $this->makePending();
        $instance = Livewire::actingAs($this->user)->test(ModifyColumn::class, ['ledgerId' => $this->ledger->id])->instance();

        [$exit, $output] = $this->runCommand();
        $this->assertSame(0, $exit, $output);

        $instance->content[1] = $this->staleScreenContent();
        $instance->handleFileRemoval(1, $this->existingHash);
        $instance->saveDirectly();
        $this->assertTrue($instance->showEditConflict, 'コマンドの版があるため、古い画面の保存は衝突になる（#501）');
        $instance->overrideConflict();

        $this->assertContentMatchesAttached(['cmd.pdf']);
    }
}
