<?php

namespace App\Filament\Resources\FolderResource\RelationManagers;

use App\Enums\FolderPermissionType;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Policies\RolePolicy;
use App\Repositories\WritableFolderRepository;
use Filament\Actions\AttachAction;
use Filament\Actions\DetachAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;

/**
 * フォルダ編集画面の「フォルダー権限」タブ。
 *
 * タブの表示は「Role の viewAny 通過」または「対象フォルダが操作者の管理フォルダに含まれる」で判定する（#337）。
 * `FolderPolicy::update()` は #561 で管理の段に揃えたが、表示条件には流用しない。
 * 流用すると、Policy が再び緩んだとき、WRITE のみの保持者が自分の所属ロールを ADMIN でアタッチする自己昇格経路になる。
 *
 * 書き込み（アタッチ、デタッチ、インライン編集）は 2 層で検証する。
 * 第 1 層は Super Admin を除く全員に対する「対象フォルダが管理フォルダに含まれること」。
 * 第 2 層は view_roles/manage_roles を持たない操作者（A4）に対する「対象ロールの全フォルダ権限が
 * 操作者の管理フォルダに完全に含まれること」（完全包含、#335 §3.5）。
 */
class RoleFolderPermissionRelationManager extends RelationManager
{
    protected static string $relationship = 'accessibleRoles'; // Folderモデルに定義されているリレーションシップ名

    protected static ?string $recordTitleAttribute = 'name';

    /**
     * リクエスト内メモ化: 操作者の管理フォルダ ID 一覧。
     */
    private ?array $memoManageableFolderIds = null;

    /**
     * リクエスト内メモ化: 操作者がロール全件の閲覧権限（view_roles/manage_roles）を持つか。
     */
    private ?bool $memoHasGlobalRoleVisibility = null;

    /**
     * リクエスト内メモ化: ロール ID ごとの完全包含判定。
     */
    private array $memoRoleWithinScope = [];

    /**
     * リクエスト内メモ化: フォルダに紐づく全ロールの完全包含判定を一括計算済みか。
     */
    private bool $memoRoleScopePrimed = false;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('ledger.folder.permission');
    }

    public static function getModelLabel(): string
    {
        return __('ledger.folder.permission');
    }

    public static function getPluralModelLabel(): string
    {
        return __('ledger.folder.permission');
    }

    /**
     * タブの表示可否。
     *
     * Filament 既定の判定（リレーション先 Role の viewAny）に加えて、
     * 対象フォルダに ADMIN 権限を持つ操作者（A4）にも表示する。
     */
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        if (parent::canViewForRecord($ownerRecord, $pageClass)) {
            return true;
        }

        $user = Auth::user();

        return $user !== null
            && in_array($ownerRecord->getKey(), app(WritableFolderRepository::class)->getManageableFolderIds($user));
    }

    public function table(Table $table): Table
    {
        $folder = $this->getOwnerRecord();
        $existingRoleIds = RoleFolderPermission::where('folder_id', $folder->id)
            ->WhereNotIn('permission', [FolderPermissionType::NOTIFY_ON, FolderPermissionType::NOTIFY_OFF])
            ->pluck('role_id');

        return $table
            ->heading(__('ledger.folder.permission'))
            ->columns([
                TextColumn::make('name')
                    ->label(__('role.role'))
                    ->searchable(),
                SelectColumn::make('permission')
                    ->label(__('ledger.folder.permission'))
                    ->options(function () {
                        return collect(FolderPermissionType::cases())
                            ->filter(function ($folderPermission) {
                                return $folderPermission->isAccessType();
                            })
                            ->mapWithKeys(function ($folderPermission) {
                                return [$folderPermission->value => __('permission.name.'.$folderPermission->value)];
                            })->toArray();
                    })
                    ->disabled(fn (Role $record): bool => ! $this->canModifyRow($record))
                    ->tooltip(fn (Role $record): ?string => $this->rowDeniedReason($record))
                    // afterStateUpdated ではなく updateStateUsing で保存を置き換える。
                    // デフォルトの保存処理は afterStateUpdated より先にピボットを更新するため、
                    // 事前検証と変更前値の記録がそこでは成立しない。
                    ->updateStateUsing(function ($state, Role $record) {
                        $currentPermission = RoleFolderPermission::where('role_id', $record->id)
                            ->where('folder_id', $this->getOwnerRecord()->id)
                            ->whereNotIn('permission', [FolderPermissionType::NOTIFY_ON, FolderPermissionType::NOTIFY_OFF])
                            ->first();

                        if (! $this->canModifyRow($record)) {
                            $this->denyWrite($this->rowDeniedReason($record));

                            return $this->permissionValue($currentPermission?->permission);
                        }

                        $roleFolderPermission = $currentPermission;

                        if (! is_null($roleFolderPermission)) {
                            $oldPermission = $this->permissionValue($roleFolderPermission->permission);
                            $roleFolderPermission->permission = $state;
                            $roleFolderPermission->save();

                            $this->logPermissionChange($record, 'updated', [
                                'old_permission' => $oldPermission,
                                'new_permission' => $this->permissionValue($state),
                            ]);
                            $this->flushPermissionCaches();
                        }

                        return $state;
                    }),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                AttachAction::make()->form([
                    Select::make('recordId')
                        ->label(__('role.role'))
                        ->options(function () use ($existingRoleIds) {
                            $query = Role::query()->whereNotIn('id', $existingRoleIds);

                            if (! $this->hasGlobalRoleVisibility()) {
                                $query->whereNotIn('id', RoleFolderPermission::query()
                                    ->whereNotIn('folder_id', $this->manageableFolderIds())
                                    ->select('role_id'));
                            }

                            return $query->pluck('name', 'id');
                        })->searchable()
                        ->required(),
                    Select::make('permission')
                        ->label(__('permission.title'))
                        ->options(function () {
                            return collect(FolderPermissionType::cases())
                                ->filter(function ($folderPermission) {
                                    return $folderPermission->isAccessType();
                                })
                                ->mapWithKeys(function ($folderPermission) {
                                    return [$folderPermission->value => __('permission.name.'.$folderPermission->value)];
                                })->toArray();
                        })
                        ->required(),
                ])
                    ->visible(fn (): bool => $this->canWriteToOwnerFolder())
                    ->before(function (AttachAction $action, array $data) {
                        if (! $this->canWriteToOwnerFolder()) {
                            $this->denyWrite(__('permission.folder_not_manageable'));
                            $action->halt();
                        }

                        $role = Role::find($data['recordId'] ?? null);
                        if ($role !== null && ! $this->roleWithinManagementScope($role)) {
                            $this->denyWrite(__('permission.role_not_in_management_scope'));
                            $action->halt();
                        }
                    })
                    ->using(function (array $data, string $model) {
                        if (is_null($data['recordId'])) {
                            return null;
                        }
                        $folder = $this->getOwnerRecord();
                        $data['role_id'] = $data['recordId'];
                        $data['folder_id'] = $folder->id;
                        $data['notification_type_id'] = null;
                        $data['modifier_id'] = auth()->id();

                        $existFolderPermission = RoleFolderPermission::where('role_id', $data['role_id'])
                            ->whereNotIn('permission', [FolderPermissionType::NOTIFY_ON, FolderPermissionType::NOTIFY_OFF])
                            ->where('folder_id', $data['folder_id'])
                            ->first();
                        if ($existFolderPermission) {
                            $oldPermission = $this->permissionValue($existFolderPermission->permission);
                            $existFolderPermission->update($data);
                            $result = $existFolderPermission;
                        } else {
                            $oldPermission = null;
                            $result = RoleFolderPermission::create($data);
                        }

                        $role = Role::find($data['role_id']);
                        if ($role !== null) {
                            $this->logPermissionChange($role, 'attached', [
                                'old_permission' => $oldPermission,
                                'new_permission' => $this->permissionValue($data['permission'] ?? null),
                            ]);
                        }
                        $this->flushPermissionCaches();

                        return $result;
                    })
                    ->icon('heroicon-o-link')
                    ->color('primary'),
            ])->actions([
                DetachAction::make()
                    ->visible(fn (Role $record): bool => $this->canModifyRow($record))
                    ->before(function (DetachAction $action, Role $record) {
                        if (! $this->canModifyRow($record)) {
                            $this->denyWrite($this->rowDeniedReason($record));
                            $action->halt();
                        }

                        // detach は accessibleRoles リレーションの wherePivotNotIn により
                        // 通知行（NOTIFY_ON/OFF）を残すため、監査ログも実際に消える行だけを記録する
                        $detachedPermissions = RoleFolderPermission::where('role_id', $record->id)
                            ->where('folder_id', $this->getOwnerRecord()->id)
                            ->whereNotIn('permission', [FolderPermissionType::NOTIFY_ON, FolderPermissionType::NOTIFY_OFF])
                            ->pluck('permission')
                            ->map(fn ($v) => $this->permissionValue($v))
                            ->all();

                        $this->logPermissionChange($record, 'detached', [
                            'old_permissions' => $detachedPermissions,
                        ]);
                    })
                    ->after(function () {
                        $this->flushPermissionCaches();
                    }),
            ])->bulkActions([
                //
            ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->schema([]);
    }

    /**
     * 第 1 層: 操作者が対象フォルダへの書き込みを許されるか。
     *
     * Super Admin は常に許可、それ以外は対象フォルダが管理フォルダに含まれる場合のみ許可する。
     */
    protected function canWriteToOwnerFolder(): bool
    {
        $user = Auth::user();
        if ($user === null) {
            return false;
        }
        if ($user->hasRole(Role::SUPER_ADMIN)) {
            return true;
        }

        return in_array($this->getOwnerRecord()->getKey(), $this->manageableFolderIds());
    }

    /**
     * 第 2 層: 対象ロールが操作者の管理範囲に完全に含まれるか。
     *
     * 無制限ロール閲覧権限の保持者は常に許可する。
     * それ以外は、ロールの全フォルダ権限が管理フォルダに含まれる場合のみ許可する（完全包含）。
     * 中央管理ロールのローカルな切断や昇格、テナント越境の接続をこの層で防ぐ。
     *
     * `Role::folderPermissions()` は Folder への belongsToMany であり、Folder の
     * BelongsToTenant グローバルスコープによって他テナント分の権限行が見えなくなる。
     * 越境防止が目的の判定でそれは許されないため、テナントスコープを持たない
     * ピボットモデルを直接クエリする。
     */
    protected function roleWithinManagementScope(Role $role): bool
    {
        if ($this->hasGlobalRoleVisibility()) {
            return true;
        }

        $this->primeRoleScopeMemoForAttachedRoles();

        return $this->memoRoleWithinScope[$role->id] ??= ! RoleFolderPermission::query()
            ->where('role_id', $role->id)
            ->whereNotIn('folder_id', $this->manageableFolderIds())
            ->exists();
    }

    /**
     * フォルダに紐づく全ロールの完全包含判定を 2 クエリで一括計算しメモへ載せる。
     *
     * 一覧描画では行（ロール）ごとに disabled/tooltip/detach 可視性の判定が走るため、
     * ロール単位の exists() のままだと行数ぶんのクエリになる。
     * フォルダに紐づかないロール（アタッチ検証の対象）は個別クエリへフォールバックする。
     */
    protected function primeRoleScopeMemoForAttachedRoles(): void
    {
        if ($this->memoRoleScopePrimed) {
            return;
        }
        $this->memoRoleScopePrimed = true;

        $attachedRoleIds = RoleFolderPermission::where('folder_id', $this->getOwnerRecord()->getKey())
            ->distinct()
            ->pluck('role_id');

        $outOfScopeRoleIds = RoleFolderPermission::query()
            ->whereIn('role_id', $attachedRoleIds)
            ->whereNotIn('folder_id', $this->manageableFolderIds())
            ->distinct()
            ->pluck('role_id')
            ->all();

        foreach ($attachedRoleIds as $roleId) {
            $this->memoRoleWithinScope[$roleId] ??= ! in_array($roleId, $outOfScopeRoleIds);
        }
    }

    /**
     * 行単位の書き込み可否（第 1 層と第 2 層の両方を満たすこと）。
     */
    protected function canModifyRow(Role $record): bool
    {
        return $this->canWriteToOwnerFolder() && $this->roleWithinManagementScope($record);
    }

    /**
     * 行が操作不可である理由のメッセージ。操作可能なら null。
     */
    protected function rowDeniedReason(Role $record): ?string
    {
        if (! $this->canWriteToOwnerFolder()) {
            return __('permission.folder_not_manageable');
        }
        if (! $this->roleWithinManagementScope($record)) {
            return __('permission.role_not_in_management_scope');
        }

        return null;
    }

    /**
     * 操作者がロール全件を閲覧できる（view_roles/manage_roles 保有）かどうか。
     *
     * `RolePolicy::hasUnrestrictedRoleVisibility()` は view_users/manage_users も
     * 真とする閲覧用の述語であり、書き込みの完全包含チェックのスキップ条件に使うと
     * 閲覧権限の保有が書き込みスコープを広げる非対称が生じる。
     * このため書き込み側は `RolePolicy::viewAny()` と同じ view_roles/manage_roles に限定する。
     */
    protected function hasGlobalRoleVisibility(): bool
    {
        $user = Auth::user();
        if ($user === null) {
            return false;
        }

        return $this->memoHasGlobalRoleVisibility ??= (bool) app(RolePolicy::class)->viewAny($user);
    }

    protected function manageableFolderIds(): array
    {
        $user = Auth::user();
        if ($user === null) {
            return [];
        }

        return $this->memoManageableFolderIds ??= app(WritableFolderRepository::class)->getManageableFolderIds($user);
    }

    protected function denyWrite(?string $message): void
    {
        Notification::make()
            ->title(__('ledger.error.operation_failed'))
            ->body($message ?? __('permission.folder_not_manageable'))
            ->danger()
            ->send();
    }

    /**
     * 権限変更の監査ログを記録する（#327 修正側の FolderPermissionRelationManager と同形式）。
     */
    protected function logPermissionChange(Role $role, string $event, array $properties): void
    {
        activity('folderPermission')
            ->performedOn($role)
            ->causedBy(Auth::user())
            ->event($event)
            ->withProperties(array_merge(['folder_id' => $this->getOwnerRecord()->id], $properties))
            ->log($event);
    }

    /**
     * 権限キャッシュを flush する。
     *
     * RoleFolderPermission にはモデルイベントがなく、素の save() では
     * Spatie 層と WritableFolderRepository 層のキャッシュが残る。
     * #327 修正側と同じく cache:clear で両層を確実に無効化する。
     */
    protected function flushPermissionCaches(): void
    {
        Artisan::call('cache:clear');
    }

    /**
     * enum と文字列が混在する permission 値を文字列へ正規化する。
     */
    protected function permissionValue(mixed $permission): ?string
    {
        return $permission instanceof FolderPermissionType ? $permission->value : $permission;
    }
}
