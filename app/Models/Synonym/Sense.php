<?php

namespace App\Models\Synonym;

use Illuminate\Database\Eloquent\Model;

/**
 * @property Synset|null $synset
 * @property int|null $wordid
 * @property string|null $lang
 * @property string|null $rank
 * @property int|null $lexid
 * @property int|null $freq
 * @property string|null $src
 * @property-read Word|null $word
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Sense newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Sense newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Sense query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Sense whereFreq($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Sense whereLang($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Sense whereLexid($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Sense whereRank($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Sense whereSrc($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Sense whereSynset($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Sense whereWordid($value)
 *
 * @mixin \Eloquent
 */
class Sense extends Model
{
    public $incrementing = false;

    protected $connection = 'wordnet';

    protected $table = 'sense';

    public $timestamps = false;

    protected $primaryKey = ['wordid', 'synset'];

    protected $fillable = ['synset', 'wordid', 'lang', 'rank', 'lexid', 'freq', 'src'];

    public function synset()
    {
        return $this->belongsTo(Synset::class, 'synset', 'synset');
    }

    public function word()
    {
        return $this->belongsTo(Word::class, 'wordid', 'wordid');
    }

    /*    public function word()
        {
            return $this->belongsTo(Word::class, 'wordid', 'wordid')->with('word');
        }*/
}
