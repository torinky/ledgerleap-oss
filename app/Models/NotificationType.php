<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property string|null $description
 * @property string|null $model
 * @property string|null $route
 * @property string|null $folder_relation
 * @property string|null $event
 * @property int $default_notify
 * @property int $enabled
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NotificationType newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NotificationType newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NotificationType query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NotificationType whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NotificationType whereDefaultNotify($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NotificationType whereDescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NotificationType whereEnabled($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NotificationType whereEvent($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NotificationType whereFolderRelation($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NotificationType whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NotificationType whereModel($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NotificationType whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NotificationType whereRoute($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NotificationType whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class NotificationType extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'description',
        'model',
        'route',
        'folder_relation',
        'event',
        'default_notify',
        'enabled',
    ];

    /**
     * Get the related folder for this notification type.
     *
     * @return mixed
     */
    public function folder()
    {
        if (! $this->folder_relation) {
            return null;
        }

        // リレーションシップパスを使ってフォルダーを取得
        return data_get($this, $this->folder_relation);
    }

    /**
     * Check if this notification type is for the given model.
     *
     * @param  mixed  $model
     */
    public function isForModel($model): bool
    {
        return $this->model === get_class($model);
    }
}
