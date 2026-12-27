<?php

namespace App\Jobs\Ledger;

use App\Exports\LedgerExport;
use App\Services\Ledger\ExportCacheService;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Maatwebsite\Excel\Facades\Excel;

class ExportJob implements ShouldQueue
{
    use Batchable;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * Ledger定義のID
     *
     * @var int
     */
    protected $ledgerDefineId;

    /**
     * キーワード情報
     *
     * @var array
     */
    protected $keywords = [];

    /**
     * フィルター情報
     *
     * @var array
     */
    protected $filter = [];

    /**
     * カラム定義情報
     *
     * @var object
     */
    protected $columnDefines;

    /**
     * ファイル名
     *
     * @var string
     */
    protected $filename = 'ledgerRecords.csv';

    /**
     * 一覧の検索設定（同義語、専門用語、状態の絞り込み）
     *
     * 本修正より前に積まれたジョブには無いため、既定値を持たせて handle() で揃える。
     *
     * @var array<string, mixed>
     */
    protected array $options = [];

    /**
     * コンストラクタメソッド
     *
     * @param  int  $ledgerDefineId  Ledger定義のID
     * @param  array  $keywords  キーワード情報
     * @param  array  $filter  フィルター情報
     * @param  object  $columnDefines  カラム定義情報
     * @param  string  $filename  ファイル名
     * @param  array<string, mixed>  $options  一覧の検索設定（#485）
     */
    public function __construct(
        int $ledgerDefineId,
        array $keywords,
        array $filter,
        object $columnDefines,
        string $filename,
        array $options = []
    ) {
        $this->ledgerDefineId = $ledgerDefineId;
        $this->keywords = $keywords;
        $this->filter = $filter;
        $this->columnDefines = $columnDefines;
        $this->filename = $filename;
        $this->options = $options;
    }

    /**
     * Jobを実行するメソッド
     */
    public function handle()
    {
        $options = ExportCacheService::normalizeOptions($this->options);
        $export = new LedgerExport(
            $this->ledgerDefineId,
            $this->keywords,
            $this->filter,
            $this->columnDefines,
            useSynonym: $options['use_synonym'],
            useTechnicalTerm: $options['use_technical_term'],
            filterStatus: $options['status'],
            period: $options['period'] ?? '',
            ownerId: $options['owner_id'] ?? null,
        );
        $cache = app(ExportCacheService::class);
        Excel::store($export, $cache->path($this->filename), ExportCacheService::DISK);
    }
}
