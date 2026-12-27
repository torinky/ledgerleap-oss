<?php

namespace App\Services\Activity;

use App\Models\ApiKey;
use App\Models\AttachedFile;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDeletion;
use App\Models\LedgerDiff;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\UserService;
use Illuminate\Database\Eloquent\Builder;

/**
 * 活動履歴の「行」をどこまで見せるかを、クエリに掛ける（ADR 5、Issue #474）。
 *
 * 内容層（変更内容、コメント、ファイル名など）は {@see ActivityContentVisibility} が別に判定する。
 * 画面（ActivityHistoryDisplay）と MCP（GetActivityLogTool）は、どちらもこのサービスを通す。
 *
 * - 監査の権限 view_activity_logs を持つ人は絞らない。
 * - それ以外は、WRITE 権限を持つフォルダの行（フォルダ、台帳定義、台帳、添付）だけを見る。
 *   点検と承認のフォルダ権限は WRITE を含むため、ここに入る。
 *   フォルダ権限が無くても、点検者か承認者に割り当てられた台帳とその添付の行は見る。
 *   削除済みの台帳は墓標（ledger_deletions）から、論理削除された定義と添付は withTrashed で辿る。
 * - フォルダに属さない管理対象の変更は、対応する閲覧権限を持つ人にだけ見せる。
 * - 検索記録と API キーの行は、本人のものだけを見せる。
 * - それ以外の種別は、監査でなければ見せない（閉じる側に倒す）。
 */
class ActivityRowScope
{
    /**
     * 監査の権限。ADR 5 で「活動履歴を閲覧できる」から「全域を監査できる」へ意味を改めた。
     */
    public const AUDIT_PERMISSION = 'view_activity_logs';

    /**
     * フォルダに属さない管理対象と、その行を見せる閲覧権限。
     *
     * @var array<class-string, string>
     */
    private const STRUCTURE_PERMISSIONS = [
        User::class => 'view_users',
        Organization::class => 'view_organizations',
        Role::class => 'view_roles',
        Permission::class => 'view_permissions',
        RoleFolderPermission::class => 'view_folder_permissions',
    ];

    public function __construct(
        private readonly WritableFolderRepository $folders,
        private readonly UserService $users,
    ) {}

    public function isAuditor(?User $user): bool
    {
        return $user instanceof User && $this->users->hasPermission($user, self::AUDIT_PERMISSION);
    }

    /**
     * 活動履歴を開いてよいか。見える行が 1 つもありえない利用者には画面を出さない。
     */
    public function canViewAny(?User $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        // 検索記録は本人の分が常に見えるため、ログインしていれば開ける。
        return true;
    }

    /**
     * 利用者に見せてよい行だけに絞る。
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function apply(Builder $query, ?User $user): Builder
    {
        if (! $user instanceof User) {
            return $query->whereRaw('0 = 1');
        }

        if ($this->isAuditor($user)) {
            return $query;
        }

        $writableFolderIds = array_values(array_map('intval', $this->folders->getWritableFolderIds($user)));

        $defineIds = LedgerDefine::withoutGlobalScopes()
            ->withTrashed()
            ->whereIn('folder_id', $writableFolderIds)
            ->select('id');

        // 点検者か承認者に割り当てられた台帳。フォルダ権限が無くても、判断する役割として履歴を見る（ADR 5）。
        $assignedLedgerIds = LedgerDiff::withoutGlobalScopes()
            ->where(fn (Builder $d) => $d->where('inspector_id', $user->id)->orWhere('approver_id', $user->id))
            ->select('ledger_id');

        $structureTypes = array_keys(array_filter(
            self::STRUCTURE_PERMISSIONS,
            fn (string $permission) => $this->users->hasPermission($user, $permission),
        ));

        return $query->where(function (Builder $q) use ($writableFolderIds, $defineIds, $assignedLedgerIds, $structureTypes, $user) {
            $q->where(fn (Builder $s) => $s->where('subject_type', Folder::class)
                ->whereIn('subject_id', $writableFolderIds))
                ->orWhere(fn (Builder $s) => $s->where('subject_type', LedgerDefine::class)
                    ->whereIn('subject_id', clone $defineIds))
                ->orWhere(fn (Builder $s) => $s->where('subject_type', Ledger::class)
                    ->where(fn (Builder $l) => $l
                        ->whereIn('subject_id', Ledger::withoutGlobalScopes()->whereIn('ledger_define_id', clone $defineIds)->select('id'))
                        ->orWhereIn('subject_id', LedgerDeletion::withoutGlobalScopes()->whereIn('ledger_define_id', clone $defineIds)->select('ledger_id'))
                        ->orWhereIn('subject_id', clone $assignedLedgerIds)))
                ->orWhere(fn (Builder $s) => $s->where('subject_type', AttachedFile::class)
                    ->where(fn (Builder $a) => $a
                        ->whereIn('subject_id', AttachedFile::withoutGlobalScopes()->whereIn('ledger_define_id', clone $defineIds)->select('id'))
                        ->orWhereIn('subject_id', AttachedFile::withoutGlobalScopes()->whereIn('ledger_id', clone $assignedLedgerIds)->select('id'))))
                ->orWhere(fn (Builder $s) => $s->whereNull('subject_type')
                    ->where('event', 'searched')
                    ->where('causer_type', User::class)
                    ->where('causer_id', $user->id))
                // 自分の API キーの発行と停止（#666）。管理者が止めた行も、持ち主には見せる。
                ->orWhere(fn (Builder $s) => $s->where('subject_type', ApiKey::class)
                    ->whereIn('subject_id', ApiKey::query()
                        ->where('tokenable_type', User::class)
                        ->where('tokenable_id', $user->id)
                        ->select('id')));

            if ($structureTypes !== []) {
                $q->orWhereIn('subject_type', $structureTypes);
            }
        });
    }
}
