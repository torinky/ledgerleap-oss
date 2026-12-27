<?php

namespace App\Exports;

use App\Models\ColumnTypes\FilesType;
use App\Models\Ledger;
use App\Services\Config\SynonymServiceConfig;
use App\Services\Ledger\LedgerListPeriod;
use App\Services\Ledger\SearchContext;
use App\Services\SynonymService;
use App\Support\CheckboxValue;
use Illuminate\Database\Query\Builder;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithCustomCsvSettings;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

class LedgerExport implements FromQuery, WithCustomCsvSettings, WithHeadings, WithMapping
{
    use Exportable;

    protected $ledgerDefineId;

    protected $keywords;

    protected $filter;

    protected $columnDefines;

    protected bool $useSynonym;

    protected bool $useTechnicalTerm;

    protected string $filterStatus;

    /** 新一覧の期間（LedgerListPeriod の値。空は指定なし）。 */
    protected string $period;

    /** 「自分の」の利用者 ID（作った人か直近で変えた人）。null は絞らない（#656）。 */
    protected ?int $ownerId;

    /**
     * Create a new export instance.
     *
     * 同義語と専門用語の展開、状態の絞り込みは、出力元の一覧の設定をそのまま受け取る（#485）。
     */
    public function __construct(
        int $ledgerDefineId,
        array $keywords,
        array $filter,
        object $columnDefines,
        bool $useSynonym = true,
        bool $useTechnicalTerm = true,
        string $filterStatus = '',
        string $period = '',
        ?int $ownerId = null,
    ) {
        $this->ledgerDefineId = $ledgerDefineId;
        $this->keywords = $keywords;
        $this->filter = $filter;
        $this->columnDefines = $columnDefines;
        $this->useSynonym = $useSynonym;
        $this->useTechnicalTerm = $useTechnicalTerm;
        $this->filterStatus = $filterStatus;
        $this->period = LedgerListPeriod::normalize($period);
        $this->ownerId = $ownerId;
    }

    /**
     * Define the query to be exported.
     *
     * @return Builder
     */
    public function query()
    {
        // 一覧（RecordsTable の通常検索）と同じスコープで絞る。
        // 以前の search() は語を OR でつなぎ同義語も展開しないため、一覧と対象がずれていた（#485）。
        $searchContext = new SearchContext(new SynonymService(new SynonymServiceConfig([
            'useSynonym' => $this->useSynonym,
            'useTechnicalTerm' => $this->useTechnicalTerm,
        ])));
        $searchContext->setKeywords($this->keywords);

        return Ledger::where('ledger_define_id', $this->ledgerDefineId)
            ->listFilters($searchContext, $this->filter, $this->filterStatus, LedgerListPeriod::range($this->period), $this->ownerId)
            ->with('define.folder');
    }

    /**
     * Define the headers for the exported file.
     */
    public function headings(): array
    {
        $header = collect($this->columnDefines)->pluck('name')->toArray();

        // id, ledger_define_idのヘッダも追加
        $header[] = '[[[id]]]';
        $header[] = '[[[ledger_define_id]]]';
        $header[] = '[[[updated_at]]]';
        $header[] = '[[[modifier_id]]]';
        $header[] = '[[[created_at]]]';
        $header[] = '[[[creator_id]]]';

        return $header;
    }

    /**
     * Map the values of each row.
     *
     * @param  mixed  $record
     */
    public function map($record): array
    {
        $row = [];

        foreach ($this->columnDefines as $columnDefine) {
            $columnValue = $record->content[$columnDefine->id] ?? '';

            $columnValue = $columnDefine->convertColumnValue2Text($columnValue);

            // 添付ファイル列は配列（ハッシュ名 => 元のファイル名）のまま返るため、ここで JSON の
            // 文字列にする（#498 スプリント 4a、ADR 8）。Laravel Excel に配列のまま渡すと
            // `\u` エスケープつきで出力され、日本語版 Excel で読めない。
            if ($columnDefine->getInputType() instanceof FilesType && is_array($columnValue)) {
                $columnValue = $columnValue === []
                    ? ''
                    : json_encode($columnValue, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }

            // チェックボックス列は並び（["あり"]）と対応表（{"あり": true}）の2つの形で保存されている。
            // 表示と同じく選ばれた表示名の並びにそろえ、JSON の文字列で出す。取り込みは同じ形で戻せる（#564）。
            if ($columnDefine->getType() === 'chk') {
                $labels = CheckboxValue::labels($columnValue);
                $columnValue = $labels === []
                    ? ''
                    : json_encode($labels, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }

            $row[] = $columnValue;
        }

        // id, ledger_define_idなどの値もヘッダに追加
        $row[] = $record->id;
        $row[] = $record->ledger_define_id;
        $row[] = $record->updated_at;
        $row[] = $record->modifier_id;
        $row[] = $record->created_at;
        $row[] = $record->creator_id;

        return $row;
    }

    public function getCsvSettings(): array
    {
        return [
            'delimiter' => ',',
            'enclosure' => '"',
            'line_ending' => PHP_EOL,
            // 添付ファイル列の JSON を日本語のまま出すため（ADR 8）、BOM を付けて日本語版 Excel で
            // 文字化けしないようにする（#498 スプリント 4a）。取り込み側は BOM を読み飛ばす。
            'use_bom' => true,
            'include_separator_line' => false,
            'excel_compatibility' => false,
            'output_encoding' => '',
            'test_auto_detect' => true,
        ];
    }
}
