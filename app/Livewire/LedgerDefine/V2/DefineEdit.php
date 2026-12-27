<?php

namespace App\Livewire\LedgerDefine\V2;

use App\Enums\WorkflowStatus;
use App\Livewire\LedgerDefine\ModifyColumn;
use App\Livewire\Traits\AddsConfidentialityScopeText;
use App\Livewire\Traits\ConfirmsConfidentialityLowering;
use App\Livewire\Traits\HasFolderTree;
use App\Models\ColumnDefine;
use App\Models\ColumnTypes\FilesType;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Services\ColumnDisclosureMarkService;
use App\Services\ConfidentialityLevelService;
use App\Services\ConfidentialityLoweringService;
use App\Services\Ledger\FormAttachmentPresenter;
use App\Services\Ledger\LedgerListPreferences;
use App\Services\LedgerDefine\ColumnChoices;
use App\Services\LedgerDefine\LedgerDefineDeleter;
use App\Services\UserService;
use App\Support\LedgerListUrl;
use Fruitcake\LaravelDebugbar\Facades\Debugbar;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;

/**
 * 台帳定義の編集 v2（#542 X4）。左に区切りと列の構造、右に選んだ 1 列の中身、保存は 1 つ。
 *
 * 保存と検証は継承元（ModifyColumn）をそのまま通す。旧の画面と同じ column_define と活動履歴を作る（同値テスト）。
 * URL は旧と同じ ledgerDefine.edit で、フラグ ledger_v2 の ON のときに UpdateController が出す。
 * 上部バーと表示の設定（data-density、data-text）は部品の外（ledgerDefine.v2.edit）が持つ。
 * 継承元には触れない。構造（区切り、並び）は画面（Alpine）が $wire.columns を直接書き換え、保存の往復に載せる。
 */
class DefineEdit extends ModifyColumn
{
    use AddsConfidentialityScopeText;
    use ConfirmsConfidentialityLowering;
    use HasFolderTree;

    /** 列の選択の型。client は全列の中身を最初から描いて切り替え、server は選んだ 1 列だけをサーバが描く。 */
    #[Url(as: 'select')]
    public string $selectMode = 'client';

    /**
     * 保存で検証に落ちた誤りの一覧（画面の上の帯、欄の下の文、保存バーの「エラー N」が読む）。
     * 列の誤りは id と field（例 name、options.max）を持ち、台帳の設定の誤りは tab が settings。利用者が直したら、その項目だけ外す（updated）。
     *
     * @var array<int, array{tab: string, id: int|null, field: string, message: string}>
     */
    #[Locked]
    public array $errorItems = [];

    /** 識別子。継承元は公開のままなので、この画面では書き換えを拒む（権限の判定は ledgerDefineRecord を見る）。 */
    #[Locked]
    public ?int $ledgerDefineId = null;

    public int $selectedId = 0;

    /** 点検待ちと承認待ちの記録の数（DF-A09）。0 より大きいあいだ、並べ替えと追加と削除を止める。表示用で、止める本体は保存（canModifyColumns）。 */
    #[Locked]
    public int $pendingInspection = 0;

    #[Locked]
    public int $pendingApproval = 0;

    /** ワークフローの入り切り（設定のタブ）。切る保存は点検待ちと承認待ちを「なし」に戻す（DF-C06）。 */
    public bool $workflowEnabled = false;

    // 台帳の設定のタブ（X7、#571）。旧の Edit と同じ名前で、保存は save() の 1 本に載せる。
    public string $title = '';

    public ?int $parentFolderId = null;

    /** 空はフォルダーから継承する（#562）。 */
    public string $confidentialityLevel = '';

    public array $confidentialityScopes = [];

    public ?string $createDescription = null;

    public ?string $listDescription = null;

    public ?string $detailDescription = null;

    /** 画面を開いたときのワークフローの値。切替を実際に変えたときだけ書くために持つ（古い画面の保存が、触れていない切替を書き戻さない）。 */
    #[Locked]
    public bool $workflowEnabledAtOpen = false;

    /** 開いた時点の定義の版の印（version と updated_at）。別の人が先に保存していたら、上書きせずに知らせる。 */
    #[Locked]
    public string $openedStamp = '';

    /** 開いた時点の列の状態の印。点検待ちがあるとき、列を触っていない保存だけを通すために使う。 */
    #[Locked]
    public string $columnsHash = '';

    /** 開いた時点の、列ごとの種類ごとの設定の印（列 ID => 印）。保存前の確認が「変えた列」を数えるために使う（X9）。 */
    #[Locked]
    public array $settingsStamps = [];

    /** 木の幅（px）。null は表示の設定の既定（--ll-tree-w）。利用者ごと（LedgerListPreferences）。 */
    #[Locked]
    public ?int $treeWidth = null;

    /** プレビューの入力欄の受け皿（isDemo の部品が wire:model で結ぶ）。 */
    public array $content = [];

    public function mount(Request $request): void
    {
        $id = $this->ledgerDefineId ?? (int) $request->route('ledgerDefineId');
        $define = LedgerDefine::query()->whereKey($id)->firstOrFail();
        // 画面を開く判定。保存の判定（canModifyColumns）は継承元が書き込みのたびに持つ（#561）。
        abort_if(auth()->user()?->cannot('update', $define), 403);

        // Debugbar が下端の保存バーを覆うため切る（台帳フォーム v2 と同じ。#510）。
        if (class_exists(Debugbar::class)) {
            Debugbar::disable();
        }

        parent::mount($request);
        $this->refreshLock();
        $this->workflowEnabled = (bool) $this->ledgerDefineRecord->workflow_enabled;
        $this->workflowEnabledAtOpen = $this->workflowEnabled;
        $this->openedStamp = $this->stamp();
        $this->fillSettings();
        $this->loadColumnSettings();
        $this->columnsHash = $this->hashColumns();
        $this->settingsStamps = $this->currentSettingsStamps();
        $this->treeWidth = app(LedgerListPreferences::class)->forUser(auth()->user())['define_tree_width'];

        $this->selectMode = in_array($this->selectMode, ['client', 'server'], true) ? $this->selectMode : 'client';
        $this->selectedId = (int) (array_key_first($this->orderedForView()) ?? 0);
        // 列を名指した道（マイポータルの、印を付けた列）から来たら、その列を選んだ状態で開く（#662）。
        $requested = $request->query('column');
        if (is_numeric($requested) && isset($this->columns[(int) $requested])) {
            $this->selectedId = (int) $requested;
        }
    }

    /** 台帳の設定を保存済みの値で埋める。空の区分は空のまま出す（全体開示に置き換えると、触れずに保存しただけで下がる。#562）。 */
    private function fillSettings(): void
    {
        $r = $this->ledgerDefineRecord;
        $this->title = (string) $r->title;
        $this->parentFolderId = $r->folder_id;
        $this->confidentialityLevel = $r->confidentiality_level ?? '';
        $this->confidentialityScopes = ConfidentialityLevelService::buildScopeChoices($r->confidentiality_scopes);
        $this->createDescription = $r->create_description;
        $this->listDescription = $r->list_description;
        $this->detailDescription = $r->detail_description;
        $this->initializeFolderTree($this->parentFolderId);
    }

    private function stamp(): string
    {
        $r = $this->ledgerDefineRecord;

        return $r->version.'|'.$r->updated_at?->format('Y-m-d H:i:s');
    }

    private function hashColumns(): string
    {
        return md5(json_encode($this->columns));
    }

    protected function rules(): array
    {
        return array_merge(parent::rules(), $this->columnSettingRules(), [
            'title' => ['required', 'string', 'max:255'],
            'parentFolderId' => ['required', 'integer', 'exists:folders,id'],
            'confidentialityLevel' => ['nullable', 'string', 'in:public,internal,confidential,secret'],
            'confidentialityScopes' => ['nullable', 'array'],
            'confidentialityScopes.*' => ['string'],
            'workflowEnabled' => ['boolean'],
            'createDescription' => ['nullable', 'string'],
            'listDescription' => ['nullable', 'string'],
            'detailDescription' => ['nullable', 'string'],
        ]);
    }

    protected function validationAttributes(): array
    {
        return [
            'title' => __('ledger.define.title'),
            'parentFolderId' => __('ledger.folder.containing'),
            'confidentialityLevel' => __('ledger.confidentiality.level.label'),
            'confidentialityScopes' => __('ledger.confidentiality.scope.label'),
            'columns.*.name' => __('ledger.define_v2.edit.field_name'),
            'columns.*.type' => __('ledger.define_v2.edit.field_type'),
            'columns.*.group' => __('ledger.define_v2.edit.field_group'),
            'columns.*.display_level' => __('ledger.define_v2.edit.field_display_level'),
            'columns.*.sort_index' => __('ledger.column.sort_index'),
            'columns.*.hint' => __('ledger.define_v2.edit.field_hint'),
            // 列の種類ごとの設定。項目名が無いと、誤りの文に「columns.3.options.min」がそのまま出る
            'columns.*.placeholder' => __('ledger.define_v2.settings.placeholder'),
            'columns.*.options.min' => __('ledger.column.number.min'),
            'columns.*.options.max' => __('ledger.column.number.max'),
            'columns.*.options.step' => __('ledger.column.number.step'),
            'columns.*.options.unit' => __('ledger.column.number.unit'),
            'columns.*.options.accept' => __('ledger.define_v2.settings.files_accept'),
            'columns.*.options.max_size_mb' => __('ledger.define_v2.settings.files_max_size'),
            'columns.*.options.max_files' => __('ledger.define_v2.settings.files_max_files'),
            'columns.*.choices.*.label' => __('ledger.define_v2.settings.choice_label'),
            'columns.*.choices.*.description' => __('ledger.define_v2.settings.choice_description'),
        ];
    }

    /**
     * v2 の編集画面は、確認と記録を経て印を付け外しできる。付けられない型の列は、届いた値に関わらず落とす。
     *
     * @param  array<string, mixed>  $column
     * @param  array<int, bool>  $savedMarks
     */
    protected function discloseIdentityToStore(array $column, array $savedMarks): bool
    {
        return ColumnDefine::canDiscloseType($column['type'] ?? null)
            && filter_var($column['disclose_identity'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /** 切る保存のあいだ、継承元のロック判定（点検待ちがあれば列を書かない）を外す。このあと記録を戻すため。1 往復の中だけ（protected は持ち越さない）。 */
    protected bool $releasesPendingLock = false;

    protected function pendingLockReleased(): bool
    {
        return $this->releasesPendingLock;
    }

    /** 確認を経た下げる保存は、同じ保存に戻る（ConfirmsConfidentialityLowering）。 */
    protected function confirmedConfidentialityLoweringSave(): void
    {
        $this->save();
    }

    /**
     * 秘密区分を下げる確認を経た保存。画面は保存が通ったかを返り値で知る（保存して戻る、変更の基準の取り直し）。
     * ConfirmsConfidentialityLowering::confirmConfidentialityLowering と同じ手順で、返り値だけを持つ。
     */
    public function confirmLoweringAndSave(): bool
    {
        $this->confirmingConfidentialityLowering = false;
        $this->confidentialityLoweringConfirmed = true;

        return $this->save();
    }

    /** 読むだけの往復も、開いた時点の判定を信用せず、都度確かめる（livewire.instructions.md の認可の規則）。 */
    private function authorizeView(): void
    {
        abort_if(Gate::denies('update', $this->ledgerDefineRecord), 403);
    }

    /**
     * 台帳を削除する確認に出す、この台帳のレコードの件数（DF-A08）。確認を開くときだけ数える。
     * 削除の権限が無い人には数えない（件数も見せない）。
     */
    public function countLedgers(): int
    {
        abort_if(Gate::denies('delete', $this->ledgerDefineRecord), 403);

        return $this->ledgerDefineRecord->ledgers()->count();
    }

    /**
     * 台帳を削除して、一覧へ戻る（DF-A08）。旧の画面の DELETE ルートと同じ処理（LedgerDefineDeleter）を、同じ Policy で通す。
     * 開いた時点の判定は信用せず、都度 delete を確かめる。
     */
    public function deleteDefine()
    {
        $record = $this->ledgerDefineRecord;
        abort_if(Gate::denies('delete', $record), 403);

        $folderId = $record->folder_id ?: 1;
        app(LedgerDefineDeleter::class)->delete($record, auth()->user());
        session()->flash('status', __('ledger.define_v2.edit.deleted'));

        return $this->redirect(LedgerListUrl::byFolder($folderId), navigate: false);
    }

    /** 点検待ちと承認待ちの数を数え直す。画面を開いたときと、保存前の確認を開くときに呼ぶ。 */
    private function refreshLock(): void
    {
        $counts = Ledger::query()
            ->where('ledger_define_id', $this->ledgerDefineRecord->id)
            ->whereIn('status', [WorkflowStatus::PENDING_INSPECTION, WorkflowStatus::PENDING_APPROVAL])
            ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $this->pendingInspection = (int) ($counts[WorkflowStatus::PENDING_INSPECTION->value] ?? 0);
        $this->pendingApproval = (int) ($counts[WorkflowStatus::PENDING_APPROVAL->value] ?? 0);
    }

    /**
     * 継承元の列（名前で拾い直した配列）に、列の種類ごとの設定のうち継承元が知らない項目を足す（X9）。
     * 例示文（#565）は全部の列、選択肢（#566）は select と chk だけ。保存では LedgerDefine が `choices` を正として `options` をそろえる。
     */
    private function loadColumnSettings(): void
    {
        foreach ($this->ledgerDefineRecord->column_define as $define) {
            $id = (int) $define->id;
            if (! isset($this->columns[$id])) {
                continue;
            }
            $this->columns[$id]['placeholder'] = $define->placeholder;
            if (in_array($define->type, self::CHOICE_TYPES, true)) {
                $this->columns[$id]['choices'] = $define->choices;
            }
        }
    }

    /**
     * 列ごとの種類ごとの設定の印。値は文字に揃えて比べる（画面から届く数値は文字列になることがある）。
     * 選択肢の固有の値は、新しい選択肢に無いので印に入れない。
     *
     * @return array<int, string>
     */
    private function currentSettingsStamps(): array
    {
        $norm = function ($v) use (&$norm) {
            return is_array($v) ? array_map($norm, $v) : (is_bool($v) ? (int) $v : (string) $v);
        };

        return collect($this->columns)->map(function (array $c) use ($norm) {
            $choices = array_map(fn ($ch) => [(string) ($ch['label'] ?? ''), (string) ($ch['description'] ?? ''), (int) ($ch['retired'] ?? 0)], (array) ($c['choices'] ?? []));
            $file = (array) ($c['file'] ?? []);

            return md5(json_encode([(string) ($c['placeholder'] ?? ''), $norm((array) ($c['options'] ?? [])), $choices, (string) ($file['title'] ?? ''), (string) ($file['note'] ?? ''), (string) ($file['path'] ?? ''), (string) ($file['pending'] ?? '')]));
        })->all();
    }

    /** 選択肢を持つ入力形式。 */
    private const CHOICE_TYPES = ['select', 'chk'];

    /** 列の行に出す入力形式の印（1 つの形式に 1 つの意味。#568 R-A24）。 */
    public const TYPE_ICONS = [
        'text' => 'heroicon-o-language',
        'textarea' => 'heroicon-o-document-text',
        'number' => 'heroicon-o-hashtag',
        'auto_number' => 'heroicon-o-numbered-list',
        'chk' => 'heroicon-o-check-circle',
        'select' => 'heroicon-o-chevron-up-down',
        'YMD' => 'heroicon-o-calendar-days',
        'YMDHM' => 'heroicon-o-clock',
        'files' => 'heroicon-o-paper-clip',
        'phone' => 'heroicon-o-phone',
        'user_name' => 'heroicon-o-user',
    ];

    /**
     * 列の種類ごとの設定の検査。数値、採番、日付、電話の検査は継承元（rules）が持つ。ここは X9 で足した項目だけ。
     *
     * @return array<string, mixed>
     */
    private function columnSettingRules(): array
    {
        $rules = [
            'columns.*.placeholder' => ['nullable', 'string', 'max:255'],
            'columns.*.file.path' => ['nullable', 'string', $this->referencePathRule()],
            'columns.*.disclose_identity' => ['nullable', 'boolean', $this->discloseIdentityRule()],
        ];
        foreach ($this->columns as $id => $column) {
            $type = $column['type'] ?? '';
            if (in_array($type, self::CHOICE_TYPES, true)) {
                $rules["columns.{$id}.choices"] = ['array'];
                $rules["columns.{$id}.choices.*.label"] = ['required', 'string', 'max:255', 'distinct'];
                $rules["columns.{$id}.choices.*.description"] = ['nullable', 'string', 'max:255'];
                $rules["columns.{$id}.choices.*.retired"] = ['boolean'];
            } elseif ($type === 'files') {
                $rules["columns.{$id}.options.accept"] = ['nullable', Rule::in(array_keys(FilesType::ACCEPT_PRESETS))];
                $rules["columns.{$id}.options.max_size_mb"] = ['nullable', 'integer', 'min:1', 'max:'.intdiv(FormAttachmentPresenter::maxUploadKb(), 1024)];
                $rules["columns.{$id}.options.max_files"] = ['nullable', 'integer', 'min:1', 'max:1000'];
            }
        }

        return $rules;
    }

    /**
     * 「権限が無くても見せる」印は、付けられる型の列だけ。サーバー側で断る（画面は出さないが、公開の columns は書き換えられる）。
     */
    private function discloseIdentityRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if (! filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
                return;
            }
            $id = (int) (explode('.', $attribute)[1] ?? 0);
            if (! ColumnDefine::canDiscloseType($this->columns[$id]['type'] ?? null)) {
                $fail(__('ledger.define_v2.edit.disclose_type_rejected'));
            }
        };
    }

    /**
     * 参考画像のパスは、保存済みの値か、この定義の画面が置いたファイル（storeFile の名前）に限る。
     * 公開プロパティの columns は利用者が書き換えられるので、別の定義や別のテナントのファイルを指させない。
     */
    private function referencePathRule(): \Closure
    {
        $saved = collect($this->ledgerDefineRecord->column_define)->map(fn ($c) => (string) ($c->file['path'] ?? ''))->filter()->all();
        $prefix = 'column_files/ledger_'.$this->ledgerDefineRecord->id.'_column_';

        return function (string $attribute, mixed $value, \Closure $fail) use ($saved, $prefix): void {
            if ($value === null || $value === '' || in_array($value, $saved, true)) {
                return;
            }
            if (! str_starts_with($value, $prefix) || str_contains($value, '..')) {
                $fail(__('validation.invalid'));
            }
        };
    }

    /** 選択肢を足す。表示名の欄を空で足し、保存で検査する。 */
    public function addChoice(int $columnId): void
    {
        $this->authorizeView();
        if (! $this->hasChoices($columnId)) {
            return;
        }
        $this->columns[$columnId]['choices'][] = ['id' => '', 'label' => '', 'description' => '', 'retired' => false];
        $this->syncChoiceOptions($columnId);
        $this->renderThisRequest();
    }

    /** 保存前の（まだ id の無い）選択肢だけ取り除く。保存済みの選択肢は廃止で表す。 */
    public function removeChoice(int $columnId, int $index): void
    {
        $this->authorizeView();
        if (! $this->hasChoices($columnId) || (string) ($this->columns[$columnId]['choices'][$index]['id'] ?? 'x') !== '') {
            return;
        }
        array_splice($this->columns[$columnId]['choices'], $index, 1);
        $this->syncChoiceOptions($columnId);
        $this->renderThisRequest();
    }

    public function moveChoice(int $columnId, int $index, int $step): void
    {
        $this->authorizeView();
        $to = $index + ($step < 0 ? -1 : 1);
        if (! $this->hasChoices($columnId) || ! isset($this->columns[$columnId]['choices'][$index], $this->columns[$columnId]['choices'][$to])) {
            return;
        }
        $choices = array_values($this->columns[$columnId]['choices']);
        [$choices[$index], $choices[$to]] = [$choices[$to], $choices[$index]];
        $this->columns[$columnId]['choices'] = $choices;
        $this->syncChoiceOptions($columnId);
        $this->renderThisRequest();
    }

    /** 貼り付けた複数行を、1 行 1 選択肢として足す。空行と、すでにある表示名は飛ばす。 */
    public function pasteChoices(int $columnId, string $text): void
    {
        $this->authorizeView();
        if (! $this->hasChoices($columnId)) {
            return;
        }
        $have = array_column($this->columns[$columnId]['choices'], 'label');
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $label = trim($line);
            if ($label !== '' && ! in_array($label, $have, true)) {
                $this->columns[$columnId]['choices'][] = ['id' => '', 'label' => $label, 'description' => '', 'retired' => false];
                $have[] = $label;
            }
        }
        $this->syncChoiceOptions($columnId);
        $this->renderThisRequest();
    }

    private function hasChoices(int $columnId): bool
    {
        return in_array($this->columns[$columnId]['type'] ?? null, self::CHOICE_TYPES, true) && is_array($this->columns[$columnId]['choices'] ?? null);
    }

    /**
     * `options`（表示名の並び）を、廃止していない選択肢から作り直す。
     * LedgerDefine は `choices` が空だと `options` から選択肢を作り直すので、食い違う古い `options` を残さない。
     */
    private function syncChoiceOptions(int $columnId): void
    {
        $this->columns[$columnId]['options'] = ColumnChoices::activeLabels(array_map(
            fn ($c) => ['label' => trim((string) ($c['label'] ?? '')), 'retired' => (bool) ($c['retired'] ?? false)] + (array) $c,
            array_filter($this->columns[$columnId]['choices'], fn ($c) => trim((string) ($c['label'] ?? '')) !== '')
        ));
        $this->isDirty = true;
    }

    public function updatedColumns($value, $key)
    {
        parent::updatedColumns($value, $key);
        $parts = explode('.', (string) $key);
        $id = (int) $parts[0];
        if (! isset($this->columns[$id])) {
            return;
        }
        if (($parts[1] ?? null) === 'disclose_identity') {
            // 往復ごとに、台帳の定義を変えられる人かを確かめる（Livewire の更新は middleware を迂回する）
            $this->authorizeView();
            $this->columns[$id]['disclose_identity'] = ColumnDefine::canDiscloseType($this->columns[$id]['type'] ?? null) && filter_var($value, FILTER_VALIDATE_BOOLEAN);

            return;
        }
        if (($parts[1] ?? null) === 'type') {
            // 付けられない型へ変えたら、印は外す
            if (! ColumnDefine::canDiscloseType((string) $value)) {
                $this->columns[$id]['disclose_identity'] = false;
            }
            // 入力形式を変えたら、選択肢は選択とチェックボックスの間だけ持ち越す。ほかの形式へ変えたら外す。
            if (in_array($value, self::CHOICE_TYPES, true)) {
                $this->columns[$id]['choices'] ??= [];
            } else {
                unset($this->columns[$id]['choices']);
            }
            if ($value === 'files') {
                $this->columns[$id]['options'] = [];
            }
        } elseif (($parts[1] ?? null) === 'choices') {
            $this->syncChoiceOptions($id);
        }
    }

    /**
     * 参考画像を選んだ。保存まではファイルを置かないが、列には「アップロード待ち」の印（file.pending）を載せる。
     * タイトルとヒントの欄がすぐ出て、画面の差分（件数、行の印、保存前の確認）にも数えられる。印は storeFile が file を作り直すときに消える。
     * 形式と大きさは、選んだ時点で断る（保存まで誤りに気づかせない）。
     */
    public function updatedColumnUploadedFile($value, $key)
    {
        parent::updatedColumnUploadedFile($value, $key);
        $columnId = (int) $key;
        if (! isset($this->columns[$columnId])) {
            $this->columnUploadedFile[$columnId] = null;

            return;
        }
        $upload = $this->columnUploadedFile[$columnId] ?? null;
        if ($upload === null) {
            unset($this->columns[$columnId]['file']['pending']);

            return;
        }
        try {
            $this->validateOnly("columnUploadedFile.{$columnId}", ['columnUploadedFile.*' => 'nullable|file|mimes:png,jpg,pdf|max:10240']);
        } catch (ValidationException $e) {
            $this->columnUploadedFile[$columnId] = null;
            unset($this->columns[$columnId]['file']['pending']);
            $this->renderThisRequest();
            throw $e;
        }
        $this->columns[$columnId]['file']['pending'] = $upload->getClientOriginalName();
        $this->renderThisRequest();
    }

    /** アップロード待ちの印は、待っているファイルがある列だけに残す（画面から印だけ書かれても、保存の形に混ざらない）。 */
    private function dropStalePendingMarks(): void
    {
        foreach ($this->columns as $id => $column) {
            if (isset($column['file']['pending']) && empty($this->columnUploadedFile[$id])) {
                unset($this->columns[$id]['file']['pending']);
            }
        }
    }

    /** 参考画像を外す。保存するまで確定しない（外したファイルは保存のあとに消す）。 */
    public function clearReference(int $columnId): void
    {
        $this->authorizeView();
        if (! isset($this->columns[$columnId])) {
            return;
        }
        $this->columns[$columnId]['file'] = [];
        $this->columnUploadedFile[$columnId] = null;
        $this->isDirty = true;
        $this->renderThisRequest();
    }

    /**
     * 参考画像を外した、または差し替えた列の元のファイルを、保存のあとの片付け（finalizeFileChanges）に載せる。
     * 外した時点では消さない（保存しなければ元に戻せるように）。差し替えは storeFile が前のファイルを載せるので、ここは外しただけの列を拾う。
     */
    private function queueRemovedReferences(): void
    {
        foreach ($this->ledgerDefineRecord->column_define as $define) {
            $saved = (array) $define->file;
            $now = $this->columns[(int) $define->id]['file']['path'] ?? null;
            if (! empty($saved['path']) && isset($this->columns[(int) $define->id]) && $now !== $saved['path']) {
                $this->replacedFiles[] = $saved;
            }
        }
    }

    public function selectColumn(int $columnId): void
    {
        $this->authorizeView();
        if (isset($this->columns[$columnId])) {
            $this->selectedId = $columnId;
        }
        $this->renderThisRequest();
    }

    /** 列名の候補。読むだけで描き直さない（1 項目の更新を小さく保つ）。 */
    #[Renderless]
    public function suggestColumnNames(int $columnId, ?string $query = null): array
    {
        $this->authorizeView();

        return parent::suggestColumnNames($columnId, $query);
    }

    /** 同名で別の入力形式の警告（保存は止めない）。 */
    #[Renderless]
    public function checkColumnNameTypeCollision(int $columnId, ?string $name = null): array
    {
        $this->authorizeView();

        return parent::checkColumnNameTypeCollision($columnId, $name);
    }

    /**
     * 選んでいる列の直後に、同じ区切りで新しい列を足し、その ID を返す（構成案 §3.4）。
     * 列 ID は欠番も再利用しない（継承元の addColumn）。点検待ちがあれば何も足さない（-1）。
     */
    public function addColumnAfter(int $afterId): int
    {
        $this->authorizeView();
        $before = array_keys($this->columns);
        parent::addColumn();
        $newId = array_values(array_diff(array_keys($this->columns), $before))[0] ?? -1;
        if ($newId < 0) {
            return -1;
        }

        $anchor = $this->columns[$afterId] ?? null;
        $flat = collect($this->orderedForView())->keys()->reject(fn ($id) => $id === $newId)->values()->all();
        $at = $anchor === null ? count($flat) : (array_search($afterId, $flat, true) + 1);
        array_splice($flat, $at, 0, [$newId]);
        foreach ($flat as $i => $id) {
            $this->columns[$id]['order'] = $i + 1;
        }
        $this->columns[$newId]['name'] = '';
        $this->columns[$newId]['group'] = $anchor['group'] ?? null;
        $this->selectedId = $newId;
        $this->renderThisRequest();

        return $newId;
    }

    /**
     * 列の設定を写した列を、元の列のすぐ下（同じ区切り）に足し、その ID を返す（#568 R-A38）。
     * 列 ID は新しく振る（継承元の addColumn）。表示名は「元の名前（コピー）」。参考画像は写さない。
     * 選択肢は、廃止していないものを新しい選択肢として写す（保存のとき ID が振られる）。保存するまで確定しない。
     * 点検待ちがあれば何も足さない（-1）。
     */
    public function duplicateColumn(int $columnId): int
    {
        $this->authorizeView();
        $source = $this->columns[$columnId] ?? null;
        if ($source === null) {
            return -1;
        }
        $before = array_keys($this->columns);
        parent::addColumn();
        $newId = array_values(array_diff(array_keys($this->columns), $before))[0] ?? -1;
        if ($newId < 0) {
            return -1;
        }

        $copy = $source;
        $copy['id'] = $newId;
        $copy['name'] = (string) ($source['name'] ?? '').__('ledger.define_v2.create.copy_suffix');
        $copy['file'] = [];
        $copy['is_collapsed'] = false;
        if (is_array($source['choices'] ?? null)) {
            $copy['choices'] = collect($source['choices'])
                ->reject(fn ($ch) => (bool) ($ch['retired'] ?? false))
                ->map(fn ($ch) => ['id' => '', 'label' => (string) ($ch['label'] ?? ''), 'description' => (string) ($ch['description'] ?? ''), 'retired' => false])
                ->values()->all();
        }
        $this->columns[$newId] = $copy;

        $flat = collect($this->orderedForView())->keys()->reject(fn ($id) => $id === $newId)->values()->all();
        array_splice($flat, (int) array_search($columnId, $flat, true) + 1, 0, [$newId]);
        foreach ($flat as $i => $id) {
            $this->columns[$id]['order'] = $i + 1;
        }
        if (is_array($copy['choices'] ?? null)) {
            $this->syncChoiceOptions($newId);
        }
        $this->selectedId = $newId;
        $this->renderThisRequest();

        return $newId;
    }

    /** 列を外す（保存するまで確定しない）。選択は隣の列へ移す。点検待ちがあれば何もしない。 */
    public function removeColumn($columnId)
    {
        $this->authorizeView();
        $ordered = array_keys($this->orderedForView());
        $i = array_search((int) $columnId, $ordered, true);
        parent::removeColumn($columnId);
        if (! isset($this->columns[(int) $columnId]) && $i !== false) {
            $rest = array_values(array_diff($ordered, [(int) $columnId]));
            $this->selectedId = $rest[min($i, count($rest) - 1)] ?? 0;
        }
        $this->renderThisRequest();
    }

    /**
     * 列の編集を取り消して、最後に保存した状態に戻す。戻すのは列の属性だけで、並び（order）と区切り（group）は今のまま残す。
     * 保存した定義に無い列（保存前に足した列）と、点検待ちがあるあいだは何もしない。
     */
    public function revertColumn(int $columnId): void
    {
        $this->authorizeView();
        if (! $this->canModifyColumns()) {
            return;
        }
        $define = collect($this->ledgerDefineRecord->column_define)->first(fn ($d) => (int) $d->id === $columnId);
        if ($define === null || ! isset($this->columns[$columnId])) {
            return;
        }

        $current = $this->columns[$columnId];
        $saved = $this->columnFromDefine($define);
        $saved['order'] = $current['order'];
        $saved['group'] = $current['group'] ?? null;
        $saved['is_collapsed'] = $current['is_collapsed'] ?? true;
        $saved['placeholder'] = $define->placeholder;
        if (in_array($define->type, self::CHOICE_TYPES, true)) {
            $saved['choices'] = $define->choices;
        }
        $this->columns[$columnId] = $saved;
        $this->hydrateColumnFile($columnId);
        $this->columnUploadedFile[$columnId] = null;
        $this->resetErrorBag(["columns.{$columnId}", "columns.{$columnId}.*"]);
        $this->selectedId = $columnId;
        $this->renderThisRequest();
    }

    /** 木の幅を保存する（利用者ごと。範囲は LedgerListPreferences が丸める）。null で表示の設定の既定に戻す。 */
    #[Renderless]
    public function setTreeWidth(?int $width): void
    {
        $this->authorizeView();
        $saved = app(LedgerListPreferences::class)->save(auth()->user(), ['define_tree_width' => $width]);
        $this->treeWidth = $saved['define_tree_width'];
    }

    /**
     * 画面全体で 1 つの保存。経緯は 内部の設計メモ と 内部の設計メモ。
     * 版の照合 → 検証 → 移す先の判定 → 秘密区分を下げる確認 → ロックの再判定 → 定義の書き込み（1 トランザクション）→ 最後に記録の戻し。
     * 巻き戻せない Mroonga の書き込み（記録の戻し）は、巻き戻せる定義の書き込みが済んだあとに置く。
     */
    public function save(): bool
    {
        $this->authorizeView();
        $record = $this->ledgerDefineRecord;
        // 画面を開いたあとに別の人が保存していたら、上書きしない。触れていない項目を古い値で書き戻すのを防ぐ。
        if ($this->openedStamp !== $this->stamp()) {
            $this->error(__('ledger.define_v2.edit.stale_conflict'));

            return false;
        }
        try {
            $this->validate();
        } catch (ValidationException $e) {
            $this->errorItems = $this->errorItemsFrom($e->errors());
            throw $e;
        }
        $this->errorItems = [];

        $destination = Folder::find($this->parentFolderId);
        // 別のフォルダへ移すときは、移す元（authorizeView）と移す先の両方に書き込みが要る（Q10）。
        if ((int) $this->parentFolderId !== (int) $record->folder_id
            && (! $destination || ! app(UserService::class)->isWritableFolderForUser(auth()->user(), $destination))) {
            $this->addError('parentFolderId', __('messages.error.unauthorized'));
            $this->errorItems = $this->errorItemsFrom($this->getErrorBag()->toArray());

            return false;
        }

        // 実効の区分が下がる保存は、確認を経てから書く（#562）。
        $before = ConfidentialityLoweringService::effectiveBefore($record, null);
        $after = ConfidentialityLoweringService::effectiveAfter($record, $this->confidentialityLevel, $destination);
        if ($this->opensConfidentialityLoweringDialog($before, $after)) {
            return false;
        }
        $scopesBefore = $record->confidentiality_scopes;
        // 印の付け外しは、列を書く保存のときだけ起こる。差は書き換える前の列から求める。
        $marks = ColumnDisclosureMarkService::diff($record->column_define, $this->columns);

        // ワークフローは、利用者が切替を実際に変えたときだけ書く。切る保存は、記録の戻しを前提にロックを外して通す。
        $workflowChanged = $this->workflowEnabled !== $this->workflowEnabledAtOpen;
        $turnedOff = $workflowChanged && ! $this->workflowEnabled && (bool) $record->workflow_enabled;

        // 点検待ちがあるあいだ、列の変更は書けない。列に触れていない保存（台帳の設定だけ）は通す。
        $this->refreshLock();
        $locked = ! $turnedOff && $this->pendingInspection + $this->pendingApproval > 0;
        if ($locked && $this->columnsHash !== $this->hashColumns()) {
            parent::save();

            return false;
        }

        $record->title = $this->title;
        $record->folder_id = $this->parentFolderId;
        $record->create_description = $this->createDescription;
        $record->list_description = $this->listDescription;
        $record->detail_description = $this->detailDescription;
        if ($workflowChanged) {
            $record->workflow_enabled = $this->workflowEnabled;
        }
        // 空はフォルダーから継承する。全体開示に置き換えない（#562）
        $record->confidentiality_level = $this->confidentialityLevel ?: null;
        $record->confidentiality_scopes = $this->confidentialityLevel
            ? ConfidentialityLevelService::parseScopeChoices($this->confidentialityScopes)
            : null;

        $this->releasesPendingLock = $turnedOff;
        // 注意の行は保存と同じトランザクションで書く。書けなければ区分も下げない。
        DB::transaction(function () use ($locked, $record, $before, $after, $scopesBefore, $marks) {
            if ($locked) {
                $record->modifier_id = auth()->id();
                $record->save();
                $this->success(__('ledger.define_v2.edit.settings_saved'));
                $this->dispatch('ledgerDefineRecordStored');
            } else {
                $this->dropStalePendingMarks();
                $this->queueRemovedReferences();
                parent::save();
            }
            if (ConfidentialityLoweringService::isLowering($before, $after)) {
                ConfidentialityLoweringService::record($record, auth()->user(), $before, $after, $scopesBefore, $record->confidentiality_scopes);
            }
            if (! $locked) {
                ColumnDisclosureMarkService::record($record, auth()->user(), $marks);
            }
        });

        // 定義を書いたあとに記録を戻す。ワークフローが無効なのに残っている点検待ちと承認待ちも、保存のたびに戻す（戻しが落ちても次の保存で直る）。
        $reset = $record->workflow_enabled ? 0 : $this->resetPendingRecords();
        $this->openedStamp = $this->stamp();
        $this->workflowEnabledAtOpen = (bool) $record->workflow_enabled;
        $this->loadColumnSettings();
        $this->columnsHash = $this->hashColumns();
        $this->settingsStamps = $this->currentSettingsStamps();
        $this->refreshLock();
        $this->initializeFolderTree($this->parentFolderId);
        if ($reset > 0) {
            $this->info(__('ledger.define.workflow_disabled_and_reset', ['count' => $reset]));
        }

        return true;
    }

    /**
     * 検証の誤りを、画面が読む一覧に直す。列の誤りは columns.{id}.{field}、それ以外は台帳の設定の誤り。
     * 同じ項目の複数の文は先頭だけ持つ。
     *
     * @param  array<string, array<int, string>>  $errors
     * @return array<int, array{tab: string, id: int|null, field: string, message: string}>
     */
    private function errorItemsFrom(array $errors): array
    {
        $items = [];
        foreach ($errors as $key => $messages) {
            $message = (string) ($messages[0] ?? '');
            if (preg_match('/^columns\.(\d+)\.(.+)$/', (string) $key, $m)) {
                $items[] = ['tab' => 'columns', 'id' => (int) $m[1], 'field' => $m[2], 'message' => $message];
            } elseif (! str_starts_with((string) $key, 'columns')) {
                $items[] = ['tab' => 'settings', 'id' => null, 'field' => (string) $key, 'message' => $message];
            }
        }

        return $items;
    }

    /** 利用者が直した項目の誤りを一覧から外す。同じ列の下の項目（options.max を直したら options.max.* など）も外す。 */
    private function dropErrorItems(string $name): void
    {
        if ($this->errorItems === []) {
            return;
        }
        $id = null;
        $field = $name;
        if (preg_match('/^columns\.(\d+)\.(.+)$/', $name, $m)) {
            $id = (int) $m[1];
            $field = $m[2];
        }
        $this->errorItems = array_values(array_filter($this->errorItems, function (array $i) use ($id, $field) {
            if ($i['id'] !== $id) {
                return true;
            }

            return ! ($i['field'] === $field || str_starts_with($i['field'], $field.'.') || str_starts_with($field, $i['field'].'.'));
        }));
    }

    /** 点検待ちと承認待ちの記録を「なし」に戻し、戻した数を返す（Edit::store と同じ更新）。 */
    private function resetPendingRecords(): int
    {
        return Ledger::query()
            ->where('ledger_define_id', $this->ledgerDefineRecord->id)
            ->whereIn('status', [WorkflowStatus::PENDING_INSPECTION, WorkflowStatus::PENDING_APPROVAL])
            ->update(['status' => WorkflowStatus::NONE, 'modifier_id' => auth()->id()]);
    }

    /**
     * 同じ往復の updated() が skipRender() を呼んでいても、この呼び出しの結果は描く。
     * skipRender() は「他のリスナーの描画も止める」（livewire.instructions.md の Update 経路の最適化）。
     * 描画が目的の呼び出しは、それを取り消す。Livewire 4.4 の store を直接触るので、更新のたびに挙動を確かめる。
     */
    private function renderThisRequest(): void
    {
        \Livewire\store($this)->set('skipRender', false);
    }

    /**
     * 項目を離れたときの更新は、画面（Alpine の木）が $wire.columns を読むので描き直さない。
     * 検証は保存で走る。F3 の「通る入力は描き直さない」（skipRender）と同じ型。
     */
    public function updated($name, $value): void
    {
        $this->dropErrorItems((string) $name);

        // server の型は選んだ列の中身を描くので、描き直しを止めない（同じ往復で selectColumn が呼ばれうる）。
        // 台帳の設定の項目は描き直す（秘密区分の「フォルダーと同じ」の今の区分が、移す先で変わる）。
        if ($this->selectMode === 'client' && str_starts_with($name, 'columns')) {
            $this->skipRender();
        }
    }

    /**
     * 保存前の確認の中身。画面の未保存の状態を、保存済みの定義と突き合わせる。
     * 削除、入力形式の変更は、値が入っている記録の数を、確認を開いたあとに別の往復で数える（countRecordsWithValue。記録が多いと 500ms を超えるため）。
     *
     * 内容の変更と並びの変更は分けて数える（X5 の決め。content は足した列、変えた列、種類を変えた列、消した列の数。order は動かした列と区切りの変更）。
     *
     * @return array{items: array<int, array<string, mixed>>, content: int, order: int, ms: float}
     */
    #[Renderless]
    public function confirmSummary(array $movedIds = [], bool $groupsMoved = false): array
    {
        $this->authorizeView();
        $this->refreshLock();
        $t0 = microtime(true);

        $movedIds = array_values(array_filter(array_map('intval', $movedIds), fn (int $id) => isset($this->columns[$id])));
        $saved = collect($this->ledgerDefineRecord->column_define)->keyBy('id');
        $settingsNow = $this->currentSettingsStamps();
        $items = [];
        $moved = 0;
        $regrouped = [];
        foreach ($this->columns as $id => $c) {
            $old = $saved->get($id);
            if ($old === null) {
                $items[] = ['kind' => 'add', 'name' => $c['name'], 'group' => $c['group']];

                continue;
            }
            if ($old->name !== $c['name'] || (string) $old->hint !== (string) $c['hint'] || (bool) $old->required !== (bool) $c['required'] || (bool) $old->unique !== (bool) $c['unique'] || (bool) $old->disclose_identity !== (bool) ($c['disclose_identity'] ?? false) || (int) $old->display_level !== (int) $c['display_level'] || (string) $old->sort_index !== (string) ($c['sort_index'] ?? '') || ($settingsNow[$id] ?? null) !== ($this->settingsStamps[$id] ?? null)) {
                $items[] = ['kind' => 'edit', 'name' => $c['name']];
            }
            if ($old->type !== $c['type']) {
                $items[] = ['kind' => 'type', 'name' => $c['name'], 'from' => $old->type, 'to' => $c['type'], 'columnId' => $id];
            }
            // 並びを動かした列の数は、番号の差ではなく、利用者が動かした列（画面が渡す。表示だけに使う）で数える。
            // 1 つ動かすと、押し出された列の番号も変わる。番号の差で数えると、動かしていない列まで数に入る。
            if (in_array($id, $movedIds, true) && ((int) $old->order !== (int) $c['order'] || (string) $old->group !== (string) ($c['group'] ?? ''))) {
                $moved++;
            }
            if ((string) $old->group !== (string) ($c['group'] ?? '')) {
                $regrouped[(string) $old->group.'→'.(string) $c['group']] = true;
            }
        }
        foreach ($saved as $id => $old) {
            if (! isset($this->columns[$id])) {
                $items[] = ['kind' => 'remove', 'name' => $old->name, 'columnId' => (int) $id];
            }
        }
        $orderCount = 0;
        if ($moved > 0 || $regrouped !== [] || $groupsMoved) {
            $items[] = ['kind' => 'order', 'moved' => $moved, 'groups' => count($regrouped) + ($groupsMoved ? 1 : 0)];
            $orderCount = $moved + count($regrouped) + ($groupsMoved ? 1 : 0);
        }
        if ((bool) $this->ledgerDefineRecord->workflow_enabled && ! $this->workflowEnabled) {
            $items[] = ['kind' => 'workflow_off', 'records' => $this->pendingInspection + $this->pendingApproval];
        }
        // 同じ列の「変えた」と「入力形式を変えた」は 1 列として数える。
        $contentCount = collect($items)->whereIn('kind', ['add', 'edit', 'type', 'remove'])->pluck('name')->unique()->count();

        // 台帳の設定（X7）。変えた項目ごとに 1 行。下げる保存は、画面が確認の前に警告を出す。
        $settings = $this->changedSettings();
        foreach ($settings as $field) {
            $items[] = ['kind' => 'setting', 'field' => $field];
        }
        $contentCount += count($settings);

        return [
            'items' => $items,
            'content' => $contentCount,
            'order' => $orderCount,
            'lowering' => $this->loweringSummary(),
            'disclosure' => $this->disclosureSummary(),
            'ms' => round((microtime(true) - $t0) * 1000, 1),
        ];
    }

    /**
     * 台帳の設定のうち、保存済みから変えた項目。保存前の確認に出す。
     *
     * @return array<int, string>
     */
    private function changedSettings(): array
    {
        $r = $this->ledgerDefineRecord;
        $changed = [];
        if ($this->title !== (string) $r->title) {
            $changed[] = 'title';
        }
        if ((int) $this->parentFolderId !== (int) $r->folder_id) {
            $changed[] = 'folder';
        }
        if ($this->confidentialityLevel !== ($r->confidentiality_level ?? '')) {
            $changed[] = 'level';
        }
        // 何も選んでいない公開範囲は、空の配列も null も同じ（触れていない公開範囲を「変えた」と数えない）。
        $scopeIds = fn (?array $v) => [array_column($v['org_ids'] ?? [], 'id'), array_column($v['role_ids'] ?? [], 'id'), array_values($v['texts'] ?? [])];
        $scopes = $this->confidentialityLevel ? ConfidentialityLevelService::parseScopeChoices($this->confidentialityScopes) : null;
        if ($scopeIds($scopes) !== $scopeIds($r->confidentiality_scopes)) {
            $changed[] = 'scopes';
        }
        foreach (['createDescription' => 'create_description', 'listDescription' => 'list_description', 'detailDescription' => 'detail_description'] as $prop => $column) {
            if ((string) $this->{$prop} !== (string) $r->{$column}) {
                $changed[] = $column;
            }
        }

        return $changed;
    }

    /**
     * 秘密区分を下げる保存なら、前と後の区分の表示名。下げないなら null。
     *
     * @return array{before: string, after: string}|null
     */
    private function loweringSummary(): ?array
    {
        $before = ConfidentialityLoweringService::effectiveBefore($this->ledgerDefineRecord, null);
        $after = ConfidentialityLoweringService::effectiveAfter($this->ledgerDefineRecord, $this->confidentialityLevel, Folder::find($this->parentFolderId));
        if (! ConfidentialityLoweringService::isLowering($before, $after)) {
            return null;
        }

        return ['before' => ConfidentialityLevelService::label($before['level']), 'after' => ConfidentialityLevelService::label($after['level'])];
    }

    /**
     * 「権限が無くても見せる」印を付ける列と外す列。確認に出す。秘密区分が付いた定義では、区分の表示名を添える。
     *
     * @return array{enabled: list<string>, disabled: list<string>, level: ?string}|null
     */
    private function disclosureSummary(): ?array
    {
        $marks = ColumnDisclosureMarkService::diff($this->ledgerDefineRecord->column_define, $this->columns);
        if ($marks['enabled'] === [] && $marks['disabled'] === []) {
            return null;
        }
        $level = ConfidentialityLevelService::getEffectiveLevel($this->ledgerDefineRecord);

        return [
            'enabled' => array_column($marks['enabled'], 'name'),
            'disabled' => array_column($marks['disabled'], 'name'),
            'level' => ($level['level'] ?? 'public') === 'public' ? null : ConfidentialityLevelService::label($level['level']),
        ];
    }

    /**
     * 値が入っている記録の数を、列 ID ごとに数える（保存前の確認を開いたあとに、遅れて呼ぶ）。
     * content は列IDを添字にした JSON 配列（ledger-content-data-structure）。数える列が複数でも 1 回の走査にする
     * （記録 5 万件 × 57 列の実測: 1 列 714ms、3 列を別々に数えると 2,130ms、1 回の走査で 800ms。内部の設計メモ §計測）。
     *
     * @param  array<int, int|string>  $columnIds
     * @return array<int, int>
     */
    #[Renderless]
    public function countRecordsWithValue(array $columnIds): array
    {
        $this->authorizeView();
        $known = collect($this->ledgerDefineRecord->column_define)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $ids = array_values(array_unique(array_filter(array_map('intval', $columnIds), fn (int $id) => in_array($id, $known, true))));
        if ($ids === []) {
            return [];
        }

        $select = collect($ids)->map(fn (int $id) => "COALESCE(SUM(JSON_EXTRACT(content, '\$[{$id}]') IS NOT NULL AND JSON_UNQUOTE(JSON_EXTRACT(content, '\$[{$id}]')) <> ''), 0) as c{$id}")->implode(', ');
        $row = Ledger::query()->where('ledger_define_id', $this->ledgerDefineRecord->id)->selectRaw($select)->first();

        return collect($ids)->mapWithKeys(fn (int $id) => [$id => (int) ($row->{"c{$id}"} ?? 0)])->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function orderedForView(): array
    {
        return collect($this->columns)->sortBy([['order', 'asc'], ['id', 'asc']])->all();
    }

    /** 見出しの機密区分のチップ。台帳の見出しと同じ解決（公開は出さない）。 */
    private function headConfidentiality(): ?array
    {
        $level = ConfidentialityLevelService::getEffectiveLevel($this->ledgerDefineRecord);

        return $level && $level['level'] !== 'public' ? $level : null;
    }

    public function render(): View
    {
        return view('livewire.ledger-define.v2.define-edit', [
            'columnInputTypes' => ColumnDefine::typeLabels(),
            'columnInputTypeIcons' => collect(self::TYPE_ICONS)->map(fn (string $name) => svg($name, 'size-3')->toHtml())->all(),
            'headConfidentiality' => $this->headConfidentiality(),
            'orderedColumns' => $this->orderedForView(),
            'folderName' => $this->ledgerDefineRecord->folder?->name,
            'confidentialityLevelOptions' => ConfidentialityLevelService::selectOptionsWithInherit('ledger.confidentiality.inherit.from_folder'),
            'confidentialityScopeOptions' => ConfidentialityLevelService::scopeOptionsWith($this->confidentialityScopes),
            'inheritedLevelLabel' => ($folder = $this->parentFolderId ? Folder::find($this->parentFolderId) : null) ? ConfidentialityLevelService::getEffectiveLevel($folder)['label'] : null,
        ]);
    }
}
