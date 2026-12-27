<?php

namespace App\Enums;

use App\Services\EmbeddingService;

/**
 * 埋め込みを何のために作るか。
 *
 * 接頭辞の付け方はモデルごとに違う。
 * 呼び出し側は使い道だけを選び、接頭辞は `config/rag.php` のモデル設定から引く。
 * モデルを替えるときは、config の接頭辞だけを直せばよい。
 *
 * @see EmbeddingService::embed()
 */
enum EmbeddingPurpose: string
{
    /** 語や文で記録を探すときの問い合わせ。索引の文書と比べる。 */
    case SearchQuery = 'search_query';

    /** 索引に入れる記録の本文。 */
    case IndexDocument = 'index_document';

    /** ある記録に近い記録を探す。記録の本文を問い合わせにして索引を引く。 */
    case RecordMatch = 'record_match';

    /** 2 つの文を直接比べる。両方を同じ扱いで埋め込む。 */
    case TextPair = 'text_pair';

    /**
     * モデルの接頭辞の役割（config の `prefix` の鍵）に写す。
     *
     * @return 'query'|'passage'|'similarity'
     */
    public function prefixRole(): string
    {
        return match ($this) {
            self::SearchQuery, self::RecordMatch => 'query',
            self::IndexDocument => 'passage',
            self::TextPair => 'similarity',
        };
    }

    /** 索引（検索文書として埋め込んだ記録）を引ける使い道か。 */
    public function canQueryIndex(): bool
    {
        return $this === self::SearchQuery || $this === self::RecordMatch;
    }
}
