<?php

namespace App\Livewire\LedgerDefine\V2;

use App\Http\Requests\LedgerDefine\CreateRequest;
use App\Livewire\BaseLivewireComponent;
use App\Livewire\Traits\AddsConfidentialityScopeText;
use App\Livewire\Traits\ConfirmsConfidentialityLowering;
use App\Livewire\Traits\HasFolderTree;
use App\Livewire\Traits\InitializesTenantContext;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Services\ConfidentialityLevelService;
use App\Services\ConfidentialityLoweringService;
use App\Services\LedgerDefine\DefineCopySourceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Mary\Traits\Toast;

/**
 * 台帳定義の作成 v2（#542 X10、DF-A02、C09、C16）。
 *
 * 作成のあとは編集の画面（DefineEdit）へ移る。既存の台帳をもとに作るときは、列の構造だけを写す（{@see DefineCopySourceService}）。
 * 書き込みの操作（store）は開いたときの判定を信用せず、作成の Policy と元の候補の判定を毎回やり直す。
 */
class DefineCreate extends BaseLivewireComponent
{
    use AddsConfidentialityScopeText;
    use ConfirmsConfidentialityLowering;
    use HasFolderTree;
    use InitializesTenantContext;
    use Toast;

    /** new: 空の枠から、copy: 既存の台帳をもとに */
    public string $mode = 'new';

    /** 元のスペースと定義。画面の操作では selectSource() だけが書く（利用者の入力をそのまま信用しない） */
    #[Locked]
    public ?string $sourceTenantId = null;

    #[Locked]
    public ?int $sourceDefineId = null;

    /** 台帳の情報から開いて元が決まっているか。決まっていると、元を選ぶ欄を出さず札で見せる */
    #[Locked]
    public bool $sourceFixed = false;

    /** 元の画面の上にダイアログとして開いているか。開き方は親が決める（利用者の入力では変えられない） */
    #[Locked]
    public bool $modal = false;

    public string $sourceSearch = '';

    /**
     * 所属の注記の「フォルダーを作成」で、この上に重ねるフォルダーの作成のシート（#568 §6 の 9）。
     * 重ねるだけで、このダイアログの入力は捨てない。開く操作で権限を調べ、保存は部品（FolderFormV2）が調べ直す。
     */
    public bool $showFolderSheet = false;

    #[Locked]
    public ?int $folderSheetId = null;

    #[Locked]
    public ?int $folderSheetParentId = null;

    public string $title = '';

    public ?int $parentFolderId = null;

    // 空はフォルダーから継承する。既定は継承（#562）
    public string $confidentialityLevel = '';

    public array $confidentialityScopes = [];

    protected function confirmedConfidentialityLoweringSave(): void
    {
        $this->store();
    }

    protected function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'parentFolderId' => ['required', 'integer', 'exists:folders,id'],
            'confidentialityLevel' => ['nullable', 'string', 'in:public,internal,confidential,secret'],
            'confidentialityScopes' => ['nullable', 'array'],
            'confidentialityScopes.*' => ['string'],
            'mode' => ['in:new,copy'],
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'title' => __('ledger.define.title'),
            'parentFolderId' => __('ledger.folder.containing'),
            'confidentialityLevel' => __('ledger.confidentiality.level.label'),
            'confidentialityScopes' => __('ledger.confidentiality.scope.label'),
        ];
    }

    /**
     * 直接開く（URL）ときはクエリから、ダイアログで開くときは親が渡す値から初期化する。
     * 元の候補に入るかは find() が決める（渡された ID は信用しない）。
     */
    public function mount(CreateRequest $request, bool $modal = false, ?int $folderId = null, ?int $source = null, bool $copy = false, ?string $sourceTenant = null): void
    {
        $this->modal = $modal;
        if ($modal) {
            // ダイアログは一覧の /livewire/update の中で組み立てられ、ルートにテナントの ID が無い。
            // 親が復元した今のテナントを覚えておき、あとの往復（元の選択、保存）で復元する。
            $this->tenantId ??= tenant()?->getTenantKey();
        } else {
            $this->title = (string) $request->title();
            $folderId = (int) $request->folderId();
            $source = (int) $request->query('source');
            $sourceTenant = $request->query('source_tenant') ?: null;
            $copy = $request->boolean('copy');
        }
        $requestedFolderId = (int) $folderId;
        $this->initializeFolderTree($requestedFolderId);
        // 書き込めないフォルダが指定されたときは、選ばずに開く（#561）
        $this->parentFolderId = in_array($requestedFolderId, $this->selectableFolderIds(), true) ? $requestedFolderId : null;

        if (($source ?? 0) > 0) {
            $this->mode = 'copy';
            $found = $this->sources()->find(auth()->user(), (string) ($sourceTenant ?: tenant()?->getTenantKey()), $source);
            if ($found) {
                $this->applySource($found);
                $this->sourceFixed = true;
            }
        } elseif ($copy) {
            $this->mode = 'copy';
        }
    }

    /** ダイアログを閉じる（親が受ける） */
    public function close(): void
    {
        $this->dispatch('close-define-create');
    }

    /** 「フォルダーを作成」。選んでいるフォルダーの中に作る（そこに作る権限が無ければ、親は決めずに開く） */
    public function openFolderSheet(): void
    {
        abort_unless($this->canCreateFolder(), 403);
        $parent = $this->parentFolderId ? Folder::find($this->parentFolderId) : null;
        $this->folderSheetId = null;
        $this->folderSheetParentId = $parent && Gate::allows('create', [Folder::class, $parent]) ? $parent->id : null;
        $this->showFolderSheet = true;
    }

    #[On('close-folder-sheet')]
    public function closeFolderSheet(): void
    {
        $this->showFolderSheet = false;
        $this->folderSheetId = null;
        $this->folderSheetParentId = null;
    }

    /** 作ったフォルダーを候補に入れ直し、所属に入れる。選べないフォルダー（書き込めない）なら、候補だけ更新して選ばない */
    #[On('folderSavedAndRefreshList')]
    public function adoptCreatedFolder(?int $folderId = null): void
    {
        if (! $this->showFolderSheet) {
            return;
        }
        $this->initializeFolderTree($this->parentFolderId);
        if ($folderId !== null && in_array($folderId, $this->selectableFolderIds(), true)) {
            $this->parentFolderId = $folderId;
            $this->resetErrorBag('parentFolderId');
        }
        // シートの中で削除したフォルダーを、所属に残さない（削除のあとも同じ通知が来る）
        if ($this->parentFolderId !== null && ! in_array((int) $this->parentFolderId, $this->selectableFolderIds(), true)) {
            $this->parentFolderId = null;
        }
    }

    /** フォルダーを作る権限と、書き込めるフォルダーがあること（無い人には出さない） */
    private function canCreateFolder(): bool
    {
        return auth()->user()?->can('create', Folder::class) === true && $this->selectableFolderIds() !== [];
    }

    public function setMode(string $mode): void
    {
        $this->mode = $mode === 'copy' ? 'copy' : 'new';
    }

    /** 候補の一覧から元を選ぶ。候補に入らない元は選べない（判定は毎回やり直す）。 */
    public function selectSource(string $key): void
    {
        [$tenantId, $defineId] = array_pad(explode(':', $key, 2), 2, '');
        $found = $this->sources()->find(auth()->user(), $tenantId, (int) $defineId);
        if (! $found) {
            $this->clearSource();
            $this->addError('sourceDefineId', __('ledger.define_v2.create.source_gone'));

            return;
        }
        $this->resetErrorBag('sourceDefineId');
        $this->applySource($found);
    }

    /** 「別の台帳にする」。決まっていた元を外し、選ぶ形へ戻す。 */
    public function clearSource(): void
    {
        $this->sourceTenantId = null;
        $this->sourceDefineId = null;
        $this->sourceFixed = false;
    }

    /** @param  array<string, mixed>  $source */
    private function applySource(array $source): void
    {
        $this->sourceTenantId = (string) $source['tenant_id'];
        $this->sourceDefineId = (int) $source['id'];
        if (trim($this->title) === '' || str_ends_with($this->title, __('ledger.define_v2.create.copy_suffix'))) {
            $this->title = $source['title'].__('ledger.define_v2.create.copy_suffix');
        }
    }

    private function sources(): DefineCopySourceService
    {
        return app(DefineCopySourceService::class);
    }

    public function store(): void
    {
        $this->validate();

        $folder = Folder::find($this->parentFolderId);
        if (Gate::denies('create', [LedgerDefine::class, $folder])) {
            $this->addError('parentFolderId', __('ledger.define.not_allow_create'));

            return;
        }

        $source = null;
        $columns = [];
        if ($this->mode === 'copy') {
            $source = $this->sourceDefineId !== null && $this->sourceTenantId !== null
                ? $this->sources()->find(auth()->user(), $this->sourceTenantId, $this->sourceDefineId)
                : null;
            if (! $source) {
                $this->addError('sourceDefineId', __('ledger.define_v2.create.source_required'));

                return;
            }
            $columns = $this->sources()->copiedColumns($this->sourceTenantId, $this->sourceDefineId);
        }

        // フォルダーの区分より軽い区分で作るときは、確認を経てから作る（#562）
        $record = new LedgerDefine;
        $before = ConfidentialityLoweringService::effectiveBefore(null, $folder);
        $after = ConfidentialityLoweringService::effectiveAfter($record, $this->confidentialityLevel, $folder);
        if ($this->opensConfidentialityLoweringDialog($before, $after)) {
            return;
        }

        $record->title = $this->title;
        $record->folder_id = $this->parentFolderId;
        $record->modifier_id = auth()->id();
        $record->creator_id = auth()->id();
        $record->setAttribute('column_define', $columns);
        $record->confidentiality_level = $this->confidentialityLevel ?: null;
        $record->confidentiality_scopes = $this->confidentialityLevel
            ? ConfidentialityLevelService::parseScopeChoices($this->confidentialityScopes)
            : null;

        // 注意の行と、元の記録は保存と同じトランザクションで書く。書けなければ定義も作らない
        DB::transaction(function () use ($record, $before, $after, $source) {
            $record->save();
            if (ConfidentialityLoweringService::isLowering($before, $after)) {
                ConfidentialityLoweringService::record($record, auth()->user(), $before, $after, null, $record->confidentiality_scopes);
            }
            if ($source) {
                // 誰がどの様式を写したかを、あとでたどれるようにする（設計 personas-and-scenarios §10）
                activity('ledger_define')
                    ->performedOn($record)
                    ->causedBy(auth()->user())
                    ->event('copied_from')
                    ->withProperties([
                        'source_define_id' => $source['id'],
                        'source_title' => $source['title'],
                        'source_space' => $source['space'],
                        'source_readable' => $source['readable'],
                    ])
                    ->log(__('ledger.activity.event.copied_from', ['title' => $source['title'], 'space' => $source['space']]));
            }
        });

        $this->success(
            $source ? __('ledger.define_v2.create.created_from') : __('ledger.has_been_created'),
            redirectTo: route('ledgerDefine.edit', [
                'tenant' => $record->tenant_id,
                'ledgerDefineId' => $record->id,
                'fromCreate' => true,
            ])
        );
    }

    public function render()
    {
        $folder = $this->parentFolderId ? Folder::find($this->parentFolderId) : null;
        $user = auth()->user();
        $candidates = collect();
        $source = null;
        $sourceColumns = collect();
        $unmarkedNames = [];

        if ($this->mode === 'copy') {
            if ($this->sourceDefineId !== null && $this->sourceTenantId !== null) {
                $source = $this->sources()->find($user, $this->sourceTenantId, $this->sourceDefineId);
                if ($source) {
                    $sourceColumns = collect($this->sources()->copiedColumns($this->sourceTenantId, $this->sourceDefineId));
                    $unmarkedNames = $this->sources()->markedColumnNames($this->sourceTenantId, $this->sourceDefineId);
                }
            }
            if (! $source || ! $this->sourceFixed) {
                $candidates = $this->sources()->candidates($user, $this->sourceSearch);
            }
        }

        return view('livewire.ledger-define.v2.define-create', [
            'confidentialityLevelOptions' => ConfidentialityLevelService::selectOptionsWithInherit('ledger.confidentiality.inherit.from_folder'),
            'confidentialityScopeOptions' => ConfidentialityLevelService::scopeOptionsWith($this->confidentialityScopes),
            'inheritedLevelLabel' => $folder ? ConfidentialityLevelService::getEffectiveLevel($folder)['label'] : null,
            'candidates' => $candidates,
            'source' => $source,
            'sourceColumns' => $sourceColumns,
            'unmarkedNames' => $unmarkedNames,
            'typeLabels' => ColumnDefine::typeLabels(),
            'canCreateFolder' => $this->canCreateFolder(),
            'hereSpace' => (string) (tenant()?->name ?: tenant()?->getTenantKey()),
        ]);
    }
}
