<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\MorphPivot;

/**
 * @property int $auto_link_id
 * @property string $scopeable_type
 * @property int $scopeable_id
 * @property-read AutoLink $autoLink
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AutoLinkScope newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AutoLinkScope newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AutoLinkScope query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AutoLinkScope whereAutoLinkId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AutoLinkScope whereScopeableId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AutoLinkScope whereScopeableType($value)
 *
 * @mixin \Eloquent
 */
class AutoLinkScope extends MorphPivot
{
    protected $table = 'auto_link_scopes';

    public $timestamps = false;

    /**
     * 親モデルのタイムスタンプを更新するリレーション
     *
     * @var string[]
     */
    protected $touches = ['autoLink'];

    public function autoLink()
    {
        return $this->belongsTo(AutoLink::class);
    }
}
