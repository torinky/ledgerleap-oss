<?php

namespace App\Traits;

use App\Filament\Pages\RoleParticipants;
use App\Filament\Resources\RoleResource;
use App\Models\Role;
use Illuminate\Support\Facades\Gate;

/**
 * ロールバッジ等のリンク先を、閲覧者の権限に応じて出し分ける（#332）。
 *
 * view_roles/manage_roles保有者はRoleResourceの編集画面へ、それ以外で
 * RolePolicy::viewParticipants()が許可される場合（A4等）は閲覧専用の
 * RoleParticipantsへ、どちらも不可なら遷移先なし（null）を返す。
 */
trait ResolvesRoleLinkUrl
{
    /**
     * ロールIDごとのリンク先URLのリクエスト内メモ化キャッシュ。
     * 一覧表示（ロールバッジのループ等）で同じロールに対して繰り返し呼ばれても、
     * viewParticipants()内のRoleFolderPermissionクエリを再実行しないため。
     *
     * @var array<int, string|null>
     */
    protected array $roleLinkUrlCache = [];

    public function roleLinkUrl(Role $role): ?string
    {
        if (array_key_exists($role->id, $this->roleLinkUrlCache)) {
            return $this->roleLinkUrlCache[$role->id];
        }

        if (Gate::allows('view', Role::class)) {
            return $this->roleLinkUrlCache[$role->id] = RoleResource::getUrl('edit', ['record' => $role->id]);
        }

        if (Gate::allows('viewParticipants', $role)) {
            return $this->roleLinkUrlCache[$role->id] = RoleParticipants::getUrl(['role' => $role->id]);
        }

        return $this->roleLinkUrlCache[$role->id] = null;
    }
}
