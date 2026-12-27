<?php

namespace App\Models\Synonym;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string|null $synset
 * @property string|null $pos
 * @property string|null $name
 * @property string|null $src
 * @property-read Collection<int, Sense> $senses
 * @property-read int|null $senses_count
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Synset newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Synset newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Synset query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Synset whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Synset wherePos($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Synset whereSrc($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Synset whereSynset($value)
 *
 * @mixin \Eloquent
 */
class Synset extends Model
{
    public $incrementing = false;

    protected $connection = 'wordnet';

    protected $table = 'synset';

    public $timestamps = false;

    protected $fillable = ['synset', 'pos', 'name', 'src'];

    public function senses()
    {
        return $this->hasMany(Sense::class, 'synset', 'synset');
    }
}
