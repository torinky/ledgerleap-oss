<?php

namespace App\Models;

use App\Enums\TagSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * @property int $id
 * @property string|null $tenant_id
 * @property int $ledger_define_id
 * @property int $folder_id
 * @property int $creator_id
 * @property int $modifier_id
 * @property string $name
 * @property TagSource $source
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $creator
 * @property-read Ledger|null $define
 * @property-read Folder|null $folder
 * @property-read LedgerDefine|null $ledgerDefine
 * @property-read User|null $modifier
 * @property-read RoleTag|null $pivot
 * @property-read Collection<int, Role> $roles
 * @property-read int|null $roles_count
 * @property-read Tenant|null $tenant
 *
 * @method static \Database\Factories\TagFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Tag newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Tag newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Tag query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Tag whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Tag whereCreatorId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Tag whereFolderId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Tag whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Tag whereLedgerDefineId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Tag whereModifierId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Tag whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Tag whereTenantId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Tag whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class Tag extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $fillable = [
        'folder_id', 'ledger_define_id', 'creator_id', 'modifier_id', 'name', 'source',
    ];

    protected $attributes = [
        'source' => 'user',
    ];

    protected $casts = [
        'source' => TagSource::class,
    ];

    /**
     * 利用者が付けたタグだけに絞る。システムが付けた分類は含めない。
     */
    public function scopeUserSourced(Builder $query): Builder
    {
        return $query->where('source', TagSource::User->value);
    }

    /**
     * システムが付けた分類のタグだけに絞る（IMP-06c）。
     */
    public function scopeSystemSourced(Builder $query): Builder
    {
        return $query->where('source', TagSource::System->value);
    }

    public function isSystemSourced(): bool
    {
        return $this->source === TagSource::System;
    }

    public function define()
    {
        // Tag.ledger_define_id と Ledger.ledger_define_id が一致する最初の Ledger を取得する
        // hasOne(関連モデル, 外部キー, ローカルキー)
        return $this->hasOne(Ledger::class, 'ledger_define_id', 'ledger_define_id');
    }

    public function folder()
    {
        return $this->belongsTo(Folder::class, 'folder_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    public function modifier()
    {
        return $this->belongsTo(User::class, 'modifier_id');
    }

    public function roles()
    {
        return $this->belongsToMany(Role::class, 'role_tag')
            ->using(RoleTag::class);
    }

    public function ledgerDefine()
    {
        return $this->belongsTo(LedgerDefine::class, 'ledger_define_id');
    }
}
