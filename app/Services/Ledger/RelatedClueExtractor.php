<?php

namespace App\Services\Ledger;

use App\Models\Ledger;
use App\Models\Synonym\TechnicalTermGroup;
use App\Services\SynonymService;
use App\Support\PlainText;

/**
 * 開いている記録から、関連する記録を探す手がかりの一覧を取り出す（#676 U1）。
 *
 * 手がかりは番号（num）、名前（name）、語（word）の 3 種類。
 * 画面にも MCP にも触れず、記録の値だけから作る。
 * 上限の値は `config('ledgerleap.related_discovery')` に置く。
 */
class RelatedClueExtractor
{
    /** 名前として取る値の長さ（文字数）。 */
    private const NAME_MIN = 2;

    private const NAME_MAX = 40;

    /** 本文を形態素解析にかける最大の文字数。 */
    private const BODY_LIMIT = 2000;

    /** 記号を外す前に読む本文の最大の文字数。記号と URL を外すと短くなるので、上の値より長く取る。 */
    private const RAW_BODY_LIMIT = 8000;

    public function __construct(private RelatedLedgerService $relatedLedgerService) {}

    /**
     * @return list<array{kind: 'num'|'name'|'word', value: string, column: string, source: string}>
     */
    public function extract(Ledger $ledger): array
    {
        $ledger->loadMissing('define');
        $define = $ledger->define;
        if (! $define) {
            return [];
        }

        $numbers = $this->numbers($ledger);
        $numberKeys = array_map([RelatedLedgerService::class, 'normalizeIdentifier'], array_column($numbers, 'value'));

        $names = $this->names($ledger, $numberKeys);
        $nameKeys = array_map([RelatedLedgerService::class, 'normalizeIdentifier'], array_column($names, 'value'));

        $words = $this->words($ledger, array_merge($numberKeys, $nameKeys));

        return array_merge($numbers, $names, $words);
    }

    /**
     * @return list<array{kind: 'num', value: string, column: string, source: string}>
     */
    private function numbers(Ledger $ledger): array
    {
        $max = max(0, (int) config('ledgerleap.related_discovery.max_numbers', 5));
        $clues = [];
        foreach ($this->relatedLedgerService->extractAutoNumberValues($ledger) as $value => $info) {
            if (count($clues) >= $max) {
                break;
            }
            $clues[] = ['kind' => 'num', 'value' => (string) $value, 'column' => $info['column'], 'source' => $info['source']];
        }

        return $clues;
    }

    /**
     * 選択肢の列（select）は取らない。「提案中」のような状態の値は多くの記録に出るので、同じ値でも関係があるとは言えない。
     *
     * @param  list<string>  $numberKeys  番号として取った値（正規化済み）
     * @return list<array{kind: 'name', value: string, column: string, source: string}>
     */
    private function names(Ledger $ledger, array $numberKeys): array
    {
        $max = max(0, (int) config('ledgerleap.related_discovery.max_names', 10));
        $clues = [];
        $seen = [];

        foreach ($ledger->define->column_define as $column) {
            if (! in_array($column->type, ['text', 'user_name'], true)) {
                continue;
            }
            $raw = $ledger->content[$column->id] ?? null;
            foreach (is_array($raw) ? $raw : [$raw] as $value) {
                if (! is_string($value)) {
                    continue;
                }
                $value = trim($value);
                $length = mb_strlen($value);
                if ($length < self::NAME_MIN || $length > self::NAME_MAX) {
                    continue;
                }
                $key = RelatedLedgerService::normalizeIdentifier($value);
                if (isset($seen[$key]) || in_array($key, $numberKeys, true)) {
                    continue;
                }
                if (count($clues) >= $max) {
                    break 2;
                }
                $seen[$key] = true;
                $clues[] = ['kind' => 'name', 'value' => $value, 'column' => $column->name, 'source' => 'name_column'];
            }
        }

        return $clues;
    }

    /**
     * @param  list<string>  $excludedKeys  番号と名前の値（正規化済み）
     * @return list<array{kind: 'word', value: string, column: string, source: string}>
     */
    private function words(Ledger $ledger, array $excludedKeys): array
    {
        $max = max(0, (int) config('ledgerleap.related_discovery.max_words', 10));
        $stop = array_map([RelatedLedgerService::class, 'normalizeIdentifier'], (array) config('ledgerleap.related_discovery.stop_words', []));

        $candidates = [];
        $seen = [];
        $add = function (string $value, string $column, string $source) use (&$candidates, &$seen, $stop, $excludedKeys): void {
            $value = trim($value);
            if (mb_strlen($value) < 2 || ! preg_match('/\p{L}/u', $value)) {
                return;
            }
            $key = RelatedLedgerService::normalizeIdentifier($value);
            if (isset($seen[$key]) || in_array($key, $stop, true) || in_array($key, $excludedKeys, true)) {
                return;
            }
            $seen[$key] = true;
            $candidates[] = ['kind' => 'word', 'value' => $value, 'column' => $column, 'source' => $source];
        };

        $titleColumn = null;
        foreach ($ledger->define->column_define as $column) {
            if ($column->type === 'text' && (int) $column->display_level === 1) {
                $titleColumn = $column;
                break;
            }
        }
        if ($titleColumn !== null) {
            $title = $ledger->content[$titleColumn->id] ?? null;
            if (is_string($title)) {
                foreach (SynonymService::nounTerms($title) as $term) {
                    $add($term, $titleColumn->name, 'title');
                }
            }
        }

        foreach ($ledger->define->column_define as $column) {
            if (! in_array($column->type, ['textarea', 'memo'], true)) {
                continue;
            }
            $body = $ledger->content[$column->id] ?? null;
            if (! is_string($body) || trim($body) === '') {
                continue;
            }
            // 行の境目に句点を置き、となりの行の名詞がつながって 1 語にならないようにする
            $text = implode('。', PlainText::lines(mb_substr($body, 0, self::RAW_BODY_LIMIT)));
            // 絵文字と記号も語の境目にする（後ろの名詞とつながり「★★。権限管理」のような語になる）
            $text = (string) preg_replace('/[\p{So}\p{Sk}\x{FE0F}\x{200D}]+/u', '。', $text);
            foreach (SynonymService::nounTerms(mb_substr($text, 0, self::BODY_LIMIT)) as $term) {
                $add($term, $column->name, 'term');
            }
        }

        foreach ($ledger->define->tags as $tag) {
            $add((string) $tag->name, '', 'tag');
        }

        return $this->orderWords($candidates, $max);
    }

    /**
     * 技術用語の辞書に載っている語を先に、続いて長い語の順に並べ、上限で切る。同順位は取り出した順。
     *
     * @param  list<array{kind: 'word', value: string, column: string, source: string}>  $candidates
     * @return list<array{kind: 'word', value: string, column: string, source: string}>
     */
    private function orderWords(array $candidates, int $max): array
    {
        if ($candidates === []) {
            return [];
        }

        $dictionary = [];
        foreach (TechnicalTermGroup::query()->pluck('synonyms') as $synonyms) {
            foreach ((array) $synonyms as $term) {
                $dictionary[RelatedLedgerService::normalizeIdentifier((string) $term)] = true;
            }
        }

        $indexed = [];
        foreach ($candidates as $i => $clue) {
            $indexed[] = [
                'clue' => $clue,
                'dict' => isset($dictionary[RelatedLedgerService::normalizeIdentifier($clue['value'])]) ? 1 : 0,
                'len' => mb_strlen($clue['value']),
                'i' => $i,
            ];
        }
        usort($indexed, fn (array $a, array $b) => [$b['dict'], $b['len'], $a['i']] <=> [$a['dict'], $a['len'], $b['i']]);

        return array_slice(array_column($indexed, 'clue'), 0, $max);
    }
}
