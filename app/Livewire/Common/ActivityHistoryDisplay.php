<?php

namespace App\Livewire\Common;

use App\Enums\ActivityChannel;
use App\Helpers\ActivityLogFormatter;
use App\Livewire\BaseLivewireComponent;
use App\Livewire\Traits\InitializesTenantContext;
use App\Models\ApiKey;
use App\Models\AttachedFile;
use App\Models\CustomActivity;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use App\Services\Activity\ActivityContentVisibility;
use App\Services\Activity\ActivityRowScope;
use App\Services\Ledger\SearchHistoryService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;
use Stancl\Tenancy\Database\TenantScope;

/**
 * Paginated activity history viewer for resources.
 *
 * Displays the audit trail for a ledger, ledger definition, or folder,
 * including creation, updates, deletions, downloads, and workflow events.
 * Supports filtering by event type, causer name, and channel, with optional
 * inclusion of parent resource activity.
 */
class ActivityHistoryDisplay extends BaseLivewireComponent
{
    use InitializesTenantContext;
    use WithoutUrlPagination;
    use WithPagination;

    // リソースタイプとIDが指定されない場合、全件表示モードとなる
    #[Locked]
    public ?int $resourceId = null;

    #[Locked]
    public ?string $resourceType = null; // 'Ledger', 'LedgerDefine', 'Folder'

    #[Locked]
    public bool $includeRelatedResources = false; // レコードのアクティビティ表示時に、親の台帳定義とフォルダのアクティビティも含めるか
    //    public string $paginationTheme = 'app';

    // ★★★ 非表示にするカラムのキーを格納する配列 ★★★
    #[Locked]
    public array $hiddenColumns = [];

    /**
     * ADD-11b: 説明フィルタの選択肢から外す検索記録の description。
     *
     * 1 リクエスト内で一度だけ解決して使い回す。Livewire にシリアライズさせないため
     * public にしない。公開プロパティにするとクライアント由来の値になってしまう。
     *
     * @var array<int, string>|null
     */
    protected ?array $restrictedSearchLabels = null;

    // フィルタリング用プロパティ
    public ?string $filterCauserName = null;

    public ?string $filterEventType = null;

    public ?string $filterStartDate = null;

    public ?string $filterEndDate = null;

    public ?string $searchQuery = null;

    // 実行者・操作内容・説明は複数選択。選択肢が運用規模に比例して増え、単一選択では
    // 「この2人の操作だけ見たい」「この3種類の操作だけ見たい」に応えられないため
    // （2026-08-01 のUIレビュー指摘。実測で description は開発DBで既に 66 種類ある）。
    // 同一フィールド内は OR、フィールド間は AND で結合する。
    /** @var array<int, int> */
    public array $filterByUserId = [];

    /** @var array<int, string> */
    public array $filterByEvent = [];

    // ADD-11a: 経路（channel）の絞り込み軸。値は ActivityChannel::value（web/api/mcp/console）
    public ?string $filterByChannel = null;

    // ★★★ 新規追加: フィルタ選択肢用プロパティ ★★★
    public Collection $userOptions;

    public Collection $eventOptions;

    public Collection $descriptionOptions;

    // ADD-11a: 経路（channel）の選択肢。固定4値のため mount() で一度だけ構築する。
    public Collection $channelOptions;

    // DaisyUI Theme Colors for Changes Display
    private const TEXT_COLOR_SUCCESS = 'text-success';         // For added items, success states, etc.

    private const TEXT_COLOR_ERROR = 'text-error';           // For removed items, error states, etc.

    private const TEXT_COLOR_INFO = 'text-info';             // For general changes, informational content

    private const TEXT_COLOR_NEUTRAL = 'text-neutral-content'; // For neutral or less emphasized information

    private const TEXT_STYLE_MUTED = 'text-base-content/70'; // For muted text (e.g., null values)

    private const TEXT_STYLE_ITALIC_MUTED = 'italic '.self::TEXT_STYLE_MUTED; // For italic muted text

    // filterByUserId / filterByEvent と同じ理由で複数選択。選択肢が最も多いフィールド。
    /** @var array<int, string> */
    public array $filterByDescription = [];

    /**
     * コンポーネントの初期化
     */
    public function mount(
        ?int $resourceId = null,
        ?string $resourceType = null,
        bool $includeRelatedResources = false,
        array $hiddenColumns = []
    ): void {
        $this->resourceId = $resourceId;
        $this->resourceType = $resourceType;
        $this->includeRelatedResources = $includeRelatedResources;
        $this->hiddenColumns = $hiddenColumns;

        // ADD-11a: テナント境界の明示的固定。
        // タブ/フォルダ/レコード配下のルートでは boot() (InitializesTenantContext) が
        // ルートパラメータから既に解決済み。/notifications のようなセントラルルートには
        // {tenant} パラメータが無いため、mount() 時点の ambient tenant() を最後のフォールバックとして採用する。
        // これで /livewire/update 経由の以後のインタラクションでも同じ tenantId を使い続けられる。
        if (is_null($this->tenantId)) {
            $this->tenantId = tenant()?->id;
        }

        // ★★★ フィルタ選択肢を初期化 ★★★
        $this->eventOptions = collect();
        $this->descriptionOptions = collect();
        // 実行者の選択肢は render() で連動フィルタとして構築する（{@see causerOptions()}）。
        $this->userOptions = collect();
        // ADD-11a: channel は ActivityChannel enum の固定4値のため DB クエリ不要
        $this->channelOptions = collect(ActivityChannel::cases())->map(
            fn (ActivityChannel $channel) => [
                'value' => $channel->value,
                'label' => __('ledger.activity.filter.channel.'.$channel->value),
            ]
        )->values();
    }

    /**
     * ソート機能 (MVPでは非実装だが定義しておく)
     */
    public function sortBy(string $field): void
    {
        // ToDo: ソートロジックを実装
    }

    /**
     * アクティビティログを取得するクエリを構築
     * (★☆★ このメソッドを全面的に修正 ★☆★)
     *
     * @return Builder
     */
    public function getActivitiesQuery()
    {
        return $this->applyFilters($this->scopedQuery())
            ->orderBy('created_at', 'desc');
    }

    /**
     * テナントと対象リソースだけで絞った、フィルタ適用前のクエリを返す。
     *
     * 並び順は付けない。選択肢の構築では `distinct()` と組み合わせるため、
     * 選択していない列での `ORDER BY` が付いていると MySQL が拒否する。
     * 並び順は {@see getActivitiesQuery()} 側で付ける。
     */
    protected function scopedQuery(bool $rowScope = true): EloquentBuilder
    {
        $query = CustomActivity::query();

        // ADD-11a: テナント境界を明示的に固定する。
        // CustomActivity は BelongsToTenant だが、TenantScope は tenancy()->initialized の
        // ときだけ絞り込む。この画面は通知のセントラルルート（/notifications）からも
        // @livewire() で呼び出され、初回 GET は RestoreTenantContextForCentralRoutes で
        // テナントが復元されるが、Livewire の /livewire/update はこのミドルウェアを通らず
        // tenancy が未初期化になる。ambient な tenancy() 状態に依存せず、mount() で
        // 確定させた $this->tenantId を毎回明示的な WHERE 条件として使うことで、
        // 初回表示とその後のフィルタ操作/ページ送りで絞り込み結果が変わらないようにする。
        if ($this->tenantId && $this->resourceType === null) {
            // API キーはスペースに結びつかず、行に tenant_id が無い。全体の履歴には、どのスペースを開いていても出す（#666）。
            $query->withoutGlobalScope(TenantScope::class)->where(fn (EloquentBuilder $q) => $q->where('tenant_id', $this->tenantId)
                ->orWhere(fn (EloquentBuilder $k) => $k->whereNull('tenant_id')->where('subject_type', ApiKey::class)));
        } elseif ($this->tenantId) {
            $query->where('tenant_id', $this->tenantId);
        }

        // ADR 5（Issue #474）: 行の範囲を絞る。監査は全行、それ以外は書けるフォルダ、管理対象、本人の検索記録。
        // MCP の GetActivityLogTool も同じサービスを通す。
        // $rowScope が false のときは、行の範囲を掛けない対象だけの問い合わせを返す。
        // v2 の「表示できない履歴 N 件」を、書ける人が見る行と同じ範囲で数えるために使う（#659）。
        if ($rowScope) {
            $user = auth()->user();
            app(ActivityRowScope::class)->apply($query, $user instanceof User ? $user : null);
        } else {
            // 行の範囲を外しても、数える対象はフォルダーに属するものだけにする。
            // 他人の検索記録と、利用者やロールなどの管理対象の行は、書ける人にも見えない行なので数えない。
            $query->whereIn('subject_type', [Folder::class, LedgerDefine::class, Ledger::class, AttachedFile::class]);
        }

        // NOTE: properties は必要だが JSON で大容量のため orderBy との組み合わせで
        // sort_buffer_size を超える場合がある。インデックス追加と sort_buffer_size 設定で対処済み。

        // 特定のリソースに絞り込む場合
        if ($this->resourceId !== null && $this->resourceType !== null) {
            switch ($this->resourceType) {
                case 'Folder':
                    $folder = Folder::find($this->resourceId);
                    if (! $folder) {
                        return $query->whereRaw('0=1');
                    }
                    $folderIds = $folder->descendantsAndSelf($this->resourceId)->pluck('id');

                    $query->where(function (EloquentBuilder $q) use ($folderIds) {
                        $q->where(function (EloquentBuilder $subQ) use ($folderIds) {
                            $subQ->where('subject_type', Folder::class)
                                ->whereIn('subject_id', $folderIds);
                        })
                            ->orWhereHasMorph('subject', [LedgerDefine::class], function (EloquentBuilder $subjectQuery) use ($folderIds) {
                                $subjectQuery->whereIn('folder_id', $folderIds);
                            })
                            ->orWhereHasMorph('subject', [Ledger::class], function (EloquentBuilder $subjectQuery) use ($folderIds) {
                                $subjectQuery->whereHas('define', function (EloquentBuilder $defineQuery) use ($folderIds) {
                                    $defineQuery->whereIn('folder_id', $folderIds);
                                });
                            });
                    });
                    break;

                case 'LedgerDefine':
                    $query->where(function (EloquentBuilder $q) {
                        $q->where(function (EloquentBuilder $subQ) {
                            $subQ->where('subject_type', LedgerDefine::class)
                                ->where('subject_id', $this->resourceId);
                        })
                            ->orWhereHasMorph('subject', [Ledger::class], function (EloquentBuilder $subjectQuery) {
                                $subjectQuery->where('ledger_define_id', $this->resourceId);
                            });
                    });
                    break;

                case 'Ledger':
                    $query->where(function (EloquentBuilder $q) {
                        $q->where(function (EloquentBuilder $subQ) {
                            $subQ->where('subject_type', Ledger::class)
                                ->where('subject_id', $this->resourceId);
                        });

                        if ($this->includeRelatedResources) {
                            $ledger = Ledger::find($this->resourceId);
                            if ($ledger && $ledger->define) {
                                $q->orWhere(function (EloquentBuilder $subQ) use ($ledger) {
                                    $subQ->where('subject_type', LedgerDefine::class)
                                        ->where('subject_id', $ledger->ledger_define_id);
                                });
                                if ($ledger->define->folder) {
                                    $q->orWhere(function (EloquentBuilder $subQ) use ($ledger) {
                                        $subQ->where('subject_type', Folder::class)
                                            ->where('subject_id', $ledger->define->folder_id);
                                    });
                                }
                            }
                        }
                    });
                    break;

                default:
                    return $query->whereRaw('0=1');
            }
        }

        if ($this->resourceId !== null && $this->resourceType !== null) {
            $query->whereNotNull('subject_id');
        }

        return $query;
    }

    /**
     * ユーザーが指定したフィルタを適用する。
     *
     * 複数選択のフィルタは同一フィールド内 OR（whereIn）、フィールド間 AND で結合する。
     *
     * `$except` に挙げたフィルタは適用しない。選択肢の構築で自分自身のフィルタを外すために使う。
     * 外さないと、ある値を選んだ瞬間にその項目の選択肢がその値だけになり、
     * 2 つ目を選べなくなる（絞り込みの自己閉塞）。
     *
     * @param  array<int, string>  $except  'causer' | 'event' | 'channel' | 'description' | 'date'
     */
    protected function applyFilters(EloquentBuilder $query, array $except = []): EloquentBuilder
    {
        if (! in_array('causer', $except, true) && ! empty($this->filterByUserId)) {
            $query->whereIn('causer_id', $this->filterByUserId);
        }
        if (! in_array('event', $except, true) && ! empty($this->filterByEvent)) {
            $query->whereIn('event', $this->filterByEvent);
        }
        if (! in_array('channel', $except, true) && $this->filterByChannel) {
            $query->where('properties->channel', $this->filterByChannel);
        }
        // 選択肢は description の distinct 値そのものなので、部分一致ではなく完全一致で絞る。
        // 単一選択時代の like '%...%' は、ある description が別の description の部分文字列
        // だった場合に意図しない行まで拾っていた。
        if (! in_array('description', $except, true) && ! empty($this->filterByDescription)) {
            $query->whereIn('description', $this->filterByDescription);
        }
        if (! in_array('date', $except, true)) {
            if ($this->filterStartDate) {
                $query->where('created_at', '>=', Carbon::parse($this->filterStartDate)->startOfDay());
            }
            if ($this->filterEndDate) {
                $query->where('created_at', '<=', Carbon::parse($this->filterEndDate)->endOfDay());
            }
        }

        return $query;
    }

    /**
     * 連動フィルタ用に、自分自身のフィルタを外した範囲での distinct 値を返す。
     *
     * 現在選択済みの値は結果に必ず含める。候補から落ちるとチップのラベルが解決できず、
     * 選択の解除もできなくなるため。
     *
     * @param  string  $column  対象カラム
     * @param  string  $filterKey  {@see applyFilters()} の $except に渡すキー
     * @return Collection<int, string>
     */
    protected function distinctFilterValues(string $column, string $filterKey): Collection
    {
        $values = $this->applyFilters($this->scopedQuery(), [$filterKey])
            ->whereNotNull($column)
            ->distinct()
            ->orderBy($column)
            ->pluck($column);

        if ($column === 'description') {
            $values = $values->reject(fn (string $value) => in_array($value, $this->restrictedSearchLabels(), true));
        }

        $selected = $filterKey === 'event' ? $this->filterByEvent : $this->filterByDescription;

        return $values->concat($selected)->unique()->sort()->values();
    }

    /**
     * ADD-11b: 内容層として伏せるべき検索記録の description を返す。
     *
     * 検索記録の description は {@see SearchHistoryService::buildLabel()} が組む
     * 「検索語 / ステータス / フォルダ名」であり、検索語そのものを含む。
     * 行の列には出ないが、説明フィルタの選択肢には distinct 値として並ぶため、
     * 読めないフォルダを対象にした検索の検索語がそこから漏れる。
     *
     * 判定は {@see ActivityContentVisibility} に委ねる。件数は多くないうえ
     * 1 リクエストで一度しか引かないため、行数に比例した負荷にはならない。
     *
     * @return array<int, string>
     */
    protected function restrictedSearchLabels(): array
    {
        if ($this->restrictedSearchLabels !== null) {
            return $this->restrictedSearchLabels;
        }

        $user = auth()->user();
        $visibility = app(ActivityContentVisibility::class);

        return $this->restrictedSearchLabels = $this->scopedQuery()
            // 添付の行の description はファイル名を含む（'User activity logged for file: ...'）。
            // ファイル名は内容層として伏せるため、検索記録と同じく選択肢から外す（ADR 5、Issue #474）。
            ->where(fn (EloquentBuilder $q) => $q
                ->where(fn (EloquentBuilder $s) => $s->whereNull('subject_type')->where('event', SearchHistoryService::EVENT_SEARCHED))
                ->orWhere('subject_type', AttachedFile::class))
            ->whereNotNull('description')
            ->get(['id', 'event', 'subject_type', 'description', 'properties'])
            ->reject(fn (CustomActivity $activity) => $visibility->canView($activity, $user instanceof User ? $user : null))
            ->pluck('description')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * 実行者の選択肢を、いま表示されている範囲に実際に登場する causer だけで構築する。
     *
     * 以前は `User::orderBy('name')->get()` で全テナントの全ユーザーを並べており、
     * 活動が 1 件も無いユーザーまで候補に出ていた。
     *
     * @return Collection<int, User>
     */
    protected function causerOptions(): Collection
    {
        $causerIds = $this->applyFilters($this->scopedQuery(), ['causer'])
            ->whereNotNull('causer_id')
            ->distinct()
            ->pluck('causer_id')
            ->concat($this->filterByUserId)
            ->unique()
            ->values();

        return $this->causerOptionsFor($causerIds);
    }

    /**
     * 実行者の id から選択肢（id と名前）を作る。
     *
     * @param  Collection<int, int>  $causerIds
     */
    protected function causerOptionsFor(Collection $causerIds): Collection
    {
        if ($causerIds->isEmpty()) {
            return collect();
        }

        return User::whereIn('id', $causerIds)->orderBy('name')->get(['id', 'name']);
    }

    /**
     * フィルタが更新された際にページネーションをリセットする
     */
    public function updated($propertyName): void
    {
        if (in_array($propertyName, ['filterByUserId', 'filterByEvent', 'filterByDescription', 'filterByChannel', 'filterStartDate', 'filterEndDate'])) {
            $this->resetPage(pageName: 'activity_page');
        }
    }

    /**
     * フィルタをリセットする
     */
    public function resetFilters(): void
    {
        $this->reset(['filterByUserId', 'filterByEvent', 'filterByDescription', 'filterByChannel', 'filterStartDate', 'filterEndDate']);
        $this->resetPage(pageName: 'activity_page');
    }

    /**
     * コンポーネントのレンダリング
     *
     * @return View
     */
    public function render()
    {
        // ログ閲覧権限チェック
        if (! auth()->check() || ! auth()->user()->can('viewAny', CustomActivity::class)) {
            return view('livewire.common.activity-history-display-no-permission');
        }

        // 選択肢は「いま表示されている範囲に実在する値」だけにする（連動フィルタ）。
        // 以前は CustomActivity 全体から distinct を取っていたため、次の 3 つの問題があった。
        //   1. 他のフィルタを設定しても選択肢が減らず、全件から選ばされる（UIレビュー指摘 2026-08-01）
        //   2. テナント境界を無視していた。getActivitiesQuery() 側は ADD-11a で明示的な
        //      where('tenant_id', ...) を入れたが、選択肢の構築は素の CustomActivity のままで、
        //      tenancy 未初期化時に他テナントの description が候補に出ていた
        //   3. resourceId/resourceType を無視していた。1 レコードの履歴タブでも
        //      システム全体の description が候補に並んでいた
        // 自分自身のフィルタだけは外す。外さないと 1 つ選んだ時点で候補がその値だけになり、
        // 2 つ目を選べなくなる。
        $this->eventOptions = $this->distinctFilterValues('event', 'event')
            ->map(fn (string $event) => [
                'event' => $event,
                'label' => $this->getOperationLabel($event),
            ])
            ->values();

        $this->descriptionOptions = $this->distinctFilterValues('description', 'description')
            ->map(fn (string $description) => [
                'description' => $description,
                'label' => $this->getDescriptionLabel($description),
            ])
            ->values();

        $this->userOptions = $this->causerOptions();

        // 2段階クエリ: まず ID のみで ORDER BY + LIMIT を実行（sort_buffer_size 節約）
        // → 対象 ID で本データを取得することで大容量の properties カラムをソートに含めない
        $idsQuery = $this->getActivitiesQuery()->select('id');
        $activities = $idsQuery->paginate(10, ['id'], pageName: 'activity_page');
        $orderedIds = $activities->pluck('id')->toArray();

        if (! empty($orderedIds)) {
            // ID順を維持して本データを取得
            $idOrder = implode(',', $orderedIds);
            // ADD-11b: 内容層の可視判定は行ごとに subject のフォルダを必要とする。
            // Ledger は define 経由でしかフォルダに辿り着けないため、morphWith で
            // まとめて読む。行ごとの遅延ロードにすると 1 ページ 10 行で最大 10 クエリになる。
            $fullRecords = CustomActivity::with([
                'causer',
                'subject' => fn (MorphTo $morphTo) => $morphTo->morphWith([
                    Ledger::class => ['define:id,folder_id'],
                ]),
            ])
                ->withoutGlobalScope(TenantScope::class) // ID は scopedQuery() で絞ってある。スペースの無い API キーの行を落とさない
                ->whereIn('id', $orderedIds)
                ->orderByRaw("FIELD(id, {$idOrder})")
                ->get()
                ->keyBy('id');

            // Paginator の items を差し替える
            $activities->setCollection($fullRecords->values());
        }

        // ★★★ Bladeに渡すヘッダー情報を動的に生成 ★★★
        $headers = $this->getVisibleHeaders();

        return view('livewire.common.activity-history-display', [
            'activities' => $activities,
            'headers' => $headers,
        ]);
    }

    /**
     * 表示するヘッダーのリストを生成する
     */
    protected function getVisibleHeaders(): array
    {
        $allHeaders = [
            ['key' => 'time', 'label' => __('ledger.activity.column.time'), 'class' => 'min-w-[10rem]'],
            ['key' => 'causer', 'label' => __('ledger.activity.column.causer'), 'class' => 'min-w-[6rem]'],
            ['key' => 'subject', 'label' => __('ledger.activity.column.subject'), 'class' => 'min-w-[10rem]'],
            ['key' => 'operation', 'label' => __('ledger.activity.column.operation'), 'class' => 'min-w-[10rem]'],
            ['key' => 'changes', 'label' => __('ledger.activity.column.changes')],
            ['key' => 'comment', 'label' => __('ledger.activity.column.comment'), 'class' => 'min-w-[10rem]'],
        ];

        return array_filter($allHeaders, function ($header) {
            return ! in_array($header['key'], $this->hiddenColumns);
        });
    }

    /**
     * ADD-11b: この行の内容層（変更内容・コメント・検索語・詳細リンク）を表示してよいかを返す。
     *
     * 行の範囲は ActivityRowScope が絞る（ADR 5）。ここでは見えている行の内容層だけを判定する。
     * 内容層に関門を掛ける種別と条件は {@see ActivityContentVisibility} に集約してある。
     */
    public function canViewContent(CustomActivity $activity): bool
    {
        $user = auth()->user();

        return app(ActivityContentVisibility::class)
            ->canView($activity, $user instanceof User ? $user : null);
    }

    /**
     * `x-mary-choices` 用の検索
     */
    // userSearch() は削除した。実行者の選択肢が全ユーザーではなく「表示範囲に登場する causer」
    // に限定されたことで候補数が有界になり、サーバ検索が不要になったため
    // （x-mary-choices-offline のクライアント側検索で足りる）。

    // ActivityLogFormatter に移譲
    public function getOperationDescription(CustomActivity $activity): string
    {
        return ActivityLogFormatter::getOperationDescription($activity);
    }

    // ActivityLogFormatter に移譲
    public function getSubjectNameForDisplay(CustomActivity $activity): string
    {
        return ActivityLogFormatter::getSubjectNameForDisplay($activity);
    }

    // ActivityLogFormatter に移譲
    protected function getRelatedEntityNameForDisplay(CustomActivity $activity): string
    {
        return ActivityLogFormatter::getRelatedEntityNameForDisplay($activity);
    }

    // ActivityLogFormatter に移譲
    public function formatChanges(CustomActivity $activity): string|HtmlString
    {
        return ActivityLogFormatter::formatChanges($activity);
    }

    // ActivityLogFormatter に移譲
    public function formatComment(CustomActivity $activity): string
    {
        return ActivityLogFormatter::formatComment($activity);
    }

    // ActivityLogFormatter に移譲
    public function getSubjectDisplay(CustomActivity $activity): string
    {
        // 内容層を伏せる行では、添付のファイル名を拡張子だけにする（ADR 5、Issue #474）。
        return ActivityLogFormatter::getSubjectDisplay($activity, ! $this->canViewContent($activity));
    }

    // ActivityLogFormatter に移譲
    public function getCauserDisplayName(CustomActivity $activity): string
    {
        return ActivityLogFormatter::getCauserDisplayName($activity);
    }

    // ActivityLogFormatter に移譲
    public function getSubjectDetailLink(CustomActivity $activity): ?string
    {
        return ActivityLogFormatter::getSubjectDetailLink($activity);
    }

    // ActivityLogFormatter に移譲
    public function getCauserDetailLink(CustomActivity $activity): ?string
    {
        return ActivityLogFormatter::getCauserDetailLink($activity);
    }

    protected function getDescriptionLabel(?string $description): string
    {
        if (! $description) {
            return '';
        }

        if (str_starts_with($description, 'User activity logged for file: ')) {
            $filename = substr($description, strlen('User activity logged for file: '));

            return __('ledger.activity.filter.description.file_activity_logged', ['filename' => $filename]);
        }

        if (str_starts_with($description, 'User downloaded VLM result for file: ')) {
            $filename = substr($description, strlen('User downloaded VLM result for file: '));

            return __('ledger.activity.filter.description.downloaded_vlm_result', ['filename' => $filename]);
        }

        if (str_starts_with($description, 'User downloaded OCR PDF: ')) {
            $filename = substr($description, strlen('User downloaded OCR PDF: '));

            return __('ledger.activity.filter.description.downloaded_ocr_pdf_file', ['filename' => $filename]);
        }

        $key = 'ledger.activity.filter.description.'.$description;

        return __($key) !== $key ? __($key) : $description;
    }

    protected function getOperationLabel(?string $event): string
    {
        if (! $event) {
            return '';
        }

        $key = 'ledger.activity.filter.operation.'.$event;

        return __($key) !== $key ? __($key) : $event;
    }
}
