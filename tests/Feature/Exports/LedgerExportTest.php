<?php

namespace Tests\Feature\Exports;

use App\Exports\LedgerExport;
use App\Jobs\Ledger\ExportJob;
use App\Livewire\Ledger\Export as LedgerExportComponent;
use App\Models\ColumnDefine;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Services\Ledger\ExportCacheService;
use App\Services\Ledger\LedgerExportService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

#[CoversClass(LedgerExport::class)]
class LedgerExportTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    protected bool $tenancy = true;

    private LedgerDefine $ledgerDefine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->ledgerDefine = LedgerDefine::factory()->create();
    }

    // ----------------------------------------------------------------
    // headings
    // ----------------------------------------------------------------

    /**
     * 台帳定義を読める利用者としてログインする。出力の開始は ledgerView を要する（Issue #473）。
     */
    private function actingAsLedgerViewer(): User
    {
        Gate::before(fn ($user, $ability) => $ability === 'ledgerView' ? true : null);

        $user = User::factory()->create();
        $this->grantTenantAccess($user, $this->getTenant());
        $this->actingAs($user);

        return $user;
    }

    public function test_headings_includes_column_names(): void
    {
        $export = new LedgerExport(
            ledgerDefineId: $this->ledgerDefine->id,
            keywords: [],
            filter: [],
            columnDefines: $this->ledgerDefine->column_define
        );

        $headings = $export->headings();

        $this->assertIsArray($headings);
        // カラム名 + システム列が含まれる
        $this->assertContains('[[[id]]]', $headings);
        $this->assertContains('[[[ledger_define_id]]]', $headings);
        $this->assertContains('[[[updated_at]]]', $headings);
        $this->assertContains('[[[created_at]]]', $headings);
    }

    public function test_headings_includes_column_define_names(): void
    {
        $textColumn = new ColumnDefine(0, 'テスト項目', 'text', 1, [], false, false, null, '', [], 1);
        $define = LedgerDefine::factory()->create(['column_define' => [$textColumn]]);

        $export = new LedgerExport(
            ledgerDefineId: $define->id,
            keywords: [],
            filter: [],
            columnDefines: $define->column_define
        );

        $headings = $export->headings();
        $this->assertContains('テスト項目', $headings);
    }

    public function test_headings_count_equals_columns_plus_system_fields(): void
    {
        // デフォルト 1カラム + システム列 6つ = 7
        $export = new LedgerExport(
            ledgerDefineId: $this->ledgerDefine->id,
            keywords: [],
            filter: [],
            columnDefines: $this->ledgerDefine->column_define
        );

        $this->assertCount(7, $export->headings());
    }

    // ----------------------------------------------------------------
    // map
    // ----------------------------------------------------------------

    public function test_map_returns_array_with_correct_count(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'test value'],
        ]);

        $export = new LedgerExport(
            ledgerDefineId: $this->ledgerDefine->id,
            keywords: [],
            filter: [],
            columnDefines: $this->ledgerDefine->column_define
        );

        $row = $export->map($ledger);

        $this->assertIsArray($row);
        // カラム数(1) + システム列(6) = 7
        $this->assertCount(7, $row);
    }

    public function test_map_includes_ledger_content_value(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'exported value'],
        ]);

        $export = new LedgerExport(
            ledgerDefineId: $this->ledgerDefine->id,
            keywords: [],
            filter: [],
            columnDefines: $this->ledgerDefine->column_define
        );

        $row = $export->map($ledger);
        $this->assertContains('exported value', $row);
    }

    /**
     * #498 スプリント 4a（ADR 8）: 添付ファイル列は配列のままでは Laravel Excel に `\u` エスケープ
     * つきで出力される（下調べメモ §12.2）。JSON_UNESCAPED_UNICODE で日本語のまま文字列にする。
     */
    public function test_map_encodes_files_column_as_unescaped_json(): void
    {
        $ledgerDefine = LedgerDefine::factory()->create([
            'column_define' => [
                new ColumnDefine(0, '添付', 'files', 1, [], false, false, 1, '', [], 1, null),
            ],
        ]);
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $ledgerDefine->id,
            'content' => [0 => ['abc123.pdf' => '報告書.pdf']],
        ]);

        $export = new LedgerExport(
            ledgerDefineId: $ledgerDefine->id,
            keywords: [],
            filter: [],
            columnDefines: $ledgerDefine->column_define
        );

        $row = $export->map($ledger);

        $this->assertSame('{"abc123.pdf":"報告書.pdf"}', $row[0]);
        $this->assertStringNotContainsString('\u', $row[0]);
    }

    /**
     * 添付の無い行は空欄のままにする（ADR 8: 空欄はこの列を変えないと取り込み側が読む）。
     */
    public function test_map_leaves_empty_files_column_blank(): void
    {
        $ledgerDefine = LedgerDefine::factory()->create([
            'column_define' => [
                new ColumnDefine(0, '添付', 'files', 1, [], false, false, 1, '', [], 1, null),
            ],
        ]);
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $ledgerDefine->id,
            'content' => [0 => []],
        ]);

        $export = new LedgerExport(
            ledgerDefineId: $ledgerDefine->id,
            keywords: [],
            filter: [],
            columnDefines: $ledgerDefine->column_define
        );

        $row = $export->map($ledger);

        $this->assertSame('', $row[0]);
    }

    public function test_map_includes_ledger_id(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
        ]);

        $export = new LedgerExport(
            ledgerDefineId: $this->ledgerDefine->id,
            keywords: [],
            filter: [],
            columnDefines: $this->ledgerDefine->column_define
        );

        $row = $export->map($ledger);
        $this->assertContains($ledger->id, $row);
    }

    // ----------------------------------------------------------------
    // query
    // ----------------------------------------------------------------

    public function test_query_returns_ledgers_for_define(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
        ]);

        $export = new LedgerExport(
            ledgerDefineId: $this->ledgerDefine->id,
            keywords: [],
            filter: [],
            columnDefines: $this->ledgerDefine->column_define
        );

        $results = $export->query()->get();
        $this->assertTrue($results->contains('id', $ledger->id));
    }

    public function test_query_excludes_other_define_ledgers(): void
    {
        $otherDefine = LedgerDefine::factory()->create();
        Ledger::factory()->create(['ledger_define_id' => $otherDefine->id]);
        $ledger = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);

        $export = new LedgerExport(
            ledgerDefineId: $this->ledgerDefine->id,
            keywords: [],
            filter: [],
            columnDefines: $this->ledgerDefine->column_define
        );

        $results = $export->query()->get();
        $this->assertTrue($results->contains('id', $ledger->id));
        $this->assertFalse($results->contains('ledger_define_id', $otherDefine->id));
    }

    // ----------------------------------------------------------------
    // getCsvSettings
    // ----------------------------------------------------------------

    public function test_get_csv_settings_returns_expected_keys(): void
    {
        $export = new LedgerExport(
            ledgerDefineId: $this->ledgerDefine->id,
            keywords: [],
            filter: [],
            columnDefines: $this->ledgerDefine->column_define
        );

        $settings = $export->getCsvSettings();
        $this->assertIsArray($settings);
        $this->assertArrayHasKey('use_bom', $settings);
        $this->assertArrayHasKey('delimiter', $settings);
        $this->assertEquals(',', $settings['delimiter']);
    }

    /**
     * #498 スプリント 4a（ADR 8）: 添付の JSON を日本語のまま出すため、日本語版 Excel で
     * 文字化けしないよう BOM を付ける。取り込み側（LedgerImport::CSV_SETTINGS）は BOM を読み飛ばす。
     */
    public function test_get_csv_settings_enables_bom(): void
    {
        $export = new LedgerExport(
            ledgerDefineId: $this->ledgerDefine->id,
            keywords: [],
            filter: [],
            columnDefines: $this->ledgerDefine->column_define
        );

        $this->assertTrue($export->getCsvSettings()['use_bom']);
    }

    // ----------------------------------------------------------------
    // Excel::fake() による出力確認
    // ----------------------------------------------------------------

    public function test_export_can_be_downloaded_via_excel_facade(): void
    {
        Excel::fake();

        Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);

        $export = new LedgerExport(
            ledgerDefineId: $this->ledgerDefine->id,
            keywords: [],
            filter: [],
            columnDefines: $this->ledgerDefine->column_define
        );

        Excel::download($export, 'test.csv');

        Excel::assertDownloaded('test.csv');
    }

    public function test_export_job_stores_csv_on_private_disk_not_public(): void
    {
        Storage::fake(ExportCacheService::DISK);
        Storage::fake('public');

        Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'exported value'],
        ]);

        $cacheService = app(ExportCacheService::class);
        $filename = $cacheService->buildFilename($this->ledgerDefine->id, [], []);

        $job = new ExportJob(
            ledgerDefineId: $this->ledgerDefine->id,
            keywords: [],
            filter: [],
            columnDefines: $this->ledgerDefine->column_define,
            filename: $filename,
        );

        $job->handle();

        Storage::disk(ExportCacheService::DISK)->assertExists(app(ExportCacheService::class)->path($filename));
        $this->assertStringContainsString('exported value', Storage::disk(ExportCacheService::DISK)->get(app(ExportCacheService::class)->path($filename)));
        Storage::disk('public')->assertMissing($filename);
    }

    public function test_export_directory_is_outside_publicly_served_storage(): void
    {
        // 公開ディスクは public/storage から認証なしで配信されるため、その配下に置いてはならない（Issue #473）。
        $exportDir = Storage::disk(ExportCacheService::DISK)->path(ExportCacheService::DIRECTORY);
        $publicRoot = Storage::disk('public')->path('');

        $this->assertFalse(str_starts_with($exportDir, $publicRoot), "{$exportDir} is under {$publicRoot}");
    }

    public function test_download_export_via_controller_returns_file_for_authorized_user(): void
    {
        Storage::fake(ExportCacheService::DISK);
        $cacheService = app(ExportCacheService::class);
        $filename = $cacheService->buildFilename($this->ledgerDefine->id, [], []);
        Storage::disk(ExportCacheService::DISK)->put(app(ExportCacheService::class)->path($filename), "dummy\n");

        Gate::before(fn ($user, $ability) => true);

        $user = User::factory()->create();
        // ADD-16 (#352): テナントルートのアクセス判定を通すために配属を表現する。
        $this->grantTenantAccess($user, $this->getTenant());

        $this->actingAs($user)
            ->get(route('ledger.export.download', [
                'tenant' => $this->getTenant()->id,
                'ledgerDefineId' => $this->ledgerDefine->id,
                'filename' => $filename,
            ]))
            ->assertOk()
            ->assertHeader('content-disposition');
    }

    public function test_download_export_via_controller_returns_403_for_unauthorized_user(): void
    {
        Storage::fake(ExportCacheService::DISK);
        $cacheService = app(ExportCacheService::class);
        $filename = $cacheService->buildFilename($this->ledgerDefine->id, [], []);
        Storage::disk(ExportCacheService::DISK)->put(app(ExportCacheService::class)->path($filename), "dummy\n");

        Gate::define('ledgerView', fn () => false);

        $user = User::factory()->create();
        // ADD-16 (#352): テナントルートのアクセス判定を通すために配属を表現する。
        $this->grantTenantAccess($user, $this->getTenant());

        $this->actingAs($user)
            ->get(route('ledger.export.download', [
                'tenant' => $this->getTenant()->id,
                'ledgerDefineId' => $this->ledgerDefine->id,
                'filename' => $filename,
            ]))
            ->assertForbidden();
    }

    public function test_download_export_via_controller_returns_404_when_file_missing(): void
    {
        Storage::fake(ExportCacheService::DISK);

        Gate::before(fn ($user, $ability) => true);

        $user = User::factory()->create();
        // ADD-16 (#352): テナントルートのアクセス判定を通すために配属を表現する。
        $this->grantTenantAccess($user, $this->getTenant());

        $this->actingAs($user)
            ->get(route('ledger.export.download', [
                'tenant' => $this->getTenant()->id,
                'ledgerDefineId' => $this->ledgerDefine->id,
                'filename' => 'missing.csv',
            ]))
            ->assertNotFound();
    }

    public function test_update_export_progress_marks_export_finished_without_toast(): void
    {
        $this->actingAsLedgerViewer();

        Bus::shouldReceive('findBatch')
            ->once()
            ->andReturn(new class
            {
                public function finished(): bool
                {
                    return true;
                }
            });

        Livewire::test(
            LedgerExportComponent::class,
            [$this->ledgerDefine->id, [], [], $this->ledgerDefine->title]
        )
            ->set('batchId', 'batch-1')
            ->call('updateExportProgress')
            ->assertSet('exportFinished', true)
            ->assertSet('exporting', false);
    }

    public function test_render_shows_exporting_label_then_download_link(): void
    {
        $this->actingAsLedgerViewer();

        $component = Livewire::test(
            LedgerExportComponent::class,
            [$this->ledgerDefine->id, [], [], $this->ledgerDefine->title]
        )
            ->assertSeeHtml('wire:key="ledger_export_request-')
            ->assertDontSeeHtml('wire:key="ledger_export_download-');

        $component->set('exporting', true)
            ->set('exportFinished', false)
            ->assertSeeHtml('wire:key="ledger_export_request-')
            ->assertSeeHtml('disabled="disabled"')
            ->assertDontSeeHtml('wire:key="ledger_export_download-');

        $component->set('exportFinished', true)
            ->assertSeeHtml('wire:key="ledger_export_download-')
            ->assertDontSeeHtml('wire:key="ledger_export_request-')
            ->assertDontSeeHtml('disabled="disabled"');
    }

    public function test_render_shows_download_button_when_cached_file_exists_at_mount(): void
    {
        $this->actingAsLedgerViewer();

        Storage::fake(ExportCacheService::DISK);
        $cacheService = app(ExportCacheService::class);
        $filename = $cacheService->buildFilename($this->ledgerDefine->id, [], []);
        Storage::disk(ExportCacheService::DISK)->put(app(ExportCacheService::class)->path($filename), "cached\n");

        Livewire::test(
            LedgerExportComponent::class,
            [$this->ledgerDefine->id, [], [], $this->ledgerDefine->title]
        )
            ->assertSet('exportFinished', true)
            ->assertSet('exporting', false)
            ->assertSeeHtml('wire:key="ledger_export_download-')
            ->assertDontSeeHtml('wire:key="ledger_export_request-');
    }

    public function test_export_skips_batch_when_cached_file_exists(): void
    {
        $this->actingAsLedgerViewer();

        Storage::fake(ExportCacheService::DISK);
        Bus::fake();

        $cacheService = app(ExportCacheService::class);
        $filename = $cacheService->buildFilename($this->ledgerDefine->id, [], []);
        Storage::disk(ExportCacheService::DISK)->put(app(ExportCacheService::class)->path($filename), "cached\n");

        Livewire::test(
            LedgerExportComponent::class,
            [$this->ledgerDefine->id, [], [], $this->ledgerDefine->title]
        )
            ->call('export')
            ->assertSet('exportFinished', true)
            ->assertSet('exporting', false);

        Bus::assertNothingDispatched();
    }

    public function test_export_dispatches_batch_when_cached_file_missing(): void
    {
        $this->actingAsLedgerViewer();

        Storage::fake(ExportCacheService::DISK);

        Livewire::test(
            LedgerExportComponent::class,
            [$this->ledgerDefine->id, [], [], $this->ledgerDefine->title]
        )
            ->call('export')
            ->assertSet('exporting', true)
            ->assertSet('exportFinished', false);
    }

    public function test_export_filename_changes_with_search_conditions(): void
    {
        $cacheService = app(ExportCacheService::class);

        $filenameEmpty = $cacheService->buildFilename($this->ledgerDefine->id, [], []);
        $filenameWithKeyword = $cacheService->buildFilename($this->ledgerDefine->id, ['test'], []);
        $filenameWithFilter = $cacheService->buildFilename($this->ledgerDefine->id, [], ['status' => 'active']);

        $this->assertNotEquals($filenameEmpty, $filenameWithKeyword);
        $this->assertNotEquals($filenameEmpty, $filenameWithFilter);
        $this->assertNotEquals($filenameWithKeyword, $filenameWithFilter);
    }

    public function test_export_filename_changes_with_list_search_options(): void
    {
        // 一覧の検索設定が違えば対象も違うので、同じファイルを使い回してはならない（#485）。
        $cacheService = app(ExportCacheService::class);

        $default = $cacheService->buildFilename($this->ledgerDefine->id, ['test'], []);

        $this->assertSame($default, $cacheService->buildFilename($this->ledgerDefine->id, ['test'], [], [
            'use_synonym' => true,
            'use_technical_term' => true,
            'status' => '',
        ]));
        $this->assertNotEquals($default, $cacheService->buildFilename($this->ledgerDefine->id, ['test'], [], ['use_synonym' => false]));
        $this->assertNotEquals($default, $cacheService->buildFilename($this->ledgerDefine->id, ['test'], [], ['use_technical_term' => false]));
        $this->assertNotEquals($default, $cacheService->buildFilename($this->ledgerDefine->id, ['test'], [], ['status' => 'approved']));

        // WorkflowStatus にない状態は捨てる。
        $this->assertSame($default, $cacheService->buildFilename($this->ledgerDefine->id, ['test'], [], ['status' => 'bogus']));
    }

    public function test_export_passes_list_search_options_to_the_job(): void
    {
        $this->actingAsLedgerViewer();
        Storage::fake(ExportCacheService::DISK);
        Bus::fake();

        $options = ['use_synonym' => false, 'use_technical_term' => true, 'status' => 'approved'];

        Livewire::test(
            LedgerExportComponent::class,
            [$this->ledgerDefine->id, ['stale'], [], $this->ledgerDefine->title]
        )
            ->call('export', [], [], $options)
            ->assertSet('keywords', [])
            ->assertSet('exportFilename', app(ExportCacheService::class)->buildFilename($this->ledgerDefine->id, [], [], $options));

        Bus::assertBatched(function ($batch) {
            $job = $batch->jobs->first();
            $read = fn (string $name) => (fn () => $this->{$name})->call($job);

            // 検索語を消した一覧から出力したときは、mount 時の検索語に戻さない（#485）。
            return $job instanceof ExportJob
                && $read('keywords') === []
                && $read('options') === ['use_synonym' => false, 'use_technical_term' => true, 'status' => 'approved'];
        });
    }

    public function test_ledger_observer_clears_export_cache_on_create(): void
    {
        Storage::fake(ExportCacheService::DISK);
        $cacheService = app(ExportCacheService::class);
        $filename = $cacheService->buildFilename($this->ledgerDefine->id, [], []);
        Storage::disk(ExportCacheService::DISK)->put(app(ExportCacheService::class)->path($filename), "cached\n");

        Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
        ]);

        Storage::disk(ExportCacheService::DISK)->assertMissing(app(ExportCacheService::class)->path($filename));
    }

    public function test_ledger_observer_clears_export_cache_on_update(): void
    {
        Storage::fake(ExportCacheService::DISK);
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'old'],
        ]);

        $cacheService = app(ExportCacheService::class);
        $filename = $cacheService->buildFilename($this->ledgerDefine->id, [], []);
        Storage::disk(ExportCacheService::DISK)->put(app(ExportCacheService::class)->path($filename), "cached\n");

        $ledger->update(['content' => [0 => 'new']]);

        Storage::disk(ExportCacheService::DISK)->assertMissing(app(ExportCacheService::class)->path($filename));
    }

    public function test_ledger_define_observer_clears_export_cache_on_column_define_change(): void
    {
        Storage::fake(ExportCacheService::DISK);
        $cacheService = app(ExportCacheService::class);
        $filename = $cacheService->buildFilename($this->ledgerDefine->id, [], []);
        Storage::disk(ExportCacheService::DISK)->put(app(ExportCacheService::class)->path($filename), "cached\n");

        $this->ledgerDefine->update(['column_define' => $this->ledgerDefine->column_define]);

        // column_define が実際に変更されていない場合はクリアされない
        Storage::disk(ExportCacheService::DISK)->assertExists(app(ExportCacheService::class)->path($filename));

        // column_define を実際に変更
        $newColumn = new ColumnDefine(99, '新規項目', 'text', 1, [], false, false, null, '', [], 1);
        $this->ledgerDefine->update(['column_define' => [$newColumn]]);

        Storage::disk(ExportCacheService::DISK)->assertMissing(app(ExportCacheService::class)->path($filename));
    }

    public function test_export_cannot_be_started_for_unreadable_ledger_define(): void
    {
        Storage::fake(ExportCacheService::DISK);
        Bus::fake();

        $user = User::factory()->create();
        $this->grantTenantAccess($user, $this->getTenant());

        // フォルダ権限を持たない利用者は、出力の開始（start）で拒否される（Issue #473）。
        $this->expectException(AuthorizationException::class);

        try {
            app(LedgerExportService::class)->start($user, $this->ledgerDefine->id, [], []);
        } finally {
            Bus::assertNothingDispatched();
        }
    }

    public function test_export_component_rejects_unreadable_ledger_define_at_mount(): void
    {
        $user = User::factory()->create();
        $this->grantTenantAccess($user, $this->getTenant());
        $this->actingAs($user);

        Livewire::test(
            LedgerExportComponent::class,
            [$this->ledgerDefine->id, [], [], $this->ledgerDefine->title]
        )->assertForbidden();
    }

    public function test_export_component_authorizes_by_id_when_passed_model_differs(): void
    {
        $readableDefine = LedgerDefine::factory()->create();
        Gate::before(fn ($user, $ability, $arguments) => $ability === 'ledgerView'
            ? (($arguments[0] ?? null)?->id === $readableDefine->id)
            : null);

        $user = User::factory()->create();
        $this->grantTenantAccess($user, $this->getTenant());
        $this->actingAs($user);

        // 読み込み済みの定義を渡せても、認可は ID の定義に掛かる（Issue #489）。
        Livewire::test(
            LedgerExportComponent::class,
            [$this->ledgerDefine->id, [], [], $this->ledgerDefine->title, $readableDefine]
        )->assertForbidden();
    }

    public function test_export_component_reuses_passed_ledger_define_without_refetch(): void
    {
        $this->actingAsLedgerViewer();
        $ledgerDefine = LedgerDefine::findOrFail($this->ledgerDefine->id);

        DB::enableQueryLog();
        Livewire::test(
            LedgerExportComponent::class,
            [$ledgerDefine->id, [], [], $ledgerDefine->title, $ledgerDefine]
        )->assertOk();
        $refetches = collect(DB::getQueryLog())
            ->filter(fn ($q) => str_contains($q['query'], 'from `ledger_defines`'));
        DB::disableQueryLog();

        // 一覧の定義ごとに取り直すと、表示する定義の数だけクエリが増える（Issue #489）。
        $this->assertCount(0, $refetches);
    }

    public function test_export_component_locks_ledger_define_id(): void
    {
        $this->actingAsLedgerViewer();
        $otherDefine = LedgerDefine::factory()->create();

        // 往復で別の定義へ差し替えて出力することはできない（Issue #473）。
        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(
            LedgerExportComponent::class,
            [$this->ledgerDefine->id, [], [], $this->ledgerDefine->title]
        )->set('ledgerDefineId', $otherDefine->id);
    }

    public function test_download_rejects_filename_of_another_ledger_define(): void
    {
        Storage::fake(ExportCacheService::DISK);
        $cacheService = app(ExportCacheService::class);
        $otherDefine = LedgerDefine::factory()->create();
        $otherFilename = $cacheService->buildFilename($otherDefine->id, [], []);
        Storage::disk(ExportCacheService::DISK)->put($cacheService->path($otherFilename), "secret\n");

        // 読める定義の ID で認可を通しても、別の定義のファイルは渡さない（Issue #473）。
        Gate::before(fn ($user, $ability) => $ability === 'ledgerView'
            && request()->route('ledgerDefineId') == $this->ledgerDefine->id ? true : null);

        $user = User::factory()->create();
        $this->grantTenantAccess($user, $this->getTenant());

        $this->actingAs($user)
            ->get(route('ledger.export.download', [
                'tenant' => $this->getTenant()->id,
                'ledgerDefineId' => $this->ledgerDefine->id,
                'filename' => $otherFilename,
            ]))
            ->assertNotFound();
    }
}
