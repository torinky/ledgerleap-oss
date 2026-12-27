<?php

namespace App\Livewire\Common\V2;

use App\Enums\FolderPermissionType;
use App\Filament\Resources\FolderResource;
use App\Filament\Resources\FolderResource\RelationManagers\RoleFolderPermissionRelationManager;
use App\Livewire\Common\PermissionDisplay as LegacyPermissionDisplay;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Organization;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\ChangeContactService;
use App\Services\ColumnDisclosureMarkService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator as LengthAwarePaginatorContract;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Stancl\Tenancy\Tenancy;

/**
 * アクセスと権限 v2（G4 S2、#668。モック `内部の設計メモ` v3 の案 P2）。
 *
 * 計算は旧の部品（ロール、組織、利用者の一覧）を引き継ぎ、見せ方と出し分けを作り替えた。
 * - 先頭に情報オーナー（記録、台帳の枠組み、フォルダーの管理）を、閲覧のみの人にも個人の名前で出す（ADR 10）。
 * - 読める範囲（人数、ロールと組織の数、あなたの権限）と、権限を決めている場所を、その下に小さく置く。
 * - 読める人全員の名前とメールの一覧は、書き込み以上の人にだけ描く。畳むのは見た目だけなので、
 *   閲覧のみの人には一覧のデータ自体を渡さない（CM-P55）。`showList` を手で付けても、`canSeeList()` が閉じる。
 * - 設定を開く入口は、フォルダーを変えられる人（FolderPolicy::update）にだけ出す。いつも新しいタブで開き、
 *   開いているフォームから離れない（CM-P54。フォルダーの設定のシートの中でも未保存を失わない）。
 *
 * 呼び出し先は 3 つ。surface で見出しの語と、決めている場所の並びを替える。
 *  - tab: 記録の詳細のタブ。dialog: 一覧のダイアログ。sheet: フォルダーの設定のシートの中。
 */
class PermissionDisplay extends LegacyPermissionDisplay
{
    /** 呼び出し先（tab、dialog、sheet）。mount でだけ決める。 */
    #[Locked]
    public string $surface = 'tab';

    /** 一覧を開いているか。見た目の開閉だけを持ち、出してよいかは canSeeList() が決める。 */
    public bool $showList = false;

    /** 変更の権限を持つ人を、1 ページに描く人数と、畳む人数の境目（#685）。 */
    public const HOLDER_PAGE = 10;

    public const HOLDER_FOLD_ABOVE = 6;

    /** 変更の権限を持つ人の検索の語。サーバーで絞る。 */
    public string $holderQuery = '';

    /** 変更の権限を持つ人を、今いくつまで描くか。つづきを読むと増える（`loadMoreHolders()`）。クライアントからは書けない。 */
    #[Locked]
    public int $holderLimit = self::HOLDER_PAGE;

    /** 一覧のタブ（users、roles、organizations）。 */
    public string $listTab = 'users';

    public function mount(int $resourceId, string $resourceType, string $surface = 'tab'): void
    {
        // 後の往復（/livewire/update）は tenant() が空になる。テナントの ID を持ち回り、メールの URL と問い合わせが落ちないようにする。
        $this->initializeTenantContext(app(Tenancy::class));
        // シートの中では /livewire/update の途中で組み立てられ、ルートからは取れない。今のテナントを覚えておく
        $this->tenantId ??= tenant()?->getTenantKey();
        parent::mount($resourceId, $resourceType);

        $this->surface = in_array($surface, ['tab', 'dialog', 'sheet'], true) ? $surface : 'tab';
        $this->authorizeTarget();
    }

    /** 検索の語が変わったら、1 ページ目から描き直す。長い語は切る。 */
    public function updatedHolderQuery(): void
    {
        $this->holderQuery = mb_substr($this->holderQuery, 0, 100);
        $this->holderLimit = self::HOLDER_PAGE;
    }

    /** 枠の下端に近づいたとき、つづきの 1 ページを描く。 */
    public function loadMoreHolders(): void
    {
        $this->holderLimit += self::HOLDER_PAGE;
    }

    /** 往復のたびに、保存したテナントのコンテキストを戻す（#[Locked] の tenantId を使う）。 */
    public function hydrate(): void
    {
        $this->initializeTenantContext(app(Tenancy::class));
    }

    /** 対象を読めない人には、開かせない。旧の部品は呼び手に任せていた（CM-P21）。v2 は部品の側でも確かめる。 */
    private function authorizeTarget(): void
    {
        $user = auth()->user();
        $allowed = false;

        if ($user) {
            $allowed = match ($this->resourceType) {
                'Folder' => in_array($this->resourceId, array_map('intval', app(WritableFolderRepository::class)->getReadableFolderIds($user)), true),
                'LedgerDefine' => ($d = LedgerDefine::query()->find($this->resourceId)) !== null && Gate::allows('ledgerView', $d),
                'Ledger' => ($l = Ledger::query()->find($this->resourceId)) !== null && Gate::allows('view', $l),
                default => false,
            };
        }

        if (! $allowed) {
            throw new AuthorizationException;
        }
    }

    public function targetFolder(): ?Folder
    {
        return match ($this->resourceType) {
            'Folder' => Folder::query()->find($this->resourceId),
            'LedgerDefine' => LedgerDefine::query()->with('folder')->find($this->resourceId)?->folder,
            'Ledger' => Ledger::query()->with('define.folder')->find($this->resourceId)?->define?->folder,
            default => null,
        };
    }

    /** この断面でアクセスを変えられるか。設定を開く入口を出すかを決める。 */
    public function canChange(): bool
    {
        $folder = $this->targetFolder();

        return $folder !== null && $this->canEditFolder($folder->id);
    }

    /**
     * フォルダーの権限を変える画面（管理画面のフォルダーの編集の、ロールの権限の欄）への URL。
     * 権限を書き換えるのは管理画面だけで、フォルダーの設定（folder.edit）は読むだけなので、そちらへは送らない。
     * 出す条件は、フォルダーの設定の「権限を変える」と同じ（フォルダーを更新できて、フォルダーの一覧を見られる人）。
     */
    public function adminFolderUrl(int $folderId): ?string
    {
        if (! $this->canEditFolder($folderId) || ! Gate::allows('viewAny', Folder::class)) {
            return null;
        }

        // 開いたときに「フォルダー権限」の欄を選んでおく。Filament v5 は欄の位置を `relation` のクエリで受け取る
        // （HasRelationManagers の #[Url(as: 'relation')]）。位置は getRelations() の並びの鍵なので、クラスから引く。
        $relation = array_search(RoleFolderPermissionRelationManager::class, FolderResource::getRelations(), true);

        return route('filament.admin.resources.folders.edit', array_filter([
            'tenant' => $this->resolveTenantId(),
            'record' => $folderId,
            'relation' => $relation === false ? null : (string) $relation,
        ], fn ($v) => $v !== null));
    }

    /** 読める人全員の名前とメールの一覧を、描いてよいか。書き込み以上（管理を含む）の人だけ。 */
    public function canSeeList(): bool
    {
        if ($this->canChange()) {
            return true;
        }

        return collect($this->getCurrentUserAllPermissionsProperty() ?? [])
            ->contains(fn (FolderPermissionType $p) => $p->includes(FolderPermissionType::WRITE));
    }

    public function listVisible(): bool
    {
        return $this->showList && $this->canSeeList();
    }

    public function toggleList(): void
    {
        $this->showList = $this->canSeeList() && ! $this->showList;
    }

    public function setListTab(string $tab): void
    {
        $this->listTab = in_array($tab, ['users', 'roles', 'organizations'], true) ? $tab : 'users';
    }

    /** 一覧のデータは、出してよい人にだけ渡す。閲覧のみの人には空を返す（呼び手が描き忘れても届かない）。 */
    #[Computed]
    public function getAccessRolesProperty(): Collection
    {
        if (! $this->canSeeList()) {
            return collect();
        }

        return $this->filterByName(parent::getAccessRolesProperty(), fn ($item) => (string) $item->role->name);
    }

    #[Computed]
    public function getAccessOrganizationsProperty(): Collection
    {
        if (! $this->canSeeList()) {
            return collect();
        }

        return $this->filterByName(parent::getAccessOrganizationsProperty(), fn ($item) => (string) $item->display_name);
    }

    /** ロールと組織の表も、検索の欄（名前の一部）で絞る。利用者の表は、サービスが名前とメールで絞る。 */
    private function filterByName(Collection $items, callable $name): Collection
    {
        $needle = mb_strtolower(trim((string) $this->searchUserQuery));

        return $needle === '' ? $items : $items->filter(fn ($item) => str_contains(mb_strtolower($name($item)), $needle))->values();
    }

    /**
     * 絞り込みの選択肢（ロールと組織の全件）。一覧を開いたときだけ引く。
     *
     * @return array{roles: Collection, organizations: Collection}
     */
    #[Computed]
    public function filterChoices(): array
    {
        return [
            'roles' => Role::query()->orderBy('name')->get(['id', 'name']),
            'organizations' => Organization::query()->orderBy('name')->get(['id', 'name']),
        ];
    }

    /** ロールの表の「ユーザー n」。 */
    public function roleUserCount(string $roleName): int
    {
        return User::role($roleName)->count();
    }

    #[Computed]
    public function getAccessUsersProperty(): LengthAwarePaginatorContract
    {
        return $this->canSeeList() ? parent::getAccessUsersProperty() : new LengthAwarePaginator([], 0, 10);
    }

    /**
     * 読める範囲の数。名前もメールも含まない。閲覧のみの人にも出す。
     *
     * @return array{users: int, roles: int, organizations: int}
     */
    #[Computed]
    public function reach(): array
    {
        return [
            'users' => $this->permissionService->getAccessUsers($this->resourceId, $this->resourceType)->total(),
            'roles' => $this->permissionService->getAccessRolesWithPermissions($this->resourceId, $this->resourceType)->count(),
            'organizations' => $this->permissionService->getAccessOrganizationsWithPermissions($this->resourceId, $this->resourceType)->count(),
        ];
    }

    /**
     * 情報オーナーの 3 単位と、問い合わせのメールの対象。
     *
     * @return array{units: list<array<string, mixed>>, abouts: array<string, array<string, mixed>>}
     */
    #[Computed]
    public function owners(): array
    {
        $service = app(ChangeContactService::class);
        $ledger = $this->resourceType === 'Ledger' ? Ledger::query()->find($this->resourceId) : null;
        $define = match ($this->resourceType) {
            'Ledger' => $ledger?->define,
            'LedgerDefine' => LedgerDefine::query()->find($this->resourceId),
            default => null,
        };
        $folder = $this->resourceType === 'Folder' ? Folder::query()->find($this->resourceId) : $define?->folder;
        $subject = $ledger ?? $define ?? $folder;

        $abouts = [];
        if ($ledger) {
            $abouts['record'] = ['kind' => 'record', 'ledgerId' => $ledger->id, 'def' => (string) $define?->title];
        }
        if ($define) {
            $abouts['define'] = ['kind' => 'define', 'name' => (string) $define->title, 'targetId' => $define->id];
        }
        if ($folder) {
            $abouts['folder'] = ['kind' => 'folder', 'name' => $this->folderName($folder), 'targetId' => $folder->id];
        }

        $units = $subject ? $service->units($subject) : [];

        // フォルダーの設定の中では、フォルダーを作った人と直近で変えた人を、情報オーナーの行に出さない（モックに無い行）。
        // 管理か書き込みを持っていれば、権限の行（holders）で出る。
        if ($this->resourceType === 'Folder') {
            $units = array_map(fn (array $unit) => $unit['unit'] === 'folder' ? [...$unit, 'creator' => null, 'modifier' => null] : $unit, $units);
        }

        return ['units' => $units, 'abouts' => $abouts];
    }

    /**
     * 情報オーナーの 3 単位のうち、フォルダーの管理の人を、検索の語で絞り、`holderLimit` 人までに切って返す（#685）。
     * 人数が境目以下なら、絞らず切らない（paging は null）。出してよい人は `owners()` が決めており、ここは描く行を減らすだけで、増やさない。
     * 閲覧のみの人にも、見せる人は今までと同じ（情報オーナーの個人名。ADR 10）。読める人の一覧（`getAccessUsersProperty`）には触れない。
     *
     * @return array{units: list<array<string, mixed>>, paging: ?array{total: int, matched: int, shown: int, more: bool, query: string}}
     */
    #[Computed]
    public function holderView(): array
    {
        // 計算済みの値（#[Computed] の記憶）を使う。メソッドとして呼ぶと、もう一度算出する
        $units = $this->owners['units'];
        $index = collect($units)->search(fn (array $unit) => $unit['unit'] === 'folder');
        $holders = $index === false ? null : $units[$index]['holders'];
        if ($holders === null || count($holders) <= self::HOLDER_FOLD_ABOVE) {
            return ['units' => $units, 'paging' => null];
        }

        $query = mb_strtolower(trim($this->holderQuery));
        $matched = $query === '' ? $holders : $holders->filter(
            fn ($h) => str_contains(mb_strtolower(ChangeContactService::displayName($h->user).' '.$h->via.' '.$h->user->email), $query)
        )->values();
        $shown = $matched->take($this->holderLimit)->values();
        $units[$index] = [...$units[$index], 'holders' => $shown];

        return ['units' => $units, 'paging' => [
            'total' => count($holders),
            'matched' => $matched->count(),
            'shown' => $shown->count(),
            'more' => $matched->count() > $shown->count(),
            'query' => $query,
        ]];
    }

    /**
     * 権限を決めている場所。自分のフォルダーを先頭に、親へさかのぼる。
     * 自分のフォルダーは、直接の付与が 0 件でも出す（足す先なので）。
     *
     * @return list<array{id: int, name: string, self: bool, direct: int, canOpen: bool, url: ?string}>
     */
    #[Computed]
    public function places(): array
    {
        $folder = $this->targetFolder();
        if (! $folder) {
            return [];
        }

        $chain = $folder->ancestors->sortByDesc('_lft')->prepend($folder)->values();
        $direct = RoleFolderPermission::query()
            ->whereIn('folder_id', $chain->pluck('id'))
            ->whereIn('permission', FolderPermissionType::accessPermissionValues())
            ->get(['folder_id', 'role_id'])
            ->groupBy('folder_id')
            ->map(fn (Collection $rows) => $rows->pluck('role_id')->unique()->count());

        return $chain->map(function (Folder $f, int $i) use ($direct) {
            $url = $this->adminFolderUrl($f->id);

            return [
                'id' => $f->id,
                'name' => $this->folderName($f),
                'self' => $i === 0,
                'direct' => (int) ($direct[$f->id] ?? 0),
                'canOpen' => $url !== null,
                'url' => $url,
            ];
        })->all();
    }

    /**
     * 「権限が無くても見せる」印を付けた列の一覧（ADR 10 批判 5）。フォルダーを管理する人（単位 3）にだけ渡す。
     * フォルダーの設定の断面でだけ出す。管理する人でなければ空を返し、描き忘れても届かない。
     *
     * @return Collection<int, array{define_id: int, define_title: string, folder_title: string, columns: list<string>, url: ?string}>
     */
    #[Computed]
    public function disclosureMarks(): Collection
    {
        $folder = $this->disclosureMarksFolder();
        if (! $folder) {
            return collect();
        }

        return ColumnDisclosureMarkService::marksUnder($folder)->map(function (array $mark) {
            $define = LedgerDefine::query()->find($mark['define_id']);
            $mark['url'] = $define && Gate::allows('update', $define)
                ? route('ledgerDefine.edit', ['tenant' => $define->tenant_id, 'ledgerDefineId' => $define->id])
                : null;

            return $mark;
        });
    }

    /** 印の一覧を出す断面か。フォルダーを管理する人にだけ。 */
    public function showsDisclosureMarks(): bool
    {
        return $this->disclosureMarksFolder() !== null;
    }

    /** 印の一覧を見せてよい断面のフォルダー。見せる判定と渡す判定をここ 1 つにする。 */
    private function disclosureMarksFolder(): ?Folder
    {
        $folder = $this->resourceType === 'Folder' ? $this->targetFolder() : null;

        return $folder && $this->canChange() && Gate::allows('update', $folder) ? $folder : null;
    }

    private function folderName(Folder $folder): string
    {
        return $folder->isRoot() ? (string) __('ledger.folder.root') : (string) $folder->title;
    }

    public function render()
    {
        if (! auth()->check()) {
            return view('livewire.common.permission-display-no-permission');
        }

        return view('livewire.common.v2.permission-display');
    }
}
