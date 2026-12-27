<?php

namespace App\Models;

use App\Enums\FolderPermissionType;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Lang;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property int $id
 * @property int $role_id
 * @property int $folder_id
 * @property int|null $modifier_id
 * @property FolderPermissionType $permission
 * @property int|null $notification_type_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, CustomActivity> $activitiesAsSubject
 * @property-read int|null $activities_as_subject_count
 * @property-read Folder|null $folder
 * @property-read NotificationType|null $notificationType
 * @property-read Role $role
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RoleFolderPermission newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RoleFolderPermission newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RoleFolderPermission query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RoleFolderPermission whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RoleFolderPermission whereFolderId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RoleFolderPermission whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RoleFolderPermission whereModifierId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RoleFolderPermission whereNotificationTypeId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RoleFolderPermission wherePermission($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RoleFolderPermission whereRoleId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RoleFolderPermission whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class RoleFolderPermission extends Pivot
{
    use LogsActivity;

    protected $table = 'role_folder_permissions';

    /**
     * The primary key associated with the table.
     *
     * @var string
     */
    protected $primaryKey = 'id';

    /**
     * Indicates if the model's ID is auto-incrementing.
     *
     * @var bool
     */
    public $incrementing = true;

    protected $fillable = [
        'role_id',
        'folder_id',
        'permission',
        'modifier_id',
        'notification_type_id',
    ];

    protected $casts = [
        'permission' => FolderPermissionType::class,
    ];

    // Optionally disable logging of empty attributes.
    public function attributeValuesToBeLogged(): array
    {
        //        $attributes = parent::attributeValues();
        $attributes = $this->getAttributes();

        return array_filter($attributes, function ($value, $key) {
            return $key !== '';
        }, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Get the notification type that the permission relates to.
     */
    public function notificationType(): BelongsTo
    {
        return $this->belongsTo(NotificationType::class);
    }

    public function folder(): BelongsTo
    {
        return $this->belongsTo(Folder::class);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * ログに記録する項目
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->useLogName('roleFolderPermission')
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $eventName) => $this->getLogDescriptionForEvent($eventName));
    }

    /**
     * ログに記録する際のメッセージを取得
     */
    protected function getLogDescriptionForEvent(string $eventName): string
    {
        $key = "activitylog.default_message.roleFolderPermission_{$eventName}";

        // 言語ファイルにキーがあれば、言語ファイルから取得。なければ、デフォルト値を返す
        return Lang::has($key) ? trans($key) : "フォルダー権限またはフォルダー通知が{$eventName}されました";
    }
}
