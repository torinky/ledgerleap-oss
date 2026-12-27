<?php

namespace Tests\Unit\Imports;

use App\Imports\LedgerImport;
use App\Imports\Readers\ChunkedCsvReader;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithCustomCsvSettings;
use Maatwebsite\Excel\Concerns\WithGroupedHeadingRow;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Excel;
use Maatwebsite\Excel\Facades\Excel as ExcelFacade;
use Maatwebsite\Excel\Filters\ChunkReadFilter;
use Maatwebsite\Excel\Imports\HeadingRowFormatter;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * ChunkedCsvReader が、標準の PhpSpreadsheet の CSV リーダーと同じ行を同じ値で返すことを固定する。
 *
 * 取り込み前の確認（LedgerImportPreflight）と取り込みの本体（LedgerImport）は、どちらも同じリーダーを通る。
 * 読み方が標準と違うと、確認の件数と結果の件数がずれる（LedgerImportPreflightMatchesWriterTest が守る不変条件）。
 * 標準のリーダーを登録した結果と、ChunkedCsvReader を登録した結果を、チャンクの大きさを変えながら厳密に比べる。
 * phpoffice/phpspreadsheet を上げたとき、標準の挙動が変わっていればここで落ちる。
 */
#[CoversClass(ChunkedCsvReader::class)]
class ChunkedCsvReaderEquivalenceTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/chunked-csv-'.uniqid();
        mkdir($this->dir);
        HeadingRowFormatter::default('none');
        ChunkedCsvReader::forgetOffsets();
    }

    protected function tearDown(): void
    {
        IOFactory::registerReader(IOFactory::READER_CSV, ChunkedCsvReader::class);
        HeadingRowFormatter::reset();
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function fixtures(): array
    {
        $many = "[[[id]]],名前,数量\n";
        for ($i = 1; $i <= 23; $i++) {
            $many .= ($i % 5 === 0 ? '' : (string) $i).",行$i,".($i * 3)."\n";
        }
        $multiline = "ID,メモ,数量\n";
        for ($i = 1; $i <= 12; $i++) {
            $multiline .= "$i,\"1行目\n2行目 $i, \"\"引用\"\"\",$i\n";
        }

        return [
            '型の変換（整数、小数、真偽、先頭の 0、指数、日付、式）' => ["ID,A,B,C,D,E\n1,007,TRUE,1.50,1e3,2026-01-05\n2,a b,false,-3,+5,=SUM(1)\n3,0x1A,True,1,234,\"1,234\",50%\n4,,,,,\n"],
            'BOM と CRLF' => ["\xEF\xBB\xBFID,名前\r\n1,あ\r\n2,い\r\n3,う\r\n"],
            'セミコロン区切り' => ["ID;名前;数量\n1;あ;1,5\n2;い;2,5\n3;う;3\n"],
            'タブ区切り' => ["ID\t名前\n1\tあ\n2\tい\n3\tう\n"],
            'sep= の行' => ["sep=;\nID;名前\n1;あ\n2;い\n3;う\n"],
            '引用符の中の改行と二重の引用符（チャンクをまたぐ）' => [$multiline],
            '空行と全部空の行' => ["ID,名前\n1,あ\n\n2,い\n,,\n3,う\n\n\n"],
            '末尾の改行なし' => ["ID,名前\n1,あ\n2,い"],
            'ヘッダーの重複（グループ化）' => ["タグ,タグ,名前,タグ\n1,2,あ,3\n4,5,い,6\n7,8,う,9\n"],
            '見出しだけ' => ["ID,名前\n"],
            '空のファイル' => [''],
            'CR だけの改行' => ["ID,名前\r1,あ\r2,い\r3,う\r"],
            '行数が多い（チャンクの境目を複数またぐ）' => [$many],
            '列が行ごとに違う' => ["ID,A,B\n1,x\n2,x,y,z\n3\n4,x,y\n"],
            'Shift_JIS のバイト列（文字コードは UTF-8 の指定のまま）' => [mb_convert_encoding("ID,名前\n1,日本語\n2,表示\n", 'SJIS-win', 'UTF-8')],
            'UTF-16LE の BOM 付き' => ["\xFF\xFE".mb_convert_encoding("ID,名前\n1,あ\n2,い\n3,う\n", 'UTF-16LE', 'UTF-8')],
        ];
    }

    /**
     * @return array<int, array<int, array<int|string, mixed>>> チャンクごとの行
     */
    private function readChunks(string $path, int $chunkSize, bool $forgetBetweenChunks): array
    {
        $import = new class($chunkSize, $forgetBetweenChunks) implements ToCollection, WithChunkReading, WithCustomCsvSettings, WithGroupedHeadingRow, WithHeadingRow
        {
            /** @var array<int, array<int, array<int|string, mixed>>> */
            public array $chunks = [];

            public function __construct(private readonly int $size, private readonly bool $forget) {}

            public function collection(Collection $rows): void
            {
                $this->chunks[] = $rows->map(fn ($row) => $row->all())->all();
                if ($this->forget) {
                    // キューのジョブのように、前のチャンクの位置を知らずに読む場合。
                    ChunkedCsvReader::forgetOffsets();
                }
            }

            public function chunkSize(): int
            {
                return $this->size;
            }

            public function getCsvSettings(): array
            {
                return LedgerImport::CSV_SETTINGS;
            }
        };

        ExcelFacade::clearResolvedInstance();
        ExcelFacade::import($import, $path, null, Excel::CSV);

        return $import->chunks;
    }

    #[Test]
    #[DataProvider('fixtures')]
    public function it_returns_the_same_rows_as_the_stock_reader(string $csv): void
    {
        $path = $this->dir.'/fixture.csv';
        file_put_contents($path, $csv);

        foreach ([1, 2, 3, 7, 1000] as $chunkSize) {
            IOFactory::registerReader(IOFactory::READER_CSV, Csv::class);
            $expected = $this->readChunks($path, $chunkSize, false);

            IOFactory::registerReader(IOFactory::READER_CSV, ChunkedCsvReader::class);
            ChunkedCsvReader::forgetOffsets();
            $this->assertSame($expected, $this->readChunks($path, $chunkSize, false), "チャンク {$chunkSize} 行（順に読む）");

            ChunkedCsvReader::forgetOffsets();
            $this->assertSame($expected, $this->readChunks($path, $chunkSize, true), "チャンク {$chunkSize} 行（位置を引き継がない）");
        }
    }

    #[Test]
    public function it_does_not_reuse_a_remembered_position_after_the_file_changes(): void
    {
        $path = $this->dir.'/changing.csv';
        file_put_contents($path, "ID,名前\n1,あ\n2,い\n3,う\n4,え\n");
        $this->readChunks($path, 2, false);

        // 同じ場所のファイルが、別の内容（長さも違う）に変わった。前の位置を使うと読み違える。
        file_put_contents($path, "ID,名前\n10,AAAAAAAAAAAAAAAAAAAA\n20,BBBBBBBBBBBBBBBBBBBB\n30,C\n40,D\n50,E\n");
        $actual = $this->readChunks($path, 2, false);

        IOFactory::registerReader(IOFactory::READER_CSV, Csv::class);
        $this->assertSame($this->readChunks($path, 2, false), $actual);
    }

    #[Test]
    public function it_reads_only_the_chunk_and_resumes_from_the_remembered_position(): void
    {
        $path = $this->dir.'/large.csv';
        $handle = fopen($path, 'w');
        fputcsv($handle, ['ID', 'A', 'B']);
        for ($i = 1; $i <= 6000; $i++) {
            fputcsv($handle, [$i, "a$i", "b$i"]);
        }
        fclose($handle);

        // 順に読む（確認の経路）。各チャンクで読むレコードは、見出し 1 行と、チャンクの行だけ。
        ChunkedCsvReader::forgetOffsets();
        ChunkedCsvReader::resetStats();
        $chunks = $this->readChunks($path, 500, false);
        $stats = ChunkedCsvReader::stats();

        $this->assertCount(12, $chunks);
        $this->assertSame(6000, array_sum(array_map('count', $chunks)));
        // 範囲の終わりで止めない、または覚えた位置を使わないと、この数を超える（標準のリーダーは 12 × 6001 回）。
        $this->assertSame(6000 + 12, $stats['records'], '読んだレコードの数');
        $this->assertSame(11, $stats['seeks'], '覚えた位置から読み始めた回数（最初のチャンクを除く）');

        // 位置を引き継がない（キューのジョブの経路）。位置は使わず、レコードを数えて読み飛ばす。
        ChunkedCsvReader::forgetOffsets();
        ChunkedCsvReader::resetStats();
        $this->readChunks($path, 500, true);
        $stats = ChunkedCsvReader::stats();

        $this->assertSame(0, $stats['seeks']);
        // チャンク k（0 始まり）は、見出し 1 行、読み飛ばし 500 × k 行、チャンクの 500 行を読む。ただし範囲の終わりで止まる。
        $this->assertSame(12 + 6000 + 500 * (11 * 12 / 2), $stats['records'], '読み飛ばしを含むレコードの数');
    }

    #[Test]
    public function it_follows_the_auto_detect_line_endings_setting_of_the_reader(): void
    {
        // 全部 CR のファイル。自動判定が切れていると、全体が 1 つのレコードに読まれる。
        // Laravel Excel 経由だと、標準の側が 1 行のファイルと見なしてチャンクを読まず、差が出ない。
        // そのためリーダーを直接呼び、チャンクの読み取りフィルターを付けて比べる。
        $path = $this->dir.'/cr-only.csv';
        file_put_contents($path, "ID,名前\r1,あ\r2,い\r3,う\r");

        $read = function (Csv $reader, bool $autoDetect) use ($path): array {
            $reader->setTestAutoDetect($autoDetect);
            $reader->setReadFilter(new ChunkReadFilter(1, 2, 1000, ''));

            return $reader->load($path)->getActiveSheet()->toArray(null, true, false, false);
        };

        $stockOn = $read(new Csv, true);
        $stockOff = $read(new Csv, false);
        $this->assertNotSame($stockOn, $stockOff, '入力が、設定の違いを区別できること');

        $this->assertSame($stockOn, $read(new ChunkedCsvReader, true), '設定が true');
        $this->assertSame($stockOff, $read(new ChunkedCsvReader, false), '設定が false');
    }
}
