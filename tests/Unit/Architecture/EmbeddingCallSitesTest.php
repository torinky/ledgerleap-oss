<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\Attributes\Test;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * 埋め込みの使い道（`EmbeddingPurpose`）を選ぶ所と、埋め込みサービスを呼ぶ所を固定する。
 *
 * 使い道を間違えると、接頭辞が合わず、点数の意味が変わる（#676 の測定で、検索クエリと記録の本文を同じ扱いにして点数が 10 点ほど動いた）。
 * 試験は通り、実機の点数だけが静かにずれる。
 * そこで、使い道を選ぶ所が増えたり減ったりしたら落とし、`開発規約` の選び方を読み直してから一覧を直させる。
 *
 * 見るのは `app/` の `EmbeddingPurpose::<ケース>` の使用と、埋め込みサービスの設定（`rag.embedding_service.url`）と `/embed` への HTTP 送信。
 */
class EmbeddingCallSitesTest extends TestCase
{
    /**
     * 使い道を選ぶ所（`クラスの完全名::ケース名`）。足すときは、使い道が合う理由を書く。
     */
    private const REVIEWED = [
        // 利用者が入れた語や文で、記録の索引を引く。索引は IndexDocument で作ってあるので、探す側は query の接頭辞。
        'App\Jobs\Embedding\ComputeQueryEmbedding::SearchQuery',
        // 記録の本文を索引に入れる。探される側なので passage の接頭辞。
        'App\Jobs\ProcessLedgerForRagJob::IndexDocument',
        // 検索の入力欄の語から候補を出す。入力は利用者の問い合わせなので SearchQuery。
        'App\Services\Ledger\SearchKeywordService::SearchQuery',
        // 記録の本文を問い合わせにして、近い記録を索引から探す。索引を引くので query の接頭辞を使う RecordMatch。
        'App\Services\Ledger\RelatedLedgerService::RecordMatch',
        // 2 つの文を同じ扱いで直接比べる（索引は引かない）。similarity の接頭辞。
        'App\Services\Vlm\OutputConsensusChecker::TextPair',
        // 既定引数の SearchQuery と、索引を引けない使い道を弾く例外の文。ここは選ぶ所ではなく、索引を引ける使い道かの確認。
        'App\Services\RagSearchService::SearchQuery',
    ];

    /** 埋め込みサービスの URL を読み、`/embed` へ送ってよいクラス。 */
    private const HTTP_OWNER = 'App\Services\EmbeddingService';

    #[Test]
    public function embedding_purpose_call_sites_match_the_reviewed_list(): void
    {
        $found = [];
        foreach ($this->appPhpFiles() as $path => $source) {
            if (str_ends_with($path, 'app/Enums/EmbeddingPurpose.php')) {
                continue;
            }
            if (! preg_match_all('/\bEmbeddingPurpose::([A-Za-z]+)\b/', $source, $m)) {
                continue;
            }
            $class = $this->classOf($source);
            foreach (array_unique($m[1]) as $case) {
                if ($case === 'class') {
                    continue;
                }
                $found[] = "{$class}::{$case}";
            }
        }
        sort($found);
        $expected = self::REVIEWED;
        sort($expected);

        $added = array_values(array_diff($found, $expected));
        $removed = array_values(array_diff($expected, $found));

        $message = '';
        if ($added !== []) {
            $message .= '埋め込みの使い道を選ぶ所が増えた: '.implode(', ', $added)."\n";
        }
        if ($removed !== []) {
            $message .= '埋め込みの使い道を選ぶ所が減った: '.implode(', ', $removed)."\n";
        }
        $message .= '`開発規約` の選び方を読み、使い道が合っているかを確かめてから REVIEWED に足す（減ったときは REVIEWED から消す）。';

        $this->assertSame($expected, $found, $message);
    }

    #[Test]
    public function embedding_purpose_is_not_imported_under_another_name(): void
    {
        // 別名（use ... EmbeddingPurpose as P）で書くと、上の一覧の走査をすり抜ける
        $offenders = [];
        foreach ($this->appPhpFiles() as $path => $source) {
            if (preg_match('/^use\s+[\\\w]*EmbeddingPurpose\s+as\s+/mi', $source)) {
                $offenders[] = (string) $this->classOf($source);
            }
        }

        $this->assertSame([], $offenders, 'EmbeddingPurpose は別名を付けずに使う。一覧の試験が使い道を選ぶ所を見つけられなくなる。');
    }

    #[Test]
    public function only_the_embedding_service_reads_its_url_and_posts_to_embed(): void
    {
        $offenders = [];
        foreach ($this->appPhpFiles() as $path => $source) {
            $class = $this->classOf($source);
            if ($class === self::HTTP_OWNER) {
                continue;
            }
            // `rag.embedding_service.url` を読む所。timeout や待機秒数の設定は読んでよい。
            if (preg_match("/rag\.embedding_service\.url|['\"]rag\.embedding_service['\"]|\['url'\]/", $source) && str_contains($source, 'embedding_service')) {
                $offenders[] = "{$class}: rag.embedding_service.url を読んでいる";
            }
            // `/embed` へ送る所（`/embed` の直後が単語の続きでないもの）。
            if (preg_match('#/embed(?![A-Za-z0-9_])#', $source)) {
                $offenders[] = "{$class}: /embed へ送っている";
            }
        }

        $this->assertSame([], $offenders, '埋め込みサービスは '.self::HTTP_OWNER.' だけが呼ぶ。ほかは EmbeddingService::embed() を使い、使い道（EmbeddingPurpose）を選ぶ。');
    }

    /**
     * @return \Generator<string, string> パス => 中身
     */
    private function appPhpFiles(): \Generator
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app'), RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() === 'php') {
                yield $file->getPathname() => (string) file_get_contents($file->getPathname());
            }
        }
    }

    private function classOf(string $source): ?string
    {
        if (! preg_match('/^namespace\s+([^;]+);/m', $source, $ns) || ! preg_match('/^(?:final\s+|abstract\s+)*(?:class|enum|trait|interface)\s+(\w+)/m', $source, $cls)) {
            return null;
        }

        return $ns[1].'\\'.$cls[1];
    }
}
