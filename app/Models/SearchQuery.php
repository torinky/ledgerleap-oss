<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $tenant_id
 * @property string $query_text
 * @property string|null $embedding
 * @property int $search_count
 * @property int $user_count
 * @property Carbon|null $last_searched_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, SearchQueryWord> $words
 * @property-read int|null $words_count
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchQuery newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchQuery newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchQuery query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchQuery whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchQuery whereEmbedding($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchQuery whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchQuery whereLastSearchedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchQuery whereQueryText($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchQuery whereSearchCount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchQuery whereTenantId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchQuery whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchQuery whereUserCount($value)
 *
 * @mixin \Eloquent
 */
class SearchQuery extends Model
{
    protected $fillable = [
        'tenant_id',
        'query_text',
        'embedding',
        'search_count',
        'user_count',
        'last_searched_at',
    ];

    protected $casts = [
        'search_count' => 'integer',
        'user_count' => 'integer',
        'last_searched_at' => 'datetime',
    ];

    public function words(): HasMany
    {
        return $this->hasMany(SearchQueryWord::class, 'query_id');
    }
}
