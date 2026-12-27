<?php

namespace App\Services\Ledger;

use App\Models\Ledger;
use App\Support\PlainText;

/**
 * 関連レコードを「関係の種類」で分け、つながりの根拠（どの列に何と書かれているか）を作る。
 *
 * 番号、名前、内容の近さの順に、関係がはっきりしている。1 件の記録は、いちばんはっきりした種類にだけ入れる。
 * 判定は {@see RelatedLedgerService::discover()} の `hits` だけから決め、検索はしない。
 */
class RelatedEvidence
{
    public const NUMBER = 'num';

    public const NAME = 'name';

    public const SIMILAR = 'similar';

    /** 根拠として並べる数。これを超えると、行の高さが不ぞろいになる。 */
    private const MAX_EVIDENCE = 2;

    private const MAX_WORDS = 5;

    /** 一致した文字の前後に添える文字数。 */
    private const BEFORE = 12;

    private const AFTER = 18;

    /** 内容が近いだけの記録に出す、本文の書き出しの文字数。 */
    private const LEAD = 60;

    /**
     * @param  list<array<string, mixed>>  $hits
     */
    public static function relation(array $hits): string
    {
        $kinds = array_column($hits, 'kind');

        return match (true) {
            in_array('num', $kinds, true) => self::NUMBER,
            in_array('name', $kinds, true) => self::NAME,
            default => self::SIMILAR,
        };
    }

    /**
     * 並びを保ったまま、関係の種類ごとに分ける。
     *
     * @param  list<array<string, mixed>>  $items  `RelatedLedgerService::discover()['items']`
     * @return array{num: list<array<string, mixed>>, name: list<array<string, mixed>>, similar: list<array<string, mixed>>}
     */
    public static function split(array $items): array
    {
        $groups = [self::NUMBER => [], self::NAME => [], self::SIMILAR => []];
        foreach ($items as $item) {
            $groups[self::relation($item['hits'] ?? [])][] = $item;
        }

        return $groups;
    }

    /**
     * 関係の種類ごとの要約。見出しと、種類のカードに使う。値が 1 つに決まるときだけ `value` と `column` を返す。
     *
     * @param  list<array<string, mixed>>  $clues  `RelatedLedgerService::discover()['clues']`
     * @param  array<string, list<array<string, mixed>>>  $groups  {@see self::split()} の結果
     * @return array<string, array{count: int, values: list<string>, value: string|null, column: string|null}>
     */
    public static function summarize(array $clues, array $groups): array
    {
        $summary = [];
        foreach ($groups as $relation => $items) {
            $ownClues = collect($clues)->where('kind', $relation);
            // 当たった記録があれば実際に当たった値を、無ければ探すのに使った値を出す
            $matched = collect($items)->flatMap(fn (array $i) => $i['hits'] ?? [])->where('kind', $relation)->pluck('value')->filter()->unique()->values();
            $values = $matched->isNotEmpty() ? $matched : $ownClues->pluck('value')->unique()->values();
            $single = $matched->count() === 1 ? (string) $matched->first() : null;
            $own = $single === null ? null : $ownClues->first(fn (array $c) => RelatedLedgerService::normalizeIdentifier((string) $c['value']) === RelatedLedgerService::normalizeIdentifier($single));

            $summary[$relation] = [
                'count' => count($items),
                'values' => $values->map(fn ($v) => (string) $v)->all(),
                'value' => $single,
                'column' => ($own['column'] ?? '') !== '' ? (string) $own['column'] : null,
            ];
        }

        return $summary;
    }

    /**
     * 1 件の記録のつながりの根拠。いちばんはっきりした種類のものだけを返す。
     *
     * @param  list<array<string, mixed>>  $hits
     * @return list<array{kind: string, column: string|null, before: string, match: string, after: string, words: list<string>}>
     */
    public static function for(Ledger $ledger, array $hits): array
    {
        $relation = self::relation($hits);
        if ($relation !== self::SIMILAR) {
            return collect($hits)->where('kind', $relation)
                ->unique(fn (array $h) => ($h['column'] ?? '').'|'.($h['value'] ?? ''))
                ->take(self::MAX_EVIDENCE)
                ->map(fn (array $h) => ['kind' => $relation, 'column' => $h['column'] ?? null, 'words' => []] + self::excerpt($ledger, (string) ($h['column'] ?? ''), (string) $h['value']))
                ->values()->all();
        }

        $words = collect($hits)->where('kind', 'word')->pluck('value')->filter()->unique()->take(self::MAX_WORDS)->values()->all();
        if ($words !== []) {
            return [['kind' => 'word', 'column' => null, 'before' => '', 'match' => '', 'after' => '', 'words' => $words]];
        }

        $lead = self::lead($ledger);

        return $lead === null ? [] : [['kind' => 'sem', 'column' => $lead['column'], 'before' => $lead['text'], 'match' => '', 'after' => '', 'words' => []]];
    }

    /**
     * @return array{before: string, match: string, after: string}
     */
    private static function excerpt(Ledger $ledger, string $columnName, string $value): array
    {
        $only = ['before' => '', 'match' => $value, 'after' => ''];
        foreach ($ledger->define->column_define ?? [] as $column) {
            if ((string) $column->name !== $columnName) {
                continue;
            }
            $text = self::columnText($ledger, $column);
            $at = mb_stripos($text, $value);
            if ($at === false) {
                // 全角と半角の違いで当たったとき。抜き出す文も同じ形にそろえてから探す
                $text = \Normalizer::normalize($text, \Normalizer::FORM_KC) ?: $text;
                $value = \Normalizer::normalize($value, \Normalizer::FORM_KC) ?: $value;
                $at = mb_stripos($text, $value);
            }
            if ($at === false) {
                continue;
            }
            $length = mb_strlen($value);
            $from = max(0, $at - self::BEFORE);
            $end = $at + $length;

            return [
                'before' => ($from > 0 ? '…' : '').mb_substr($text, $from, $at - $from),
                'match' => mb_substr($text, $at, $length),
                'after' => mb_substr($text, $end, self::AFTER).(mb_strlen($text) > $end + self::AFTER ? '…' : ''),
            ];
        }

        return $only;
    }

    /**
     * 本文の書き出し。長文の列が無いか空なら null。
     *
     * @return array{column: string, text: string}|null
     */
    private static function lead(Ledger $ledger): ?array
    {
        foreach ($ledger->define->column_define ?? [] as $column) {
            if (! in_array($column->type, ['textarea', 'memo'], true)) {
                continue;
            }
            $text = self::columnText($ledger, $column);
            if ($text !== '') {
                return ['column' => (string) $column->name, 'text' => mb_substr($text, 0, self::LEAD).(mb_strlen($text) > self::LEAD ? '…' : '')];
            }
        }

        return null;
    }

    /** 列の値を、記号を外した 1 行の文字にする。 */
    public static function columnText(Ledger $ledger, object $column): string
    {
        $value = $ledger->content[$column->id] ?? null;
        $text = is_array($value) ? implode(' ', array_filter($value, 'is_scalar')) : (is_scalar($value) ? (string) $value : '');

        return in_array($column->type, ['textarea', 'memo'], true)
            ? PlainText::fromMarkdown($text)
            : trim((string) preg_replace('/[\s　]+/u', ' ', $text));
    }
}
