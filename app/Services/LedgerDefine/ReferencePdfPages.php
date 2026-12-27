<?php

namespace App\Services\LedgerDefine;

use Imagick;
use ImagickException;
use RuntimeException;

/**
 * 台帳定義の参考資料（PDF）を、ページごとの WebP 画像にする（Issue #528）。
 *
 * 1 ページの幅は 72dpi で読んで求め、目標の幅になる解像度で読み直す。
 * 計測は 内部の設計メモ §8.4。
 * 画像の保存先は参考資料と同じ public ディスクの column_pages/ 以下で、配信は
 * LedgerDefineBackgroundImageController が定義の認可を通して行う。
 */
class ReferencePdfPages
{
    /** ページ画像の幅（px） */
    public const PAGE_WIDTH = 1280;

    /** 定義画面とフォームの背景に使う、1 ページ目のサムネイルの幅（px） */
    public const THUMBNAIL_WIDTH = 200;

    /** 1 つの PDF から作るページの上限。10MB の上限でも極端に多いページを許さない */
    public const MAX_PAGES = 200;

    private const WEBP_QUALITY = 80;

    public static function isPdf(?string $path): bool
    {
        return is_string($path) && strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'pdf';
    }

    /** ページ画像を置くディレクトリ（public ディスクの相対パス）。 */
    public static function directory(string $path): string
    {
        return 'column_pages/'.pathinfo($path, PATHINFO_FILENAME);
    }

    /** $page は 1 始まり。 */
    public static function pagePath(string $path, int $page): string
    {
        return self::directory($path).'/'.$page.'.webp';
    }

    /**
     * PDF のページ数を返す。読めないときは 0。上限は MAX_PAGES で切る。
     */
    public function pageCount(string $absolutePath): int
    {
        try {
            $imagick = $this->newImagick();
            $imagick->pingImage($absolutePath);
            $count = $imagick->getNumberImages();
            $imagick->clear();
        } catch (ImagickException) {
            return 0;
        }

        return min($count, self::MAX_PAGES);
    }

    /**
     * 1 ページを WebP のバイト列にする。
     *
     * @param  int  $pageIndex  0 始まり
     */
    public function renderPage(string $absolutePath, int $pageIndex, int $width = self::PAGE_WIDTH): string
    {
        $source = $absolutePath.'['.$pageIndex.']';

        $probe = $this->newImagick();
        $probe->setResolution(72, 72);
        $probe->readImage($source);
        $baseWidth = max(1, $probe->getImageWidth());
        $probe->clear();

        $density = 72 * $width / $baseWidth;

        $image = $this->newImagick();
        $image->setResolution($density, $density);
        $image->readImage($source);
        $image->setImageBackgroundColor('white');
        $image->setImageAlphaChannel(Imagick::ALPHACHANNEL_REMOVE);
        $image->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
        $image->setImageFormat('webp');
        $image->setImageCompressionQuality(self::WEBP_QUALITY);
        $bytes = $image->getImageBlob();
        $image->clear();

        return $bytes;
    }

    private function newImagick(): Imagick
    {
        if (! extension_loaded('imagick')) {
            throw new RuntimeException('Imagick extension is not loaded.');
        }

        return new Imagick;
    }
}
