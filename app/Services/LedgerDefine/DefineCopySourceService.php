<?php

namespace App\Services\LedgerDefine;

use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ConfidentialityLevelService;
use App\Services\TenantAccessService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * 既存の台帳をもとに定義を作るときの「元」の候補と、写す列の構造（#542 X10、DF-C16）。
 *
 * 線引きは「構造は開示し、中身を守る」（`information-visibility-policy`）。写すのは列の構造だけで、説明、ヒント、参考画像、選択肢の説明は写さない。
 * 候補の範囲（Q16、Q17）:
 * - 今のスペースの定義は、元の台帳に閲覧の権限が無くても、秘密区分を問わず出す。閲覧できない元は説明を伏せる。
 * - 利用者が属する別のスペースの定義は、スペース名を添えて出す。ただし秘密区分が全体開示でない元は、閲覧できるときだけ出す。
 * - 利用者が属さないスペースの定義は出さない。
 * 判定は `LedgerPolicy::view`（元の台帳を閲覧できるか）。保存の操作でも {@see self::find()} で判定し直す。
 */
class DefineCopySourceService
{
    /** 候補の最大件数。探す語で絞る前提の上限 */
    public const LIMIT = 50;

    public function __construct(private readonly TenantAccessService $tenantAccess) {}

    /**
     * 元の候補。今のスペースの定義を先に、別のスペースの定義を後に並べる。
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function candidates(User $user, string $search = ''): Collection
    {
        $search = trim($search);
        $here = (string) tenant()?->getKey();

        return $this->accessibleTenants($user)
            ->flatMap(fn (Tenant $tenant) => $tenant->run(fn () => $this->candidatesInCurrentSpace($user, $tenant, $here, $search)))
            ->sortBy(fn (array $c) => [$c['same_space'] ? 0 : 1, $c['title']])
            ->take(self::LIMIT)
            ->values();
    }

    /**
     * 指定の元が、いま候補に入るかを判定し直して返す。入らなければ null（他のスペースの ID を推測しても何も返らない）。
     *
     * @return array<string, mixed>|null
     */
    public function find(User $user, string $tenantId, int $defineId): ?array
    {
        $tenant = $this->accessibleTenants($user)->first(fn (Tenant $t) => (string) $t->getKey() === (string) $tenantId);
        if (! $tenant) {
            return null;
        }

        $here = (string) tenant()?->getKey();

        return $tenant->run(fn () => $this->candidatesInCurrentSpace($user, $tenant, $here, '', $defineId)->first());
    }

    /**
     * 元の列の構造を、写す形にして返す。説明の類は空にし、選択肢は廃止していない表示名だけを新しい ID で作り直す。
     *
     * 呼び出す前に {@see self::find()} を通すこと（この関数は権限を見ない）。
     *
     * @return list<array<string, mixed>>
     */
    public function copiedColumns(string $tenantId, int $defineId): array
    {
        $tenant = Tenant::query()->find($tenantId);
        if (! $tenant) {
            return [];
        }

        return $tenant->run(function () use ($defineId) {
            $define = LedgerDefine::query()->find($defineId);
            if (! $define) {
                return [];
            }

            return $define->column_define
                ->map(fn ($column) => $this->copiedColumn($column->toArray()))
                ->values()
                ->all();
        });
    }

    /**
     * 元の台帳で「権限が無くても見せる」印（`disclose_identity`）が付いていた列の名前（#660）。複製では印を写さないので、複製の画面で知らせるのに使う。
     * 呼び出す前に {@see self::find()} を通すこと（この関数は権限を見ない）。
     *
     * @return list<string>
     */
    public function markedColumnNames(string $tenantId, int $defineId): array
    {
        $tenant = Tenant::query()->find($tenantId);
        if (! $tenant) {
            return [];
        }

        return $tenant->run(function () use ($defineId) {
            $define = LedgerDefine::query()->find($defineId);

            return $define
                ? $define->column_define->filter(fn ($column) => (bool) $column->disclose_identity)->sortBy('order')->pluck('name')->map(fn ($n) => (string) $n)->values()->all()
                : [];
        });
    }

    /**
     * @param  array<string, mixed>  $column
     * @return array<string, mixed>
     */
    private function copiedColumn(array $column): array
    {
        $column['hint'] = '';
        $column['file'] = [];
        $column['placeholder'] = '';
        // 権限が無くても見せる印は写さない。付けるときは確認と記録が要るので、複製先の編集画面で付け直す（#660）
        $column['disclose_identity'] = false;

        if (isset($column['choices'])) {
            $labels = ColumnChoices::activeLabels(ColumnChoices::normalize($column['choices']));
            $column['choices'] = ColumnChoices::fromLabels($labels);
            $column['options'] = $labels;
        }

        return $column;
    }

    /** @return Collection<int, Tenant> */
    private function accessibleTenants(User $user): Collection
    {
        $current = tenant();
        $tenants = $this->tenantAccess->getAccessibleTenants($user);
        if ($current instanceof Tenant && ! $tenants->contains(fn (Tenant $t) => (string) $t->getKey() === (string) $current->getKey())) {
            $tenants = $tenants->push($current);
        }

        return $tenants->values();
    }

    /**
     * 今入っているスペースの中の候補。`$tenant->run()` の中で呼ぶ。
     *
     * @return Collection<int, array{key: non-falsy-string, tenant_id: string, id: int, title: string, columns: int<0, max>, space: string, same_space: bool, path: string, level: mixed, level_label: mixed, readable: bool, description: string|null}>
     */
    private function candidatesInCurrentSpace(User $user, Tenant $tenant, string $here, string $search, ?int $onlyId = null): Collection
    {
        $sameSpace = (string) $tenant->getKey() === $here;

        $query = LedgerDefine::query()->with('folder')->orderBy('title');
        if ($onlyId !== null) {
            $query->whereKey($onlyId);
        } elseif ($search !== '') {
            $query->where('title', 'like', '%'.addcslashes($search, '%_\\').'%');
        }

        $folders = Folder::query()->get(['id', 'title', 'parent_id'])->keyBy('id');
        // スペース名は tenants.data に持つ仮想属性で、`Tenant` に宣言が無い
        $name = $tenant->getAttribute('name');
        $spaceName = (string) (is_string($name) && $name !== '' ? $name : $tenant->getKey());

        return $query->limit(self::LIMIT)->get()
            ->map(function (LedgerDefine $define) use ($user, $tenant, $sameSpace, $folders, $spaceName) {
                $readable = $this->readable($user, $define);
                $level = ConfidentialityLevelService::getEffectiveLevel($define);
                // 他のスペースへ届く候補は、秘密区分が全体開示でない元を、閲覧できるときだけ出す
                if (! $sameSpace && ! $readable && ($level['level'] ?? null) !== 'public') {
                    return null;
                }

                return [
                    'key' => $tenant->getKey().':'.$define->id,
                    'tenant_id' => (string) $tenant->getKey(),
                    'id' => (int) $define->id,
                    'title' => (string) $define->title,
                    'columns' => $define->column_define->count(),
                    'space' => $spaceName,
                    'same_space' => $sameSpace,
                    'path' => $this->folderPath($folders, $define->folder_id),
                    'level' => $level['level'],
                    'level_label' => $level['label'],
                    'readable' => $readable,
                    // 閲覧できない元は説明を伏せる
                    'description' => $readable ? (string) ($define->create_description ?? '') : null,
                ];
            })
            ->filter()
            ->values();
    }

    /** 元の台帳を閲覧できるか。判定は `LedgerPolicy::view`。 */
    private function readable(User $user, LedgerDefine $define): bool
    {
        $ledger = new Ledger;
        $ledger->setRelation('define', $define);

        return Gate::forUser($user)->allows('view', $ledger);
    }

    /** @param Collection<int, Folder> $folders */
    private function folderPath(Collection $folders, ?int $folderId): string
    {
        $titles = [];
        $guard = 0;
        while ($folderId !== null && $folders->has($folderId) && $guard++ < 50) {
            $folder = $folders->get($folderId);
            array_unshift($titles, (string) $folder->title);
            $folderId = $folder->parent_id;
        }

        return collect($titles)->reject(fn ($t) => $t === '' || $t === '/')->implode(' / ');
    }
}
