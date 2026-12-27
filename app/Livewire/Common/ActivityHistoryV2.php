<?php

namespace App\Livewire\Common;

use App\Models\ApiKey;
use App\Models\AttachedFile;
use App\Models\CustomActivity;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\Activity\ActivityRowScope;
use App\Services\ChangeContactService;
use App\Services\Ledger\RecordBody;
use App\Services\UserService;
use App\Support\ActivityChangeSummary;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Livewire\Attributes\Locked;
use Spatie\Permission\Models\Permission;
use Stancl\Tenancy\Database\TenantScope;

/**
 * 活動履歴 v2（#667、#659）。記録の詳細のタブ、一覧のダイアログ、通知の活動タブの 3 か所が呼ぶ。
 *
 * 行の範囲、内容層の判定、対象の切り分けは旧の {@see ActivityHistoryDisplay} をそのまま使う
 * （3 つの呼び出し先で同じ行を返すため。旧と新が同じ行を返す同値の試験がある）。
 * 変えたのは見た目と、次の 4 点である。
 *  - 変更内容に、画面の言葉を持つ項目だけを出す（CM-A37、{@see ActivityChangeSummary}）
 *  - 0 件の理由を分けて言う（CM-A38、A39）
 *  - 「自分の」で絞れる。定義は台帳リストと同じ {@see Ledger::scopeOwnedBy()}（#656）
 *  - 見えない行の件数と、情報オーナーを出す（#659、ADR 10）。行と中身は出さない
 */
class ActivityHistoryV2 extends ActivityHistoryDisplay
{
    private const PAGE_SIZES = [10, 25, 50];

    private const MAX = 200;

    /** 表示する行数。「つづきを表示」で増える。クライアントからは書き換えさせない。 */
    #[Locked]
    public int $limit = 25;

    /** 1 回に表示する件数（通知の活動タブだけ、画面の選択で変える。10、25、50 のどれか）。 */
    public int $pageSize = 25;

    public bool $mine = false;

    /** 実行者の「自分以外」。 */
    public bool $filterOthers = false;

    /** 対象の種類（record、define、folder、api_key、other。空は全部）。 */
    public string $filterByKind = '';

    /** 記録の詳細のタブだけ。このレコード自身の行に絞る（親のフォルダー、台帳定義の行を外す）。 */
    public bool $onlyThis = false;

    private function pageSize(): int
    {
        return in_array($this->pageSize, self::PAGE_SIZES, true) ? $this->pageSize : 25;
    }

    public function updatedPageSize(): void
    {
        $this->limit = $this->pageSize();
    }

    public function toggleOnlyThis(): void
    {
        $this->onlyThis = ! $this->onlyThis;
        $this->limit = $this->pageSize();
    }

    /** はじめて開いたタブの読み込み待ち（遅らせて読む画面だけで使う）。 */
    public function placeholder(): View
    {
        return view('components.v2.tab-skeleton');
    }

    /** チップの × で、その条件だけを外す。 */
    public function dropCondition(string $key): void
    {
        match ($key) {
            'mine' => $this->mine = false,
            'whos' => $this->reset(['filterByUserId', 'filterOthers']),
            'ops' => $this->filterByEvent = [],
            'via' => $this->filterByChannel = null,
            'kind' => $this->filterByKind = '',
            'per' => $this->reset(['filterStartDate', 'filterEndDate']),
            default => null,
        };
        $this->limit = $this->pageSize();
    }

    /** 条件を適用する。deferred のモデルは、この呼び出しと一緒に届く。 */
    public function applyConditions(): void
    {
        $this->limit = $this->pageSize();
    }

    public function loadMore(): void
    {
        $this->limit = min(self::MAX, $this->limit + $this->pageSize());
    }

    public function resetFilters(): void
    {
        parent::resetFilters();
        $this->mine = false;
        $this->filterOthers = false;
        $this->filterByKind = '';
        $this->limit = $this->pageSize();
    }

    /** 旧の絞り込みに、「自分の」を足す。自分の = 作った人か直近で変えた人が自分のレコード（台帳リストと同じ）。 */
    protected function applyFilters(EloquentBuilder $query, array $except = []): EloquentBuilder
    {
        parent::applyFilters($query, $except);

        if ($this->mine && $this->canFilterMine() && auth()->id()) {
            $owned = Ledger::query()->ownedBy((int) auth()->id());
            if ($this->tenantId) {
                $owned->where('ledgers.tenant_id', $this->tenantId);
            }
            $query->where('subject_type', Ledger::class)
                ->whereIn('subject_id', $owned->select('ledgers.id'));
        }

        if ($this->filterOthers && auth()->id()) {
            $query->where(fn (EloquentBuilder $q) => $q->whereNull('causer_id')->orWhere('causer_id', '!=', auth()->id()));
        }

        $models = [Ledger::class, LedgerDefine::class, Folder::class, ApiKey::class];
        match ($this->filterByKind) {
            'record' => $query->where('subject_type', Ledger::class),
            'define' => $query->where('subject_type', LedgerDefine::class),
            'folder' => $query->where('subject_type', Folder::class),
            'api_key' => $query->where('subject_type', ApiKey::class),
            'other' => $query->where(fn (EloquentBuilder $q) => $q->whereNull('subject_type')->orWhereNotIn('subject_type', $models)),
            default => null,
        };

        if ($this->onlyThis && $this->resourceType === 'Ledger' && $this->resourceId) {
            $query->where('subject_type', Ledger::class)->where('subject_id', $this->resourceId);
        }

        return $query;
    }

    /** 絞り込みが 1 つも付いていない（親の絞り込みと、v2 で足した絞り込みのどれも）。 */
    private function hasNoFilters(): bool
    {
        return empty($this->filterByUserId)
            && empty($this->filterByEvent)
            && ! $this->filterByChannel
            && empty($this->filterByDescription)
            && ! $this->filterStartDate
            && ! $this->filterEndDate
            && ! $this->mine
            && ! $this->filterOthers
            && $this->filterByKind === ''
            && ! $this->onlyThis;
    }

    /**
     * 行の範囲を掛けた 1 本の集計から、件数、操作の選択肢、実行者の選択肢を同時に出す。
     * 絞り込みが無いときの `count`、`distinct event`、`distinct causer_id` と同じ値になる。
     *
     * @return array{total: int, events: Collection<int, string>, causers: Collection<int, int>}
     */
    private function scopedSummary(): array
    {
        $groups = $this->scopedQuery()
            ->selectRaw('event, causer_id, count(*) as aggregate')
            ->groupBy('event', 'causer_id')
            ->toBase()
            ->get();

        return [
            'total' => (int) $groups->sum('aggregate'),
            'events' => $groups->pluck('event')->filter(fn ($event) => $event !== null)->unique()->sort()->values(),
            'causers' => $groups->pluck('causer_id')->filter(fn ($id) => $id !== null)->unique()->values(),
        ];
    }

    /** 1 つのレコードの履歴では、「自分の」は意味を持たない。 */
    public function canFilterMine(): bool
    {
        return $this->resourceType !== 'Ledger';
    }

    public function render()
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->can('viewAny', CustomActivity::class)) {
            return view('livewire.common.activity-history-v2', ['denied' => true]);
        }

        // 条件が 1 つも付いていないときは、件数と 2 つの選択肢が同じ行の集まりから出る。
        // 行の範囲を掛けた重い問い合わせを 3 本打たず、1 本の集計で同じ値を得る（#684）。
        $summary = $this->hasNoFilters() ? $this->scopedSummary() : null;

        $this->eventOptions = ($summary['events'] ?? $this->distinctFilterValues('event', 'event'))
            ->map(fn (string $event) => ['value' => $event, 'label' => $this->getOperationLabel($event)])
            ->values();
        $this->userOptions = $summary
            ? $this->causerOptionsFor($summary['causers'])
            : $this->causerOptions();

        $limit = min($this->limit, self::MAX);
        $total = $summary['total'] ?? $this->getActivitiesQuery()->count();
        $ids = $this->getActivitiesQuery()->select('id')->limit($limit)->pluck('id')->all();

        $rows = collect();
        if ($ids !== []) {
            $rows = CustomActivity::with([
                'causer',
                'subject' => fn (MorphTo $morphTo) => $morphTo->morphWith([Ledger::class => ['define']])->withTrashed(),
            ])->withoutGlobalScope(TenantScope::class)->whereIn('id', $ids) // ID は scopedQuery() で絞ってある
                ->orderByRaw('FIELD(id, '.implode(',', array_map('intval', $ids)).')')
                ->get();
        }

        $visibleAll = $this->hasConditions() ? $this->scopedQuery()->count() : $total;
        $hidden = $this->hiddenCount($user, $visibleAll);
        $pageSize = $this->pageSize();

        $index = 0;
        $built = $rows->map(function (CustomActivity $a) use (&$index, $pageSize) {
            $row = $this->rowFor($a);
            $row['pageStart'] = $index > 0 && $index % $pageSize === 0;
            $index++;

            return $row;
        });

        return view('livewire.common.activity-history-v2', [
            'denied' => false,
            'scope' => $this->scope(),
            'days' => $built->groupBy(fn (array $row) => $row['date']),
            'rowsAll' => $built,
            'total' => $total,
            'visibleAll' => $visibleAll,
            'hidden' => $hidden,
            'owners' => $hidden > 0 ? $this->ownerUnits() : null,
            'hasMore' => $total > $limit,
            'shown' => $rows->count(),
            'chips' => $this->conditionChips(),
            'conditions' => count($this->conditionChips()),
            'reason' => $this->emptyReason($total, $visibleAll, $hidden),
            'kindOptions' => $this->kindOptions(),
            'pageSizes' => self::PAGE_SIZES,
            'today' => now()->toDateString(),
            'ranges' => $this->rangeShortcuts(),
            'me' => (int) auth()->id(),
            'accessAbout' => $this->accessAbout(),
        ]);
    }

    /** record（記録の詳細のタブ）、define、folder（一覧のダイアログ）、global（通知の活動タブ）。 */
    public function scope(): string
    {
        return match ($this->resourceType) {
            'Ledger' => 'record',
            'LedgerDefine' => 'define',
            'Folder' => 'folder',
            default => 'global',
        };
    }

    /**
     * 対象の種類の選択肢。断面にある種類だけ（モックの KINDS）。
     *
     * @return list<array{value: string, label: string, icon: ?string}>
     */
    private function kindOptions(): array
    {
        $all = [
            'folder' => [__('ledger.activity_v2.target_folder'), 'o-folder'],
            'define' => [__('ledger.activity_v2.target_define'), 'o-book-open'],
            'record' => [__('ledger.activity_v2.target_record'), 'o-document-text'],
            'api_key' => [__('ledger.activity_v2.target_api_key'), 'o-key'],
            'other' => [__('ledger.activity_v2.kind_other'), 'o-ellipsis-horizontal-circle'],
        ];
        $keys = match ($this->scope()) {
            'record' => ['record', 'define', 'folder'],
            'define' => ['define', 'record'],
            'folder' => ['folder', 'define', 'record'],
            default => ['folder', 'define', 'record', 'api_key', 'other'],
        };

        return array_map(fn (string $key) => ['value' => $key, 'label' => $all[$key][0], 'icon' => $all[$key][1]], $keys);
    }

    /**
     * 期間の近道（今日、7日、30日、先月）の開始日と終了日。
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function rangeShortcuts(): array
    {
        $today = now();

        return [
            'today' => [$today->toDateString(), $today->toDateString()],
            '7' => [$today->copy()->subDays(6)->toDateString(), $today->toDateString()],
            '30' => [$today->copy()->subDays(29)->toDateString(), $today->toDateString()],
            'prev' => [$today->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(), $today->copy()->subMonthNoOverflow()->endOfMonth()->toDateString()],
        ];
    }

    /**
     * 使っている条件。キーは dropCondition() が受ける名前。
     *
     * @return list<array{key: string, text: string}>
     */
    public function conditionChips(): array
    {
        $chips = [];
        if ($this->mine && $this->canFilterMine()) {
            $chips[] = ['key' => 'mine', 'text' => __('ledger.activity_v2.mine')];
        }
        if ($this->filterByUserId !== [] || $this->filterOthers) {
            $names = User::whereIn('id', $this->filterByUserId)->orderBy('name')->get(['id', 'name'])
                ->map(fn (User $u) => $u->id === auth()->id() ? __('ledger.activity_v2.me') : $u->name)->all();
            if ($this->filterOthers) {
                $names[] = __('ledger.activity_v2.others');
            }
            $chips[] = ['key' => 'whos', 'text' => __('ledger.activity_v2.filter_causer').': '.implode('、', $names)];
        }
        if ($this->filterByEvent !== []) {
            $chips[] = ['key' => 'ops', 'text' => __('ledger.activity_v2.filter_event').': '.collect($this->filterByEvent)->map(fn (string $e) => $this->getOperationLabel($e))->implode('、')];
        }
        if ($this->filterByChannel) {
            $chips[] = ['key' => 'via', 'text' => __('ledger.activity_v2.filter_channel').': '.__('ledger.activity.filter.channel.'.$this->filterByChannel)];
        }
        if ($this->filterByKind !== '') {
            $label = collect($this->kindOptions())->firstWhere('value', $this->filterByKind)['label'] ?? $this->filterByKind;
            $chips[] = ['key' => 'kind', 'text' => __('ledger.activity_v2.filter_kind').': '.$label];
        }
        if ($this->filterStartDate || $this->filterEndDate) {
            $chips[] = ['key' => 'per', 'text' => __('ledger.activity_v2.filter_period').': '.($this->filterStartDate ?: '').' 〜 '.($this->filterEndDate ?: '')];
        }

        return $chips;
    }

    /** 「アクセスと権限を見る」の行き先。全体の断面は対象が決まらないので出さない。 */
    private function accessAbout(): ?array
    {
        if ($this->resourceId === null || $this->resourceType === null) {
            return null;
        }

        return ['type' => $this->resourceType, 'id' => $this->resourceId];
    }

    public function hasConditions(): bool
    {
        return $this->conditionCount() > 0;
    }

    public function conditionCount(): int
    {
        return count($this->conditionChips());
    }

    /**
     * 見えない履歴の件数（#659）。書ける人が見る行と同じ範囲（同じ対象の切り分け）で数え、そこから見える行を引く。
     * 監査の権限がある人は全行が見えるので数えない。条件は掛けない（見える数との差だけを言う）。
     */
    public function hiddenCount(User $user, ?int $visible = null): int
    {
        if (app(ActivityRowScope::class)->isAuditor($user)) {
            return 0;
        }
        $visible ??= $this->scopedQuery()->count();
        $all = $this->scopedQuery(false)->count();

        return max(0, $all - $visible);
    }

    /** 0 件の理由。none: 履歴が無い、filtered: 条件で 0 件、hidden: 権限で見えない、null: 0 件ではない。 */
    private function emptyReason(int $total, int $visibleAll, int $hidden): ?string
    {
        if ($total > 0) {
            return null;
        }
        if ($this->hasConditions() && $visibleAll > 0) {
            return 'filtered';
        }

        return $hidden > 0 ? 'hidden' : 'none';
    }

    /**
     * 情報オーナーの 3 単位。対象が決まっている呼び出し（記録、台帳、フォルダー）だけ出す。
     * 全体の断面は対象が混ざるので出さない。
     *
     * @return ?array{units: list<array<string, mixed>>, abouts: array<string, array<string, mixed>>}
     */
    private function ownerUnits(): ?array
    {
        if ($this->resourceId === null || $this->resourceType === null) {
            return null;
        }
        $subject = match ($this->resourceType) {
            'Ledger' => Ledger::query()->with('define.folder')->find($this->resourceId),
            'LedgerDefine' => LedgerDefine::query()->with('folder')->find($this->resourceId),
            'Folder' => Folder::query()->find($this->resourceId),
            default => null,
        };
        if (! $subject) {
            return null;
        }

        $units = app(ChangeContactService::class)->units($subject);
        $define = $subject instanceof Ledger ? $subject->define : ($subject instanceof LedgerDefine ? $subject : null);
        $folder = $define?->folder ?? ($subject instanceof Folder ? $subject : null);

        $abouts = [];
        if ($subject instanceof Ledger) {
            $abouts['record'] = ['kind' => 'record', 'identifier' => null, 'ledgerId' => $subject->id, 'title' => $define?->title, 'def' => $define?->title];
        }
        if ($define) {
            $abouts['define'] = ['kind' => 'define', 'targetId' => $define->id, 'name' => $define->title];
        }
        if ($folder) {
            $abouts['folder'] = ['kind' => 'folder', 'targetId' => $folder->id, 'name' => $folder->name];
        }

        return ['units' => $units, 'abouts' => $abouts];
    }

    /**
     * 1 行分の表示用の値。内容層を読めない行は、変更内容とコメントを出さない（中身を Blade に渡さない）。
     *
     * @return array<string, mixed>
     */
    private function rowFor(CustomActivity $activity): array
    {
        $canView = $this->canViewContent($activity);
        $causer = $activity->causer;
        $kind = $this->kindOf($activity);
        $subject = $activity->subject;
        $scope = $this->scope();

        $tomb = $kind === 'record' && $subject === null;
        $arch = $kind === 'define' && $subject instanceof LedgerDefine && $subject->trashed();
        // 親の行: 記録の詳細のタブで、その記録自身でない行（親のフォルダー、台帳定義）
        $parent = $scope === 'record' && ! ($activity->subject_type === Ledger::class && (int) $activity->subject_id === $this->resourceId);

        [$target, $sub] = $this->targetOf($activity, $kind, $canView);

        $canOpen = $this->canOpenSubject($activity, $kind);

        $changes = $canView ? ActivityChangeSummary::items($activity) : [];
        $only = count($changes) === 1 && $changes[0]['kind'] === 'opaque';
        $mode = ($changes === [] || $only) ? 'none' : (count($changes) === 1 ? 'inline' : 'fold');
        $long = collect($changes)->contains(fn (array $c) => $this->isLong($c['old']) || $this->isLong($c['new']));
        $heavy = $mode !== 'none' && (count($changes) >= 3 || $long);
        $date = $activity->created_at->format('Y-m-d');

        return [
            'id' => $activity->id,
            'date' => $date,
            'time' => $activity->created_at->format('H:i'),
            'datetime' => $activity->created_at->format('Y-m-d H:i'),
            'causer' => $causer instanceof User ? ['name' => $causer->name, 'email' => $causer->email] : null,
            'causerMissing' => $activity->causer_id !== null && ! $causer instanceof User,
            'via' => (string) data_get($activity->properties, 'channel', 'web'),
            'operation' => $this->getOperationDescription($activity),
            'kind' => $kind,
            'tomb' => $tomb,
            'arch' => $arch,
            'parent' => $parent,
            'showTag' => $tomb || $arch || match ($scope) {
                'record' => $parent,
                'define' => false,
                default => true,
            },
            'showTarget' => match ($scope) {
                'record' => $parent,
                'define' => $kind !== 'define' || $tomb || $arch,
                default => true,
            },
            'target' => $target,
            'sub' => $sub,
            // 対象を開けるのは、その対象を読める行だけ。全件の履歴を読める人（監査担当）でも、読めない対象は押せない形にする
            'link' => $canView && ! $tomb && $canOpen ? $this->getSubjectDetailLink($activity) : null,
            'unopenable' => $canView && ! $tomb && ! $canOpen,
            'restricted' => ! $canView,
            'changes' => $changes,
            'mode' => $mode,
            'heavy' => $heavy,
            'summary' => $this->summaryOf($changes),
            'comment' => $canView ? $this->formatComment($activity) : '',
            'event' => $activity->event,
        ];
    }

    /** @var array<int, true>|null 読めるフォルダー ID（描画ごとに 1 度だけ引く。行ごとに問い合わせない） */
    private ?array $readableFolderSet = null;

    private ?bool $canViewLedgers = null;

    /**
     * この行の対象（レコード、台帳定義、フォルダー）を、いまの利用者が読めるか。
     * 読めるフォルダーの一覧と機能権限を 1 度だけ引き、行ごとの判定は集合の照合だけで済ませる（N+1 を避ける）。
     * 判定の元は LedgerDefinePolicy::ledgerView（view_ledgers かつ置かれたフォルダーを読める）と、フォルダーの読み取り権限。
     * 対象が引けない行（削除済みなど）と、その他の種別は、ここでは閉じない（リンクは別の条件で出ない）。
     */
    private function canOpenSubject(CustomActivity $activity, string $kind): bool
    {
        if (! in_array($kind, ['record', 'define', 'folder'], true)) {
            return true;
        }
        $subject = $activity->subject;
        if ($subject === null) {
            return true;
        }
        $user = auth()->user();
        if (! $user instanceof User) {
            return false;
        }

        $this->readableFolderSet ??= array_fill_keys(array_map('intval', app(WritableFolderRepository::class)->getReadableFolderIds($user)), true);

        if ($subject instanceof Folder) {
            return isset($this->readableFolderSet[(int) $subject->id]);
        }

        $this->canViewLedgers ??= app(UserService::class)->hasPermission($user, 'view_ledgers');
        $define = $subject instanceof Ledger ? $subject->define : $subject;

        return $this->canViewLedgers && $define instanceof LedgerDefine && isset($this->readableFolderSet[(int) $define->folder_id]);
    }

    private function isLong(?string $value): bool
    {
        return $value !== null && (mb_strlen($value) >= 40 || str_contains($value, "\n"));
    }

    /**
     * 変更の要約（先頭の 2 項目と「あと N項目」）。詳細の面を開く前の 1 行ずつ。
     *
     * @param  list<array<string, mixed>>  $changes
     * @return list<string>
     */
    private function summaryOf(array $changes): array
    {
        $cut = fn (?string $text) => mb_strlen((string) $text) > 16 ? mb_substr((string) $text, 0, 16).'…' : str_replace("\n", ' ', (string) $text);
        $lines = [];
        foreach (array_slice($changes, 0, 2) as $c) {
            $lines[] = $c['label'].': '.match ($c['kind']) {
                'opaque' => __('ledger.activity_v2.content_changed'),
                'changed' => $cut($c['old']).' → '.$cut($c['new']),
                'added' => $cut($c['new']),
                default => $cut($c['old']),
            };
        }
        if (count($changes) > 2) {
            $lines[] = __('ledger.activity_v2.more_items', ['count' => count($changes) - 2]);
        }

        return $lines;
    }

    /**
     * 対象の名前と、補足（記録の台帳名）。記録の名前は内容層なので、読める行にだけ付ける。
     *
     * @return array{0: string, 1: string}
     */
    private function targetOf(CustomActivity $activity, string $kind, bool $canView): array
    {
        $subject = $activity->subject;
        $scope = $this->scope();

        if ($kind === 'record') {
            if (! $subject instanceof Ledger) {
                return [__('ledger.activity_v2.record_id', ['id' => $activity->subject_id]), ''];
            }
            $define = (string) ($subject->define?->title ?? '');
            $name = $canView ? app(RecordBody::class)->recordName($subject)->text() : $define;

            return [$name, $scope === 'define' || $scope === 'record' ? '' : ($canView ? $define : '')];
        }
        if ($kind === 'folder' && $subject instanceof Folder) {
            return [$this->folderPath($subject), ''];
        }

        // 権限は、画面で使っている日本語名（permission.name.*）で出す。訳が無ければ内部名（view_folders など）は出さず、種別の名前に落とす
        if ($subject instanceof Permission) {
            $key = 'permission.name.'.$subject->name;
            $label = __($key);

            return [is_string($label) && $label !== $key ? $label : __('ledger.activity.model_name.permission'), ''];
        }

        // 利用者、添付、検索など。「種別: 名前」の名前だけを使う（種別は札が言う）。添付は内容層を伏せる行で拡張子だけ。
        $text = $this->getSubjectDisplay($activity);

        return [str_contains($text, ': ') ? substr($text, strpos($text, ': ') + 2) : $text, ''];
    }

    /** 「全社共通 › 報告書」の形（上のフォルダーから順に）。 */
    private function folderPath(Folder $folder): string
    {
        $names = [$folder->title];
        for ($up = $folder->parent, $i = 0; $up && $i < 8; $up = $up->parent, $i++) {
            array_unshift($names, $up->title);
        }

        // 根のフォルダー（「/」）は経路に出さない
        return implode(' › ', array_values(array_filter($names, fn ($n) => $n !== '/' && $n !== '')) ?: $names);
    }

    private function kindOf(CustomActivity $activity): string
    {
        return match ($activity->subject_type) {
            Ledger::class => 'record',
            LedgerDefine::class => 'define',
            Folder::class => 'folder',
            User::class => 'user',
            ApiKey::class => 'api_key',
            AttachedFile::class => 'file',
            null => $activity->event === 'searched' ? 'search' : 'other',
            default => 'other',
        };
    }
}
