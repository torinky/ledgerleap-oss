<?php

namespace App\Services\Vlm;

use App\Enums\EmbeddingPurpose;
use App\Services\EmbeddingService;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 2つのOCR/VLM出力を突き合わせ、一致度を算出する（Issue #435）。
 *
 * 主指標は文字バイグラムのDice係数で、純粋なPHP計算のため常に算出できる（GPU・ネットワーク不要）。
 * 副指標の編集距離は計算量が O(n*m) と重いため、設定で明示的に有効にした場合のみ算出する。
 * 意味レベル一致度はEmbeddingServiceへの問い合わせが必要で、失敗時はnullを返す（fail-open）。
 */
class OutputConsensusChecker
{
    public function __construct(private readonly EmbeddingService $embeddingService) {}

    /**
     * @return array{agreement: float, char_agreement: ?float, semantic_agreement: ?float, low_quality: bool}
     */
    public function compare(string $primary, string $secondary): array
    {
        $normalizedPrimary = $this->normalize($primary);
        $normalizedSecondary = $this->normalize($secondary);

        $agreement = $this->ngramAgreement($normalizedPrimary, $normalizedSecondary);
        $threshold = (float) config('vlm.quality.consensus_agreement_threshold', 0.6);

        return [
            'agreement' => $agreement,
            'char_agreement' => $this->charAgreement($normalizedPrimary, $normalizedSecondary),
            'semantic_agreement' => $this->semanticAgreement($normalizedPrimary, $normalizedSecondary),
            'low_quality' => $agreement < $threshold,
        ];
    }

    /**
     * 主指標。文字バイグラムの多重集合に対するDice係数（1.0が完全一致）。
     *
     * 集合演算なのでブロックの並び順に依存せず、文字数に対して線形時間で済む。
     * レイアウト解析器が違えばブロック順は普通に食い違うため、順序非依存であることが要件になる。
     *
     * @param  string  $a  normalize()済みの文字列
     * @param  string  $b  normalize()済みの文字列
     */
    public function ngramAgreement(string $a, string $b): float
    {
        if ($a === '' && $b === '') {
            return 1.0;
        }

        if ($a === '' || $b === '') {
            return 0.0;
        }

        $gramsA = $this->bigramCounts($a);
        $gramsB = $this->bigramCounts($b);
        $totalA = array_sum($gramsA);
        $totalB = array_sum($gramsB);

        // 双方が1文字しかない場合はバイグラムを作れないので完全一致判定に落とす
        if ($totalA === 0 || $totalB === 0) {
            return $a === $b ? 1.0 : 0.0;
        }

        $intersection = 0;
        foreach ($gramsA as $gram => $count) {
            if (isset($gramsB[$gram])) {
                $intersection += min($count, $gramsB[$gram]);
            }
        }

        return 2 * $intersection / ($totalA + $totalB);
    }

    /**
     * 副指標。マルチバイト安全な編集距離から一致度を求める（Character Error Rate相当）。
     *
     * 純PHPのDPは3000文字同士で約2秒かかるため、既定では無効にしてある（§2.4）。
     * 有効にした場合も設定値でクランプする。
     *
     * @param  string  $a  normalize()済みの文字列
     * @param  string  $b  normalize()済みの文字列
     */
    public function charAgreement(string $a, string $b): ?float
    {
        if (! (bool) config('vlm.quality.consensus_edit_distance_enabled', false)) {
            return null;
        }

        if ($a === '' && $b === '') {
            return 1.0;
        }

        $maxChars = (int) config('vlm.quality.consensus_edit_distance_max_chars', 1000);
        $clampedA = $this->clampChars($a, $maxChars);
        $clampedB = $this->clampChars($b, $maxChars);

        $maxLen = max(mb_strlen($clampedA), mb_strlen($clampedB));
        if ($maxLen === 0) {
            return 1.0;
        }

        return 1.0 - ($this->mbLevenshtein($clampedA, $clampedB) / $maxLen);
    }

    /**
     * EmbeddingServiceで両テキストを埋め込み、コサイン類似度を返す。
     *
     * RAGが無効な環境、埋め込みサービスが応答しない場合はnullを返し、
     * 呼び出し側は主指標のみで判定する。
     *
     * @param  string  $a  normalize()済みの文字列
     * @param  string  $b  normalize()済みの文字列
     */
    public function semanticAgreement(string $a, string $b): ?float
    {
        if (! (bool) config('rag.enabled', false)) {
            return null;
        }

        if ($a === '' || $b === '') {
            return null;
        }

        // 埋め込みモデルには最大系列長がある。数万文字を送っても先頭しか見られない。
        $maxChars = (int) config('vlm.quality.consensus_semantic_max_chars', 2000);

        try {
            $vectors = $this->embeddingService->embed(
                [$this->clampChars($a, $maxChars), $this->clampChars($b, $maxChars)],
                EmbeddingPurpose::TextPair
            );
        } catch (Throwable $e) {
            Log::warning('[VLM] Consensus semantic agreement unavailable, embedding call failed', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if (! isset($vectors[0], $vectors[1])) {
            return null;
        }

        return $this->cosineSimilarity($vectors[0], $vectors[1]);
    }

    /**
     * 比較前の正規化（§2.5）。
     *
     * バックエンドごとにMarkdownの書式が違う（paddleocr-vl-mlxは素のテキスト行、
     * mineru/markerは見出しと表を含むMarkdown）ため、書式に由来する差を先に落とす。
     */
    public function normalize(string $text): string
    {
        $result = preg_replace('/!\[[^\]]*\]\([^)]*\)/u', '', $text) ?? $text;
        $result = preg_replace('/\[([^\]]*)\]\([^)]*\)/u', '$1', $result) ?? $result;
        $result = preg_replace('/<[^>]+>/u', '', $result) ?? $result;
        // 表の区切り行（|---|:--:| など）を行ごと落とす
        $result = preg_replace('/^[\s|:\-]{3,}$/mu', '', $result) ?? $result;
        // 行頭の見出し・引用・リスト記号
        $result = preg_replace('/^[ \t]*(#{1,6}|>|[-*+]|\d+\.)[ \t]+/mu', '', $result) ?? $result;
        // 表のパイプと強調記号
        $result = preg_replace('/[|*_`~]/u', '', $result) ?? $result;
        // 全角/半角・カタカナの表記ゆれ。VはKまたはHとの併用が必須（PHPマニュアル）
        $result = mb_convert_kana($result, 'KVas');
        // 改行と空白はレイアウト差なのですべて落とす（PHP 8.4のPCRE2はU+3000も\sに含む）

        return preg_replace('/\s+/u', '', $result) ?? $result;
    }

    /**
     * @return array<string, int> バイグラムとその出現回数
     */
    private function bigramCounts(string $text): array
    {
        $chars = mb_str_split($text);
        $counts = [];
        $last = count($chars) - 1;

        for ($i = 0; $i < $last; $i++) {
            $gram = $chars[$i].$chars[$i + 1];
            $counts[$gram] = ($counts[$gram] ?? 0) + 1;
        }

        return $counts;
    }

    private function clampChars(string $text, int $maxChars): string
    {
        if ($maxChars <= 0 || mb_strlen($text) <= $maxChars) {
            return $text;
        }

        return mb_substr($text, 0, $maxChars);
    }

    /**
     * マルチバイト安全な編集距離。空間計算量O(min(n, m))のローリング配列DP。
     */
    private function mbLevenshtein(string $a, string $b): int
    {
        $charsA = mb_str_split($a);
        $charsB = mb_str_split($b);

        if (count($charsA) < count($charsB)) {
            [$charsA, $charsB] = [$charsB, $charsA];
        }

        $lenA = count($charsA);
        $lenB = count($charsB);
        $previousRow = range(0, $lenB);

        for ($i = 1; $i <= $lenA; $i++) {
            $currentRow = [$i];
            for ($j = 1; $j <= $lenB; $j++) {
                $cost = $charsA[$i - 1] === $charsB[$j - 1] ? 0 : 1;
                $currentRow[$j] = min(
                    $currentRow[$j - 1] + 1,
                    $previousRow[$j] + 1,
                    $previousRow[$j - 1] + $cost
                );
            }
            $previousRow = $currentRow;
        }

        return $previousRow[$lenB];
    }

    private function cosineSimilarity(array $a, array $b): float
    {
        $dot = 0.0;
        $normA = 0.0;
        $normB = 0.0;

        foreach ($a as $i => $value) {
            $dot += $value * $b[$i];
            $normA += $value ** 2;
            $normB += $b[$i] ** 2;
        }

        if ($normA === 0.0 || $normB === 0.0) {
            return 0.0;
        }

        return $dot / (sqrt($normA) * sqrt($normB));
    }
}
