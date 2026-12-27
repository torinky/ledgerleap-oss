<?php

namespace App\Imports\Readers;

use Maatwebsite\Excel\Filters\ChunkReadFilter;
use PhpOffice\PhpSpreadsheet\Calculation\Calculation;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Shared\StringHelper;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

/**
 * Laravel Excel のチャンク読み取り（WithChunkReading）で CSV を読むときの、行数の 2 乗の費用をなくす。
 *
 * 標準の PhpSpreadsheet の CSV リーダー（Csv::loadIntoExisting）は、チャンクごとにファイルの先頭から末尾まで
 * 全行を走査する。読み取りフィルター（ChunkReadFilter）は範囲外のセルを捨てるだけで、ループを止めない。
 * 範囲外の行にも、全セルに型の変換が走る。チャンクが N/1000 個、各チャンクが N 行を走査するので、
 * 読み取りは N の 2 乗で伸びる（10 万行で約 150 秒、内部の設計メモ）。
 *
 * このクラスは、チャンクの範囲内の行を標準と同じ処理で読み、範囲外の行は読み飛ばす。
 * 範囲の終わりでループを止める。直前のチャンクが終わった位置を覚えておき、次のチャンクはそこから読み始める
 * （同じプロセスで順に読む場合。キューのジョブのようにプロセスが違うと、レコードを数えて読み飛ばす）。
 *
 * 標準と同じ結果を保つため、次の場合は標準の実装に任せる。
 * - 読み取りフィルターが ChunkReadFilter でない（チャンク読みでない）。
 * - 文字コードが UTF-8 でない、または UTF-16 / UTF-32 の BOM がある（全体を変換して読む標準の経路）。
 *
 * 覚えた位置の鍵は、パス、inode、大きさ、更新時刻（秒）、読み方の設定である。
 * Laravel Excel が読む一時ファイル（名前がランダムで、読み取り中に書き換えない）を前提にしている。
 * 同じ秒のうちに同じ大きさで書き換えるファイルを、同じパスで続けて読む使い方は想定しない。
 *
 * 標準のリーダーとの対応は phpoffice/phpspreadsheet 1.30.7 の Csv::loadStringOrFile2() に合わせてある。
 * 上げたときは tests/Unit/Imports/ChunkedCsvReaderEquivalenceTest が標準との差を検知する。
 * AppServiceProvider が IOFactory の 'Csv' にこのクラスを登録する。
 */
class ChunkedCsvReader extends Csv
{
    private const OFFSET_CACHE_LIMIT = 8;

    /**
     * 直前のチャンクの終わりの位置。ファイルの識別 → [次の開始行 => バイト位置]。
     *
     * @var array<string, array<int, int>>
     */
    private static array $offsets = [];

    /**
     * 読んだレコードの数と、覚えた位置から読み始めた回数。試験が「範囲外を読んでいない」ことを数で確かめる。
     *
     * @var array{records: int, seeks: int}
     */
    private static array $stats = ['records' => 0, 'seeks' => 0];

    /**
     * 改行の自動判定の設定（標準の Csv::setTestAutoDetect() と同じ。標準側は private で読めないため写す）。
     */
    private bool $autoDetectLineEndings = true;

    public function setTestAutoDetect(bool $value): static
    {
        $this->autoDetectLineEndings = $value;

        return parent::setTestAutoDetect($value);
    }

    public function loadIntoExisting(string $filename, Spreadsheet $spreadsheet): Spreadsheet
    {
        $bounds = $this->chunkBounds();
        if ($bounds === null || ! $this->readsAsPlainUtf8($filename)) {
            return parent::loadIntoExisting($filename, $spreadsheet);
        }

        // Deprecated in Php8.1。標準と同じく、CR だけの改行も行として読めるようにする。
        $iniset = $this->autoDetectLineEndings ? @ini_set('auto_detect_line_endings', '1') : null;

        try {
            $this->loadChunk($filename, $spreadsheet, ...$bounds);
        } finally {
            if (is_string($iniset)) {
                @ini_set('auto_detect_line_endings', $iniset);
            }
        }

        return $spreadsheet;
    }

    /**
     * 追加のチャンク読みの記憶を捨てる（試験用）。
     */
    public static function forgetOffsets(): void
    {
        self::$offsets = [];
    }

    /**
     * @return array{records: int, seeks: int}
     */
    public static function stats(): array
    {
        return self::$stats;
    }

    public static function resetStats(): void
    {
        self::$stats = ['records' => 0, 'seeks' => 0];
    }

    /**
     * @return array{0: int, 1: int, 2: int}|null 見出しの行、開始行、終了行（含まない）。チャンク読みでなければ null
     */
    private function chunkBounds(): ?array
    {
        $filter = $this->readFilter;
        if (! $filter instanceof ChunkReadFilter) {
            return null;
        }

        return (function (): array {
            return [$this->headingRow, $this->startRow, $this->endRow];
        })->call($filter);
    }

    private function readsAsPlainUtf8(string $filename): bool
    {
        if ($this->getInputEncoding() !== 'UTF-8') {
            return false;
        }

        $encoding = self::guessEncodingBom($filename);

        return $encoding === '' || $encoding === 'UTF-8';
    }

    private function loadChunk(string $filename, Spreadsheet $spreadsheet, int $headingRow, int $startRow, int $endRow): void
    {
        $this->openFile($filename);
        $fileHandle = $this->fileHandle;

        // 標準と同じ手順で BOM と区切り文字を決める。
        $this->skipBOM();
        $this->checkSeparator();
        $this->inferSeparator();

        while ($spreadsheet->getSheetCount() <= $this->getSheetIndex()) {
            $spreadsheet->createSheet();
        }
        $sheet = $spreadsheet->setActiveSheetIndex($this->getSheetIndex());

        $delimiter = $this->getDelimiter() ?? '';
        $enclosure = $this->getEnclosure();
        $escape = $this->getEscapeCharacter();
        $contiguous = $this->getContiguous();
        $preserveNullString = $this->getPreserveNullString();

        $valueBinder = Cell::getValueBinder();
        $preserveBooleanString = method_exists($valueBinder, 'getBooleanConversion') && $valueBinder->getBooleanConversion();

        $cacheKey = $this->offsetCacheKey($filename, $delimiter, $enclosure, $escape);
        // この行まで読めば、フィルターが通す行はすべて読み終える。
        $lastNeededRow = max($headingRow, $endRow - 1);

        $currentRow = 1;
        $outRow = 0;
        $rowData = $this->readRecord($fileHandle, $delimiter, $enclosure, $escape);

        while (is_array($rowData)) {
            if ($currentRow === $headingRow || ($currentRow >= $startRow && $currentRow < $endRow)) {
                $noOutputYet = true;
                $columnLetter = 'A';
                foreach ($rowData as $rowDatum) {
                    $this->convertBooleanValue($rowDatum, $preserveBooleanString);
                    $numberFormatMask = $this->convertFormattedNumberValue($rowDatum);
                    if (($rowDatum !== '' || $preserveNullString) && $this->readFilter->readCell($columnLetter, $currentRow)) {
                        if ($contiguous) {
                            if ($noOutputYet) {
                                $noOutputYet = false;
                                $outRow++;
                            }
                        } else {
                            $outRow = $currentRow;
                        }
                        $cell = $sheet->getCell($columnLetter.$outRow);
                        // 書式が標準（General）のままなら、設定しても何も変わらない。セルごとのスタイルの作成が重いので省く。
                        if ($numberFormatMask !== NumberFormat::FORMAT_GENERAL) {
                            $cell->getStyle()->getNumberFormat()->setFormatCode($numberFormatMask);
                        }
                        $cell->setValue($rowDatum);
                    }
                    $columnLetter++;
                }
            }

            if ($currentRow >= $lastNeededRow) {
                // 次のチャンクが、ここから読み始められるようにする。
                $this->rememberOffset($cacheKey, $currentRow + 1, ftell($fileHandle));
                break;
            }

            $currentRow++;

            // 見出しの後ろ、開始行の前は、読み飛ばす。
            if ($currentRow > $headingRow && $currentRow < $startRow) {
                $offset = self::$offsets[$cacheKey][$startRow] ?? null;
                if ($offset !== null && fseek($fileHandle, $offset) === 0) {
                    self::$stats['seeks']++;
                    $currentRow = $startRow;
                } else {
                    while ($currentRow < $startRow) {
                        if ($this->readRecord($fileHandle, $delimiter, $enclosure, $escape) === false) {
                            break 2;
                        }
                        $currentRow++;
                    }
                }
            }

            $rowData = $this->readRecord($fileHandle, $delimiter, $enclosure, $escape);
        }

        fclose($fileHandle);
    }

    /**
     * @param  resource  $stream
     * @return array<int, ?string>|false
     */
    private function readRecord($stream, string $delimiter, string $enclosure, string $escape): array|false
    {
        // PHP 8.4 は、escape が空でないと fgetcsv が非推奨の通知を出す。標準のリーダーも抑止している。
        self::$stats['records']++;

        return @fgetcsv($stream, 0, $delimiter, $enclosure, $escape);
    }

    private function offsetCacheKey(string $filename, string $delimiter, string $enclosure, string $escape): string
    {
        clearstatcache(true, $filename);

        return implode('|', [realpath($filename) ?: $filename, fileinode($filename), filesize($filename), filemtime($filename), $delimiter, $enclosure, $escape]);
    }

    private function rememberOffset(string $cacheKey, int $row, int|false $offset): void
    {
        if ($offset === false) {
            return;
        }

        if (! isset(self::$offsets[$cacheKey]) && count(self::$offsets) >= self::OFFSET_CACHE_LIMIT) {
            array_shift(self::$offsets);
        }
        self::$offsets[$cacheKey][$row] = $offset;
    }

    /**
     * Csv::convertBoolean() と同じ。private のため写している。
     */
    private function convertBooleanValue(mixed &$rowDatum, bool $preserveBooleanString): void
    {
        if (is_string($rowDatum) && ! $preserveBooleanString) {
            if (strcasecmp(Calculation::getTRUE(), $rowDatum) === 0 || strcasecmp('true', $rowDatum) === 0) {
                $rowDatum = true;
            } elseif (strcasecmp(Calculation::getFALSE(), $rowDatum) === 0 || strcasecmp('false', $rowDatum) === 0) {
                $rowDatum = false;
            }
        } else {
            $rowDatum = $rowDatum ?? '';
        }
    }

    /**
     * Csv::convertFormattedNumber() と同じ。private のため写している。
     */
    private function convertFormattedNumberValue(mixed &$rowDatum): string
    {
        $numberFormatMask = NumberFormat::FORMAT_GENERAL;
        if ($this->castFormattedNumberToNumeric === true && is_string($rowDatum)) {
            $numeric = str_replace(
                [StringHelper::getThousandsSeparator(), StringHelper::getDecimalSeparator()],
                ['', '.'],
                $rowDatum
            );

            if (is_numeric($numeric)) {
                $decimalPos = strpos($rowDatum, StringHelper::getDecimalSeparator());
                if ($this->preserveNumericFormatting === true) {
                    $numberFormatMask = (strpos($rowDatum, StringHelper::getThousandsSeparator()) !== false)
                        ? '#,##0' : '0';
                    if ($decimalPos !== false) {
                        $decimals = strlen($rowDatum) - $decimalPos - 1;
                        $numberFormatMask .= '.'.str_repeat('0', min($decimals, 6));
                    }
                }

                $rowDatum = ($decimalPos !== false) ? (float) $numeric : (int) $numeric;
            }
        }

        return $numberFormatMask;
    }
}
