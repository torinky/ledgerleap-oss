<?php

namespace App\Models;

// use App\Casts\AsCollection;

use App\Casts\AsColumnArrayJson;
use App\Enums\WorkflowStatus;
use App\Services\Ledger\SearchContext;
use App\Services\Search\MroongaQuery;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Lang;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * @property array $content_attached
 * @property array $content
 * @property LedgerDefine $define
 *
 * @method static create(array $array)
 * @method static find(string $ledgerId)
 *
 * @property int $id
 * @property string|null $tenant_id
 * @property int $ledger_define_id
 * @property int $creator_id
 * @property int $modifier_id
 * @property WorkflowStatus $status
 * @property int|null $latest_diff_id
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property string|null $default_sort_value
 * @property int $activity_score
 * @property numeric $composite_score
 * @property-read Collection<int, CustomActivity> $activitiesAsSubject
 * @property-read int|null $activities_as_subject_count
 * @property-read Collection<int, AttachedFile> $attachedFiles
 * @property-read int|null $attached_files_count
 * @property-read User|null $creator
 * @property-read LedgerDiff|null $latestDiff
 * @property-read Collection<int, LedgerDiff> $ledgerDiff
 * @property-read int|null $ledger_diff_count
 * @property-read User|null $modifier
 * @property-read Tenant|null $tenant
 *
 * @method static EloquentBuilder<static>|Ledger contentsFilter(array $filter)
 * @method static EloquentBuilder<static>|Ledger createdBetween($value)
 * @method static \Database\Factories\LedgerFactory factory($count = null, $state = [])
 * @method static EloquentBuilder<static>|Ledger folderHierarchy($folderId)
 * @method static EloquentBuilder<static>|Ledger newModelQuery()
 * @method static EloquentBuilder<static>|Ledger newQuery()
 * @method static EloquentBuilder<static> withoutTenancy()
 * @method static EloquentBuilder<static>|Ledger query()
 * @method static EloquentBuilder<static>|Ledger search(string $freeWord)
 * @method static EloquentBuilder<static>|Ledger searchContext(\App\Services\Ledger\SearchContext $searchContext)
 * @method static EloquentBuilder<static>|Ledger listFilters(\App\Services\Ledger\SearchContext $searchContext, array $filter, ?string $status = null)
 * @method static EloquentBuilder<static>|Ledger updatedBetween($value)
 * @method static EloquentBuilder<static>|Ledger whereActivityScore($value)
 * @method static EloquentBuilder<static>|Ledger whereCompositeScore($value)
 * @method static EloquentBuilder<static>|Ledger whereContent($value)
 * @method static EloquentBuilder<static>|Ledger whereContentAttached($value)
 * @method static EloquentBuilder<static>|Ledger whereCreatedAt($value)
 * @method static EloquentBuilder<static>|Ledger whereCreatorId($value)
 * @method static EloquentBuilder<static>|Ledger whereDefaultSortValue($value)
 * @method static EloquentBuilder<static>|Ledger whereId($value)
 * @method static EloquentBuilder<static>|Ledger whereLatestDiffId($value)
 * @method static EloquentBuilder<static>|Ledger whereLedgerDefineId($value)
 * @method static EloquentBuilder<static>|Ledger whereModifierId($value)
 * @method static EloquentBuilder<static>|Ledger whereStatus($value)
 * @method static EloquentBuilder<static>|Ledger whereTenantId($value)
 * @method static EloquentBuilder<static>|Ledger whereUpdatedAt($value)
 * @method static EloquentBuilder<static>|Ledger whereVersion($value)
 * @method static EloquentBuilder<static>|Ledger withNeededRelations()
 * @method static EloquentBuilder<static>|Ledger withTags($tags)
 * @method static EloquentBuilder<static>|Ledger withoutTags($excludeTags)
 *
 * @mixin \Eloquent
 */
class Ledger extends Model
{
    use BelongsToTenant;
    use HasFactory;
    use LogsActivity;

    /**
     * Mroonga が内部で付ける全文索引の名前（`{表名}#{索引名}.index`）。
     *
     * `MroongaQuery::whereAnyTerm()` などへ渡す。物理カラム名（`content` など）ではなく、
     * この索引列の名前を渡す（#479 計画 §2.6）。
     * 索引の名前は Mroonga の更新で変わる可能性があり、その場合は本文検索が
     * `unknown identifier` エラーになる。`MroongaQueryTest` が名前の存在を確かめる。
     *
     * @var array<int, string>
     */
    public const FULLTEXT_INDEX_COLUMNS = ['ledgers#content.index', 'ledgers#content_attached.index'];

    /**
     * Groonga の `select` の `--match_columns` に渡す物理列名（索引名ではない）。件数だけを速く知る口が使う（#472）。
     *
     * @var array<int, string>
     */
    public const GROONGA_MATCH_COLUMNS = ['content', 'content_attached'];

    protected $casts = [
        'content' => AsColumnArrayJson::class,
        'content_attached' => AsColumnArrayJson::class,
        'status' => WorkflowStatus::class,
    ];

    protected $fillable = [
        // インポート（upsert）時に id を明示的にセットできるよう追加。
        // 通常の Ledger::create() 呼び出しは id を渡さないため autoincrement には影響しない。
        'id',
        'content', 'content_attached', 'ledger_define_id', 'creator_id', 'modifier_id', 'status', 'latest_diff_id', 'version',
        'activity_score', 'composite_score', 'default_sort_value',
    ];

    /**
     * モデルの作成と更新イベントを処理するメソッドです。
     */
    protected static function booted(): void
    {
        static::saving(static function ($ledger) {
            $ledger->normalizeContent();
        });

        static::saved(static function ($ledger) {
            app('ColumnHtml')?->clearCacheForLedger($ledger);
        });
    }

    /**
     * content / content_attached を LedgerDefine の column_define に基づいて正規化する。
     * 保存時に欠番を埋め、DB に正規化済みデータを永続化する。
     */
    public function normalizeContent(): void
    {
        $define = $this->define ?? LedgerDefine::find($this->ledger_define_id);

        if (! $define) {
            return;
        }

        $this->content = $define->densifyContent($this->content ?? []);
        $this->content_attached = $define->normalizeByColumnDefine($this->content_attached ?? []);
    }

    /**
     * 指定されたフリーワードで content を検索するスコープです。
     *
     * @return void
     */
    public function scopeSearch(EloquentBuilder $query, string $freeWord)
    {
        $freeWord = trim($freeWord);
        if (empty($freeWord)) {
            return $query;
        }

        $keywords = MroongaQuery::splitTerms($freeWord);

        if (empty($keywords)) {
            return $query;
        }

        // OR検索: content / content_attached のどちらかに、いずれかの語が含まれる。
        // MATCH の組み立ては MroongaQuery に集約する（#479 計画 §2.4）。
        MroongaQuery::whereAnyTerm($query, $keywords, self::FULLTEXT_INDEX_COLUMNS);

        return $query;
    }

    /**
     * 台帳定義とテナントで絞る問い合わせのための索引の名前（#516）。
     *
     * ledgers は Mroonga のストレージモードで、実行計画の行数の推定がどの索引でも 1,001 になる。
     * 優劣がつかず、`ledger_define_id` と `tenant_id` を条件にした問い合わせは `tenant_id` の索引を選び、
     * テナントの全件をなめる（記録 60 万件で 1 ページ目が 22 秒）。索引を指名して避ける。
     * 複合索引を足しただけでは、オプティマイザーは選び直さない（2026-12-05 の測定）。
     */
    public const INDEX_DEFINE_SORT = 'ledgers_ledger_define_id_default_sort_value_index';

    /** 台帳、テナント、ステータス、最新の履歴。ステータスごとの件数と、差戻しの数え上げが索引だけで済む。 */
    public const INDEX_DEFINE_STATUS = 'idx_ledgers_define_tenant_status';

    /** 台帳、テナント、スコア。スコアが正の記録だけの範囲走査と、最小値の取得に使う。 */
    public const INDEX_DEFINE_SCORE = 'idx_ledgers_define_tenant_score';

    /** 台帳、テナント、更新日。台帳ごとの最新の更新を、索引の端 1 件で引く。 */
    public const INDEX_DEFINE_UPDATED = 'idx_ledgers_define_tenant_updated';

    /** 台帳、テナント、作成日。作成日の並びを、台帳 1 つずつ索引の端から読む。 */
    public const INDEX_DEFINE_CREATED = 'idx_ledgers_define_tenant_created';

    /**
     * 索引を指名して引くスコープ（FORCE INDEX）。TenantScope の絞り込みは外さない。
     *
     * 全文検索（MATCH AGAINST）と併せてはならない。全文索引が使えず、エラーになる。
     * 呼び出し側が、検索語と列フィルタが無いときだけ使う。
     */
    public function scopeFromIndex(EloquentBuilder $query, string $index): void
    {
        $query->from(new Expression('`'.$this->getTable().'` FORCE INDEX (`'.$index.'`)'));
    }

    /**
     * 指定されたSearchContextで content を検索するスコープです。
     *
     * @return void
     */
    public function scopeSearchContext(EloquentBuilder $query, SearchContext $searchContext)
    {
        // 打った語どうしは MATCH ごとに AND でつなぐ。打った語 1 つは、打った語の経路と
        // 名詞の検索語の経路の OR を 1 つの MATCH の中で探す（#484）。
        foreach ($searchContext->keywords as $keyword) {
            // scopeSearch() と同じく、空白を含む同義語は語に分けて OR に入れる。
            $paths = array_map(
                static fn (array $groups) => array_map(
                    static fn (array $terms) => MroongaQuery::splitTerms(implode(' ', $terms)),
                    $groups
                ),
                $searchContext->getKeywordPaths((string) $keyword)
            );

            MroongaQuery::whereAnyPath($query, $paths, self::FULLTEXT_INDEX_COLUMNS);
        }
    }

    /**
     * 台帳一覧の通常検索の絞り込み（キーワード、列フィルタ、状態）をまとめて掛けるスコープです。
     *
     * CSV 出力も同じ条件で絞るため、一覧（RecordsTable）と出力（LedgerExport）はこのスコープだけを通す。
     * 条件を別々に書いていたことで、出力が一覧と違う台帳を出していた（#485）。
     *
     * @param  array<int|string, string>  $filter  列 ID をキーにした列フィルタ
     * @param  string|null  $status  `WorkflowStatus` の値。空なら絞らない
     * @param  array{0: Carbon, 1: Carbon}|null  $createdRange  作成日の範囲（両端を含む。LedgerListPeriod::range()）。null なら絞らない
     * @param  int|null  $ownerId  「自分の」（#656）。作った人か直近で変えた人がこの利用者のレコードだけに絞る。null なら絞らない
     */
    public function scopeListFilters(EloquentBuilder $query, SearchContext $searchContext, array $filter, ?string $status = null, ?array $createdRange = null, ?int $ownerId = null): void
    {
        $query->searchContext($searchContext)
            ->contentsFilter($filter)
            ->when(! empty($status), fn (EloquentBuilder $query) => $query->statusFilter($status))
            // whereDate は created_at の索引を使えないので、時刻つきの範囲で比べる。
            ->when($createdRange !== null, fn (EloquentBuilder $query) => $query->whereBetween('ledgers.created_at', $createdRange))
            ->when($ownerId !== null, fn (EloquentBuilder $query) => $query->ownedBy($ownerId));
    }

    /**
     * 作った人か直近で変えた人が、指定の利用者のレコード（台帳リストの「自分の」、#656）。
     * ほかの人があとから変えても、作った人の側からは外れない。
     */
    public function scopeOwnedBy(EloquentBuilder $query, int $userId): void
    {
        $query->where(fn (EloquentBuilder $q) => $q->where('ledgers.creator_id', $userId)->orWhere('ledgers.modifier_id', $userId));
    }

    /** 「差戻し」は状態ではなく、作成中のうち直近の履歴に差し戻し日時があるものの印（モック v15）。 */
    public const STATUS_RETURNED = 'returned';

    /**
     * 状態で絞るスコープ。`WorkflowStatus` の値に加え、`returned`（作成中のうち差し戻されたもの）を受ける。
     * 一覧、件数、エクスポートが同じ絞り込みを使うよう、状態の条件はここに集める。
     */
    public function scopeStatusFilter(EloquentBuilder $query, string $status): void
    {
        if ($status === self::STATUS_RETURNED) {
            $query->where('ledgers.status', WorkflowStatus::DRAFT->value)
                ->whereExists(fn ($sub) => $sub->selectRaw('1')
                    ->from('ledger_diffs')
                    ->whereColumn('ledger_diffs.id', 'ledgers.latest_diff_id')
                    ->where('ledger_diffs.returned_at', '>', '1970-01-02'));

            return;
        }

        $query->where('ledgers.status', $status);
    }

    /**
     * 指定されたフィルタ条件で content をフィルタリングするスコープです。
     */
    public static function scopeContentsFilter(EloquentBuilder $query, array $filter): void
    {
        if (empty($filter)) {
            return;
        }

        foreach ($filter as $column => $filterStr) {
            $filterStr = trim($filterStr);
            if (empty($filterStr)) {
                continue;
            }

            // AGAINST の文字列は MroongaQuery だけが組み立て、whereRaw のバインドで渡す
            // （#479 計画 §2.4。以前はここで $filterStr を SQL 文字列へ直接埋め込んでおり
            // SQL インジェクションになっていた）。
            MroongaQuery::whereTermInSection($query, $filterStr, (int) $column, self::FULLTEXT_INDEX_COLUMNS);
        }
    }

    public function scopeCreatedBetween(EloquentBuilder $query, $value, $end = null)
    {
        // spatie/laravel-query-builder は `from,to` を配列にして、スコープの引数へ展開する（$value=from, $end=to）。
        // 展開されたときに $end を読まないと、終端の日付が黙って落ちる（#496）。
        if ($end !== null && ! is_array($value)) {
            $value = [$value, $end];
        }

        // $value が配列の場合と文字列の場合の両方に対応
        if (is_array($value)) {
            $dates = $value;
        } else {
            // $value は 'YYYY-MM-DD,YYYY-MM-DD' の形式を想定
            $dates = explode(',', $value);
        }

        $startDate = $dates[0] ?? null;
        $endDate = $dates[1] ?? null;

        if ($startDate) {
            $query->whereDate('created_at', '>=', $startDate);
        }

        if ($endDate) {
            $query->whereDate('created_at', '<=', $endDate);
        }

        return $query;
    }

    /**
     * 更新日時範囲での絞り込みスコープ
     * spatie/laravel-query-builder 用
     */
    public function scopeUpdatedBetween(EloquentBuilder $query, $value, $end = null)
    {
        // spatie/laravel-query-builder は `from,to` を配列にして、スコープの引数へ展開する（$value=from, $end=to）。
        // 展開されたときに $end を読まないと、終端の日付が黙って落ちる（#496）。
        if ($end !== null && ! is_array($value)) {
            $value = [$value, $end];
        }

        if (is_array($value)) {
            $dates = $value;
        } else {
            $dates = explode(',', $value);
        }

        $startDate = $dates[0] ?? null;
        $endDate = $dates[1] ?? null;

        if ($startDate) {
            $query->whereDate('updated_at', '>=', $startDate);
        }

        if ($endDate) {
            $query->whereDate('updated_at', '<=', $endDate);
        }

        return $query;
    }

    /**
     * フォルダIDでの階層的絞り込みスコープ
     * spatie/laravel-query-builder 用
     */
    public function scopeFolderHierarchy(EloquentBuilder $query, $folderId)
    {
        if (! empty($folderId)) {
            $folderIds = Folder::descendantsAndSelf($folderId)->pluck('id');
            $query->whereHas('define.folder', function (Builder $q) use ($folderIds) {
                $q->whereIn('id', $folderIds);
            });
        }

        return $query;
    }

    /**
     * タグでの絞り込みスコープ (AND条件)
     * spatie/laravel-query-builder 用
     */
    public function scopeWithTags(EloquentBuilder $query, $tags)
    {
        if (! empty($tags)) {
            $tagNames = is_string($tags) ? array_filter(explode(',', $tags)) : $tags;
            if (! empty($tagNames)) {
                $query->whereHas('define.tags', function (Builder $q) use ($tagNames) {
                    $q->whereIn('name', $tagNames);
                }, '=', count($tagNames));
            }
        }

        return $query;
    }

    /**
     * 除外タグでの絞り込みスコープ
     * spatie/laravel-query-builder 用
     */
    public function scopeWithoutTags(EloquentBuilder $query, $excludeTags)
    {
        if (! empty($excludeTags)) {
            $excludeTagNames = is_string($excludeTags) ? array_filter(explode(',', $excludeTags)) : $excludeTags;
            if (! empty($excludeTagNames)) {
                $query->whereDoesntHave('define.tags', function (Builder $q) use ($excludeTagNames) {
                    $q->whereIn('name', $excludeTagNames);
                });
            }
        }

        return $query;
    }

    /**
     * LedgerDefine モデルへのリレーションを定義します。
     */
    public function define(): BelongsTo
    {
        return $this->belongsTo(LedgerDefine::class, 'ledger_define_id');
    }

    /**
     * LedgerDiff モデルへのリレーションを定義します。
     */
    public function ledgerDiff(): HasMany
    {
        return $this->hasMany(LedgerDiff::class, 'ledger_id');
    }

    /**
     * User モデルへの creator リレーションを定義します。
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    /**
     * User モデルへの modifier リレーションを定義します。
     */
    public function modifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'modifier_id');
    }

    /**
     * Ledgerに関連するAttachedFileを取得する。
     *
     * @return HasMany
     */
    public function attachedFiles()
    {
        return $this->hasMany(AttachedFile::class);
    }

    /**
     * Ledgerを削除する際に関連するAttachedFileも削除する。
     *
     * @return bool|null
     *
     * @throws Exception
     */
    public function delete()
    {
        // まず関連するAttachedFileを削除する
        $this->attachedFiles()->delete();

        // 差分テーブルのレコードも削除
        $this->ledgerDiff()->delete();

        // 親のdeleteメソッドを呼び出す
        return parent::delete();
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'content', 'ledger_define_id', 'status', 'version', 'modifier_id']) // 変更を監視する属性
            ->logOnlyDirty() // 変更があった場合のみ記録
            ->dontLogEmptyChanges() // 空のログは記録しない
            ->setDescriptionForEvent(fn (string $eventName) => $this->getLogDescriptionForEvent($eventName))
            ->logFillable()
            // ->logUnguarded() // ガードされていないすべての属性をログに記録 (fillable の逆)
            ->dontLogIfAttributesChangedOnly(['latest_diff_id', 'activity_score', 'composite_score']); // 特定の属性のみが変更された場合はログを記録しない
    }

    /**
     * ログに記録する際のメッセージを取得
     */
    protected function getLogDescriptionForEvent(string $eventName): string
    {
        $key = "activitylog.default_message.ledger_{$eventName}";

        // 言語ファイルにキーがあれば、言語ファイルから取得。なければ、デフォルト値を返す
        return Lang::has($key) ? trans($key) : "台帳が{$eventName}されました";
    }

    public function folder()
    {
        return $this->define->folder();
    }

    /**
     * 最新の LedgerDiff レコードへのリレーション
     */
    public function latestDiff(): BelongsTo
    {
        return $this->belongsTo(LedgerDiff::class, 'latest_diff_id');
    }

    /**
     * 現在のバージョンに対応する LedgerDiff レコードへのリレーション (オプション)
     * $ledger->diffForVersion(3) のように使う場合。より複雑。
     * 通常は LedgerDiff 側から ledger_id で検索する方が多い。
     */
    // public function diffForVersion(int $version) { ... }

    /**
     * 編集がロックされているか (APPROVED 状態か) を判定するヘルパー
     */
    public function isLocked(): bool
    {
        return $this->status === WorkflowStatus::APPROVED;
    }

    // クラス定数として必要なリレーションを定義
    public const NEEDED_RELATIONS = [
        'define:id,title,workflow_enabled,folder_id',
        'creator:id,name',
        'latestDiff.inspector:id,name',
        'latestDiff.approver:id,name',
    ];

    public function scopeWithNeededRelations(EloquentBuilder $query): EloquentBuilder
    {
        // 定数を使ってリレーションを指定
        return $query->with(self::NEEDED_RELATIONS);
    }

    /**
     * 現在の内容に対して、全ての必須点検ロールによる点検が完了しているか
     */
    public function areAllRequiredInspectionsCompleted(): bool
    {
        if (! $this->define?->workflow_enabled || ! $this->define?->folder) {
            return true; // ワークフロー無効またはフォルダ未設定なら、点検は不要とみなす
        }
        $progress = $this->getRequiredRolesProgressDetails();

        return $progress['inspection']['is_all_completed'];
    }

    /**
     * 現在の内容に対して、全ての必須承認ロールによる承認が完了しているか
     */
    public function areAllRequiredApprovalsCompleted(): bool
    {
        if (! $this->define?->workflow_enabled || ! $this->define?->folder) {
            return true; // ワークフロー無効またはフォルダ未設定なら、承認は不要とみなす
        }
        $progress = $this->getRequiredRolesProgressDetails();

        return $progress['approval']['is_all_completed'];
    }

    /**
     * ワークフローを次の承認ステップに進められるか
     * (全ての必須点検が完了しているか)
     */
    public function canProceedToApprovalStep(): bool
    {
        $progress = $this->getRequiredRolesProgressDetails();

        return $progress['inspection']['is_all_completed'];
    }

    /**
     * この台帳を最終承認できるか
     * (全ての必須点検と全ての必須承認が完了しているか)
     */
    public function canBeFinallyApproved(): bool
    {
        $progress = $this->getRequiredRolesProgressDetails();

        return $progress['inspection']['completed_count'] > 0
        && (
            ! $progress['inspection']['is_all_completed'] || ! $progress['approval']['is_all_completed']
        );
    }

    /**
     * この台帳のワークフローにおいて、必須ロールの処理進捗状況を取得する。
     *
     * @return array ['inspection' => ['total_roles' => Collection<Role>, 'completed_roles' => Collection<Role>, 'pending_roles' => Collection<Role>, 'completed_count' => int, 'total_count' => int],
     *               'approval' => ['total_roles' => Collection<Role>, 'completed_roles' => Collection<Role>, 'pending_roles' => Collection<Role>, 'completed_count' => int, 'total_count' => int]]
     */
    public function getRequiredRolesProgressDetails(): array
    {
        $result = [
            'inspection' => ['total_roles' => collect(), 'completed_roles' => collect(), 'pending_roles' => collect(), 'completed_count' => 0, 'total_count' => 0, 'is_all_completed' => false],
            'approval' => ['total_roles' => collect(), 'completed_roles' => collect(), 'pending_roles' => collect(), 'completed_count' => 0, 'total_count' => 0, 'is_all_completed' => false],
        ];

        if (! $this->define?->workflow_enabled || ! $this->define?->folder || ! $this->latestDiff) {
            // フォルダ設定がない場合や、まだDiffが一度も作られていない場合はデフォルト値を返す
            if ($this->define?->folder) { // フォルダ設定はあるが進捗がない場合
                $result['inspection']['total_roles'] = $this->define->folder->requiredInspectorRoles;
                $result['inspection']['total_count'] = $result['inspection']['total_roles']->count();
                $result['inspection']['pending_roles'] = $result['inspection']['total_roles'];
                $result['inspection']['is_all_completed'] = $result['inspection']['total_count'] === 0;

                $result['approval']['total_roles'] = $this->define->folder->requiredApproverRoles;
                $result['approval']['total_count'] = $result['approval']['total_roles']->count();
                $result['approval']['pending_roles'] = $result['approval']['total_roles'];
                $result['approval']['is_all_completed'] = $result['approval']['total_count'] === 0;
            }

            return $result;
        }

        $folder = $this->define->folder;
        $latestDiff = $this->latestDiff;

        // --- 点検進捗 ---
        $requiredInspectorRoles = $folder->requiredInspectorRoles;
        $result['inspection']['total_roles'] = $requiredInspectorRoles;
        $result['inspection']['total_count'] = $requiredInspectorRoles->count();
        $completedInspectorRoleIds = $latestDiff->completed_inspector_role_ids ?? [];

        foreach ($requiredInspectorRoles as $role) {
            //                        dd($role, $completedInspectorRoleIds);
            if (in_array($role->id, $completedInspectorRoleIds)) {
                $result['inspection']['completed_roles']->push($role);
            } else {
                $result['inspection']['pending_roles']->push($role);
            }
        }
        $result['inspection']['completed_count'] = $result['inspection']['completed_roles']->count();
        $result['inspection']['is_all_completed'] = ($result['inspection']['total_count'] > 0
                && $result['inspection']['completed_count'] >= $result['inspection']['total_count'])
            || $result['inspection']['total_count'] === 0;
        //                dd($result);

        // --- 承認進捗 ---
        $requiredApproverRoles = $folder->requiredApproverRoles;
        $result['approval']['total_roles'] = $requiredApproverRoles;
        $result['approval']['total_count'] = $requiredApproverRoles->count();
        $completedApproverRoleIds = $latestDiff->completed_approver_role_ids ?? [];

        foreach ($requiredApproverRoles as $role) {
            if (in_array($role->id, $completedApproverRoleIds)) {
                $result['approval']['completed_roles']->push($role);
            } else {
                $result['approval']['pending_roles']->push($role);
            }
        }
        $result['approval']['completed_count'] = $result['approval']['completed_roles']->count();
        $result['approval']['is_all_completed'] = ($result['approval']['total_count'] > 0 && $result['approval']['completed_count'] >= $result['approval']['total_count']) || $result['approval']['total_count'] === 0;

        return $result;
    }

    /**
     * 現在の内容に対して、いずれかの必須点検ロールによる点検が完了した実績があるか
     * (getRequiredRolesProgressDetails の結果を利用)
     */
    public function hasAnyRequiredInspectionBeenDoneForCurrentContent(): bool
    {
        // ワークフローが無効、またはフォルダ/必須点検ロールが未設定なら、
        // この条件は「常に満たされている」または「考慮不要」とみなす。
        // 承認アクションの前提条件として使うため、「満たされている」と解釈するのが自然か。
        if (
            ! $this->define?->workflow_enabled
            || ! $this->define?->folder
            || $this->define->folder->requiredInspectorRoles->isEmpty()
        ) {
            return true;
        }

        $progress = $this->getRequiredRolesProgressDetails(); // 内部で latestDiff を参照

        return $progress['inspection']['completed_count'] > 0;
    }

    /**
     * デフォルトソート用正規化文字列を生成します。
     * ColumnDefine の sort_index に基づき、優先順位に従ってカラム値を連結します。
     */
    public function generateDefaultSortValue(): ?string
    {
        $define = $this->define;
        if (! $define || ! $define->column_define) {
            return null;
        }

        // sort_index が設定されているカラムを優先順に取得
        $columns = collect($define->column_define)
            ->filter(fn ($col) => ! is_null($col->sort_index))
            ->sortBy('sort_index');

        if ($columns->isEmpty()) {
            return null;
        }

        $normalizedValues = [];
        foreach ($columns as $column) {
            $value = $this->content[$column->id] ?? null;
            $normalizedValues[] = $this->normalizeValueForSort($column, $value);
        }

        $result = implode('|', $normalizedValues);

        // キー長制限(512文字)を考慮
        return mb_strimwidth($result, 0, 512);
    }

    /**
     * カラム型に応じた正規化処理
     */
    protected function normalizeValueForSort(ColumnDefine $column, $value): string
    {
        if (is_null($value) || $value === '') {
            return '';
        }

        switch ($column->type) {
            case 'number':
                // 正負、整数20桁、小数10桁のゼロパディング
                if (! is_numeric($value)) {
                    return str_repeat(' ', 32);
                }
                $num = (float) $value;
                $sign = $num >= 0 ? '+' : '-';
                $abs = abs($num);
                $parts = explode('.', sprintf('%.10f', $abs));
                $intPart = str_pad($parts[0], 20, '0', STR_PAD_LEFT);
                $decPart = str_pad($parts[1] ?? '', 10, '0', STR_PAD_RIGHT);

                return "{$sign}{$intPart}.{$decPart}";

            case 'auto_number':
                // そのまま使用（既にパディング済み）
                return (string) $value;

            case 'YMD':
            case 'YMDHM':
                try {
                    return Carbon::parse($value)->format('Y-m-d');
                } catch (Exception $e) {
                    return '0000-00-00';
                }

            case 'files':
                // 最初のオリジナルファイル名を取得
                if (is_array($value) && ! empty($value)) {
                    $originalName = reset($value);

                    return $this->normalizeTextForSort($originalName);
                }

                return '';

            case 'chk':
                return $value ? '1' : '0';

            default:
                // text, textarea, select, phone, user_name 等
                return $this->normalizeTextForSort($value);
        }
    }

    /**
     * テキスト型の正規化
     */
    protected function normalizeTextForSort($value): string
    {
        $text = (string) $value;
        $text = strip_tags($text);
        // Markdown簡易除去（あくまでソート用なので厳密でなくて良い）
        // _ はファイル名等で一般的かつソートに有用なため除外対象から外す
        $text = preg_replace('/[#*`~\[\]]/', '', $text);
        // 改行、タブを空白置換
        $text = str_replace(["\r", "\n", "\t"], ' ', $text);
        // 連続空白を1つに
        $text = preg_replace('/\s+/', ' ', $text);

        return mb_substr(trim($text), 0, 50);
    }
}
