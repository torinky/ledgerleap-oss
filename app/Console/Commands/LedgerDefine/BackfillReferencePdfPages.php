<?php

namespace App\Console\Commands\LedgerDefine;

use App\Helpers\LedgerDefineBackgroundImageUrlHelper;
use App\Jobs\LedgerDefine\RenderReferencePdfPages;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Services\LedgerDefine\ReferencePdfPages;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * 登録済みの PDF の参考資料に、ページ数とページ画像とサムネイルを作り置く（Issue #546）。
 *
 * #528 より前に登録した PDF の列には file.pages が無く、ページ画像も無い。
 * ページ画像の生成が失敗したままの列も、同じ手順でやり直せる。何度流しても同じ結果になる。
 */
class BackfillReferencePdfPages extends Command
{
    protected $signature = 'ledger-define:backfill-reference-pdf-pages
                            {--dry-run : 変える列を一覧するだけで、書き込まない}';

    protected $description = '登録済みの PDF の参考資料に、ページ数・サムネイル・ページ画像を作り置く（マルチテナント対応）';

    public function handle(ReferencePdfPages $renderer): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $changed = 0;

        foreach (Tenant::all() as $tenant) {
            $changed += $tenant->run(fn () => $this->processTenant((string) $tenant->id, $renderer, $dryRun));
        }

        $this->info(($dryRun ? '[dry-run] ' : '')."Columns to update: {$changed}");

        return Command::SUCCESS;
    }

    private function processTenant(string $tenantId, ReferencePdfPages $renderer, bool $dryRun): int
    {
        $disk = Storage::disk('public');
        $changed = 0;

        foreach (LedgerDefine::query()->get() as $define) {
            foreach ($define->column_define ?? [] as $column) {
                $file = (array) ($column->file ?? []);
                $path = $file['path'] ?? null;

                if (! ReferencePdfPages::isPdf($path)) {
                    continue;
                }

                $label = "tenant {$tenantId} / define {$define->id} / column {$column->id}";

                if (! $disk->exists($path)) {
                    $this->warn("{$label}: source not found, skipped ({$path})");

                    continue;
                }

                $pages = (int) ($file['pages'] ?? 0);
                $needsCount = $pages <= 0;
                if ($needsCount) {
                    $pages = $renderer->pageCount($disk->path($path));
                    if ($pages <= 0) {
                        $this->warn("{$label}: page count unreadable, skipped ({$path})");

                        continue;
                    }
                }

                $needsThumbnail = ! $disk->exists('thumbnails/'.$path);
                $needsRender = $this->hasMissingPage($path, $pages);
                $needsUrls = empty($file['thumbnail_url']) || empty($file['page_urls']);

                if (! $needsCount && ! $needsThumbnail && ! $needsRender && ! $needsUrls) {
                    continue;
                }

                $changed++;
                $what = array_keys(array_filter([
                    'pages' => $needsCount,
                    'thumbnail' => $needsThumbnail,
                    'page images' => $needsRender,
                    'urls' => $needsUrls,
                ]));
                $this->line("{$label}: ".implode(', ', $what)." ({$path}, {$pages} pages)");

                if ($dryRun) {
                    continue;
                }

                if ($needsThumbnail) {
                    $this->createThumbnail($renderer, $path);
                }

                $this->writeFile($define->id, (int) $column->id, $path, $pages, $tenantId);

                if ($needsRender) {
                    RenderReferencePdfPages::dispatch($tenantId, $path, $pages);
                }
            }
        }

        return $changed;
    }

    private function hasMissingPage(string $path, int $pages): bool
    {
        $disk = Storage::disk('public');

        for ($page = 1; $page <= $pages; $page++) {
            if (! $disk->exists(ReferencePdfPages::pagePath($path, $page))) {
                return true;
            }
        }

        return false;
    }

    /** 1 ページ目をサムネイルにする。作れないときは作らない（画面が PDF のアイコンで代える）。 */
    private function createThumbnail(ReferencePdfPages $renderer, string $path): void
    {
        $disk = Storage::disk('public');

        try {
            $disk->put(
                'thumbnails/'.$path,
                $renderer->renderPage($disk->path($path), 0, ReferencePdfPages::THUMBNAIL_WIDTH),
            );
        } catch (\Throwable $e) {
            Log::warning("[BackfillReferencePdfPages] PDF thumbnail failed for {$path}: {$e->getMessage()}");
            $this->warn("thumbnail failed: {$path}");
        }
    }

    /**
     * 定義の保存は column_define 全体の置き換えになるため、書く直前に読み直し、
     * 対象の列の file だけを差し替える。読み直した時点でファイルが変わっていたら書かない。
     */
    private function writeFile(int $defineId, int $columnId, string $path, int $pages, string $tenantId): void
    {
        $define = LedgerDefine::query()->find($defineId);
        $columns = $define?->column_define;
        $column = $columns?->get($columnId);

        if (! $column || (((array) $column->file)['path'] ?? null) !== $path) {
            $this->warn("define {$defineId} column {$columnId}: changed meanwhile, skipped");

            return;
        }

        $file = (array) $column->file;
        $file['pages'] = $pages;
        $file['url'] = LedgerDefineBackgroundImageUrlHelper::downloadUrl($defineId, $columnId, $tenantId);
        $file['thumbnail_url'] = Storage::disk('public')->exists('thumbnails/'.$path)
            ? LedgerDefineBackgroundImageUrlHelper::thumbnailUrl($defineId, $columnId, $tenantId)
            : null;
        $file['page_urls'] = LedgerDefineBackgroundImageUrlHelper::pageUrls($defineId, $columnId, $pages, $tenantId);

        $column->file = $file;
        $define->column_define = $columns;
        $define->save();
    }
}
