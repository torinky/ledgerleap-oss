<?php

namespace App\Services\Ledger;

use App\Enums\WorkflowStatus;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 台帳の CSV 出力ファイルの置き場所と名前を管理する。
 *
 * 出力ファイルは公開されないディスクに置き、配信は {@see LedgerExportService::download()} だけを通す。
 * 以前は公開ディスク（`public/storage` から Web サーバーが直接配信する）に推測できる名前で置いており、
 * 認証なしで取得できた（Issue #473）。
 */
class ExportCacheService
{
    public const DISK = 'local';

    public const DIRECTORY = 'ledger-exports';

    /**
     * 一覧の検索設定（同義語、専門用語、状態の絞り込み）を、既定値を埋めた形に揃える（#485）。
     *
     * 画面から届く値なので、状態は `WorkflowStatus` にない値を捨てる。
     *
     * @param  array<string, mixed>  $options
     * @return array{use_synonym: bool, use_technical_term: bool, status: string, period?: string, owner_id?: int}
     */
    public static function normalizeOptions(array $options): array
    {
        $status = WorkflowStatus::tryFrom((string) ($options['status'] ?? ''));

        $normalized = [
            'use_synonym' => (bool) ($options['use_synonym'] ?? true),
            'use_technical_term' => (bool) ($options['use_technical_term'] ?? true),
            'status' => $status->value ?? '',
        ];

        // 期間は新一覧だけの条件。指定なしのときはキーごと省き、旧一覧の出力ファイル名（ハッシュ）を変えない。
        $period = LedgerListPeriod::normalize($options['period'] ?? '');
        if ($period !== '') {
            $normalized['period'] = $period;
        }

        // 「自分の」（#656）も新一覧だけの条件。指定なしのときはキーごと省く。
        $ownerId = (int) ($options['owner_id'] ?? 0);
        if ($ownerId > 0) {
            $normalized['owner_id'] = $ownerId;
        }

        return $normalized;
    }

    /**
     * 検索条件に基づいて一意なエクスポートファイル名を生成する
     *
     * @param  array<string, mixed>  $options  {@see normalizeOptions()}
     */
    public function buildFilename(int $ledgerDefineId, array $keywords, array $filter, array $options = []): string
    {
        $normalized = self::normalizeOptions($options);
        // 相対の期間は、解決後の日付をハッシュに入れる。名前だけだと、月をまたいでも前の月のファイルを返す。
        if (isset($normalized['period'])) {
            $normalized['period_range'] = LedgerListPeriod::rangeKey($normalized['period']);
        }
        $hash = md5(json_encode(
            [$keywords, $filter, $normalized],
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        ));

        return "ledger-export-{$ledgerDefineId}-{$hash}.csv";
    }

    /**
     * 出力ファイルがその台帳定義のものかを確かめる。
     *
     * 配信側で、認可した定義と別の定義のファイル名を指定されるのを防ぐ（Issue #473）。
     */
    public function belongsToDefine(int $ledgerDefineId, string $filename): bool
    {
        return preg_match('/\Aledger-export-'.$ledgerDefineId.'-[0-9a-f]{32}\.csv\z/', $filename) === 1;
    }

    /**
     * ディスク上の相対パス
     */
    public function path(string $filename): string
    {
        return self::DIRECTORY.'/'.$filename;
    }

    /**
     * 指定されたファイル名の出力ファイルが存在するか
     */
    public function exists(string $filename): bool
    {
        return Storage::disk(self::DISK)->exists($this->path($filename));
    }

    /**
     * 出力ファイルの最終更新時刻（UNIX 時刻）
     */
    public function lastModified(string $filename): int
    {
        return Storage::disk(self::DISK)->lastModified($this->path($filename));
    }

    /**
     * 出力ファイルを配信する。認可は呼び出し元（{@see LedgerExportService::download()}）が済ませる。
     */
    public function download(string $filename, string $downloadName): StreamedResponse
    {
        return Storage::disk(self::DISK)->download($this->path($filename), $downloadName);
    }

    /**
     * 指定された LedgerDefine の全CSVエクスポートを削除する
     */
    public function clearByLedgerDefineId(int $ledgerDefineId): void
    {
        $prefix = "ledger-export-{$ledgerDefineId}-";

        foreach (Storage::disk(self::DISK)->files(self::DIRECTORY) as $file) {
            if (str_starts_with(basename($file), $prefix)) {
                Storage::disk(self::DISK)->delete($file);
            }
        }
    }
}
