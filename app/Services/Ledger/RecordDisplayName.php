<?php

namespace App\Services\Ledger;

use App\Models\ColumnDefine;
use App\Models\Ledger;
use Illuminate\Support\Collection;

/**
 * 記録の呼び名（新一覧の識別番号の出し分け、#514、モック v15).
 *
 * カードの先頭に出す 1 行の名前を決める。モックの規則は次の 3 段である。
 *
 * 1. 識別番号の列（auto_number 型）の値を順に見て、空でなければその値。
 * 2. 無ければ、識別番号でない最初の文字列系の列（text / user_name）の値。
 * 3. それも無ければ呼び名なし。画面が台帳名とレコード ID（{@see RecordName}）を場所に合わせて出す。
 *
 * 識別番号を持たない台帳では、最初の文字の項目を呼び名にする（モックの注記）。
 * 呼び名は AutoLink にしない。番号の検索は本文側で行う。
 *
 * 呼び名は本文のセルと同じ可視性に従う。呼び出し側が表示中の列（表示レベルと利用者の非表示を反映した
 * もの）と台帳名を渡す。権限の判定は呼び出し側が行い、閲覧できない記録では呼び名を出さない。
 * 隠した列の値が呼び名として復活しないよう、候補は渡された列だけにする。
 */
class RecordDisplayName
{
    /** 識別番号として扱う列の型。RelatedLedgerService の抽出と同じである。 */
    private const IDENTIFIER_TYPE = 'auto_number';

    /** 呼び名の代わりに使う文字列系の列の型。モックの T.TEXT と T.USER に当たる。 */
    private const NAME_TYPES = ['text', 'user_name'];

    /**
     * 記録の呼び名を文字で返す。{@see self::describe()} の {@see RecordName::text()} である。
     * 呼び名が無ければ「台帳名 #ID」になる。
     *
     * @param  Ledger  $record  対象の記録
     * @param  Collection<int, ColumnDefine>  $columns  表示中の列（表示レベルと利用者の非表示を反映したもの）
     * @param  string  $defineTitle  台帳名。部分ロードの define では title が無いため、呼び出し側が全量から渡す
     */
    public function forRecord(Ledger $record, Collection $columns, string $defineTitle): string
    {
        return $this->describe($record, $columns, $defineTitle)->text();
    }

    /**
     * 記録の呼び名と、呼び名が無いときの台帳名とレコード ID を持つ値を返す。
     * 表示中の列から識別番号の値、最初の文字列の値の順に選ぶ。どちらも無ければ呼び名は null になる。
     *
     * @param  Ledger  $record  対象の記録
     * @param  Collection<int, ColumnDefine>  $columns  表示中の列（表示レベルと利用者の非表示を反映したもの）
     * @param  string  $defineTitle  台帳名。部分ロードの define では title が無いため、呼び出し側が全量から渡す
     */
    public function describe(Ledger $record, Collection $columns, string $defineTitle): RecordName
    {
        $identifier = $this->firstValue($record, $columns, fn ($column) => ($column->type ?? null) === self::IDENTIFIER_TYPE);
        if ($identifier !== null) {
            return new RecordName($identifier, $defineTitle, (int) $record->id);
        }

        $name = $this->firstValue($record, $columns, function ($column) {
            $type = $column->type ?? null;

            return $type !== self::IDENTIFIER_TYPE && in_array($type, self::NAME_TYPES, true);
        });

        return new RecordName($name, $defineTitle, (int) $record->id);
    }

    /**
     * 渡された列の順に、条件に合う最初の空でない値を返す。無ければ null。
     *
     * @param  Collection<int, ColumnDefine>  $columns
     * @param  callable(ColumnDefine): bool  $matches
     */
    private function firstValue(Ledger $record, Collection $columns, callable $matches): ?string
    {
        $content = $record->content ?? [];

        foreach ($columns as $column) {
            if (! $matches($column)) {
                continue;
            }
            $value = $content[$column->id] ?? null;
            // 値は文字列だけを呼び名にする。列 ID と文字列の添字が合わない記録（正規化前）は空として扱う。
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }
}
