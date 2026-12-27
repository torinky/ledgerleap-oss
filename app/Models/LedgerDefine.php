<?php

namespace App\Models;

use App\Casts\AsColumnDefinesArrayJson;
use App\Models\ColumnTypes\DateType;
use App\Rules\RequiredCheckbox;
use App\Rules\UniqueAutoNumber;
use App\Rules\UniqueColumnValue;
use App\Services\ColumnNameSuggestionService;
use App\Services\LedgerDefine\ColumnChoices;
use App\Support\CheckboxValue;
use App\Traits\HasModelRoles;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Routing\Route;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\Rule;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * @property Collection<int, ColumnDefine> $column_define
 *
 * @method static find(Route|object|string|null $route)
 * @method maxColumnId()
 *
 * @property int $id
 * @property string|null $tenant_id
 * @property int $folder_id
 * @property string $title
 * @property string|null $confidentiality_level
 * @property array<array-key, mixed>|null $confidentiality_scopes
 * @property string|null $create_description
 * @property string|null $list_description
 * @property string|null $detail_description
 * @property int $version
 * @property bool $workflow_enabled
 * @property int|null $recommended_inspector_id
 * @property int|null $recommended_approver_id
 * @property int|null $recommended_inspector_role_id
 * @property int|null $recommended_approver_role_id
 * @property int $creator_id
 * @property int $modifier_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, CustomActivity> $activitiesAsSubject
 * @property-read int|null $activities_as_subject_count
 * @property-read User|null $creator
 * @property-read Folder|null $folder
 * @property-read int $max_column_id
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Ledger> $ledgers
 * @property-read int|null $ledgers_count
 * @property-read User|null $modifier
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Role> $parentRoles
 * @property-read int|null $parent_roles_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Permission> $permissions
 * @property-read int|null $permissions_count
 * @property-read User|null $recommendedApprover
 * @property-read Role|null $recommendedApproverRole
 * @property-read User|null $recommendedInspector
 * @property-read Role|null $recommendedInspectorRole
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Role> $roles
 * @property-read int|null $roles_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Tag> $tags
 * @property-read int|null $tags_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Permission> $teams
 * @property-read int|null $teams_count
 * @property-read Tenant|null $tenant
 *
 * @method static \Database\Factories\LedgerDefineFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static> withoutTenancy()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine onlyTrashed()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine permission($permissions, bool $without = false)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine role($roles, ?string $guard = null, bool $without = false)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine searchTags($keywords)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine team($teams, bool $without = false)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine whereColumnDefine($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine whereConfidentialityLevel($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine whereConfidentialityScopes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine whereCreateDescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine whereCreatorId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine whereDeletedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine whereDetailDescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine whereFolderId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine whereListDescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine whereModifierId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine whereRecommendedApproverId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine whereRecommendedApproverRoleId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine whereRecommendedInspectorId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine whereRecommendedInspectorRoleId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine whereTenantId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine whereTitle($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine whereVersion($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine whereWorkflowEnabled($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine withTrashed(bool $withTrashed = true)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine withoutPermission($permissions)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine withoutRole($roles, ?string $guard = null)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine withoutTeam($teams)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDefine withoutTrashed()
 *
 * @mixin \Eloquent
 */
class LedgerDefine extends Model
{
    use BelongsToTenant;
    use HasFactory;
    use HasModelRoles;
    use LogsActivity;
    use SoftDeletes;

    private ?int $cachedMaxColumnId = null;

    private ?Collection $cachedColumnDefineKeyById = null;

    protected $casts = [
        'column_define' => AsColumnDefinesArrayJson::class,
        'workflow_enabled' => 'boolean',
        'confidentiality_scopes' => 'array',
        // IMP-06c: NULL は親（定義ならフォルダ、フォルダなら祖先）に従う。fillable に入れず、
        // LedgerTransferSettingService だけが切り替えて活動記録に残す。
        'bi_transfer_enabled' => 'boolean',
    ];

    protected $fillable = [
        'title', 'column_define',
        'folder_id',
        'creator_id',
        'modifier_id',
        'create_description',
        'list_description',
        'detail_description',

        'version',
        'recommended_inspector_id',
        'recommended_approver_id',
        'recommended_inspector_role_id',
        'recommended_approver_role_id',
        'confidentiality_level',
        'confidentiality_scopes',
    ];

    protected static function booted(): void
    {
        static::saving(function (LedgerDefine $ledgerDefine) {
            if ($ledgerDefine->isDirty('column_define')) {
                $ledgerDefine->normalizeColumnSettings();
            }

            // 次に振る列 ID は減らさない。消した列の ID を再利用すると、記録に残る古い値が新しい列に現れる（#581）。
            // キャストを通さず raw で読む（hook 内でキャストの値を読むと保存の形が変わる）。
            $raw = json_decode((string) ($ledgerDefine->getAttributes()['column_define'] ?? ''), true);
            $maxId = collect(is_array($raw) ? $raw : [])->map(fn ($column) => (int) ($column['id'] ?? -1))->max() ?? -1;
            $nextColumnId = max((int) $ledgerDefine->next_column_id, $maxId + 1);
            if ($nextColumnId > 0 && $nextColumnId !== $ledgerDefine->next_column_id) {
                $ledgerDefine->next_column_id = $nextColumnId;
            }
        });

        static::updating(function (LedgerDefine $ledgerDefine) {
            if ($ledgerDefine->isDirty()) {
                $ledgerDefine->version += 1;
            }
        });

        // ADD-21: 列名候補（ColumnNameSuggestionService）の集計キャッシュは全テナント
        // 横断のため、列・秘密区分・置き場所（フォルダ）に関わる変更でだけ、バックグラウンド
        // ジョブでの作り直しをキューへ積む（stale-while-revalidate。ここでは消さない）。
        static::saved(function (LedgerDefine $ledgerDefine) {
            if ($ledgerDefine->wasRecentlyCreated
                || $ledgerDefine->wasChanged(['column_define', 'confidentiality_level', 'folder_id'])) {
                ColumnNameSuggestionService::queueCacheRefresh();
            }
        });

        static::deleted(function () {
            ColumnNameSuggestionService::queueCacheRefresh();
        });
    }

    /**
     * 列の設定のうち、今の定義の編集画面が知らない項目（#565）。
     * その画面は列の項目を名前で拾い直して保存する（`LedgerDefine\ModifyColumn::mount()`）ので、ここに挙げた項目は保存のたびに消える。
     */
    private const CARRIED_COLUMN_KEYS = ['placeholder', 'disclose_identity'];

    /**
     * 届いた列に項目そのものが無ければ、同じ ID の元の列から写す。
     * 空の値を送ってきたときは、消したいという意味なので写さない（項目の有無で分ける）。
     */
    private function normalizeColumnSettings(): void
    {
        $decode = static function (mixed $raw): array {
            $data = is_string($raw) ? json_decode($raw, true) : null;

            return is_array($data) ? $data : [];
        };

        $original = collect($decode($this->getRawOriginal('column_define')))
            ->filter(fn ($column) => is_array($column) && isset($column['id']))
            ->keyBy(fn (array $column) => (int) $column['id']);

        $columns = $decode($this->getAttributes()['column_define'] ?? null);
        foreach ($columns as $index => $column) {
            if (! is_array($column) || ! isset($column['id'])) {
                continue;
            }
            $before = $original->get((int) $column['id']);
            foreach (self::CARRIED_COLUMN_KEYS as $key) {
                if (! array_key_exists($key, $column) && is_array($before) && array_key_exists($key, $before)) {
                    $column[$key] = $before[$key];
                }
            }

            // 付けられない型の列に印を残さない（写された値も含め、保存の窓口で落とす）
            if (! empty($column['disclose_identity']) && ! ColumnDefine::canDiscloseType($column['type'] ?? null)) {
                $column['disclose_identity'] = false;
            }

            if (in_array($column['type'] ?? null, ['select', 'chk'], true)) {
                $column = $this->normalizeChoices($column, is_array($before) ? $before : []);
            }
            $columns[$index] = $column;
        }

        // 保存の前に生の配列へ戻す。列の形（配列）で書くので、キャストの読み取り形（Collection）は通さない
        $this->setAttribute('column_define', $columns);
    }

    /**
     * 選択とチェックボックスの列に、選択肢（`choices`）をそろえる（#566）。
     *
     * - `choices` が届いていれば、それを正とし、`options` を廃止していない表示名の並びに直す
     * - 無ければ今の定義の編集画面からの保存なので、`options`（表示名の並び）を元の `choices` に合わせて組み直す。
     *   同じ表示名は `id`、説明、廃止の別を引き継ぎ、画面に出ない廃止済みの選択肢は残す
     *
     * @param  array<string, mixed>  $column
     * @param  array<string, mixed>  $before  同じ ID の元の列。無ければ []
     * @return array<string, mixed>
     */
    private function normalizeChoices(array $column, array $before): array
    {
        $incoming = $column['choices'] ?? null;
        $choices = is_array($incoming) && $incoming !== []
            ? ColumnChoices::normalize($incoming)
            : ColumnChoices::fromLabels(array_values((array) ($column['options'] ?? [])), (array) ($before['choices'] ?? []));

        $column['choices'] = $choices;
        $column['options'] = ColumnChoices::activeLabels($choices);

        return $column;
    }

    public function ledgers()
    {
        return $this->hasMany(Ledger::class, 'ledger_define_id');
    }

    public function tags()
    {
        return $this->hasMany(Tag::class, 'ledger_define_id');
    }

    public function folder()
    {
        return $this->belongsTo(Folder::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    public function modifier()
    {
        return $this->belongsTo(User::class, 'modifier_id');
    }

    /**
     * バリデーションルールを取得します。
     */
    public function getValidationRules(?int $ledgerId = null): array
    {
        $validationRules = [];
        $currentContent = null;

        foreach ($this->column_define as $column) {
            $columnId = $column->id;
            $columnName = 'content.'.$columnId;
            $inputType = $column->getInputType();

            // 1. InputTypeから型固有のルールを取得
            $rules = $inputType->getValidationRules();

            // 選択の列は、記録が今持っている値なら、廃止した選択肢でも保てる（#566）。新しく選べるのは廃止していない選択肢だけ
            if ($column->type === 'select' && $ledgerId !== null) {
                $currentContent ??= (array) (Ledger::query()->whereKey($ledgerId)->value('content') ?? []);
                $kept = $currentContent[$columnId] ?? null;
                if (is_string($kept) && $kept !== '' && ! in_array($kept, $column->options, true)) {
                    $rules = ['string', Rule::in(array_merge($column->options, [$kept]))];
                }
            }

            // 2. 共通のルールをマージ
            if ($column->type === 'chk') {
                $rules[] = Rule::array();
                // 必須項目の場合、少なくとも1つ選択されていることを検証
                if ($column->required) {
                    $rules[] = new RequiredCheckbox;
                }
            } else {
                // その他の型
                if ($column->required) {
                    array_unshift($rules, 'required');
                }
            }

            if ($column->unique) {
                if ($column->type === 'auto_number') {
                    $rules[] = new UniqueAutoNumber($this->id, $column, $ledgerId);
                } else {
                    // UniqueColumnValue 側に処理を集約（カスタム + 標準 unique のペアを返す）
                    $customUnique = new UniqueColumnValue($this->id, $columnId, $ledgerId);
                    $rules = array_merge($rules, $customUnique->toRules());
                }
            }

            // カラムごとのバリデーションルールを配列に追加
            $validationRules[$columnName] = $rules;
        }

        return $validationRules;
    }

    /**
     * 記録の件数（ledgers_count）を付ける。withCount('ledgers') と同じ値で、台帳とテナントの索引を指名する（#516）。
     *
     * 指名しないと、台帳とテナントを条件にした部分問い合わせは、テナントの索引でテナントの全件をなめる
     * （記録 60 万件で 1 回 18 秒）。TenantScope の絞り込みは外さない。
     */
    public function scopeWithLedgersCount($query): void
    {
        $query->withCount(['ledgers' => fn ($ledgers) => $ledgers->fromIndex(Ledger::INDEX_DEFINE_STATUS)]);
    }

    /**
     * バリデーション属性名を取得します。
     */
    public function getValidationAttributes(): array
    {
        $attributes = [];

        foreach ($this->column_define as $column) {
            $attributes["content.{$column->id}"] = $column->name;
        }

        return $attributes;
    }

    public function scopeSearchTags($query, $keywords)
    {
        if (empty($keywords)) {
            return $query;
        }

        foreach ((array) $keywords as $keyword) {
            $keyword = trim((string) $keyword);

            if ($keyword === '') {
                continue;
            }

            $query->whereHas('tags', function ($query) use ($keyword) {
                $query->where('name', 'LIKE', '%'.$keyword.'%');
            });
        }

        return $query;
    }

    /**
     * @return int
     */
    public function getMaxColumnIdAttribute()
    {
        if ($this->cachedMaxColumnId !== null) {
            return $this->cachedMaxColumnId;
        }

        return $this->cachedMaxColumnId = collect($this->column_define)->pluck('id')->max();
    }

    /**
     * @return Collection
     */
    private function getColumnDefineKeyByIdAttribute()
    {
        if ($this->cachedColumnDefineKeyById !== null) {
            return $this->cachedColumnDefineKeyById;
        }

        return $this->cachedColumnDefineKeyById = collect($this->column_define)->keyBy('id')->sortKeys();
    }

    /**
     * 記録の値のうち、チェックボックスの列を、選んだ表示名の並びにそろえる（#564）。
     * 旧フォームや事前入力の対応表（{"a": true}）もここで直る。`content_attached` には使わない（そちらは列ごとの添付の入れ物）。
     */
    public function normalizeCheckboxValues(array $content): array
    {
        foreach ($this->getColumnDefineKeyByIdAttribute() as $columnId => $columnDefine) {
            if ($columnDefine->type === 'chk' && isset($content[$columnId]) && is_array($content[$columnId])) {
                $content[$columnId] = CheckboxValue::labels($content[$columnId]);
            }
        }

        return $content;
    }

    /**
     * 書き込みの入口が cast へ渡す前に、content を列 ID の位置に並べ、チェックボックスの値をそろえる。
     *
     * `AsColumnArrayJson::set` は代入のたびに `array_values` で添字を詰める。
     * `saving` イベントの正規化は代入のあとに走るので、列 ID が飛ぶ入力はそこでは間に合わない（#595）。
     * 空の `chk` と `files` の列は `[]` になる。
     *
     * @param  array<int|string, mixed>  $content
     * @return array<int|string, mixed>
     */
    public function densifyContent(array $content): array
    {
        return $this->normalizeCheckboxValues($this->normalizeByColumnDefine($content));
    }

    public function normalizeByColumnDefine($content)
    {
        $maxId = $this->getMaxColumnIdAttribute();
        $columnDefineKeyById = $this->getColumnDefineKeyByIdAttribute();

        $normalizedContent = is_array($content) ? $content : collect($content)->all();

        // 欠番を埋める
        for ($i = 0; $i <= $maxId; $i++) {
            if (! array_key_exists($i, $normalizedContent)) {
                if ($columnDefineKeyById->has($i)) {
                    $normalizedContent[$i] = in_array($columnDefineKeyById[$i]->type, ['chk', 'files'], true) ? [] : '';
                } else {
                    // 他の欠番（削除されたカラム等）も空文字で埋めてインデックスを維持する
                    $normalizedContent[$i] = '';
                }
            }
        }

        // キーで並び替え（ID順を維持）
        // values() は呼び出さず、連想配列（ID => Value）の状態を維持する。
        // これにより、後続の calculateAutoFillValues で ID ベースのアクセスが可能になる。
        // 最終的な添字配列化はモデルのキャスト(AsColumnArrayJson)に任せる。
        ksort($normalizedContent, SORT_NUMERIC);

        return $normalizedContent;
    }

    /**
     * 自動入力項目の値を計算する
     *
     * `applyAutoFill()`（1段目）と `normalizeValues()`（2段目）を順に呼ぶ。
     * 画面の保存（LedgerService、WorkflowService）はこのメソッドを呼び、振る舞いは変わらない。
     * CSV 取り込み（#498 §2.5）は `normalizeValues()` だけを呼び、自動入力は走らせない
     * （利用者判断、メモ §6.2）。
     *
     * @param  array  $currentContent  既存の内容
     * @param  bool  $isUpdating  更新かどうか(falseなら新規作成)
     * @return array 更新された内容
     */
    public function calculateAutoFillValues(array $currentContent, bool $isUpdating = false): array
    {
        $currentContent = $this->applyAutoFill($currentContent, $isUpdating);

        return $this->normalizeValues($currentContent);
    }

    /**
     * 1段目: 日付型の自動入力（default_offset と overwrite_existing）。
     *
     * CSV 取り込みでは呼ばない。自動入力の列が CSV で空でも値を作らないためである
     * （利用者判断、メモ §6.2、計画書 §2.5）。
     *
     * @param  array  $currentContent  既存の内容
     * @param  bool  $isUpdating  更新かどうか(falseなら新規作成)
     * @return array 更新された内容
     */
    public function applyAutoFill(array $currentContent, bool $isUpdating = false): array
    {
        foreach ($this->column_define as $column) {
            $columnId = $column->id;
            $inputType = $column->getInputType();

            if ($inputType instanceof DateType) {
                $offset = $inputType->default_offset;
                $overwrite = $inputType->overwrite_existing;

                if (! empty($offset)) {
                    // オフセットがある場合は自動入力対象
                    if ($overwrite) {
                        // 「既存値を上書き」が ON の場合は常にセット（更新時含む）
                        $currentContent[$columnId] = $inputType->getDefaultDate($currentContent[$columnId] ?? null);
                    } elseif (! $isUpdating && empty($currentContent[$columnId])) {
                        // 「既存値を上書き」が OFF の場合は新規作成時かつ未設定の場合のみセット
                        $currentContent[$columnId] = $inputType->getDefaultDate();
                    }
                }
            }
        }

        return $currentContent;
    }

    /**
     * 2段目: 型ごとの正規化・クレンジング（`convertColumnValue2Text()`）。
     *
     * phone の全角変換や、number の半角変換などを保存直前に実行する。
     * shouldConvertToJson が true の型（files, chk 等）は、キャスト側でシリアライズするため
     * ここでの convertColumnValue2Text（JSON文字列化）をスキップする。
     * また、インデックス不整合を防ぐため、$currentContent 内に該当 $columnId が存在するか、
     * または defaultValue が必要な場合のみ処理を行う。
     *
     * CSV 取り込みでもこのメソッドだけを呼ぶ（計画書 §2.5）。
     *
     * @param  array  $currentContent  既存の内容
     * @return array 更新された内容
     */
    public function normalizeValues(array $currentContent): array
    {
        foreach ($this->column_define as $column) {
            $columnId = $column->id;
            $inputType = $column->getInputType();

            if (array_key_exists($columnId, $currentContent) && ! $inputType->shouldConvertToJson()) {
                $currentContent[$columnId] = $column->convertColumnValue2Text($currentContent[$columnId]);
            }
        }

        return $currentContent;
    }

    /**
     * ログに記録する項目
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->useLogName('ledger_define')
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $eventName) => $this->getLogDescriptionForEvent($eventName));
    }

    /**
     * ログに記録する際のメッセージを取得
     */
    protected function getLogDescriptionForEvent(string $eventName): string
    {
        $key = "activitylog.default_message.ledger_define_{$eventName}";

        // 言語ファイルにキーがあれば、言語ファイルから取得。なければ、デフォルト値を返す
        return Lang::has($key) ? trans($key) : "台帳定義が{$eventName}されました";
    }

    public function recommendedInspector()
    {
        return $this->belongsTo(User::class, 'recommended_inspector_id');
    }

    public function recommendedApprover()
    {
        return $this->belongsTo(User::class, 'recommended_approver_id');
    }

    public function recommendedInspectorRole()
    {
        // Role モデルが Spatie\Permission\Models\Role の場合
        return $this->belongsTo(config('permission.models.role'), 'recommended_inspector_role_id');
        // 自作 Role モデルの場合は App\Models\Role::class を指定
        // return $this->belongsTo(Role::class, 'recommended_inspector_role_id');
    }

    public function recommendedApproverRole()
    {
        return $this->belongsTo(config('permission.models.role'), 'recommended_approver_role_id');
        // return $this->belongsTo(Role::class, 'recommended_approver_role_id');
    }
}
