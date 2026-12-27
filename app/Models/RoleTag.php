<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $role_id
 * @property int $tag_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Role $role
 * @property-read Tag $tag
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RoleTag newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RoleTag newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RoleTag query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RoleTag whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RoleTag whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RoleTag whereRoleId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RoleTag whereTagId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RoleTag whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class RoleTag extends Pivot
{
    public $incrementing = true;

    protected $table = 'role_tag';

    protected $fillable = [
        'role_id',
        'tag_id',
    ];

    public function role()
    {
        return $this->belongsTo(Role::class);
    }

    public function tag()
    {
        return $this->belongsTo(Tag::class);
    }
}
