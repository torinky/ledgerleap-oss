<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property int $organization_id
 * @property int $is_primary
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Organization|null $organization
 * @property-read User|null $user
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserOrganization newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserOrganization newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserOrganization query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserOrganization whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserOrganization whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserOrganization whereIsPrimary($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserOrganization whereOrganizationId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserOrganization whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserOrganization whereUserId($value)
 *
 * @mixin \Eloquent
 */
class UserOrganization extends Pivot
{
    protected $table = 'user_organizations';

    protected $fillable = ['user_id', 'organization_id', 'is_primary'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }
}
