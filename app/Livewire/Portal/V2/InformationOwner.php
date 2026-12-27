<?php

namespace App\Livewire\Portal\V2;

use App\Livewire\BaseLivewireComponent;
use App\Livewire\Traits\InitializesTenantContext;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Services\ChangeContactService;
use App\Services\InformationOwnerService;
use App\Support\ContactMail;
use App\Support\LedgerListUrl;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Lazy;
use Livewire\Attributes\Locked;

/**
 * ポータル（v2）の「問い合わせへの対応」（#662、2026-12-26 に作り直し）。
 *
 * 台帳の問い合わせ先として名前とメールが表示される人（情報オーナー）にだけ出す。
 * カードは、問い合わせが届いたときの 3 つの手順と、自分が問い合わせ先になる範囲の種類ごとの件数を出す。
 * 中身の一覧は、種類を押すとダイアログで出す。
 * 件数は開いたときに 1 度だけ数える。ダイアログの往復では、カードの数を数え直さない。
 * ダイアログの中身は、往復のたびに本人の範囲から引き直す（公開プロパティを認可の根拠にしない）。
 */
#[Lazy(isolate: true)]
class InformationOwner extends BaseLivewireComponent
{
    use InitializesTenantContext;

    /** 全件のダイアログで、1 度に足す行の数。 */
    private const PAGE = 50;

    /** 全件のダイアログの種類。 */
    private const KINDS = ['folders', 'defines', 'records', 'marks'];

    #[Locked]
    public int $folderTotal = 0;

    #[Locked]
    public int $defineTotal = 0;

    #[Locked]
    public int $recordTotal = 0;

    /** 読めなくなったレコードの数。名前も場所も持たない。 */
    #[Locked]
    public int $unreadableTotal = 0;

    #[Locked]
    public int $markTotal = 0;

    public bool $showList = false;

    #[Locked]
    public string $kind = 'folders';

    public string $query = '';

    public string $sort = 'recent';

    #[Locked]
    public int $limit = self::PAGE;

    public bool $showPeople = false;

    /** 管理する人を見ているフォルダー。null なら、読めなくなったレコードのフォルダー。 */
    #[Locked]
    public ?int $peopleFolderId = null;

    /** 1 回の往復で 1 つ。スペースのフォルダーを、行ごとに読み直さないために持つ。 */
    private ?InformationOwnerService $ownerService = null;

    public function mount(): void
    {
        if (tenant('id') === null) {
            return;
        }
        $owner = $this->owner();
        $user = Auth::user();

        $defines = $owner->ownedDefines($user);
        $this->folderTotal = $owner->managedFolders($user)->count();
        $this->defineTotal = $defines->count();
        $this->markTotal = $owner->markedColumns($defines)->count();
        $this->recordTotal = (int) array_sum($owner->recordCounts($user));
        $this->unreadableTotal = (int) array_sum($owner->unreadableRecordCounts($user));
    }

    public function hasAny(): bool
    {
        return $this->folderTotal + $this->defineTotal + $this->recordTotal + $this->unreadableTotal > 0;
    }

    public function openList(string $kind): void
    {
        if (! in_array($kind, self::KINDS, true)) {
            return;
        }
        $this->kind = $kind;
        $this->query = '';
        $this->sort = 'recent';
        $this->limit = self::PAGE;
        $this->showList = true;
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['query', 'sort'], true)) {
            $this->query = mb_substr($this->query, 0, 100);
            $this->limit = self::PAGE;
        }
    }

    public function more(): void
    {
        $this->limit += self::PAGE;
    }

    public function openPeople(int $folderId): void
    {
        if ($this->managedFolder($folderId) === null) {
            return;
        }
        $this->peopleFolderId = $folderId;
        $this->showPeople = true;
    }

    public function openUnreadablePeople(): void
    {
        $this->peopleFolderId = null;
        $this->showPeople = true;
    }

    public function dialogFolderName(?int $folderId): string
    {
        $folder = $folderId === null ? null : $this->managedFolder($folderId);

        return $folder ? $this->owner()->folderName($folder) : '';
    }

    /**
     * 全件のダイアログの中身。絞り込み、並び、50 件ずつの送りを掛け、親フォルダーごとに区切る。
     *
     * @return array{total: int, matched: int, shown: int, sections: list<array{name: string, count: int, items: list<array<string, mixed>>}>}
     */
    #[Computed]
    public function listPage(): array
    {
        $owner = $this->owner();
        $user = Auth::user();
        $all = match ($this->kind) {
            'defines' => $owner->ownedDefines($user)->map(fn (LedgerDefine $d) => $this->defineItem($d)),
            'records' => $this->recordItems(),
            'marks' => $owner->markedColumns($owner->ownedDefines($user))->map(fn (array $m) => $this->markItem($m)),
            default => $owner->managedFolders($user)->map(fn (Folder $f) => $this->folderItem($f)),
        };

        $needle = trim($this->query);
        $matched = $needle === '' ? $all : $all->filter(
            fn (array $item) => mb_stripos($item['name'], $needle) !== false || mb_stripos($item['parent'], $needle) !== false
        );
        if ($this->sort === 'name') {
            $matched = $matched->sort(fn (array $a, array $b) => ChangeContactService::compareNames($a['name'], $b['name']));
        }
        $shown = $matched->take($this->limit)->values()->all();
        $perParent = $matched->countBy('parentId')->all();
        $sections = [];
        foreach ($this->kind === 'folders' ? $this->withOthers($shown) : $shown as $item) {
            $id = $item['parentId'];
            $sections[$id] ??= ['name' => $item['parent'], 'count' => $perParent[$id], 'items' => []];
            $sections[$id]['items'][] = $item;
        }

        return ['total' => $all->count(), 'matched' => $matched->count(), 'shown' => count($shown), 'sections' => array_values($sections)];
    }

    /**
     * 「管理する人」のダイアログの人。フォルダーを名指したときは自分を除き、読めなくなったレコードのときは、対象のフォルダーの人を合わせて出す。
     *
     * @return Collection<int, array{name: string, email: string, mail: string}>
     */
    #[Computed]
    public function people(): Collection
    {
        $owner = $this->owner();
        if ($this->peopleFolderId !== null) {
            $folder = $this->managedFolder($this->peopleFolderId);
            $folders = collect($folder ? [$folder] : []);
        } else {
            $folders = $owner->folders()->only(array_keys($owner->unreadableRecordCounts(Auth::user())))->values();
        }

        return collect(app(ChangeContactService::class)->managers($folders))->flatten(1)
            ->reject(fn (User $user) => $user->id === Auth::id())
            ->unique('id')->values()
            ->map(function (User $user) use ($folders, $owner) {
                $name = ChangeContactService::displayName($user);
                // 読めなくなったレコードの場所は出さないので、件名と本文は書かずに、宛先だけを開く。
                $mail = $this->peopleFolderId === null ? 'mailto:'.$user->email : ContactMail::href((string) $user->email, $name, [
                    'kind' => ContactMail::KIND_FOLDER, 'name' => $owner->folderName($folders->first()), 'targetId' => $this->peopleFolderId,
                ], $this->tenant());

                return ['name' => $name, 'email' => (string) $user->email, 'mail' => $mail];
            });
    }

    public function placeholder(): string
    {
        // 範囲を持つ人にだけ出すので、数え終わるまで題も骨組みも見せない。プロフィールからの飛び先だけを置く。
        return '<div id="portal-owner" class="ll-jump-target" aria-busy="true"></div>';
    }

    public function render()
    {
        return view('livewire.portal.v2.information-owner');
    }

    private function owner(): InformationOwnerService
    {
        return $this->ownerService ??= app(InformationOwnerService::class);
    }

    private function tenant(): string
    {
        return (string) $this->resolveTenantId();
    }

    private function managedFolder(int $folderId): ?Folder
    {
        return $this->owner()->managedFolders(Auth::user())->firstWhere('id', $folderId);
    }

    /** @return array{id: int, name: string, parent: string, parentId: int, url: string} */
    private function folderItem(Folder $folder): array
    {
        $owner = $this->owner();
        $parent = $folder->parent_id ? $owner->folders()->get($folder->parent_id) : null;

        return [
            'id' => (int) $folder->id,
            'name' => $owner->folderName($folder),
            'parent' => $owner->folderName($parent),
            'parentId' => (int) $folder->parent_id,
            'url' => LedgerListUrl::byFolder($folder->id, $this->tenant()),
        ];
    }

    /** @return array{id: int, name: string, parent: string, parentId: int, url: string} */
    private function defineItem(LedgerDefine $define): array
    {
        $owner = $this->owner();

        return [
            'id' => (int) $define->id,
            'name' => (string) $define->title,
            'parent' => $owner->folderName($owner->folders()->get($define->folder_id)),
            'parentId' => (int) $define->folder_id,
            'url' => LedgerListUrl::byDefine($define->id, $this->tenant()),
        ];
    }

    /**
     * 自分が作った、または直近で変えたレコードの、台帳ごとの件数。多い順。
     *
     * @return Collection<int, array{id: int, name: string, parent: string, parentId: int, url: string, count: int}>
     */
    private function recordItems(): Collection
    {
        $counts = $this->owner()->recordCounts(Auth::user());
        $defines = LedgerDefine::query()->whereIn('id', array_keys($counts))->get(['id', 'title', 'folder_id'])->keyBy('id');

        return collect($counts)->map(fn (int $count, int $id) => [
            'count' => $count,
            'url' => LedgerListUrl::byDefine($id, $this->tenant(), ['mine' => 1]),
        ] + $this->defineItem($defines->get($id)))->values();
    }

    /**
     * 列の設定を開けるのは、台帳の枠組みを変えられる人だけ。開けない人の行は、リンクにしない。
     *
     * @param  array{define: LedgerDefine, column_id: int, column: string}  $mark
     * @return array{id: string, name: string, parent: string, parentId: int, url: ?string}
     */
    private function markItem(array $mark): array
    {
        $define = $mark['define'];
        $define->setRelation('folder', $this->owner()->folders()->get($define->folder_id));

        return [
            'id' => $define->id.'-'.$mark['column_id'],
            'name' => __('ledger.portal_v2.owner.mark_name', ['define' => $define->title, 'column' => $mark['column']]),
            'url' => Gate::allows('update', $define)
                ? route('ledgerDefine.edit', ['tenant' => $this->tenant(), 'ledgerDefineId' => $define->id, 'column' => $mark['column_id']])
                : null,
        ] + $this->defineItem($define);
    }

    /**
     * フォルダーの行に、自分のほかに管理する人の数を添える。
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function withOthers(array $items): array
    {
        $folders = $this->owner()->folders()->only(array_column($items, 'id'))->values();
        $managers = app(ChangeContactService::class)->managers($folders);

        return array_map(fn (array $item) => $item + ['others' => $managers[$item['id']]->where('id', '!=', Auth::id())->count()], $items);
    }
}
