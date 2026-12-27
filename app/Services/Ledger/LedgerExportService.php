<?php

namespace App\Services\Ledger;

use App\Jobs\Ledger\ExportJob;
use App\Models\LedgerDefine;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 台帳の CSV 出力の認可、生成、配信を 1 か所にまとめる。
 *
 * Web（`Livewire\Ledger\Export` と `LedgerExportDownloadController`）はこのサービスだけを通す。
 * REST や MCP に出力の口を足すときも、このサービスを使えば同じ認可が掛かる。
 *
 * 出力ファイルは公開されないディスクに置く（{@see ExportCacheService}）。
 * 以前は公開ディスクに推測できる名前で置いており、認証なしで取得できた（Issue #473）。
 */
class LedgerExportService
{
    public function __construct(
        private readonly ExportCacheService $cache,
    ) {}

    /**
     * 利用者が台帳定義の台帳を読めることを確かめる。
     *
     * @throws AuthorizationException 定義のフォルダを読めない場合
     */
    public function authorize(User $user, LedgerDefine $ledgerDefine): void
    {
        Gate::forUser($user)->authorize('ledgerView', $ledgerDefine);
    }

    /**
     * 出力を開始する。同じ条件のファイルが既にあれば生成を省く。
     *
     * @param  array<int|string, mixed>  $keywords
     * @param  array<int|string, mixed>  $filter
     * @param  array<string, mixed>  $options  一覧の検索設定。{@see ExportCacheService::normalizeOptions()}
     * @return array{filename: string, batch_id: string|null}
     *
     * @throws AuthorizationException 定義のフォルダを読めない場合
     */
    public function start(User $user, int $ledgerDefineId, array $keywords, array $filter, array $options = []): array
    {
        $ledgerDefine = LedgerDefine::findOrFail($ledgerDefineId);
        $this->authorize($user, $ledgerDefine);

        $options = ExportCacheService::normalizeOptions($options);
        $filename = $this->cache->buildFilename($ledgerDefine->id, $keywords, $filter, $options);

        if ($this->cache->exists($filename)) {
            return ['filename' => $filename, 'batch_id' => null];
        }

        $columnDefines = $ledgerDefine->column_define
            ->sortBy('order')
            ->values();

        $batch = Bus::batch([
            new ExportJob($ledgerDefine->id, $keywords, $filter, $columnDefines, $filename, $options),
        ])->dispatch();

        return ['filename' => $filename, 'batch_id' => $batch->id];
    }

    /**
     * 出力済みのファイルを配信する。
     *
     * ファイル名は、認可した台帳定義のものに限る。
     * 限らないと、読める定義の ID で認可を通し、別の定義のファイル名を指定して取り出せてしまう。
     *
     * @throws AuthorizationException 定義のフォルダを読めない場合
     */
    public function download(User $user, int $ledgerDefineId, string $filename): StreamedResponse
    {
        $ledgerDefine = LedgerDefine::findOrFail($ledgerDefineId);
        $this->authorize($user, $ledgerDefine);

        if (! $this->cache->belongsToDefine($ledgerDefine->id, $filename) || ! $this->cache->exists($filename)) {
            abort(404, 'File Not Found');
        }

        return $this->cache->download($filename, $this->buildDownloadName($ledgerDefine, $filename));
    }

    /**
     * ペルソナにとって理解しやすいダウンロードファイル名を組み立てる
     *
     * 形式: 台帳名-フォルダ階層-生成日時.csv
     */
    private function buildDownloadName(LedgerDefine $ledgerDefine, string $filename): string
    {
        $generatedAt = Carbon::createFromTimestamp($this->cache->lastModified($filename))
            ->format('Y-m-d_H-i-s');

        $segments = array_filter([$ledgerDefine->title, $this->resolveFolderPath($ledgerDefine), $generatedAt]);

        return $this->sanitizeFilename(implode('-', $segments)).'.csv';
    }

    /**
     * 台帳定義が属するフォルダの階層パスを文字列で返す
     */
    private function resolveFolderPath(LedgerDefine $ledgerDefine): ?string
    {
        $folder = $ledgerDefine->folder;

        if (! $folder) {
            return null;
        }

        return $folder->ancestors->push($folder)
            ->reject(fn ($f) => $f->parent_id === null)
            ->map(fn ($f) => $f->title)
            ->implode(' › ');
    }

    /**
     * ファイル名に使用できない文字を安全な文字に置き換える
     */
    private function sanitizeFilename(string $name): string
    {
        // Windows/macOS/Linux で問題になりやすい文字を除去・置換
        $name = str_replace(['\\', '/', ':', '*', '?', '"', '<', '>', '|', "\0"], '-', $name);

        // 先頭末尾の空白・ドットを除去
        $name = trim($name, " \t\n\r\0\x0B.");

        // 連続するハイフンを1つに
        $name = preg_replace('/-+/', '-', $name);

        if ($name === '' || $name === null) {
            $name = 'ledger-export';
        }

        // 長すぎる場合は切る（OS上限を考慮）
        return Str::limit($name, 200, '');
    }
}
