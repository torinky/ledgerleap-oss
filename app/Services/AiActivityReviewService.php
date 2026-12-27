<?php

namespace App\Services;

use App\Enums\ActivityChannel;
use App\Enums\ActivityGroupReviewDecision;
use App\Enums\FolderPermissionType;
use App\Models\ActivityGroupReview;
use App\Models\CustomActivity;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\Tenant;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * ADD-11: AI 操作系列（`activity_log.properties.group`）の一覧取得と、
 * 受入/差し戻しの判定記録を行う。
 *
 * v1 は `subject_type = Ledger::class` の activity のみを対象とする
 * （設計書 `内部の設計メモ` §2.4）。
 *
 * 判定できるのは、系列が触れた全フォルダへの INSPECT 権限を持ち、かつ系列の
 * causer（AI が操作した際に使われたアカウント）本人ではないユーザー。
 * WRITE ではなく INSPECT を要求するのは、判定がワークフローの点検/承認に相当する
 * 統制行為であり、単なる編集権限とは粒度が異なるため（2026-07-29 訂正、
 * ユーザーレビュー指摘を受けた再評価。既存の `FolderPermissionType` が
 * READ/WRITE/INSPECT/APPROVE/ADMIN を区別している設計にならう）。
 * causer 本人を除外するのは、`WorkflowService::claimTask()` が申請者本人の
 * 点検/承認引き継ぎを禁止している既存の統制原則（`applicant_cannot_claim`）と
 * 同じ理由: 自己判定では第三者による客観的な評価という ADD-11 の目的が成立しない。
 */
class AiActivityReviewService
{
    /**
     * 一覧に含める系列の保持期間（日）。設計書 §2.5。
     */
    private const RETENTION_DAYS = 90;

    /**
     * 一覧・バッジ件数の安全上限。ページング/フィルタは呼び出し側（Livewire コンポーネント）が
     * このメソッドが返す全件コレクションに対してメモリ上で行うため、無制限に取得すると
     * 90 日分の未判定系列が極端に多い場合にメモリを圧迫する。実運用では 1 系列 = 人間の
     * レビューが必要な単位であり、90 日で 500 系列を超える未判定は運用上の異常（レビュー体制の
     * 破綻）とみなせる規模のため、これを安全上限として採用する。超過分は一覧にもバッジ件数にも
     * 反映されない既知の制約（2026-07-29、ユーザーレビュー指摘を受けた再評価で導入）。
     */
    private const SAFETY_LIMIT = 500;

    public function __construct(
        private readonly WritableFolderRepository $folderRepository,
        private readonly TenantAccessService $tenantAccessService,
    ) {}

    /**
     * ユーザーが判定可能な、未判定の AI 操作系列を新しい順に返す（安全上限 {@see SAFETY_LIMIT} 件まで）。
     * ページングとテナント絞り込みは呼び出し側で、この戻り値に対して行う。
     *
     * @return Collection<int, array{group_uuid: string, activities: Collection, started_at: Carbon, finished_at: Carbon, causer: ?User, causer_ids: Collection, folder_ids: Collection, tenant_id: string, tenant_name: string, folder_names: string}>
     */
    public function pendingSeries(User $user): Collection
    {
        $inspectableFolderIds = $this->crossTenantInspectableFolderIds($user);
        if (empty($inspectableFolderIds)) {
            return collect();
        }

        // `CustomActivity`/`ActivityGroupReview` は BelongsToTenant で、tenancy() が初期化されていると
        // TenantScope が現在のテナントだけに絞り込んでしまう。本メソッドは常に全テナント横断で
        // 動く設計のため、呼び出し元の ambient な tenancy 状態(central ルートの初回 GET では
        // RestoreTenantContextForCentralRoutes によりテナントが復元されているが、Livewire の
        // /livewire/update はこのミドルウェアを通らず未初期化のまま、というように読み込みタイミングで
        // 変わり得る)に依存せず、明示的に central コンテキストへ固定して取得する
        // (2026-07-29 訂正、ユーザーレビュー指摘を受けた再評価で発覚)。
        [$decidedGroupUuids, $activities] = tenancy()->central(function () {
            $decidedGroupUuids = ActivityGroupReview::query()->pluck('group_uuid')->all();

            $activities = CustomActivity::query()
                ->where('subject_type', Ledger::class)
                ->where('properties->channel', ActivityChannel::Mcp->value)
                ->whereNotNull('properties->group')
                ->where('created_at', '>=', now()->subDays(self::RETENTION_DAYS))
                ->with(['subject.define:id,folder_id', 'causer'])
                ->orderByDesc('created_at')
                ->get();

            return [$decidedGroupUuids, $activities];
        });

        return $activities
            ->filter(fn (CustomActivity $activity) => $activity->subject?->define?->folder_id !== null)
            ->groupBy(fn (CustomActivity $activity) => $activity->properties->get('group'))
            ->reject(fn (Collection $group, string $groupUuid) => in_array($groupUuid, $decidedGroupUuids, true))
            ->map(function (Collection $group, string $groupUuid) {
                $folderIds = $group->map(fn (CustomActivity $a) => $a->subject->define->folder_id)->unique()->values();

                return [
                    'group_uuid' => $groupUuid,
                    'activities' => $group->sortBy('created_at')->values(),
                    'started_at' => $group->min('created_at'),
                    'finished_at' => $group->max('created_at'),
                    'causer' => $group->first()->causer,
                    'causer_ids' => $group->pluck('causer_id')->filter()->unique()->values(),
                    'folder_ids' => $folderIds,
                    'tenant_id' => $group->first()->tenant_id,
                ];
            })
            // 系列が触れた全フォルダへの INSPECT 権限を要求する（部分的な可視性は許可しない）
            ->filter(fn (array $series) => $series['folder_ids']->every(
                fn (int $folderId) => in_array($folderId, $inspectableFolderIds, true)
            ))
            // causer 本人は自分自身が(AI経由で)行った操作を判定できない(自己判定の禁止)
            ->filter(fn (array $series) => ! $series['causer_ids']->contains($user->id))
            ->sortByDesc('finished_at')
            ->take(self::SAFETY_LIMIT)
            ->values()
            ->pipe(fn (Collection $series) => $this->attachLocationLabels($series));
    }

    /**
     * ユーザーが INSPECT 権限を持つフォルダ ID を、アクセス可能な全テナントにまたがって集める。
     *
     * `WritableFolderRepository::getAccessibleFolderIds()` は `Folder`（BelongsToTenant）を
     * 内部でクエリし、キャッシュキーにも `tenant()?->id` を含むため、本質的に「今アクティブな
     * 1 テナント」の権限しか返せない（2026-07-29、ユーザーレビュー指摘を受けた再評価で発覚。
     * `tenancy()->central()` でクエリだけを中央化しても、この権限チェック層は変わらず
     * 単一テナントのままだった）。`TenantAccessService::getAccessibleTenants()` が
     * `getAccessibleTenants()` 自体で同じ問題を `tenancy()->central()` 経由で解決済みのため、
     * それでユーザーがアクセスしうるテナント一覧を得たうえで、テナントごとに
     * `getAccessibleFolderIds()` を実行して合算する。
     *
     * @return array<int, int>
     */
    private function crossTenantInspectableFolderIds(User $user): array
    {
        return $this->tenantAccessService->getAccessibleTenants($user)
            ->flatMap(fn (Tenant $tenant) => $tenant->run(
                fn () => $this->folderRepository->getAccessibleFolderIds($user, FolderPermissionType::INSPECT)
            ))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * 系列カードにテナント名・フォルダ名を付与する(NAV-15/16 と同様、全組織横断の一覧で
     * どの組織/フォルダの操作かを明示するため)。
     */
    private function attachLocationLabels(Collection $series): Collection
    {
        // Folder は BelongsToTenant のため、pendingSeries() と同じ理由で central 固定が必要。
        [$tenantNames, $folderTitles] = tenancy()->central(function () use ($series) {
            // Tenant::name は data カラムに乗る仮想属性のため、pluck ではなくモデルハイドレート経由で取得する。
            $tenantNames = Tenant::query()
                ->whereIn('id', $series->pluck('tenant_id')->unique())
                ->get()
                ->mapWithKeys(fn (Tenant $tenant) => [$tenant->id => $tenant->name ?: $tenant->id]);

            $folderTitles = Folder::query()
                ->whereIn('id', $series->pluck('folder_ids')->flatten()->unique())
                ->pluck('title', 'id');

            return [$tenantNames, $folderTitles];
        });

        return $series->map(function (array $item) use ($tenantNames, $folderTitles) {
            $item['tenant_name'] = $tenantNames->get($item['tenant_id'], (string) $item['tenant_id']);
            $item['folder_names'] = $item['folder_ids']
                ->map(fn (int $id) => $folderTitles->get($id, (string) $id))
                ->unique()
                ->implode('、');

            return $item;
        });
    }

    /**
     * 指定した系列の activity 一覧を返す（権限チェックなし。呼び出し側で判定用途に限定すること）。
     *
     * pendingSeries() と同じ理由で、ambient な tenancy 状態に関わらず該当系列を確実に
     * 見つけられるよう central コンテキストへ固定する。これを怠ると、呼び出し時にたまたま
     * 別テナントへ tenancy が初期化されている場合に、実在する系列が
     * ModelNotFoundException として扱われてしまう。
     */
    public function seriesActivities(string $groupUuid): Collection
    {
        return tenancy()->central(fn () => CustomActivity::query()
            ->where('subject_type', Ledger::class)
            ->where('properties->group', $groupUuid)
            ->with(['subject.define:id,folder_id', 'causer'])
            ->orderBy('created_at')
            ->get());
    }

    /**
     * 系列に対する受入/差し戻しを記録する。
     *
     * @throws ModelNotFoundException 系列が存在しない場合
     * @throws AuthorizationException ユーザーが系列内の全フォルダへの INSPECT 権限を持たない場合、
     *                                または系列の causer 本人が自己判定しようとした場合
     */
    public function decide(
        string $groupUuid,
        User $user,
        ActivityGroupReviewDecision $decision,
        ?string $comment = null,
    ): ActivityGroupReview {
        $activities = $this->seriesActivities($groupUuid);

        if ($activities->isEmpty()) {
            throw new ModelNotFoundException("AI activity group not found: {$groupUuid}");
        }

        if ($activities->pluck('causer_id')->filter()->unique()->contains($user->id)) {
            throw new AuthorizationException(__('ledger.ai_activity_review.self_review_not_allowed'));
        }

        $folderIds = $activities
            ->map(fn (CustomActivity $a) => $a->subject?->define?->folder_id)
            ->filter()
            ->unique()
            ->values();

        // notifications 系画面は central ルート（RestoreTenantContextForCentralRoutes は
        // 初回 GET にのみ適用され、Livewire の /livewire/update には効かない）で呼ばれるため、
        // tenancy() が未初期化の可能性がある。書き込みは系列自身が持つ tenant_id を正として
        // 明示的にテナントを切り替える（BelongsToTenant の creating フックは
        // tenancy()->initialized 前提のため、未初期化のままだと tenant_id が入らない）。
        $tenantId = $activities->first()->tenant_id;
        $tenant = Tenant::find($tenantId);
        if (! $tenant) {
            throw new ModelNotFoundException("Tenant not found for AI activity group: {$groupUuid}");
        }

        // 権限チェックは系列の実テナント文脈で行う。`WritableFolderRepository` は単一テナントにしか
        // スコープできないため（{@see crossTenantInspectableFolderIds()}）、ambient な tenancy 状態に
        // 頼らずここで明示的に切り替える。
        $inspectableFolderIds = $tenant->run(
            fn () => $this->folderRepository->getAccessibleFolderIds($user, FolderPermissionType::INSPECT)
        );
        foreach ($folderIds as $folderId) {
            if (! in_array($folderId, $inspectableFolderIds, true)) {
                throw new AuthorizationException(__('ledger.ai_activity_review.unauthorized'));
            }
        }

        return $tenant->run(fn () => ActivityGroupReview::updateOrCreate(
            ['group_uuid' => $groupUuid],
            [
                'decision' => $decision,
                'decided_by' => $user->id,
                'decided_at' => now(),
                'comment' => $comment,
            ]
        ));
    }
}
