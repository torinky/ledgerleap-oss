<?php

namespace App\Services\Ledger;

/**
 * 「確認結果の CSV」を 1 行ずつ書く（#633、IM-B06）。全件の値をメモリに持たない。
 *
 * 何を見せてよいかは決めない。決めるのは LedgerImportTargetSamples で、ここは渡された値をそのまま書く。
 * 文字コード（BOM つき UTF-8）、区切り、`=` などで始まる値を変えずに出すことは LedgerExport にそろえる。
 */
final class LedgerImportCheckCsvWriter
{
    /** @var resource|null */
    private $handle;

    private int $records = 0;

    /** @var array<int, list<list<string|int|null>>> 読み取りのまとまりの中で控えた行（CSV の行番号 => 書く行） */
    private array $pending = [];

    private bool $hasValues = false;

    public function __construct(string $absolutePath)
    {
        $handle = fopen($absolutePath, 'w');
        if ($handle === false) {
            throw new \RuntimeException('確認結果の CSV を作れません。');
        }
        $this->handle = $handle;

        if (fwrite($this->handle, "\xEF\xBB\xBF") === false) {
            throw new \RuntimeException('確認結果の CSV に書けません。');
        }
        $this->put(array_map(
            fn (string $column) => __('ledger.import_drawer.check_csv_columns.'.$column),
            ['line', 'kind', 'ledger_id', 'name', 'item', 'before', 'after', 'reason'],
        ));
    }

    /**
     * 既存のレコードを変える行を 1 件書く。変わる項目ごとに 1 行にする。
     *
     * @param  string  $kind  updated、changed_approved、filled_approved
     * @param  bool  $readable  台帳を読めるか。偽なら値と呼び名は null で渡される
     * @param  list<array{name: string, before: string|null, after: string|null}>  $changes
     * @param  int  $hiddenChanges  画面に表示しない列のうち、変わる数
     */
    public function change(string $kind, int $line, int $ledgerId, ?string $name, bool $readable, array $changes, int $hiddenChanges): void
    {
        $this->records++;
        $this->hasValues = $this->hasValues || $readable;
        $lead = [$line, $this->kindLabel($kind), $ledgerId, $name];
        $reason = $readable ? '' : __('ledger.import_drawer.targets_unreadable');

        foreach ($changes as $change) {
            $this->pending[$line][] = [...$lead, $change['name'], $change['before'], $change['after'], $reason];
        }
        if ($hiddenChanges > 0) {
            $this->pending[$line][] = [...$lead, '', '', '', __('ledger.import_drawer.targets_hidden_changes', ['count' => $hiddenChanges])];
        }
    }

    public function rejected(int $line, string $rawId, string $reason): void
    {
        $this->records++;
        $this->pending[$line][] = [$line, $this->kindLabel('rejected'), $rawId, '', '', '', '', $reason === LedgerImportTargetSamples::REASON_INVALID_ID
            ? __('ledger.import_drawer.targets_rejected_invalid_id')
            : __('ledger.import_drawer.targets_rejected_not_in_ledger')];
    }

    /**
     * 控えた行を、取り込む CSV の行の順に書く。読み取りのまとまり（チャンク）ごとに呼ぶ。
     *
     * 確認は、まとまりの中で取り込まない行を先に見つけるので、見つけた順に書くと行の順にならない。
     */
    public function flush(): void
    {
        ksort($this->pending, SORT_NUMERIC);
        foreach ($this->pending as $rows) {
            foreach ($rows as $row) {
                $this->put($row);
            }
        }
        $this->pending = [];
    }

    /**
     * 書き終えて閉じる。
     *
     * @return array{records: int, has_values: bool} 載せたレコードの数と、既存のレコードの値を含むか
     */
    public function finish(): array
    {
        $this->flush();
        $this->close();

        return ['records' => $this->records, 'has_values' => $this->hasValues];
    }

    public function close(): void
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
        $this->handle = null;
    }

    private function kindLabel(string $kind): string
    {
        return __('ledger.import_drawer.check_csv_kinds.'.$kind);
    }

    /** @param  list<string|int|null>  $fields */
    private function put(array $fields): void
    {
        if ($this->handle === null || fputcsv($this->handle, $fields, ',', '"', '', PHP_EOL) === false) {
            throw new \RuntimeException('確認結果の CSV に書けません。');
        }
    }
}
