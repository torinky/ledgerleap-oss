<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $tenant_id
 * @property string $keyword
 * @property string|null $lemma
 * @property string|null $reading
 * @property string|null $pos
 * @property string|null $pos_sub
 * @property bool $is_proper_noun
 * @property int $search_count
 * @property int $user_count
 * @property Carbon|null $last_searched_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchKeyword newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchKeyword newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchKeyword query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchKeyword whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchKeyword whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchKeyword whereIsProperNoun($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchKeyword whereKeyword($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchKeyword whereLastSearchedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchKeyword whereLemma($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchKeyword wherePos($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchKeyword wherePosSub($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchKeyword whereReading($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchKeyword whereSearchCount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchKeyword whereTenantId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchKeyword whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchKeyword whereUserCount($value)
 *
 * @mixin \Eloquent
 */
class SearchKeyword extends Model
{
    protected $fillable = [
        'tenant_id',
        'keyword',
        'lemma',
        'reading',
        'pos',
        'pos_sub',
        'is_proper_noun',
        'search_count',
        'user_count',
        'last_searched_at',
    ];

    protected $casts = [
        'is_proper_noun' => 'boolean',
        'search_count' => 'integer',
        'user_count' => 'integer',
        'last_searched_at' => 'datetime',
    ];
}
