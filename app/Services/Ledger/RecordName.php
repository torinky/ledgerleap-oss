<?php

namespace App\Services\Ledger;

/**
 * 記録の呼び名と、呼び名が無いときに出す台帳名とレコード ID を持つ値（#636 S3）。
 *
 * 呼び名（識別番号の列の値、無ければ最初の文字の列の値）がある記録は、どの画面でも呼び名を出す。
 * 呼び名が無い記録の出し方は画面ごとに変わる。
 * 詳細の見出しと読むドロワーは台帳名とレコード ID、同じ画面に台帳名がある場所はレコード ID だけを出す。
 * 画面は呼び名の文字を比べて見分けず、{@see self::isUnnamed()} で見分ける。
 */
final readonly class RecordName
{
    /**
     * @param  string|null  $label  呼び名の文字。呼び名が無ければ null
     * @param  string  $defineTitle  台帳名
     * @param  int  $recordId  レコード ID
     */
    public function __construct(
        public ?string $label,
        public string $defineTitle,
        public int $recordId,
    ) {}

    /** 呼び名が無い記録か。 */
    public function isUnnamed(): bool
    {
        return $this->label === null;
    }

    /** 呼び名、無ければ「台帳名 #ID」の 1 つの文字。読み上げの名前と、文字だけを出す所に使う。 */
    public function text(): string
    {
        return $this->label ?? __('ledger.v2_grid.record_name', ['define' => $this->defineTitle, 'id' => $this->recordId]);
    }

    /**
     * ブラウザーのタブの題（製品名は含まない）。
     * 呼び名があれば「呼び名 - 台帳名」、無ければ「台帳名 #ID」。
     */
    public function tabTitle(): string
    {
        return $this->label === null
            ? $this->text()
            : $this->label.' - '.$this->defineTitle;
    }
}
