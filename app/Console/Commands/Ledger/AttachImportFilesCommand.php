<?php

namespace App\Console\Commands\Ledger;

use App\Enums\LedgerImportStatus;
use App\Models\LedgerImportRun;
use App\Models\Tenant;
use App\Observers\LedgerObserver;
use App\Services\Ledger\ExportCacheService;
use App\Services\Ledger\LedgerImportAttachmentAttacher;
use App\Services\Ledger\LedgerImportNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use RuntimeException;

/**
 * CSV 取り込みの添付待ちを、管理者が置いたフォルダのファイルで片付ける（#498 スプリント 4c、§2.9）。
 *
 * 置き場は `imports/attach/{tenant_id}/{ledger_import_id}`（ディスク 'local' の中）の直下。
 * テナントを引数に取る理由は RestoreLedgerDefineCommand と同じで、artisan コマンドが HTTP の
 * ミドルウェアを通らず BelongsToTenant が働かないためである。引数のテナントを初期化してから取り込みを引くので、
 * 別のテナントの取り込みは見つからない扱いになり、そのフォルダも読まない。
 */
class AttachImportFilesCommand extends Command
{
    protected $signature = 'ledger-import:attach-files
        {tenant : テナント ID}
        {import : 取り込みの番号（画面の取り込み結果と履歴に出る）}
        {--dry-run : 何も書かずに突き合わせの結果だけを表示する}
        {--by= : 実行者の識別子（依頼元とのやり取りで使う名前・メールアドレスなど）}';

    protected $description = 'CSV 取り込みの添付待ちを、置き場のフォルダのファイルで添付する';

    public function handle(LedgerImportAttachmentAttacher $attacher, LedgerImportNotifier $notifier, ExportCacheService $exportCache): int
    {
        $operator = $this->option('by');

        if (empty($operator)) {
            // このコマンドは Laravel の認可を経由しない（実行できること自体がサーバへ入れる者に限られる）。
            // 記録の実効性はここで担保する。--by が無いと、活動記録を見ても誰が実行したかを追えない。
            $this->error('--by=<実行者の識別子> を指定してください。');

            return self::FAILURE;
        }

        $tenant = Tenant::find($this->argument('tenant'));

        if (! $tenant) {
            $this->error("テナント [{$this->argument('tenant')}] が見つかりません。");

            return self::FAILURE;
        }

        return $tenant->run(fn () => $this->attach($attacher, $notifier, $exportCache, (string) $operator));
    }

    private function attach(LedgerImportAttachmentAttacher $attacher, LedgerImportNotifier $notifier, ExportCacheService $exportCache, string $operator): int
    {
        $import = LedgerImportRun::find((int) $this->argument('import'));

        if (! $import) {
            $this->error("取り込み [{$this->argument('import')}] がこのテナントにありません。");

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        // 取り込みの書き込み（行ごとの更新）と、このコマンドの書き込みが同じレコードで交互に入ると、
        // どちらかの更新が失われうる。同じ台帳定義に進行中の取り込みがあれば止める（--dry-run も同じ）。
        if ($dryRun) {
            if ($this->importInProgress($import)) {
                return $this->failInProgress();
            }

            return $this->runAttach($import, $attacher, $notifier, $exportCache, $operator, true);
        }

        // 取り込みの入口（Import::createRunUnderLock）と同じ鍵を、コマンドの実行中ずっと持つ。
        // 入口は鍵の中で確認と作成を行う。鍵を取ってから確認すれば、確認の後に新しい取り込みが
        // 作られる隙間が無い（確認が先だと、通った直後に作られた取り込みと書き込みが交互に入る）。
        $lock = Cache::lock('ledger-import:'.$import->ledger_define_id, 3600);
        if (! $lock->get()) {
            $this->error('この台帳定義で別の取り込みの作成かコマンドが動いています。少し待ってから、もう一度実行してください。');

            return self::FAILURE;
        }

        if ($this->importInProgress($import)) {
            $lock->release();

            return $this->failInProgress();
        }

        try {
            return $this->runAttach($import, $attacher, $notifier, $exportCache, $operator, false);
        } finally {
            $lock->release();
        }
    }

    private function importInProgress(LedgerImportRun $import): bool
    {
        return LedgerImportRun::query()
            ->where('ledger_define_id', $import->ledger_define_id)
            ->whereIn('status', [LedgerImportStatus::QUEUED, LedgerImportStatus::RUNNING])
            ->exists();
    }

    private function failInProgress(): int
    {
        $this->error('この台帳定義への取り込みが進行中です。完了を待ってから、もう一度実行してください。');

        return self::FAILURE;
    }

    private function runAttach(LedgerImportRun $import, LedgerImportAttachmentAttacher $attacher, LedgerImportNotifier $notifier, ExportCacheService $exportCache, string $operator, bool $dryRun): int
    {
        try {
            // レコードごとのエクスポートのキャッシュ破棄は止め、下で定義ごとに 1 回だけ破棄する。
            $result = LedgerObserver::withoutExportCacheClear(fn () => $attacher->attach($import, $dryRun));
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->report($result, $dryRun);

        $failure = $result['failure'];
        if ($failure !== null) {
            $this->error("途中で失敗しました。それまでに片付いた分は確定しています。同じコマンドをもう一度実行してください: {$failure}");
        }

        if ($dryRun) {
            $this->info('--dry-run のため、何も書いていません。');

            return $failure === null ? self::SUCCESS : self::FAILURE;
        }

        if ($result['versions'] > 0) {
            // エクスポートは定義ごとに 1 つのキャッシュを持つ。添付を足したレコードを含むため 1 回破棄する。
            $exportCache->clearByLedgerDefineId((int) $import->ledger_define_id);
        }

        $resolved = $result['attached'] + $result['reused'] + $result['already_attached'];
        $remaining = count($result['missing']) + count($result['duplicate']);

        activity()
            ->performedOn($import)
            ->event('import_attach_files')
            ->withProperties([
                'operator' => $operator,
                'ledger_import_id' => $import->id,
                'attached' => $resolved,
                'created' => $result['attached'],
                'reused' => $result['reused'],
                'already_attached' => $result['already_attached'],
                'missing' => count($result['missing']),
                'duplicate' => count($result['duplicate']),
                'skipped_records' => $result['skipped_records'],
                'versions' => $result['versions'],
                'failure' => $failure,
            ])
            ->log(__('ledger.activity.event.import_attach_files'));

        if ($resolved > 0) {
            $notifier->notifyAttachFilesCompleted($import, $resolved, $remaining);
        }

        return $failure === null ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function report(array $result, bool $dryRun): void
    {
        $verb = $dryRun ? '添付できる見込み' : '添付した';

        $this->line("置き場: storage/app/{$result['folder']}（ファイル {$result['files']}件）");
        if ($result['subfolders'] > 0) {
            $this->warn("サブフォルダが {$result['subfolders']}件あります。サブフォルダの中は読みません。ファイルは直下へ移してください。");
        }
        if ($result['ignored_entries'] > 0) {
            $this->line("ドットで始まるファイルとシンボリックリンク {$result['ignored_entries']}件は無視しました。");
        }
        $this->line("対象の添付待ち: {$result['targets']}件");

        if ($dryRun) {
            foreach ($result['rows'] as $row) {
                $this->line(sprintf('  レコード %d 列 %d  %s  %s', $row['ledger_id'], $row['column_id'], $row['filename'], $row['outcome']));
            }
        }

        $this->info("{$verb}: {$result['attached']}件、複製元から付け直した: {$result['reused']}件、画面で先に添付済み: {$result['already_attached']}件");

        foreach ($result['missing'] as $missing) {
            $reason = $missing['reason'] === 'source_gone' ? '複製元が消えています' : 'ファイルがありません';
            $this->warn("  見つかりません（{$reason}）: レコード {$missing['ledger_id']}  {$missing['filename']}");
        }
        foreach ($result['duplicate'] as $duplicate) {
            $this->warn("  名前が重なっています（大文字小文字の違いなど）: レコード {$duplicate['ledger_id']}  {$duplicate['filename']}");
        }
        if ($result['skipped_records'] > 0) {
            $this->warn("取り込みの後に消えたレコードの添付待ち {$result['skipped_records']}件は、状態を変えずに飛ばしました。");
        }
        if (! $dryRun) {
            $this->line("版を作ったレコード: {$result['versions']}件");
        }
    }
}
