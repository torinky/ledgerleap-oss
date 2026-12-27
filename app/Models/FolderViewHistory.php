<?php

namespace App\Models;

use App\Services\FolderViewHistoryService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * ユーザーがフォルダの台帳一覧を閲覧した履歴（NAV-06「最近使ったフォルダ」）。
 *
 * ユーザー×テナント×フォルダで一意（`idx_folder_view_history_unique`）。
 * 同一フォルダを再訪すると `viewed_at` を更新する（{@see FolderViewHistoryService::record()}）。
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $user_id
 * @property int $folder_id
 * @property Carbon $viewed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Folder|null $folder
 * @property-read Tenant|null $tenant
 * @property-read User|null $user
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FolderViewHistory newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FolderViewHistory newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FolderViewHistory query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FolderViewHistory whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FolderViewHistory whereFolderId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FolderViewHistory whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FolderViewHistory whereTenantId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FolderViewHistory whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FolderViewHistory whereUserId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FolderViewHistory whereViewedAt($value)
 *
 * @mixin \Eloquent
 */
class FolderViewHistory extends Model
{
    use BelongsToTenant;

    protected $fillable = ['user_id', 'folder_id', 'viewed_at'];

    protected function casts(): array
    {
        return [
            'viewed_at' => 'datetime',
        ];
    }

    public function folder(): BelongsTo
    {
        return $this->belongsTo(Folder::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
