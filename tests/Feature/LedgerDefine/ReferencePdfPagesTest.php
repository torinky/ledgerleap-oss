<?php

namespace Tests\Feature\LedgerDefine;

use App\Jobs\LedgerDefine\RenderReferencePdfPages;
use App\Livewire\LedgerDefine\ModifyColumn;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Services\LedgerDefine\ReferencePdfPages;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\GrantsLedgerDefineEdit;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * Issue #528: 参考資料の PDF を、1 ページ目のサムネイルと全ページの WebP にする。
 */
class ReferencePdfPagesTest extends TestCase
{
    use GrantsLedgerDefineEdit;
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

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
        $tenant = $this->getTenant();
        $user = User::factory()->create();
        $this->actingAs($user);

        $folder = Folder::factory()->create(['tenant_id' => $tenant->id, 'creator_id' => $user->id]);
        $this->grantLedgerDefineEdit($user, $folder);
        $this->ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $tenant->id,
            'folder_id' => $folder->id,
            'column_define' => [
                new ColumnDefine((object) ['id' => 0, 'name' => 'Column 1', 'type' => 'files', 'order' => 1]),
            ],
        ]);

        Storage::fake('public');
    }

    /** ページ数を指定した、最小の PDF を作る。 */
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

    private function upload(string $content, string $name = 'manual.pdf'): Testable
    {
        return Livewire::test(ModifyColumn::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('columnUploadedFile.0', UploadedFile::fake()->createWithContent($name, $content))
            ->call('save')
            ->assertHasNoErrors();
    }

    private function savedFile(): array
    {
        return (array) $this->ledgerDefine->refresh()->column_define[0]->file;
    }

    #[Test]
    public function pdf_upload_keeps_page_count_and_page_urls_and_makes_a_first_page_thumbnail(): void
    {
        Queue::fake();

        $this->upload($this->pdf(3));
        $file = $this->savedFile();

        $this->assertSame(3, $file['pages']);
        $this->assertCount(3, $file['page_urls']);
        $this->assertStringContainsString('page=2', $file['page_urls'][1]);
        $this->assertNotEmpty($file['thumbnail_url']);

        $thumbnail = Storage::disk('public')->get('thumbnails/'.$file['path']);
        $this->assertSame('RIFF', substr($thumbnail, 0, 4));
        $image = new \Imagick;
        $image->readImageBlob($thumbnail);
        $this->assertSame(ReferencePdfPages::THUMBNAIL_WIDTH, $image->getImageWidth());

        Queue::assertPushed(RenderReferencePdfPages::class, fn ($job) => $job->path === $file['path'] && $job->pages === 3);
    }

    #[Test]
    public function the_job_renders_every_page_as_1280px_webp(): void
    {
        Queue::fake();
        $this->upload($this->pdf(2));
        $file = $this->savedFile();

        (new RenderReferencePdfPages((string) $this->getTenant()->id, $file['path'], 2))
            ->handle(app(ReferencePdfPages::class));

        foreach ([1, 2] as $page) {
            $bytes = Storage::disk('public')->get(ReferencePdfPages::pagePath($file['path'], $page));
            $image = new \Imagick;
            $image->readImageBlob($bytes);
            $this->assertSame('WEBP', $image->getImageFormat());
            $this->assertSame(ReferencePdfPages::PAGE_WIDTH, $image->getImageWidth());
        }
    }

    #[Test]
    public function the_job_skips_pages_that_already_exist(): void
    {
        Queue::fake();
        $this->upload($this->pdf(2));
        $file = $this->savedFile();
        $existing = ReferencePdfPages::pagePath($file['path'], 1);
        Storage::disk('public')->put($existing, 'keep');

        (new RenderReferencePdfPages((string) $this->getTenant()->id, $file['path'], 2))
            ->handle(app(ReferencePdfPages::class));

        $this->assertSame('keep', Storage::disk('public')->get($existing));
        Storage::disk('public')->assertExists(ReferencePdfPages::pagePath($file['path'], 2));
    }

    #[Test]
    public function deleting_the_file_removes_thumbnail_and_page_images(): void
    {
        Queue::fake();
        $this->upload($this->pdf(2));
        $file = $this->savedFile();
        Storage::disk('public')->put(ReferencePdfPages::pagePath($file['path'], 1), 'x');

        Livewire::test(ModifyColumn::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->call('deleteFile', 0);

        Storage::disk('public')->assertMissing($file['path']);
        Storage::disk('public')->assertMissing('thumbnails/'.$file['path']);
        Storage::disk('public')->assertMissing(ReferencePdfPages::pagePath($file['path'], 1));
        $this->assertSame([], $this->savedFile());
    }

    #[Test]
    public function title_and_note_are_saved_and_survive_a_replacement(): void
    {
        Queue::fake();
        $this->upload($this->pdf(1));

        $component = Livewire::test(ModifyColumn::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('columns.0.file.title', '見積書の見本')
            ->set('columns.0.file.note', '2ページ目に印を押す')
            ->call('save')
            ->assertHasNoErrors();

        $file = $this->savedFile();
        $this->assertSame('見積書の見本', $file['title']);
        $this->assertSame('2ページ目に印を押す', $file['note']);

        $component
            ->set('columnUploadedFile.0', UploadedFile::fake()->createWithContent('new.pdf', $this->pdf(2)))
            ->call('save');

        $file = $this->savedFile();
        $this->assertSame('new.pdf', $file['name']);
        $this->assertSame(2, $file['pages']);
        $this->assertSame('見積書の見本', $file['title']);
    }

    #[Test]
    public function title_longer_than_100_characters_is_rejected(): void
    {
        Queue::fake();
        $this->upload($this->pdf(1));

        Livewire::test(ModifyColumn::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('columns.0.file.title', str_repeat('あ', 101))
            ->call('save')
            ->assertHasErrors(['columns.0.file.title']);
    }

    #[Test]
    public function unreadable_pdf_does_not_break_the_screen_and_has_no_thumbnail(): void
    {
        Queue::fake();
        $this->upload('%PDF-1.4 not really a pdf', 'broken.pdf');
        $file = $this->savedFile();

        $this->assertEmpty($file['thumbnail_url']);
        $this->assertSame(0, $file['pages']);
        Queue::assertNotPushed(RenderReferencePdfPages::class);

        Livewire::test(ModifyColumn::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertStatus(200);
    }

    #[Test]
    public function the_controller_serves_a_rendered_page_and_404s_for_missing_or_out_of_range_pages(): void
    {
        Queue::fake();
        // 認可の判定そのものは LedgerDefinePolicy の試験が担う。ここは配信するファイルの選び方を見る
        Gate::before(fn () => true);
        $this->allowTenantAccess($this->getTenant());
        $this->upload($this->pdf(2));
        $file = $this->savedFile();

        $url = fn (int $page) => route('ledgerDefine.background-image', [
            'tenant' => $this->getTenant()->id,
            'ledgerDefineId' => $this->ledgerDefine->id,
            'columnId' => 0,
            'page' => $page,
        ]);

        $this->get($url(1))->assertNotFound();

        (new RenderReferencePdfPages((string) $this->getTenant()->id, $file['path'], 2))
            ->handle(app(ReferencePdfPages::class));

        $this->get($url(1))->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->get($url(3))->assertNotFound();
    }

    #[Test]
    public function the_screen_shows_the_reference_image_wording_page_badge_and_title_inputs(): void
    {
        Queue::fake();
        $this->upload($this->pdf(3));

        Livewire::test(ModifyColumn::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertSee(__('ledger.column.reference_file_pages', ['count' => 3]))
            ->assertSee(__('ledger.column.reference_file_title'))
            ->assertSee(__('ledger.column.reference_file_note'))
            ->assertSee('thumbnail=1', false)
            ->assertDontSee('背景画像');
    }

    #[Test]
    public function the_screen_falls_back_to_a_pdf_icon_when_no_thumbnail_exists(): void
    {
        Queue::fake();
        $this->upload('%PDF-1.4 not really a pdf', 'broken.pdf');

        Livewire::test(ModifyColumn::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->assertSeeHtml('fa-file-pdf')
            ->assertDontSeeHtml('thumbnail=1');
    }

    #[Test]
    public function replacing_removes_the_previous_file_and_its_pages_only_after_the_definition_is_saved(): void
    {
        Queue::fake();
        $this->upload($this->pdf(2));
        $old = $this->savedFile();
        Storage::disk('public')->put(ReferencePdfPages::pagePath($old['path'], 1), 'old');

        $component = Livewire::test(ModifyColumn::class, ['ledgerDefineId' => $this->ledgerDefine->id])
            ->set('columnUploadedFile.0', UploadedFile::fake()->createWithContent('manual.pdf', $this->pdf(1)))
            ->set('columns.0.file.title', str_repeat('あ', 101))
            ->call('save')
            ->assertHasErrors(['columns.0.file.title']);

        // 保存に失敗したあいだは、保存済みの定義が指す前のファイルが残る
        Storage::disk('public')->assertExists($old['path']);
        Storage::disk('public')->assertExists(ReferencePdfPages::pagePath($old['path'], 1));
        $this->assertSame($old['path'], $this->savedFile()['path']);

        $component->set('columns.0.file.title', '')->call('save')->assertHasNoErrors();

        $new = $this->savedFile();
        $this->assertNotSame($old['path'], $new['path']);
        Storage::disk('public')->assertExists($new['path']);
        Storage::disk('public')->assertMissing($old['path']);
        Storage::disk('public')->assertMissing('thumbnails/'.$old['path']);
        Storage::disk('public')->assertMissing(ReferencePdfPages::pagePath($old['path'], 1));
        Queue::assertPushed(RenderReferencePdfPages::class, fn ($job) => $job->path === $new['path']);
    }

    #[Test]
    public function saving_twice_does_not_store_the_same_upload_again(): void
    {
        Queue::fake();
        $component = $this->upload($this->pdf(1));
        $first = $this->savedFile()['path'];

        $component->call('save');

        $this->assertSame($first, $this->savedFile()['path']);
        Storage::disk('public')->assertExists($first);
    }

    #[Test]
    public function the_controller_denies_page_images_to_a_user_without_update_permission(): void
    {
        Queue::fake();
        $this->allowTenantAccess($this->getTenant());
        $this->upload($this->pdf(1));
        $file = $this->savedFile();
        Storage::disk('public')->put(ReferencePdfPages::pagePath($file['path'], 1), 'x');
        // 上げた人とは別の、定義の更新の権限を持たない利用者で取りに行く
        $this->actingAs(User::factory()->create());

        $this->get(route('ledgerDefine.background-image', [
            'tenant' => $this->getTenant()->id,
            'ledgerDefineId' => $this->ledgerDefine->id,
            'columnId' => 0,
            'page' => 1,
        ]))->assertForbidden();
    }
}
