<?php

namespace App\Models\Synonym;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int|null $wordid
 * @property string|null $lang
 * @property string|null $lemma
 * @property string|null $pron
 * @property string|null $pos
 * @property-read Collection<int, Sense> $senses
 * @property-read int|null $senses_count
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Word newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Word newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Word query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Word whereLang($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Word whereLemma($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Word wherePos($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Word wherePron($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Word whereWordid($value)
 *
 * @mixin \Eloquent
 */
class Word extends Model
{
    protected $connection = 'wordnet';

    protected $table = 'word';

    // wordidを主キーとして設定
    protected $primaryKey = 'wordid';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = ['wordid', 'lang', 'lemma', 'pron', 'pos'];

    public function senses()
    {
        return $this->hasMany(Sense::class, 'wordid', 'wordid');
    }

    public function synonyms()
    {
        return $this->senses()
            ->join('sense as s2', 'sense.synset', '=', 's2.synset')
            ->join('word as w2', 's2.wordid', '=', 'w2.wordid')
            ->where('w2.wordid', '!=', $this->wordid);
    }
}
