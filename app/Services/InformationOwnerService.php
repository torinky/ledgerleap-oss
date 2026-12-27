<?php

namespace App\Services;

use App\Enums\FolderPermissionType;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Services\Config\SynonymServiceConfig;
use App\Services\Ledger\LedgerListQuery;
use App\Services\Ledger\LedgerListRecords;
use App\Services\Ledger\SearchContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * 利用者が情報オーナーである範囲（#662、ADR 10）。マイポータルのカードと、プロフィールからの道が使う。
 *
 * 今のスペースの中だけを数える。呼び手は、テナントの文脈で呼ぶ。
 * - フォルダー: 明示して割り当てた管理（ADMIN）が及ぶ範囲で、問い合わせ先（ChangeContactService）に載る人だけ。
 *   システム管理者の暗黙の管理は数えない。
 * - 台帳の枠組み: 作った人か、直近で変えた人。
 * - レコード: 作った人か、直近で変えた人。読めるものだけを、台帳リストの「自分の」と同じ問い合わせで数える（#656）。
 * - 読めなくなったレコード: 作ったが、今はフォルダーを読めないもの。件数だけを返す。
 */
class InformationOwnerService
{
    /** @var array<string, Collection<int, Folder>> */
    private array $folders = [];

    public function __construct(
        private readonly UserService $userService,
        private readonly LedgerListQuery $listQuery,
        private readonly LedgerListRecords $listRecords,
    ) {}

    /** カードに出すものが 1 つでもあるか。軽いものから確かめ、見つかったらやめる。 */
    public function hasAny(User $user): bool
    {
        return $this->ownedDefinesQuery($user)->exists()
            || $this->managedFolders($user)->isNotEmpty()
            || array_sum($this->recordCounts($user)) > 0
            || $this->unreadableRecordCounts($user) !== [];
    }

    /**
     * 管理するフォルダー。最近変えたものから並べる。
     *
     * @return Collection<int, Folder>
     */
    public function managedFolders(User $user): Collection
    {
        // 問い合わせ先に載る条件（ChangeContactService::units のフォルダーの管理）と同じ。
        if (! $this->userService->hasPermission($user, 'update_folders')) {
            return collect();
        }
        $ids = $this->userService->folderIdsWithPermission($user, $this->folders(), FolderPermissionType::ADMIN);

        return $this->folders()->only($ids)
            ->sort(fn (Folder $a, Folder $b) => [$b->updated_at, $b->id] <=> [$a->updated_at, $a->id])
            ->values();
    }

    /**
     * 作った、または直近で変えた台帳の枠組み。最近変えたものから並べる。
     *
     * @return Collection<int, LedgerDefine>
     */
    public function ownedDefines(User $user): Collection
    {
        return $this->ownedDefinesQuery($user)
            ->orderByDesc('updated_at')->orderByDesc('id')
            ->get(['id', 'tenant_id', 'folder_id', 'title', 'column_define', 'updated_at'])
            ->toBase();
    }

    /**
     * 「権限が無くても見せる」印を付けた列。範囲は、作った、または直近で変えた台帳の枠組み。
     *
     * @param  Collection<int, LedgerDefine>  $defines
     * @return Collection<int, array{define: LedgerDefine, column_id: int, column: string}>
     */
    public function markedColumns(Collection $defines): Collection
    {
        return $defines->flatMap(fn (LedgerDefine $define) => collect($define->column_define)
            ->filter(fn (ColumnDefine $column) => $column->disclose_identity)
            ->map(fn (ColumnDefine $column) => ['define' => $define, 'column_id' => (int) $column->id, 'column' => (string) $column->name])
            ->values())->values();
    }

    /**
     * 読める自分のレコードの、台帳ごとの件数。多い順。
     *
     * @return array<int, int> 台帳定義 ID => 件数
     */
    public function recordCounts(User $user): array
    {
        $defineIds = $this->listQuery->readableDefineIds($user);
        if ($defineIds === []) {
            return [];
        }
        $context = new SearchContext(new SynonymService(new SynonymServiceConfig(['useSynonym' => false, 'useTechnicalTerm' => false])));
        $counts = array_map(
            fn (array $count) => $count['hits'],
            $this->listRecords->defineCounts($defineIds, $context, [], '', ownerId: (int) $user->id),
        );
        arsort($counts);

        return $counts;
    }

    /**
     * 作ったが、今はフォルダーを読めないレコードの、フォルダーごとの件数。名前と内容は返さない。
     *
     * @return array<int, int> フォルダー ID => 件数
     */
    public function unreadableRecordCounts(User $user): array
    {
        $readable = $this->userService->folderIdsWithPermission($user, $this->folders(), FolderPermissionType::READ);

        return Ledger::query()
            ->join('ledger_defines', 'ledger_defines.id', '=', 'ledgers.ledger_define_id')
            ->whereNull('ledger_defines.deleted_at')
            ->where('ledgers.creator_id', $user->id)
            ->whereIn('ledger_defines.folder_id', $this->folders()->keys()->diff($readable)->values())
            ->groupBy('ledger_defines.folder_id')
            ->toBase()
            ->selectRaw('ledger_defines.folder_id AS folder_id, COUNT(*) AS aggregate')
            ->pluck('aggregate', 'folder_id')
            ->map(fn ($count) => (int) $count)
            ->all();
    }

    /**
     * 今のスペースの全フォルダー（ID をキーにする）。親の名前と権限の範囲を、フォルダーごとに引き直さないために持つ。
     *
     * @return Collection<int, Folder>
     */
    public function folders(): Collection
    {
        return $this->folders[(string) tenant('id')] ??= Folder::query()
            ->get(['id', 'tenant_id', 'parent_id', 'title', '_lft', '_rgt', 'updated_at'])
            ->toBase()->keyBy('id');
    }

    /** 利用者に見せるフォルダーの名前。根は題（「/」）でなく、決めた語にする。 */
    public function folderName(?Folder $folder): string
    {
        return $folder === null || $folder->isRoot() ? (string) __('ledger.folder.root') : (string) $folder->title;
    }

    /** @return Builder<LedgerDefine> */
    private function ownedDefinesQuery(User $user): Builder
    {
        return LedgerDefine::query()->where(fn ($q) => $q->where('creator_id', $user->id)->orWhere('modifier_id', $user->id));
    }
}
