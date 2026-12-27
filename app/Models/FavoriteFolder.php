<?php

namespace App\Models;

use App\Services\FavoriteFolderService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * ユーザーが登録したお気に入りフォルダ（NAV-07「お気に入りフォルダ」）。
 *
 * ユーザー×テナント×フォルダで一意（`idx_favorite_folder_unique`）。
 * 登録・解除は {@see FavoriteFolderService::toggle()} が担う。
 * `updated_at` は持たず、登録順（`created_at`）のみを保持する。
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $user_id
 * @property int $folder_id
 * @property Carbon|null $created_at
 * @property-read Folder|null $folder
 * @property-read Tenant|null $tenant
 * @property-read User|null $user
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FavoriteFolder newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FavoriteFolder newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FavoriteFolder query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FavoriteFolder whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FavoriteFolder whereFolderId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FavoriteFolder whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FavoriteFolder whereTenantId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FavoriteFolder whereUserId($value)
 *
 * @mixin \Eloquent
 */
class FavoriteFolder extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'folder_id'];

    public function folder(): BelongsTo
    {
        return $this->belongsTo(Folder::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
