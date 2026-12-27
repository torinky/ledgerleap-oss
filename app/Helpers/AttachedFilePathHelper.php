<?php

namespace App\Helpers;

use App\Models\AttachedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

class AttachedFilePathHelper
{
    /** VLM画像ファイル名の許可パターン（ルートの where と整合させる）。 */
    public const VLM_IMAGE_NAME_PATTERN = '[A-Za-z0-9._-]+';

    /**
     * VLM画像ファイル名として保存・配信してよい名前かを判定する。
     *
     * basename() を通したうえで [A-Za-z0-9._-]+ に一致することを確認する。
     * ディレクトリ横断を防ぐため、`.`, `..` は許可しない。
     */
    public static function isValidVlmImageName(string $name): bool
    {
        $safe = basename($name);

        return $safe !== ''
            && $safe !== '.'
            && $safe !== '..'
            && preg_match('/^'.self::VLM_IMAGE_NAME_PATTERN.'$/', $safe) === 1;
    }

    /**
     * 添付ファイルの保存パスを生成します。
     *
     * @param  int  $ledgerDefineId  台帳定義ID
     * @param  string  $hashedBasename  ハッシュ化されたファイル名（拡張子含む）
     */
    public static function getAttachmentPath(int $ledgerDefineId, string $hashedBasename): string
    {
        $tenantId = tenant('id');
        if (! $tenantId) {
            Log::error('Tenant ID not found while generating attachment path.');

            return '';
        }
        $directory = 'tenants/'.$tenantId.'/Ledger/Attachments/'.$ledgerDefineId;
        // ディレクトリが存在しない場合は作成
        Storage::disk('public')->makeDirectory($directory);

        // publicディスク内の相対パスを返す
        return $directory.'/'.$hashedBasename;
    }

    /**
     * オリジナル添付ファイルの保存パスを生成します。
     *
     * @param  int  $ledgerDefineId  台帳定義ID
     * @param  string  $hashedBasename  ハッシュ化されたファイル名（拡張子含む）
     */
    public static function getOriginalAttachmentPath(int $ledgerDefineId, string $hashedBasename): string
    {
        $tenantId = tenant('id');
        if (! $tenantId) {
            Log::error('Tenant ID not found while generating original attachment path.');

            return '';
        }
        Log::info('getOriginalAttachmentPath: Tenant ID obtained: '.$tenantId); // 追加
        $directory = 'tenants/'.$tenantId.'/Ledger/Attachments/'.$ledgerDefineId.'/Originals';
        // ディレクトリが存在しない場合は作成
        Storage::disk('public')->makeDirectory($directory);

        // publicディスク内の相対パスを返す
        return $directory.'/'.$hashedBasename;
    }

    /**
     * 添付ファイルのサムネイルパスを生成します。
     *
     * @param  int  $attachedFileId  AttachedFileのID
     */
    public static function getThumbnailPath(int $attachedFileId): string
    {
        // サムネイルはAttachedFileDownloadController経由で提供されるため、
        // ここではダウンロードルートを返す。
        // 実際のサムネイルパスはコントローラ内で解決される。
        return Route::has('file.download') ? route('file.download', ['attachedFile' => $attachedFileId, 'thumbnail' => true]) : '';
    }

    /**
     * サムネイルのストレージパスを生成します。
     *
     * @param  string  $hashedBasename  ハッシュ化されたファイル名（拡張子含む）
     * @param  string|null  $tenantId  テナントID（省略時は現在のテナント）
     */
    public static function getThumbnailStoragePath(string $hashedBasename, ?string $tenantId = null): string
    {
        $tenantId = $tenantId ?? tenant('id');
        if (! $tenantId) {
            Log::error('Tenant ID not found while generating thumbnail path.');

            return '';
        }
        $directory = 'tenants/'.$tenantId.'/Ledger/thumbs';
        // ディレクトリが存在しない場合は作成
        Storage::disk('public')->makeDirectory($directory);

        // publicディスク内の相対パスを返す
        return $directory.'/'.$hashedBasename;
    }

    /**
     * VLM抽出で切り出した画像の保存パスを生成します（local ディスク）。
     *
     * サムネイルの getThumbnailStoragePath() と同じ命名と構造に揃える。
     * ディレクトリ作成は行わない（保存／読み出し側で明示的に作る）。
     *
     * @param  string  $hashedBasename  ハッシュ化されたファイル名（拡張子含む）
     * @param  string  $imageName  MinerU が出力した画像ファイル名
     * @param  int|string|null  $tenantId  テナントID（省略時は現在のテナント）
     */
    public static function getVlmImageStoragePath(string $hashedBasename, string $imageName, int|string|null $tenantId = null): string
    {
        $tenantId = $tenantId ?? tenant('id');
        if (! $tenantId) {
            Log::error('Tenant ID not found while generating vlm image path.');

            return '';
        }
        $directory = 'tenants/'.$tenantId.'/Ledger/vlm-images/'.$hashedBasename;

        return $directory.'/'.$imageName;
    }

    /**
     * attached_files に存在しない hashedbasename の VLM画像ディレクトリを削除します。
     *
     * サムネイルの cleanupOrphanedThumbnails() と同じ形で、local ディスクの
     * vlm-images/{hashedbasename} を走査する。
     *
     * @param  int|string  $tenantId  テナントID
     */
    public static function cleanupOrphanedVlmImages(int|string $tenantId): int
    {
        $baseDir = 'tenants/'.$tenantId.'/Ledger/vlm-images';
        $disk = Storage::disk('local');

        if (! $disk->exists($baseDir)) {
            return 0;
        }

        $dbHashedBasenames = AttachedFile::where('tenant_id', $tenantId)
            ->pluck('hashedbasename')
            ->toArray();

        $deleted = 0;
        $dirs = $disk->directories($baseDir);

        foreach ($dirs as $dir) {
            $hashed = basename($dir);
            if (! in_array($hashed, $dbHashedBasenames, true)) {
                $disk->deleteDirectory($dir);
                $deleted++;
            }
        }

        return $deleted;
    }

    public static function cleanupOrphanedThumbnails(int $tenantId): int
    {
        $thumbDir = 'tenants/'.$tenantId.'/Ledger/thumbs';
        $disk = Storage::disk('public');

        if (! $disk->exists($thumbDir)) {
            return 0;
        }

        $dbHashedBasenames = AttachedFile::where('tenant_id', $tenantId)
            ->pluck('hashedbasename')
            ->toArray();
        $lookup = array_flip($dbHashedBasenames);

        $deleted = 0;
        $files = $disk->files($thumbDir);

        foreach ($files as $file) {
            $basename = basename($file);
            if (! isset($lookup[$basename])) {
                $disk->delete($file);
                $deleted++;
            }
        }

        return $deleted;
    }
}
