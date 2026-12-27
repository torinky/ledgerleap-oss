<?php

namespace App\Filament\Pages;

use App\Enums\FolderPermissionType;
use App\Filament\Resources\UserResource;
use App\Models\Folder;
use App\Models\Role;
use App\Models\User;
use App\Services\EffectivePermissionService;
use App\Traits\ResolvesRoleLinkUrl;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Panel;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

class ViewEffectivePermissions extends Page
{
    use ResolvesRoleLinkUrl;

    public static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.view-effective-permissions';

    protected static ?string $slug = 'effective-permissions';

    public User $record;

    /**
     * @var array{roleSources: Collection, folderPermissions: Collection, functionalPermissions: Collection, accessibleTenants: Collection}
     */
    public array $permissionView;

    public static function getRoutePath(Panel $panel): string
    {
        return '/'.static::getSlug($panel).'/{user}';
    }

    public function mount(int|string $user): void
    {
        $this->record = User::findOrFail($user);

        Gate::authorize('viewEffectivePermissions', $this->record);

        $this->permissionView = app(EffectivePermissionService::class)->getEffectivePermissionView($this->record);
    }

    public function getTitle(): string|Htmlable
    {
        return __('permission.effective.title', ['name' => $this->record->name]);
    }

    /**
     * フォルダ権限を台帳リストと同じ階層ツリーとして返す（#338）。
     *
     * folderPermissions は「付与フォルダ + 全子孫」へ展開された平坦リストであり、
     * 大量フォルダや同名フォルダ（複数部署配下の「日報」など）では位置を判別できない。
     * エントリに加えて付与フォルダの祖先を権限なしの構造ノードとして補完し、木を組み立てる。
     *
     * 祖先クエリは付与フォルダ（RoleFolderPermission の付与行）単位であり、
     * 子孫展開後のエントリ数よりはるかに少ないため N+1 の実害はない。
     * ツリーは permissionView から毎回導出できる派生データなので、
     * public プロパティでのシリアライズを避け computed プロパティとして提供する。
     *
     * branch には自ノードと子孫に加えて祖先のタイトルも含める。
     * これにより親フォルダ名でフィルタしたときに配下のサブツリーも表示される
     * （一般的なツリーフィルタの挙動に合わせる）。
     *
     * @return array<int, array{folder: Folder, entry: ?array, children: array, branch: string}>
     */
    public function getFolderPermissionTreeProperty(): array
    {
        $entriesByFolderId = [];
        $nodesById = [];

        foreach ($this->permissionView['folderPermissions'] as $entry) {
            $entriesByFolderId[$entry['folder']->id] = $entry;
            $nodesById[$entry['folder']->id] = $entry['folder'];
        }

        $grantingFolders = [];
        foreach ($entriesByFolderId as $entry) {
            foreach ($entry['contributions'] as $contribution) {
                $grantingFolders[$contribution['granting_folder']->id] = $contribution['granting_folder'];
            }
        }
        foreach ($grantingFolders as $grantingFolder) {
            foreach ($grantingFolder->ancestors()->get() as $ancestor) {
                $nodesById[$ancestor->id] ??= $ancestor;
            }
        }

        $childrenByParentId = [];
        foreach ($nodesById as $folder) {
            if ($folder->parent_id !== null && isset($nodesById[$folder->parent_id])) {
                $childrenByParentId[$folder->parent_id][] = $folder;
            }
        }

        $build = function ($folder, string $ancestorTitles) use (&$build, $childrenByParentId, $entriesByFolderId): array {
            $ownAndAncestors = trim($ancestorTitles.' '.mb_strtolower($folder->title));

            $children = collect($childrenByParentId[$folder->id] ?? [])
                ->sortBy(fn ($child) => $child->getLft())
                ->values()
                ->map(fn ($child) => $build($child, $ownAndAncestors))
                ->all();

            $branch = $ownAndAncestors.' '.implode(' ', array_column($children, 'branch'));

            return [
                'folder' => $folder,
                'entry' => $entriesByFolderId[$folder->id] ?? null,
                'children' => $children,
                'branch' => $branch,
            ];
        };

        return collect($nodesById)
            ->filter(fn ($folder) => $folder->parent_id === null || ! isset($nodesById[$folder->parent_id]))
            ->sortBy(fn ($folder) => $folder->getLft())
            ->values()
            ->map(fn ($folder) => $build($folder, ''))
            ->all();
    }

    /**
     * 同一ロール・同一権限レベルの寄与を1つにまとめる（#338）。
     *
     * 上位の複数階層で同じロールに同じ権限レベルが付与されていると、子孫フォルダの
     * contributions には granting_folder違いの重複エントリが並ぶ。ラベルとしては
     * 同一に見えるため、役割+レベル単位でグルーピングし、複数の付与元フォルダは
     * ツールチップ側にまとめて表示する。
     *
     * @param  array<int, array{role: Role, level: FolderPermissionType, granting_folder: Folder, sources: array}>  $contributions
     * @return array<int, array{role: Role, level: FolderPermissionType, granting_folders: Collection<int, Folder>}>
     */
    public function groupContributions(array $contributions): array
    {
        return collect($contributions)
            ->groupBy(fn (array $c) => $c['role']->id.'-'.$c['level']->value)
            ->map(function (Collection $group): array {
                $first = $group->first();

                return [
                    'role' => $first['role'],
                    'level' => $first['level'],
                    'granting_folders' => $group->pluck('granting_folder')
                        ->unique('id')
                        ->sortBy(fn (Folder $folder) => $folder->getLft())
                        ->values(),
                ];
            })
            ->values()
            ->all();
    }

    protected function getHeaderActions(): array
    {
        $fromTenantId = session('filament_from_tenant_id');

        return [
            Action::make('backToUser')
                ->label(__('common.back_to_list'))
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('gray')
                ->url(fn (): string => UserResource::getUrl('edit', ['record' => $this->record]).($fromTenantId ? '?tenant='.$fromTenantId : '')),
        ];
    }
}
