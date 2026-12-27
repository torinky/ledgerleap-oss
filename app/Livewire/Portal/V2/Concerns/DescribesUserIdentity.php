<?php

namespace App\Livewire\Portal\V2\Concerns;

use App\Models\User;

/**
 * ポータル（v2）で、利用者の所属とできることを平易な文で組み立てる（G3-a、SC33）。
 *
 * 旧ポータルの「主なできること」（MP-B04）と同じ 8 項目を調べ、持つものと持たないものに分ける。
 * 「あなたの役割と、できること」の欄と「はじめに」の達成の判定が同じ値を読むよう、1 か所に置く。
 */
trait DescribesUserIdentity
{
    /** @var array<int, string> */
    private array $identityPermissions = [
        'create_ledgers',
        'update_ledgers',
        'create_ledger_defines',
        'create_folders',
        'update_folders',
        'manage_users',
        'manage_organizations',
        'view_activity_logs',
    ];

    /** @var array<string, string> 権限の名前と文言のキーが違うもの。 */
    private array $identityPermissionLabelKeys = [
        'manage_users' => 'manage_user',
        'manage_organizations' => 'manage_organization',
    ];

    /**
     * @return array{primary: ?string, others: array<int, string>, can: array<int, string>}
     */
    protected function describeIdentity(User $user): array
    {
        $primary = $user->primaryOrganization();

        $others = $user->organizations()->orderBy('name')->get()
            ->reject(fn ($organization) => $organization->id === $primary?->id)
            ->map(fn ($organization) => (string) $organization->name)
            ->values()
            ->all();

        return [
            'primary' => $primary?->name,
            'others' => $others,
            'can' => $this->describePermissions($user),
        ];
    }

    /**
     * 8 項目の権限のうち、持つものの平易な文。所属は読まない（はじめにの達成の判定に使う）。
     *
     * @return array<int, string>
     */
    protected function describePermissions(User $user): array
    {
        $granted = $user->getAllUniquePermissions()->pluck('name')->all();

        $can = [];
        foreach (array_intersect($this->identityPermissions, $granted) as $permission) {
            // 権限の名前は複数形（manage_users）、文言のキーは単数形（manage_user）。旧のポータルはこのずれで 2 項目を捨てていた（MP-B08、#648）。
            $key = 'ledger.permission_description.'.($this->identityPermissionLabelKeys[$permission] ?? $permission);
            if (trans()->has($key)) {
                $can[] = (string) __($key);
            }
        }

        return $can;
    }
}
