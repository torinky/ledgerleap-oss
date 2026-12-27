<?php

namespace App\Filament\Traits;

use App\Models\Folder;
use App\Models\Role;
use App\Models\Tenant;
use App\Repositories\WritableFolderRepository;
use CodeWithDennis\FilamentSelectTree\SelectTree;
use Filament\Forms\Components\Select;
use Filament\Tables\Filters\Filter;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Support\Facades\Auth;
use Stancl\Tenancy\Facades\Tenancy;

/**
 * テナントとフォルダの選択フォームを提供するトレイト
 */
trait HasFolderSelection
{
    /**
     * テナントとフォルダの選択用フォームコンポーネントを取得
     */
    protected function getFolderSelectionForm(): array
    {
        $manageableFolderIds = $this->getManageableFolderIdsForCurrentUser();

        return [
            Select::make('tenant_id')
                ->label(__('tenant.tenant'))
                ->options(
                    Tenancy::central(function () use ($manageableFolderIds) {
                        $query = Tenant::query();
                        if ($manageableFolderIds !== null) {
                            $manageableTenantIds = Folder::whereIn('id', $manageableFolderIds)
                                ->distinct()
                                ->pluck('tenant_id');
                            $query->whereIn('id', $manageableTenantIds);
                        }

                        return $query->get()->mapWithKeys(function ($tenant) {
                            return [$tenant->id => $tenant->name ?: $tenant->id];
                        });
                    })
                )
                ->live()
                ->afterStateUpdated(function (callable $set) {
                    $set('folder_id', null);
                })
                ->required(),

            SelectTree::make('folder_id')
                ->label(__('ledger.folder.title'))
                ->relationship(
                    relationship: 'folder',
                    titleAttribute: 'display_title',
                    parentAttribute: 'parent_id',
                    modifyQueryUsing: fn (EloquentBuilder $query, callable $get) => Tenancy::central(function () use ($query, $get, $manageableFolderIds) {
                        $selectedTenantId = $get('tenant_id');
                        if ($selectedTenantId) {
                            $query->where('tenant_id', $selectedTenantId);
                        }
                        if ($manageableFolderIds !== null) {
                            $query->whereIn('id', $manageableFolderIds);
                        }

                        return $query->with('tenant')->orderBy('_lft');
                    })
                )
                ->required()
                ->searchable()
                ->enableBranchNode()
                ->defaultOpenLevel(1),
        ];
    }

    /**
     * 現在のユーザーが管理可能なフォルダIDの配列を取得する。
     * Super Admin の場合は全フォルダ表示のため null を返す。
     */
    protected function getManageableFolderIdsForCurrentUser(): ?array
    {
        $user = Auth::user();
        if (! $user) {
            return [];
        }

        if ($user->hasRole(Role::SUPER_ADMIN)) {
            return null;
        }

        return app(WritableFolderRepository::class)->getManageableFolderIds($user);
    }

    /**
     * テナントによるフィルタを取得
     */
    protected function getTenantFilter(): Filter
    {
        return Filter::make('tenant_id')
            ->form([
                Select::make('value')
                    ->label(__('tenant.tenant'))
                    ->options(
                        Tenancy::central(function () {
                            return Tenant::all()->mapWithKeys(function ($tenant) {
                                return [$tenant->id => $tenant->name ?: $tenant->id];
                            });
                        })
                    )
                    ->searchable()
                    ->preload(),
            ])
            ->query(function (EloquentBuilder $query, array $data): EloquentBuilder {
                if (blank($data['value'])) {
                    return $query;
                }

                return $query->whereHas('folder', function (EloquentBuilder $query) use ($data) {
                    $query->where('tenant_id', $data['value']);
                });
            })
            ->label(__('tenant.tenant'));
    }

    /**
     * フォルダによるフィルタを取得
     */
    protected function getFolderFilter(): Filter
    {
        return Filter::make('folder_id')
            ->form([
                Select::make('value')
                    ->label(__('ledger.folder.title'))
                    ->relationship('folder', 'title')
                    ->searchable()
                    ->multiple()
                    ->preload(),
            ])
            ->query(function (EloquentBuilder $query, array $data): EloquentBuilder {
                if (blank($data['value'])) {
                    return $query;
                }

                return $query->whereIn('folder_id', $data['value']);
            })
            ->label(__('ledger.folder.title'));
    }
}
