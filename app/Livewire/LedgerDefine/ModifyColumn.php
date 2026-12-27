<?php

namespace App\Livewire\LedgerDefine;

use App\Enums\WorkflowStatus;
use App\Helpers\LedgerDefineBackgroundImageUrlHelper;
use App\Jobs\LedgerDefine\RenderReferencePdfPages;
use App\Livewire\BaseLivewireComponent;
use App\Livewire\Traits\InitializesTenantContext;
use App\Models\ColumnDefine;
use App\Models\ColumnTypes\AutoNumberType;
use App\Models\ColumnTypes\DateType;
use App\Models\ColumnTypes\InputTypeFactory;
use App\Models\ColumnTypes\NumberType;
use App\Models\ColumnTypes\PhoneNumberType;
use App\Models\ColumnTypes\UserNameType;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Services\ColumnNameSuggestionService;
use App\Services\LedgerDefine\ReferencePdfPages;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Image;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\WithFileUploads;
use Mary\Traits\Toast;

class ModifyColumn extends BaseLivewireComponent
{
    use InitializesTenantContext;
    use Toast;
    use WithFileUploads;

    #[Locked]
    public LedgerDefine $ledgerDefineRecord;

    /** この画面で次に振る列 ID。消した列の ID を、保存の前でも再利用しない（#581） */
    #[Locked]
    public int $nextColumnId = 0;

    /**
     * 編集中の列定義。キーは列ID（台帳レコードの content の添字と同じ番号）。
     *
     * 配列の位置を列の識別に使わない。入力欄は `columns.{列ID}.xxx` に結び付くため、
     * 並べ替えや削除で位置が変わっても、別の列の値を読み書きしない。
     * 表示順は各列の `order` だけで決め、配列の並びには意味を持たせない
     * （Livewire の往復で JSON オブジェクトになると、キーの並びは保たれない）。
     *
     * @var array<int, array<string, mixed>>
     */
    public array $columns = [];

    public $columnUploadedFile = [];

    /**
     * 差し替えで要らなくなった前のファイル。定義の保存が済んでから消す。
     *
     * @var array<int, array<string, mixed>>
     */
    protected array $replacedFiles = [];

    /**
     * 作り置きを待つ PDF（パスとページ数）。定義の保存が済んでから投入する。
     *
     * @var array<int, array{path: string, pages: int}>
     */
    protected array $pendingPageRenders = [];

    public bool $isDirty = false; // フォームが変更されたかどうかを追跡

    public array $groupNames = [];

    public ?int $ledgerDefineId = null;

    public function mount(Request $request): void
    {
        if ($request->isMethod('POST')) {
            return;
        }

        $ledgerDefineId = $this->ledgerDefineId ?? (int) $request->route('ledgerDefineId');
        $this->ledgerDefineId = $ledgerDefineId;
        /** @var LedgerDefine $ledgerDefine */
        $ledgerDefine = LedgerDefine::findOrNew($ledgerDefineId);
        $this->ledgerDefineRecord = $ledgerDefine;

        // Ensure $this->columns is initialized as an array of associative arrays.
        $this->columns = collect($this->ledgerDefineRecord->column_define)->map(fn ($columnDefineObject) => $this->columnFromDefine($columnDefineObject))->sortBy([['order', 'asc'], ['id', 'asc']])->keyBy('id')->all();

        $this->searchGroups();

        // サムネイル生成とアップロード済みファイル用の初期化
        foreach ($this->columns as $index => $column) {
            if (isset($column['file']['path'])) {
                $this->createThumbnail($column['file']['path']);
                $this->columns[$index]['file'] = array_merge(
                    $this->columns[$index]['file'],
                    $this->fileUrls($column['file']['path'], (int) $column['id'], (int) ($column['file']['pages'] ?? 0)),
                );
            }
            // アップロード用プロパティの初期化
            $this->columnUploadedFile[$column['id']] = null;
        }

        $this->isDirty = false; // 初期化時にダーティフラグをリセット
    }

    /**
     * 保存済みの列の定義 1 件から、画面の編集用の配列（列 1 件分）を作る。
     *
     * @return array<string, mixed>
     */
    protected function columnFromDefine(object $columnDefineObject): array
    {
        // ColumnDefineオブジェクトのプロパティを連想配列に変換
        $column = [
            'id' => $columnDefineObject->id,
            'name' => $columnDefineObject->name,
            'type' => $columnDefineObject->type,
            'order' => $columnDefineObject->order,
            'useOptions' => $columnDefineObject->useOptions,
            //                'options' => (array)$columnDefineObject->options,
            'required' => (bool) $columnDefineObject->required,
            'unique' => (bool) $columnDefineObject->unique,
            'disclose_identity' => (bool) $columnDefineObject->disclose_identity,
            'sort_index' => $columnDefineObject->sort_index, // sortBy を sort_index に変更
            'hint' => (string) $columnDefineObject->hint,
            'file' => (array) $columnDefineObject->file,
            'display_level' => $columnDefineObject->display_level,
            'group' => $columnDefineObject->group,
            'is_collapsed' => true, // デフォルトで折りたたむ
            'options' => array_merge(
                (array) $columnDefineObject->options,
                $columnDefineObject->getInputType() instanceof NumberType ? [
                    'min' => $columnDefineObject->getInputType()->min,
                    'max' => $columnDefineObject->getInputType()->max,
                    'step' => $columnDefineObject->getInputType()->step,
                    'unit' => $columnDefineObject->getInputType()->unit,
                ] : [],
                $columnDefineObject->getInputType() instanceof AutoNumberType ? [
                    'prefix' => $columnDefineObject->getInputType()->prefix,
                    'digits' => $columnDefineObject->getInputType()->digits,
                    'revision' => $columnDefineObject->getInputType()->revision,
                ] : [],
                $columnDefineObject->getInputType() instanceof DateType ? [
                    'default_offset' => $columnDefineObject->getInputType()->default_offset ?? '0d',
                    'overwrite_existing' => (bool) $columnDefineObject->getInputType()->overwrite_existing,
                ] : [],
                $columnDefineObject->getInputType() instanceof UserNameType ? [
                    'format' => $columnDefineObject->getInputType()->options['format'],
                    'organization_prefix' => $columnDefineObject->getInputType()->options['organization_prefix'],
                    'edit_mode' => $columnDefineObject->getInputType()->options['edit_mode'],
                ] : [],
                $columnDefineObject->getInputType() instanceof PhoneNumberType ? [
                    'normalize' => (bool) $columnDefineObject->getInputType()->normalize,
                    'allow_extension' => (bool) $columnDefineObject->getInputType()->allow_extension,
                ] : []
            ),
        ];

        return $column;
    }

    /** 保存済みの参考画像があれば、サムネイルと表示用の URL を列に載せる。 */
    protected function hydrateColumnFile(int $columnId): void
    {
        $column = $this->columns[$columnId];
        if (isset($column['file']['path'])) {
            $this->createThumbnail($column['file']['path']);
            $this->columns[$columnId]['file'] = array_merge(
                $this->columns[$columnId]['file'],
                $this->fileUrls($column['file']['path'], (int) $column['id'], (int) ($column['file']['pages'] ?? 0)),
            );
        }
    }

    public function render()
    {
        return view('livewire.ledger-define.modify-column', [
            'columnInputTypes' => ColumnDefine::typeLabels(),
            'orderedColumns' => $this->orderedColumns(),
        ]);
    }

    /**
     * 列を表示順（order、同順は列ID）に並べて返す。キーは列IDのまま保つ。
     *
     * @return array<int, array<string, mixed>>
     */
    private function orderedColumns(): array
    {
        return collect($this->columns)
            ->sortBy([['order', 'asc'], ['id', 'asc']])
            ->all();
    }

    /**
     * 列の order を表示順どおり 1 から振り直す。
     */
    private function renumberOrder(): void
    {
        $order = 1;
        foreach (array_keys($this->orderedColumns()) as $columnId) {
            $this->columns[$columnId]['order'] = $order++;
        }
    }

    /**
     * ADD-21: 入力形式が一致し、現在の入力文字列に部分一致する列名候補を返す。
     * 候補には列名、形式、使用数のみを含み、テナント、定義、フォルダの情報は含めない
     * （ColumnNameSuggestionService の PHPDoc、ADR
     * 内部の設計メモ）。
     *
     * $query は列名欄の表示値を Alpine（localName）側で持ち、Livewire へは blur 時にしか
     * コミットしないため（候補クリックが mousedown で確定する都合上、それより前に
     * wire:model のコミットで DOM が morph されると選択直後の表示が上書きされる）、
     * 呼び出し元から都度渡す。省略時は最後にコミットされたサーバー側の値にフォールバックする。
     *
     * @return array<int, array{name: string, type: string, count: int}>
     */
    public function suggestColumnNames(int $columnId, ?string $query = null): array
    {
        if (! isset($this->columns[$columnId])) {
            return [];
        }

        $type = (string) ($this->columns[$columnId]['type'] ?? '');
        $name = $query ?? (string) ($this->columns[$columnId]['name'] ?? '');

        if ($type === '') {
            return [];
        }

        return (new ColumnNameSuggestionService)->suggest($type, $name);
    }

    /**
     * ADD-21: 手入力の列名が、今の入力形式以外の形式で既に使われていれば、その形式のラベル一覧を返す。
     * 同名異型の警告表示用であり、保存を止める判定には使わない。
     * $name の扱いは {@see self::suggestColumnNames()} と同じ。
     *
     * @return array<int, string>
     */
    public function checkColumnNameTypeCollision(int $columnId, ?string $name = null): array
    {
        if (! isset($this->columns[$columnId])) {
            return [];
        }

        $name = trim($name ?? (string) ($this->columns[$columnId]['name'] ?? ''));
        $type = (string) ($this->columns[$columnId]['type'] ?? '');

        if ($name === '') {
            return [];
        }

        $typeLabels = ColumnDefine::typeLabels();

        return collect((new ColumnNameSuggestionService)->typesUsedFor($name, $type))
            ->map(fn (string $usedType) => $typeLabels[$usedType] ?? $usedType)
            ->values()
            ->all();
    }

    public function searchGroups(string $value = ''): void
    {
        //        Log::info('search method called', ['value' => $value]);

        $allGroups = LedgerDefine::all()
            ->flatMap(fn ($ledgerDefine) => collect($ledgerDefine->column_define)->pluck('group'))
            ->filter() // null や空文字列を除外
            ->unique() // 重複を除外
            ->values() // キーをリセット
            ->map(fn ($group) => ['id' => $group, 'name' => $group]) // MaryUI choices の形式に変換
            ->toArray();

        //        Log::info('search: allGroups', ['allGroups' => $allGroups]);

        if (empty($value)) {
            //            Log::info('search: returning allGroups (empty value)');
            $this->groupNames = $allGroups; // 検索クエリがない場合は全グループを返す

            return;
        }

        //        Log::info('search: filteredGroups', ['filteredGroups' => $filteredGroups]);

        // ユーザーが入力した値が既存のグループにない場合、それを新しい選択肢として追加
        if (! collect($this->groupNames)->contains('name', $value)) {
            array_unshift($this->groupNames, ['id' => $value, 'name' => $value]); // 先頭に追加
            //            Log::info('search: added new value', ['newValue' => $value]);
        }

        //        Log::info('search: final return', ['finalGroups' => $filteredGroups]);
    }

    /**
     * wire:sortable から届いた並びを、各列の order に反映する。
     *
     * 配列は列IDキーのまま並べ替えない。表示順は order だけで決まる。
     *
     * @param  array<int, array{value: int|string, order: int|string}>  $orderedItems  value は列ID、order は 1 始まりの表示位置（@wotz/livewire-sortablejs が index + 1 で送る）
     */
    public function updateColumnOrder($orderedItems)
    {
        foreach ($orderedItems as $item) {
            $columnId = (int) $item['value'];

            if (isset($this->columns[$columnId])) {
                $this->columns[$columnId]['order'] = (int) $item['order'];
            }
        }

        $this->renumberOrder();
        $this->isDirty = true;
    }

    /**
     * 列を削除する。列IDは振り直さない（欠番になる）。残りの列の order だけ詰める。
     *
     * @param  int  $columnId
     */
    public function removeColumn($columnId)
    {
        if (! $this->canModifyColumns()) {
            return;
        }

        unset($this->columns[(int) $columnId]);
        $this->renumberOrder();
        $this->isDirty = true;
    }

    public function updatedColumnUploadedFile($value, $key)
    {
        $this->isDirty = true;
    }

    public function updatedColumns($value, $key)
    {
        // $key は "{列ID}.type" の形で届く
        $parts = explode('.', $key);
        $columnId = (int) $parts[0];
        $propertyName = $parts[1] ?? null;

        if (isset($this->columns[$columnId]) && $propertyName === 'type') {
            // Determine if the new type has options
            $inputType = InputTypeFactory::make(['type' => $value]);
            $hasOptions = $inputType->hasOptions();

            // Update the useOptions property for the specific column
            $this->columns[$columnId]['useOptions'] = $hasOptions;

            // Initialize default options for the new type if it has options
            if ($hasOptions) {
                if ($value === 'YMD' || $value === 'YMDHM') {
                    $this->columns[$columnId]['options'] = [
                        'default_offset' => '0d',
                        'overwrite_existing' => false,
                    ];
                } elseif ($value === 'phone') {
                    $this->columns[$columnId]['options'] = [
                        'normalize' => false,
                        'allow_extension' => true,
                    ];
                } elseif ($value === 'number') {
                    $this->columns[$columnId]['options'] = [
                        'min' => 0,
                        'max' => 100,
                        'step' => 1,
                        'unit' => '',
                    ];
                } elseif ($value === 'auto_number') {
                    $this->columns[$columnId]['options'] = [
                        'prefix' => '',
                        'digits' => 3,
                        'revision' => '',
                    ];
                } elseif ($value === 'user_name') {
                    $this->columns[$columnId]['options'] = [
                        'format' => 'full_name',
                        'organization_prefix' => 'none',
                        'edit_mode' => 'overwrite',
                    ];
                } else {
                    $this->columns[$columnId]['options'] = [];
                }
            } else {
                $this->columns[$columnId]['options'] = [];
            }
            $this->isDirty = true; // フォームが変更された

            // ADD-21: 入力形式を変えたら、同名異型の警告と候補メニューをその形式で更新する。
            // Alpine 側は列名欄の x-data（type セレクトの外）に閉じているため、
            // window イベントで通知する（blade-alpine ルール: Alpine スコープをまたぐ通知）。
            $this->dispatch('column-type-changed', columnId: $columnId);
        } elseif (isset($this->columns[$columnId]) && $propertyName === 'is_collapsed') {
            // is_collapsed の変更をAlpine.jsに通知
            $this->dispatch('toggle-collapse', ['is_collapsed' => $value])->self();
        } else {
            // その他のカラムプロパティが変更された
            $this->isDirty = true;
        }
    }

    public function saveColumn($columnId)
    {
        if (! $this->canModifyColumns()) {
            return;
        }

        if (! isset($this->columns[$columnId])) {
            return;
        }

        $column = $this->columns[$columnId];
        $rules = [
            "columns.{$columnId}.name" => 'required|string|max:255',
            "columns.{$columnId}.type" => 'required|string',
            "columns.{$columnId}.options" => 'array',
            "columns.{$columnId}.required" => 'boolean',
            "columns.{$columnId}.unique" => 'boolean',
            "columns.{$columnId}.sort_index" => 'nullable|integer|min:1', // sort_index に変更
            "columns.{$columnId}.hint" => 'nullable|string|max:255',
            "columns.{$columnId}.file.title" => 'nullable|string|max:100',
            "columns.{$columnId}.file.note" => 'nullable|string|max:1000',
        ];

        if ($column['type'] === 'number') {
            $rules["columns.{$columnId}.options.min"] = 'required|numeric';
            $rules["columns.{$columnId}.options.max"] = ['required', 'numeric', 'gt:columns.'.$columnId.'.options.min'];
            $rules["columns.{$columnId}.options.step"] = ['required', 'numeric', 'min:0.000001', function ($attribute, $value, $fail) use ($column) {
                $min = $column['options']['min'] ?? null;
                $max = $column['options']['max'] ?? null;
                if (is_numeric($min) && is_numeric($max) && is_numeric($value)) {
                    if (($max - $min) < $value) {
                        $fail(__('validation.custom.step_too_large'));
                    }
                }
            }];
            $rules["columns.{$columnId}.options.unit"] = 'nullable|string|max:255';
        } elseif ($column['type'] === 'auto_number') {
            $rules["columns.{$columnId}.options.prefix"] = 'nullable|string|max:255';
            $rules["columns.{$columnId}.options.digits"] = 'required|integer|min:1';
            $rules["columns.{$columnId}.options.revision"] = 'nullable|string|max:255';
        } elseif ($column['type'] === 'phone') {
            $rules["columns.{$columnId}.options.normalize"] = 'boolean';
            $rules["columns.{$columnId}.options.allow_extension"] = 'boolean';
        } elseif ($column['type'] === 'YMD' || $column['type'] === 'YMDHM') {
            $rules["columns.{$columnId}.options.default_offset"] = ['nullable', 'string', 'regex:/^-?\d+[dwMyhm]$/'];
            $rules["columns.{$columnId}.options.overwrite_existing"] = 'boolean';
        }

        $this->validate($rules);

        // ファイルがアップロードされている場合、storeFileを呼び出す
        if (isset($this->columnUploadedFile[$columnId])) {
            $this->storeFile($columnId);
        }

        $this->ledgerDefineRecord->column_define = $this->columnsForStorage();

        $this->ledgerDefineRecord->modifier_id = auth()->id();
        $this->ledgerDefineRecord->save();

        $this->finalizeFileChanges();

        $this->isDirty = false; // 保存後にダーティフラグをリセット
        $this->success(__('ledger.column.saved'));
        $this->dispatch('ledgerDefineRecordStored');
    }

    public function addColumn()
    {
        if (! $this->canModifyColumns()) {
            return;
        }

        // 列IDは削除で欠番になっても再利用しない。台帳レコードの content が列IDに紐づくため
        $maxId = collect($this->columns)->max('id') ?? -1;
        // 末尾の列を消したあとも、振った ID は戻さない。保存の前後どちらでも再利用しない（#581）
        $nextId = max($maxId + 1, (int) $this->ledgerDefineRecord->next_column_id, $this->nextColumnId);
        $this->nextColumnId = $nextId + 1;
        $maxOrder = collect($this->columns)->max('order') ?? 0;

        $newColumn = [
            'id' => $nextId,
            'name' => 'no name',
            'type' => 'text',
            'order' => $maxOrder + 1,
            'useOptions' => false,
            'options' => [],
            'required' => false,
            'unique' => false,
            'disclose_identity' => false,
            'sort_index' => null,
            'hint' => '',
            'file' => [],
            'display_level' => 3,
            'group' => null,
            'is_collapsed' => false, // ユーザー要望により基本は畳むが、追加直後は編集のため展開する
        ];

        $this->columns[$newColumn['id']] = $newColumn;
        $this->isDirty = true;
    }

    public function save()
    {
        if (! $this->canModifyColumns()) {
            return;
        }

        $this->validate([
            'columns.*.file.title' => 'nullable|string|max:100',
            'columns.*.file.note' => 'nullable|string|max:1000',
        ]);

        // 全てのアップロードされた参考画像をストレージに保存する
        foreach ($this->columns as $column) {
            if (isset($this->columnUploadedFile[$column['id']])) {
                $this->storeFile($column['id']);
            }
        }

        $this->ledgerDefineRecord->column_define = $this->columnsForStorage();

        $this->ledgerDefineRecord->modifier_id = auth()->id();
        $this->ledgerDefineRecord->save();

        $this->finalizeFileChanges();

        $this->isDirty = false; // 保存後にダーティフラグをリセット
        $this->success(__('ledger.define.saved'));
        $this->dispatch('ledgerDefineRecordStored');
    }

    /**
     * 保存する列定義を表示順（order）の配列で返す。
     *
     * 読み手は order で並べ、列は列IDで引くため、保存の並びに意味は無い。
     * それでも表示順で保存しておくと、DB を直接見たときに画面と同じ順に読める。
     *
     * @return array<int, array<string, mixed>>
     */
    private function columnsForStorage(): array
    {
        $savedMarks = collect($this->ledgerDefineRecord->column_define)
            ->mapWithKeys(fn ($c) => [(int) $c->id => (bool) $c->disclose_identity])
            ->all();

        return collect($this->orderedColumns())
            ->map(function (array $column) use ($savedMarks) {
                $column['disclose_identity'] = $this->discloseIdentityToStore($column, $savedMarks);

                // group は maryUI の choices から配列で届くことがあるため文字列へ戻す
                if (is_array($column['group'])) {
                    $column['group'] = $column['group']['name'] ?? null;
                }

                return $column;
            })
            ->values()
            ->all();
    }

    protected function rules(): array
    {
        $rules = [
            'columns.*.name' => 'required|string|max:255',
            'columns.*.type' => 'required|string',
            'columns.*.options' => 'array',
            'columns.*.required' => 'boolean',
            'columns.*.unique' => 'boolean',
            'columns.*.sort_index' => 'nullable|integer|min:1', // sort_index に変更
            'columns.*.hint' => 'nullable|string|max:255',
            'columns.*.file.title' => 'nullable|string|max:100',
            'columns.*.file.note' => 'nullable|string|max:1000',
            'columnUploadedFile.*' => 'nullable|file|mimes:png,jpg,pdf|max:10240',
            'columns.*.display_level' => ['required', 'integer', 'min:1', 'max:3'],
            'columns.*.group' => ['nullable', 'string', 'max:255'],
        ];

        foreach ($this->columns as $columnId => $column) {
            if ($column['type'] === 'number') {
                $rules["columns.{$columnId}.options.min"] = 'required|numeric';
                $rules["columns.{$columnId}.options.max"] = ['required', 'numeric', 'gt:columns.'.$columnId.'.options.min'];
                $rules["columns.{$columnId}.options.step"] = ['required', 'numeric', 'min:0.000001', function ($attribute, $value, $fail) use ($column) {
                    $min = $column['options']['min'] ?? null;
                    $max = $column['options']['max'] ?? null;
                    if (is_numeric($min) && is_numeric($max) && is_numeric($value)) {
                        if (($max - $min) < $value) {
                            $fail(__('validation.custom.step_too_large'));
                        }
                    }
                }];
                $rules["columns.{$columnId}.options.unit"] = 'nullable|string|max:255';
            } elseif ($column['type'] === 'auto_number') {
                $rules["columns.{$columnId}.options.prefix"] = 'nullable|string|max:255';
                $rules["columns.{$columnId}.options.digits"] = 'required|integer|min:1';
                $rules["columns.{$columnId}.options.revision"] = 'nullable|string|max:255';
            } elseif ($column['type'] === 'phone') {
                $rules["columns.{$columnId}.options.normalize"] = 'boolean';
                $rules["columns.{$columnId}.options.allow_extension"] = 'boolean';
            } elseif ($column['type'] === 'YMD' || $column['type'] === 'YMDHM') {
                $rules["columns.{$columnId}.options.default_offset"] = ['nullable', 'string', 'regex:/^-?\d+[dwMyhm]$/'];
                $rules["columns.{$columnId}.options.overwrite_existing"] = 'boolean';
            }
        }

        return $rules;
    }

    public function storeFile($columnId)
    {
        if (! $this->canModifyColumns()) {
            return;
        }

        // columnUploadedFile は Livewire の一時ファイル
        if (isset($this->columnUploadedFile[$columnId])) {
            $file = $this->columnUploadedFile[$columnId];
            $originalFileName = $file->getClientOriginalName();
            // アップロードごとに別のパスにする。差し替えても、保存前の定義が指す前のファイルと、
            // 前のジョブが作るページ画像に触れない
            $fileName = "ledger_{$this->ledgerDefineRecord->id}_column_{$columnId}_".Str::random(8)."_{$originalFileName}";
            $previous = $this->columns[$columnId]['file'] ?? [];

            $filePath = $file->storeAs('column_files', $fileName, 'public');
            if (! empty($previous['path'])) {
                $this->replacedFiles[] = $previous;
            }

            // サムネイル作成 (PDF は 1 ページ目)
            $this->createThumbnail($filePath);

            $pages = 0;
            if (ReferencePdfPages::isPdf($filePath)) {
                $pages = app(ReferencePdfPages::class)->pageCount(Storage::disk('public')->path($filePath));
                if ($pages > 0) {
                    $this->pendingPageRenders[] = ['path' => $filePath, 'pages' => $pages];
                }
            }

            // $this->columns 配列内の該当カラムの 'file' プロパティを更新（タイトルとヒントは引き継ぐ）
            if (isset($this->columns[$columnId])) {
                $this->columns[$columnId]['file'] = [
                    'name' => $originalFileName,
                    'path' => $filePath,
                    'title' => $previous['title'] ?? '',
                    'note' => $previous['note'] ?? '',
                ] + $this->fileUrls($filePath, (int) $columnId, $pages);
            }

            // 次の保存で同じファイルを保存し直さない
            $this->columnUploadedFile[$columnId] = null;

            // isDirty フラグを立てる
            $this->isDirty = true;

            // ファイルアップロード後の保存は saveColumn または save メソッドで行う
        }
    }

    public function deleteFile($columnId)
    {
        if (! $this->canModifyColumns()) {
            return;
        }

        $columnKey = (int) $columnId;
        if (! isset($this->columns[$columnKey])) {
            return; // カラムが見つからない場合は何もしない
        }

        $this->removeDerivedFiles($this->columns[$columnKey]['file'] ?? []);

        // 元のファイルを削除
        $filePath = $this->columns[$columnKey]['file']['path'] ?? null;
        if ($filePath && Storage::disk('public')->exists($filePath)) {
            Storage::disk('public')->delete($filePath);
        }

        // $this->columns 配列内の該当カラムの 'file' プロパティをクリア
        $this->columns[$columnKey]['file'] = [];

        // isDirty フラグを立てる
        $this->isDirty = true;

        // ファイル削除後の保存は saveColumn または save メソッドで行う
        $this->save();
    }

    /**
     * 台帳定義の列構成を変更可能かチェックする
     *
     * @return bool true: 変更可能, false: 変更不可
     */
    /** 点検待ちのロックを外して書く保存か（ワークフローを切る保存。継承先が上書きする）。 */
    /**
     * 保存する「権限が無くても見せる」印。旧の編集画面は付け外しの確認と記録を持たないので、保存済みの値に戻す
     * （画面の columns は公開プロパティで、届いた値は信用しない。新しい列は偽）。v2 の編集画面が上書きする。
     *
     * @param  array<string, mixed>  $column
     * @param  array<int, bool>  $savedMarks  列 ID => 保存済みの印
     */
    protected function discloseIdentityToStore(array $column, array $savedMarks): bool
    {
        return $savedMarks[(int) ($column['id'] ?? -1)] ?? false;
    }

    protected function pendingLockReleased(): bool
    {
        return false;
    }

    protected function canModifyColumns(): bool // メソッド名変更
    {
        // 画面を開いたあとの往復は UpdateController の認可を通らないので、書き込みの操作ごとに判定し直す（#561）
        if (Gate::denies('update', $this->ledgerDefineRecord)) {
            abort(403, __('messages.error.unauthorized'));
        }

        if ($this->pendingLockReleased()) {
            return true;
        }

        $pendingCount = Ledger::where('ledger_define_id', $this->ledgerDefineRecord->id)
            ->whereIn('status', [
                WorkflowStatus::PENDING_INSPECTION,
                WorkflowStatus::PENDING_APPROVAL,
            ])->count();

        if ($pendingCount > 0) {
            $this->error(__('ledger.define.cannot_modify_while_workflow'));

            return false;
        }

        return true;
    }

    public function createThumbnail($path): void
    {
        $thumbnailRelativePath = 'thumbnails/'.$path;

        if (Storage::disk('public')->exists($thumbnailRelativePath) || ! Storage::disk('public')->exists($path)) {
            return;
        }

        if (ReferencePdfPages::isPdf($path)) {
            // PDF は 1 ページ目をサムネイルにする。作れないときは作らず、画面が PDF のアイコンで代える
            try {
                Storage::disk('public')->put(
                    $thumbnailRelativePath,
                    app(ReferencePdfPages::class)->renderPage(
                        Storage::disk('public')->path($path),
                        0,
                        ReferencePdfPages::THUMBNAIL_WIDTH,
                    ),
                );
            } catch (\Throwable $e) {
                Log::warning("[ModifyColumn] PDF thumbnail failed for {$path}: {$e->getMessage()}");
            }

            return;
        }

        $sourceContent = Storage::disk('public')->get($path);

        Image::fromBytes($sourceContent)
            ->scale(width: 200)
            ->storeAs('thumbnails/'.dirname($path), basename($path), 'public');
    }

    /**
     * 参考資料の配信 URL を組む。
     *
     * PDF のサムネイルは作れないことがあるため、実在するときだけ thumbnail_url に入れる。
     * 画像はこれまでどおり常に入れる。
     *
     * @return array<string, mixed>
     */
    private function fileUrls(string $path, int $columnId, int $pages): array
    {
        $isPdf = ReferencePdfPages::isPdf($path);
        $urls = [
            'url' => LedgerDefineBackgroundImageUrlHelper::downloadUrl($this->ledgerDefineRecord->id, $columnId, $this->tenantId),
            'thumbnail_url' => ! $isPdf || Storage::disk('public')->exists('thumbnails/'.$path)
                ? LedgerDefineBackgroundImageUrlHelper::thumbnailUrl($this->ledgerDefineRecord->id, $columnId, $this->tenantId)
                : null,
        ];

        if ($isPdf) {
            $urls['pages'] = $pages;
            $urls['page_urls'] = LedgerDefineBackgroundImageUrlHelper::pageUrls($this->ledgerDefineRecord->id, $columnId, $pages, $this->tenantId);
        }

        return $urls;
    }

    /**
     * 定義の保存が済んだあとに、差し替え前のファイルを消し、PDF のページ画像の作り置きを始める。
     */
    private function finalizeFileChanges(): void
    {
        foreach ($this->replacedFiles as $file) {
            $this->removeDerivedFiles($file);
            if (! empty($file['path'])) {
                Storage::disk('public')->delete($file['path']);
            }
        }

        foreach ($this->pendingPageRenders as $render) {
            RenderReferencePdfPages::dispatch((string) $this->tenantId, $render['path'], $render['pages']);
        }

        $this->replacedFiles = [];
        $this->pendingPageRenders = [];
    }

    /**
     * 参考資料から作った派生物（サムネイル、PDF のページ画像）を消す。元のファイルは消さない。
     *
     * @param  array<string, mixed>  $file
     */
    private function removeDerivedFiles(array $file): void
    {
        $path = $file['path'] ?? null;
        if (! $path) {
            return;
        }

        Storage::disk('public')->delete('thumbnails/'.$path);

        if (ReferencePdfPages::isPdf($path)) {
            Storage::disk('public')->deleteDirectory(ReferencePdfPages::directory($path));
        }
    }
}
