<?php

namespace Tests\Feature\LedgerDefine;

use App\Jobs\LedgerDefine\RenderReferencePdfPages;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Services\LedgerDefine\ReferencePdfPages;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * Issue #546: 登録済み PDF のページ数・サムネイル・ページ画像の作り置き。
 */
class BackfillReferencePdfPagesCommandTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    private const PATH = 'column_files/legacy_manual.pdf';

    protected LedgerDefine $ledgerDefine;

    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('imagick')) {
            $this->markTestSkipped('Imagick extension is required.');
        }

        // 拡張があっても、Ghostscript が無い、または ImageMagick の policy が PDF を禁じている環境（CI）では読めない。
        try {
            (new \Imagick)->readImageBlob($this->pdf(1));
        } catch (\ImagickException) {
            $this->markTestSkipped('Imagick cannot read PDF in this environment.');
        }

        $this->setUpRefreshDatabaseWithTenant();
        $this->app[Kernel::class]->bootstrap();

        $tenant = $this->getTenant();
        $user = User::factory()->create();
        $folder = Folder::factory()->create(['tenant_id' => $tenant->id, 'creator_id' => $user->id]);

        Storage::fake('public');
        Queue::fake();

        $this->ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $tenant->id,
            'folder_id' => $folder->id,
            'column_define' => [
                new ColumnDefine((object) [
                    'id' => 0, 'name' => 'Column 1', 'type' => 'files', 'order' => 1,
                    'file' => ['name' => 'manual.pdf', 'path' => self::PATH, 'title' => '見本'],
                ]),
                new ColumnDefine((object) ['id' => 1, 'name' => 'Column 2', 'type' => 'text', 'order' => 2]),
            ],
        ]);
    }

    private function pdf(int $pages): string
    {
        $kids = implode(' ', array_map(fn ($i) => (3 + $i).' 0 R', range(0, $pages - 1)));
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => "<< /Type /Pages /Kids [{$kids}] /Count {$pages} >>",
        ];
        for ($i = 0; $i < $pages; $i++) {
            $objects[3 + $i] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] >>';
        }

        $out = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $n => $body) {
            $offsets[$n] = strlen($out);
            $out .= "{$n} 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($out);
        $out .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $out .= sprintf("%010d 00000 n \n", $offset);
        }
        $out .= "trailer\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";

        return $out;
    }

    private function savedFile(): array
    {
        return (array) $this->ledgerDefine->refresh()->column_define[0]->file;
    }

    #[Test]
    public function dry_run_lists_the_column_and_writes_nothing(): void
    {
        Storage::disk('public')->put(self::PATH, $this->pdf(3));

        $exitCode = Artisan::call('ledger-define:backfill-reference-pdf-pages', ['--dry-run' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('define '.$this->ledgerDefine->id.' / column 0', $output);
        $this->assertArrayNotHasKey('pages', $this->savedFile());
        Storage::disk('public')->assertMissing('thumbnails/'.self::PATH);
        Queue::assertNotPushed(RenderReferencePdfPages::class);
    }

    #[Test]
    public function it_counts_pages_makes_a_thumbnail_and_dispatches_the_render_job(): void
    {
        Storage::disk('public')->put(self::PATH, $this->pdf(3));

        $exitCode = Artisan::call('ledger-define:backfill-reference-pdf-pages');

        $this->assertSame(0, $exitCode);
        $file = $this->savedFile();
        $this->assertSame(3, $file['pages']);
        $this->assertCount(3, $file['page_urls']);
        $this->assertNotEmpty($file['thumbnail_url']);
        $this->assertSame('見本', $file['title']);
        $this->assertSame(self::PATH, $file['path']);
        Storage::disk('public')->assertExists('thumbnails/'.self::PATH);
        $this->assertSame('text', $this->ledgerDefine->column_define[1]->type);
        Queue::assertPushed(RenderReferencePdfPages::class, fn ($job) => $job->path === self::PATH && $job->pages === 3);
    }

    #[Test]
    public function it_redispatches_when_page_images_are_missing_and_does_nothing_when_complete(): void
    {
        Storage::disk('public')->put(self::PATH, $this->pdf(2));
        Artisan::call('ledger-define:backfill-reference-pdf-pages');
        Queue::assertPushed(RenderReferencePdfPages::class, 1);

        foreach ([1, 2] as $page) {
            Storage::disk('public')->put(ReferencePdfPages::pagePath(self::PATH, $page), 'x');
        }
        Queue::fake();

        Artisan::call('ledger-define:backfill-reference-pdf-pages');
        $output = Artisan::output();

        Queue::assertNotPushed(RenderReferencePdfPages::class);
        $this->assertStringContainsString('Columns to update: 0', $output);
    }

    #[Test]
    public function it_skips_a_missing_source_and_non_pdf_files(): void
    {
        Artisan::call('ledger-define:backfill-reference-pdf-pages');
        $output = Artisan::output();

        $this->assertStringContainsString('source not found', $output);
        $this->assertArrayNotHasKey('pages', $this->savedFile());
        Queue::assertNotPushed(RenderReferencePdfPages::class);
    }
}
