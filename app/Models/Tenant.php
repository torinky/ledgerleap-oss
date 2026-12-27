<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Carbon;
use Stancl\Tenancy\Database\Concerns\HasDomains;
use Stancl\Tenancy\Database\Models\Domain;
use Stancl\Tenancy\Database\Models\Tenant as BaseTenant;

/**
 * LedgerLeap のテナントモデル。
 *
 * 組織・プロジェクト単位の論理的な分離境界を表す。
 * パスベースのテナント解決や Livewire コンポーネントの
 * テナントコンテキスト復元の基盤となる。
 *
 * @property string $id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property array<array-key, mixed>|null $data
 * @property-read Collection<int, Domain> $domains
 * @property-read int|null $domains_count
 *
 * @method static \Stancl\Tenancy\Database\TenantCollection<int, static> all($columns = ['*'])
 * @method static \Database\Factories\TenantFactory factory($count = null, $state = [])
 * @method static \Stancl\Tenancy\Database\TenantCollection<int, static> get($columns = ['*'])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Tenant newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Tenant newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Tenant query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Tenant whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Tenant whereData($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Tenant whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Tenant whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class Tenant extends BaseTenant
{
    use HasDomains;
    use HasFactory;

    /**
     * 所属していない人への件数と問い合わせ先の開示から外したスペースか（#472、ADR 4 批判 2）。
     * 外すのは中央管理者で、理由を `disclosure_excluded_reason` に残す。外したスペースは件数にも責任の層にも出さない。
     */
    public function isExcludedFromDisclosure(): bool
    {
        return (bool) $this->getAttribute('disclosure_excluded');
    }

    /** 開示から外す。理由は必須（`information-visibility-policy` の「伏せるなら理由を書く」）。 */
    public function excludeFromDisclosure(string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new \InvalidArgumentException('開示から外す理由は必須です。');
        }

        $this->disclosure_excluded = true;
        $this->disclosure_excluded_reason = $reason;
        $this->save();
    }

    /** 開示に戻す。 */
    public function includeInDisclosure(): void
    {
        $this->disclosure_excluded = false;
        $this->disclosure_excluded_reason = null;
        $this->save();
    }
}
