<?php

namespace App\Models\Synonym;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Class TansiV110
 *
 * @property $WORD
 * @property $pronunciation1
 * @property $pronunciation2
 * @property $category1
 * @property $category2
 * @property $CANDIDATES
 *
 * @mixin Builder
 *
 * @method static Builder<static>|Tansi newModelQuery()
 * @method static Builder<static>|Tansi newQuery()
 * @method static Builder<static>|Tansi query()
 * @method static Builder<static>|Tansi whereCANDIDATES($value)
 * @method static Builder<static>|Tansi whereCategory1($value)
 * @method static Builder<static>|Tansi whereCategory2($value)
 * @method static Builder<static>|Tansi wherePronunciation1($value)
 * @method static Builder<static>|Tansi wherePronunciation2($value)
 * @method static Builder<static>|Tansi whereWORD($value)
 *
 * @mixin \Eloquent
 */
class Tansi extends Model
{
    protected $connection = 'tansi';

    protected $table = 'TANSI_V110';

    // wordidを主キーとして設定
    protected $primaryKey = 'WORD';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = ['WORD', 'pronunciation1', 'pronunciation2', 'category1', 'category2', 'CANDIDATES'];
}
