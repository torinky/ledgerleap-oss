<?php

namespace App\Jobs\LedgerDefine;

use App\Services\LedgerDefine\ReferencePdfPages;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * 台帳定義の参考資料（PDF）の全ページを、幅 1280px の WebP にして作り置く（Issue #528）。
 *
 * 作ったページは既に有るものを飛ばすので、何度流しても同じ結果になる。
 * default キューのワーカーは 60 秒で打ち切るため、一度に使う時間に予算を置き、
 * 超えたら残りを新しいジョブに渡す。定義（column_define）は読み書きしない。
 * ページ数と URL は保存の時点で列の file に入っており、ここは画像を置くだけである。
 */
class RenderReferencePdfPages implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** 1 回のジョブで使う秒数。ワーカーの打ち切り 60 秒より手前で次に渡す。 */
    private const TIME_BUDGET_SECONDS = 40;

    public int $tries = 3;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $path,
        public readonly int $pages,
    ) {}

    public function handle(ReferencePdfPages $renderer): void
    {
        // sync キューや同じテナントの中から呼ばれたときは、既存の文脈を壊さないよう終わらせない
        $ownsTenancy = ! tenancy()->initialized || (string) tenant('id') !== $this->tenantId;
        if ($ownsTenancy) {
            tenancy()->initialize($this->tenantId);
        }

        try {
            $disk = Storage::disk('public');

            if (! $disk->exists($this->path)) {
                Log::info("[RenderReferencePdfPages] Source not found, skipping: {$this->path}");

                return;
            }

            $absolutePath = $disk->path($this->path);
            $startedAt = microtime(true);

            for ($page = 1; $page <= $this->pages; $page++) {
                $target = ReferencePdfPages::pagePath($this->path, $page);

                if ($disk->exists($target)) {
                    continue;
                }

                if (microtime(true) - $startedAt > self::TIME_BUDGET_SECONDS) {
                    self::dispatch($this->tenantId, $this->path, $this->pages);

                    return;
                }

                $disk->put($target, $renderer->renderPage($absolutePath, $page - 1));
            }
        } finally {
            if ($ownsTenancy) {
                tenancy()->end();
            }
        }
    }

    public function failed(\Throwable $exception): void
    {
        Log::error("[RenderReferencePdfPages] Failed for {$this->path}: {$exception->getMessage()}", ['exception' => $exception]);
    }
}
