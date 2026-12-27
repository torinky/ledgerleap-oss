<?php

namespace App\Services\Ledger;

use App\Imports\LedgerImport;
use App\Models\LedgerDefine;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 「確認結果の CSV」の置き場、受け取り、片付け（#633、IM-B06）。
 *
 * ファイルは既存の書き出し（ExportCacheService）と同じ、公開しないディスクに置く。名前は確認の ID（乱数）だけにする。
 * 受け取れるのは、確認の記録（LedgerImportPreflightStore）が残っている間の、確認した本人だけである。
 * 記録の鍵にテナント、定義、利用者が入るので、ほかの人やテナントの ID では記録が見つからない。
 *
 * 権限は作った時でなく、受け取る時に判定し直す。確認の後に権限を外された人へ、作り置きの値を渡さないため。
 */
class LedgerImportCheckCsv
{
    public const DISK = 'local';

    public const DIRECTORY = 'ledger-import-checks';

    public function __construct(private readonly LedgerImportPreflightStore $store) {}

    public function open(string $checkId): LedgerImportCheckCsvWriter
    {
        Storage::disk(self::DISK)->makeDirectory(self::DIRECTORY);

        return new LedgerImportCheckCsvWriter(Storage::disk(self::DISK)->path($this->path($checkId)));
    }

    public function delete(string $checkId): void
    {
        Storage::disk(self::DISK)->delete($this->path($checkId));
    }

    /**
     * 確認を捨てる。記録を先に消すので、確認がまだ動いていれば、ジョブが終わる時に自分のファイルを消す。
     *
     * @param  array<string, mixed>  $binding  {@see LedgerImportPreflightStore::binding()}
     */
    public function discard(string $checkId, array $binding): void
    {
        $this->store->forget($checkId, $binding);
        $this->delete($checkId);
    }

    /**
     * 確認結果の CSV を渡し、活動履歴に残す。履歴には件数だけを残し、値は残さない。
     *
     * @throws AuthorizationException 取り込みか閲覧の権限が、今は無い場合
     */
    public function download(User $user, int $ledgerDefineId, string $checkId): StreamedResponse
    {
        $ledgerDefine = LedgerDefine::query()->findOrFail($ledgerDefineId);
        $record = $this->store->find($checkId, (string) $ledgerDefine->tenant_id, (int) $ledgerDefine->id, (int) $user->id);
        $csv = $record['result']['check_csv'] ?? null;

        if (($record['status'] ?? null) !== LedgerImportPreflightStore::STATUS_DONE || $csv === null) {
            abort(404);
        }

        $abilities = LedgerImport::abilitiesFor((int) $record['binding']['mode']);
        if ($abilities === null) {
            abort(403);
        }
        $gate = Gate::forUser($user);
        foreach ($abilities as $ability) {
            $gate->authorize($ability, $ledgerDefine);
        }
        // 台帳を読めないまま確認した人の CSV には、値が入っていない。値を含むときだけ、今も読めることを求める。
        if ($csv['has_values']) {
            $gate->authorize('ledgerView', $ledgerDefine);
        }

        if (! Storage::disk(self::DISK)->exists($this->path($checkId))) {
            abort(404);
        }

        activity()
            ->performedOn($ledgerDefine)
            ->causedBy($user)
            ->event('import_check_downloaded')
            ->withProperties(['ledger_define_id' => $ledgerDefine->id, 'count' => $csv['records']])
            ->log(__('ledger.activity.event.import_check_downloaded'));

        $name = __('ledger.import_drawer.check_csv_filename', [
            'title' => str_replace(['\\', '/', ':', '*', '?', '"', '<', '>', '|', '%', "\0"], '-', (string) $ledgerDefine->title),
            'time' => now()->format('Y-m-d_H-i-s'),
        ]);

        return Storage::disk(self::DISK)->download($this->path($checkId), $name, ['Cache-Control' => 'no-store, private']);
    }

    /**
     * 期限（確認の記録と同じ長さ）を過ぎたファイルを消し、消した数を返す。
     */
    public function prune(): int
    {
        $disk = Storage::disk(self::DISK);
        $deleted = 0;

        foreach ($disk->files(self::DIRECTORY) as $file) {
            // 並んで動く確認や片付けが先に消していたら、飛ばす。
            if ($disk->exists($file) && $disk->lastModified($file) <= now()->timestamp - LedgerImportPreflightStore::TTL_SECONDS && $disk->delete($file)) {
                $deleted++;
            }
        }

        return $deleted;
    }

    private function path(string $checkId): string
    {
        if (preg_match('/\A[A-Za-z0-9-]+\z/', $checkId) !== 1) {
            throw new \InvalidArgumentException('確認の ID の形が正しくありません。');
        }

        return self::DIRECTORY.'/'.$checkId.'.csv';
    }
}
