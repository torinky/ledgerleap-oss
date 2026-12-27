<?php

namespace App\Livewire\Portal\V2;

use App\Enums\FolderPermissionType;
use App\Filament\Pages\RoleParticipants;
use App\Livewire\BaseLivewireComponent;
use App\Livewire\Portal\V2\Concerns\DescribesUserIdentity;
use App\Livewire\Traits\InitializesTenantContext;
use App\Models\Folder;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use App\Policies\RolePolicy;
use App\Repositories\WritableFolderRepository;
use App\Services\MembershipContactService;
use App\Services\RoleParticipantService;
use App\Support\LedgerListUrl;
use App\Traits\ResolvesRoleLinkUrl;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Lazy;

/**
 * ポータル（v2）の「あなたのロールと権限」と「ロールの参加者」。
 *
 * 権限はロールに付くので、ロールごとに、付いた元（個人、所属組織、上位の組織）と、フォルダーごとの権限を出す。
 * 同じロールが個人と組織の両方から付いているときは、1 つのロールに元を並べる。
 * フォルダーは、そのロールに直接割り当てられたものだけを出す（下の階層は割り当て元に含まれる）。
 * 「ロールの参加者」は、管理するロールを持つ人だけに出し、人数から参加者の画面へ移る。
 */
#[Lazy]
class RolesLines extends BaseLivewireComponent
{
    use DescribesUserIdentity;
    use InitializesTenantContext;
    use ResolvesRoleLinkUrl;

    /** 参加者の表に出すロールの数。超えた分は担当ロールの画面で見る。 */
    private const ADMINISTERED_LIMIT = 5;

    /** 1 つのロールの 1 つの権限に、名前を出すフォルダーの数。 */
    private const FOLDER_LIMIT = 6;

    /** @var list<array{name: string, url: ?string, sources: list<array{type: string, name: string}>, grants: list<array{permission: string, folders: list<array{name: string, url: string}>, more: int}>}> */
    public array $roles = [];

    public ?string $primaryOrganization = null;

    /** @var array<int, string> */
    public array $otherOrganizations = [];

    /** フォルダー以外でできること。 @var array<int, string> */
    public array $can = [];

    /** 権限を依頼する相手。システム管理者には出さない。 @var array{name: string, email: string}|null */
    public ?array $contact = null;

    public bool $isSuper = false;

    /** @var array<int, array{id: int, name: string, description: string, participants: int, url: ?string}> */
    public array $administered = [];

    public int $administeredTotal = 0;

    public function mount(RoleParticipantService $participants, MembershipContactService $contacts): void
    {
        $user = Auth::user();
        $this->roles = $this->describeRoles($user);

        $identity = $this->describeIdentity($user);
        $this->primaryOrganization = $identity['primary'];
        $this->otherOrganizations = $identity['others'];
        $this->can = $identity['can'];

        $this->isSuper = $user->hasRole(Role::SUPER_ADMIN);
        if (! $this->isSuper && $contact = $contacts->for($user)) {
            $this->contact = ['name' => $contact['name'], 'email' => $contact['email']];
        }

        $policy = app(RolePolicy::class);
        if (app(WritableFolderRepository::class)->getManageableFolderIds($user) === [] && ! $policy->hasUnrestrictedRoleVisibility($user)) {
            return;
        }

        $query = $policy->visibleRolesQuery($user);
        $this->administeredTotal = (clone $query)->count();
        $this->administered = $query
            ->orderBy('name')
            ->take(self::ADMINISTERED_LIMIT)
            ->get()
            ->map(fn (Role $role) => [
                'id' => (int) $role->id,
                'name' => (string) $role->name,
                'description' => trim((string) $role->description),
                'participants' => $participants->countParticipants($role),
                // 一覧に出る条件（visibleRolesQuery）と参加者の画面の条件（viewParticipants）は一致しない。
                // manage_users だけの人は全ロールが一覧に出るが、参加者の画面は 403 になる（#332 と同じずれ）。
                // 開けない行はリンクにしない。
                'url' => Gate::allows('viewParticipants', $role) ? RoleParticipants::getUrl(['role' => $role->id]) : null,
            ])
            ->all();
    }

    /**
     * ロールごとの、付いた元とフォルダーの権限。フォルダーの権限を持つロールを先に、名前の順で並べる。
     *
     * @return list<array<string, mixed>>
     */
    private function describeRoles(User $user): array
    {
        // ロールと組織はスペースをまたぐので、付いた元は中央の側で読む（UserService::getAllUniqueRolesForUser と同じ）。
        $sources = [];
        $roles = tenancy()->central(function () use ($user, &$sources) {
            $found = collect();
            $add = function (Role $role, string $type, string $name) use (&$sources, $found): void {
                $found->put($role->id, $role);
                $sources[$role->id][$type.':'.$name] = ['type' => $type, 'name' => $name];
            };
            foreach ($user->roles as $role) {
                $add($role, 'user', '');
            }
            foreach ($user->organizations()->with(['roles', 'ancestors.roles'])->orderBy('name')->get() as $organization) {
                foreach ($organization->roles as $role) {
                    $add($role, 'organization', (string) $organization->name);
                }
                /** @var Organization $ancestor */
                foreach ($organization->ancestors as $ancestor) {
                    foreach ($ancestor->roles as $role) {
                        $add($role, 'ancestor', (string) $ancestor->name);
                    }
                }
            }

            return $found;
        });

        $granted = Role::query()->whereKey($roles->keys())
            ->with(['folderPermissions' => fn ($query) => $query->wherePivotIn('permission', FolderPermissionType::accessPermissionValues())])
            ->get()->keyBy('id');

        return $roles->map(fn (Role $role) => [
            'name' => (string) $role->name,
            'url' => $this->roleLinkUrl($role),
            'sources' => array_values($sources[$role->id]),
            'grants' => $this->describeGrants($granted->get($role->id)->folderPermissions->toBase()),
        ])->sortBy([fn (array $a, array $b) => ($a['grants'] === []) <=> ($b['grants'] === []), ['name', 'asc']])->values()->all();
    }

    /**
     * @param  Collection<int, Folder>  $folders  ロールに割り当てたフォルダー（pivot に権限）
     * @return list<array{permission: string, folders: list<array{name: string, url: string}>, more: int}>
     */
    private function describeGrants(Collection $folders): array
    {
        $grants = [];
        $seen = [];
        // 上の段から見て、同じフォルダーはいちばん上の段だけに出す。
        foreach (array_reverse(FolderPermissionType::accessPermissions()) as $permission) {
            $matched = $folders->filter(fn (Folder $folder) => $folder->pivot->permission === $permission && ! isset($seen[$folder->id]))->unique('id');
            foreach ($matched as $folder) {
                $seen[$folder->id] = true;
            }
            if ($matched->isEmpty()) {
                continue;
            }
            $grants[] = [
                'permission' => $permission->value,
                'folders' => $matched->take(self::FOLDER_LIMIT)->map(fn (Folder $folder) => [
                    // 木の根（題は「/」）に付いた権限は、すべてのフォルダーに届く。
                    'name' => $folder->title === '/' ? __('ledger.portal_v2.roles.all_folders') : (string) $folder->title,
                    'url' => $folder->title === '/' ? LedgerListUrl::index() : LedgerListUrl::byFolder($folder->id),
                ])->values()->all(),
                'more' => max(0, $matched->count() - self::FOLDER_LIMIT),
            ];
        }

        return $grants;
    }

    public function placeholder()
    {
        return view('livewire.portal.v2.partials.skeleton', [
            'title' => __('ledger.portal_v2.roles.title'),
            'lines' => 4,
            // はじめにの手順 1 の飛び先。骨組みの間も同じ id を持たせ、届く前に飛んでも位置が合うようにする。
            'id' => 'portal-roles',
        ]);
    }

    public function render()
    {
        return view('livewire.portal.v2.roles-lines');
    }
}
