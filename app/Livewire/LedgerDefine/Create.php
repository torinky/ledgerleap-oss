<?php

namespace App\Livewire\LedgerDefine;

use App\Http\Requests\LedgerDefine\CreateRequest;
use App\Livewire\BaseLivewireComponent;
use App\Livewire\Traits\ConfirmsConfidentialityLowering;
use App\Livewire\Traits\HasFolderTree;
use App\Livewire\Traits\InitializesTenantContext;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Services\ConfidentialityLevelService;
use App\Services\ConfidentialityLoweringService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Mary\Traits\Toast;

class Create extends BaseLivewireComponent
{
    use ConfirmsConfidentialityLowering;
    use HasFolderTree;
    use InitializesTenantContext;
    use Toast;

    protected function confirmedConfidentialityLoweringSave(): void
    {
        $this->store();
    }

    public $ledgerDefineRecord;

    public $title;

    public $parentFolderId;

    // 空はフォルダーから継承する。既定は継承（#562）
    public string $confidentialityLevel = '';

    public array $confidentialityScopes = [];

    protected function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'parentFolderId' => ['required', 'integer', 'exists:folders,id'],
            'confidentialityLevel' => ['nullable', 'string', 'in:public,internal,confidential,secret'],
            'confidentialityScopes' => ['nullable', 'array'],
            'confidentialityScopes.*' => ['string'],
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

    public function render()
    {
        $folder = $this->parentFolderId ? Folder::find($this->parentFolderId) : null;

        return view('livewire.ledger-define.create', [
            'confidentialityLevelOptions' => ConfidentialityLevelService::selectOptionsWithInherit('ledger.confidentiality.inherit.from_folder'),
            'confidentialityScopeOptions' => ConfidentialityLevelService::scopeOptionsWith($this->confidentialityScopes),
            'inheritedLevelLabel' => $folder ? ConfidentialityLevelService::getEffectiveLevel($folder)['label'] : null,
        ])->layout('layouts.app', ['title' => 'SETTING | DocumentCabinet']);
    }

    public function mount(CreateRequest $request)
    {
        $ledgerDefine = new LedgerDefine;
        $this->ledgerDefineRecord = $ledgerDefine;

        $this->title = $request->title;
        $this->confidentialityLevel = '';
        $this->confidentialityScopes = [];
        $this->initializeFolderTree((int) $request->folderId());

        // 書き込めないフォルダが URL で指定されたときは、選ばずに開く（#561）
        $requestedFolderId = (int) $request->folderId();
        $this->parentFolderId = in_array($requestedFolderId, $this->selectableFolderIds(), true) ? $requestedFolderId : null;
    }

    public function store()
    {
        $this->validate();

        $folder = Folder::find($this->parentFolderId);
        if (Gate::denies('create', [LedgerDefine::class, $folder])) {
            $this->addError('parentFolderId', __('ledger.define.not_allow_create'));

            return;
        }

        // フォルダーの区分より軽い区分で作るときは、確認を経てから作る（#562）
        $before = ConfidentialityLoweringService::effectiveBefore(null, $folder);
        $after = ConfidentialityLoweringService::effectiveAfter($this->ledgerDefineRecord, $this->confidentialityLevel, $folder);
        if ($this->opensConfidentialityLoweringDialog($before, $after)) {
            return;
        }

        $this->ledgerDefineRecord->title = $this->title;
        $this->ledgerDefineRecord->folder_id = $this->parentFolderId;
        $this->ledgerDefineRecord->modifier_id = auth()->id();
        $this->ledgerDefineRecord->creator_id = auth()->id();
        $this->ledgerDefineRecord->column_define = [];
        $this->ledgerDefineRecord->confidentiality_level = $this->confidentialityLevel ?: null;
        $this->ledgerDefineRecord->confidentiality_scopes = $this->confidentialityLevel
            ? ConfidentialityLevelService::parseScopeChoices($this->confidentialityScopes)
            : null;
        // 注意の行は保存と同じトランザクションで書く。書けなければ定義も作らない
        DB::transaction(function () use ($before, $after) {
            $this->ledgerDefineRecord->save();
            if (ConfidentialityLoweringService::isLowering($before, $after)) {
                ConfidentialityLoweringService::record($this->ledgerDefineRecord, auth()->user(), $before, $after, null, $this->ledgerDefineRecord->confidentiality_scopes);
            }
        });

        $this->success(
            __('ledger.has_been_created'),
            redirectTo: route('ledgerDefine.edit', [
                'tenant' => $this->ledgerDefineRecord->tenant_id,
                'ledgerDefineId' => $this->ledgerDefineRecord->id,
                'fromCreate' => true,
            ])
        );
    }
}
