<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $query_id
 * @property string $word
 * @property-read SearchQuery|null $searchQuery
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchQueryWord newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchQueryWord newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchQueryWord query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchQueryWord whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchQueryWord whereQueryId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchQueryWord whereWord($value)
 *
 * @mixin \Eloquent
 */
class SearchQueryWord extends Model
{
    /**
     * Mroonga が内部で付ける全文索引の名前（`{表名}#{索引名}.index`）。
     *
     * `Ledger::FULLTEXT_INDEX_COLUMNS` と同じ役割（#479 計画 §2.6）。
     *
     * @var array<int, string>
     */
    public const FULLTEXT_INDEX_COLUMNS = ['search_query_words#ft_word.index'];

    public $timestamps = false;

    protected $fillable = [
        'query_id',
        'word',
    ];

    public function searchQuery(): BelongsTo
    {
        return $this->belongsTo(SearchQuery::class, 'query_id');
    }
}
