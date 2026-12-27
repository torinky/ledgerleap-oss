<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Kalnoy\Nestedset\Collection;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property int $id
 * @property string $label
 * @property string $pattern
 * @property string $url_template
 * @property string|null $description
 * @property int $priority
 * @property bool $is_enabled
 * @property bool $open_in_new_tab
 * @property string|null $link_type
 * @property string|null $tenant_id
 * @property int|null $creator_id
 * @property int|null $modifier_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, CustomActivity> $activitiesAsSubject
 * @property-read int|null $activities_as_subject_count
 * @property-read User|null $creator
 * @property-read AutoLinkScope|null $pivot
 * @property-read Collection<int, Folder> $folders
 * @property-read int|null $folders_count
 * @property-read User|null $modifier
 * @property-read \Illuminate\Database\Eloquent\Collection<int, AutoLinkScope> $scopes
 * @property-read int|null $scopes_count
 * @property-read Tenant|null $tenant
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AutoLink able()
 * @method static \Database\Factories\AutoLinkFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AutoLink newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AutoLink newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AutoLink query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AutoLink whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AutoLink whereCreatorId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AutoLink whereDescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AutoLink whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AutoLink whereIsEnabled($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AutoLink whereLabel($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AutoLink whereLinkType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AutoLink whereModifierId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AutoLink whereOpenInNewTab($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AutoLink wherePattern($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AutoLink wherePriority($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AutoLink whereTenantId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AutoLink whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AutoLink whereUrlTemplate($value)
 *
 * @mixin \Eloquent
 */
class AutoLink extends Model
{
    use HasFactory;
    use LogsActivity;

    protected $fillable = [
        'label',
        'pattern',
        'url_template',
        'description',
        'priority',
        'is_enabled',
        'open_in_new_tab',
        'link_type',
        'tenant_id',
        'creator_id',
        'modifier_id',
    ];

    /** link_type が未設定のレコードを安全に扱えるようにデフォルト値を設定 */
    protected $attributes = [
        'link_type' => 'default',
    ];

    protected $casts = [
        'is_enabled' => 'boolean',
        'open_in_new_tab' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function (AutoLink $autoLink) {
            if (Auth::check()) {
                $autoLink->creator_id = Auth::id();
                $autoLink->modifier_id = Auth::id();
            }
        });

        static::updating(function (AutoLink $autoLink) {
            if (Auth::check()) {
                $autoLink->modifier_id = Auth::id();
            }
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'label',
                'pattern',
                'url_template',
                'description',
                'priority',
                'is_enabled',
                'open_in_new_tab',
                'tenant_id',
            ])
            ->logOnlyDirty()
            ->setDescriptionForEvent(fn (string $eventName) => "自動リンク「{$this->label}」を{$this->getEventDescription($eventName)}しました");
    }

    private function getEventDescription(string $eventName): string
    {
        return match ($eventName) {
            'created' => '作成',
            'updated' => '更新',
            'deleted' => '削除',
            default => '操作',
        };
    }

    public function scopes()
    {
        return $this->hasMany(AutoLinkScope::class);
    }

    public function scopeable()
    {
        return $this->morphedByMany(Folder::class, 'scopeable', 'auto_link_scopes');
    }

    public function folders()
    {
        return $this->morphedByMany(Folder::class, 'scopeable', 'auto_link_scopes')
            ->using(AutoLinkScope::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    public function modifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'modifier_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
