<?php

namespace App\Livewire\LedgerDefine;

use App\Enums\WorkflowStatus;
use App\Livewire\BaseLivewireComponent;
use App\Livewire\Traits\ConfirmsConfidentialityLowering;
use App\Livewire\Traits\HasFolderTree;
use App\Livewire\Traits\InitializesTenantContext;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Services\ConfidentialityLevelService;
use App\Services\ConfidentialityLoweringService;
use App\Services\UserService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Mary\Traits\Toast;

class Edit extends BaseLivewireComponent
{
    use ConfirmsConfidentialityLowering;
    use HasFolderTree;
    use InitializesTenantContext;
    use Toast;

    #[Locked]
    public $ledgerDefineRecord;

    public $createDescription;

    public $detailDescription;

    public $listDescription;

    public $title;

    public $parentFolderId;

    public $descriptionGroup = 'createDescription';

    public bool $workflow_enabled = false;

    // 空はフォルダーから継承する（#562）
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
            'workflow_enabled' => ['boolean'],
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
        $confidentialityLevelOptions = ConfidentialityLevelService::selectOptionsWithInherit('ledger.confidentiality.inherit.from_folder');
        $confidentialityScopeOptions = ConfidentialityLevelService::scopeOptionsWith($this->confidentialityScopes);
        $folder = $this->parentFolderId ? Folder::find($this->parentFolderId) : null;

        return view('livewire.ledger-define.edit', [
            'confidentialityLevelOptions' => $confidentialityLevelOptions,
            'confidentialityScopeOptions' => $confidentialityScopeOptions,
            'inheritedLevelLabel' => $folder ? ConfidentialityLevelService::getEffectiveLevel($folder)['label'] : null,
        ]);
    }

    protected function confirmedConfidentialityLoweringSave(): void
    {
        $this->store();
    }

    /**
     * リクエストに基づいてコンポーネントの状態を初期化します。
     *
     * このメソッドは、台帳定義レコードの詳細やフォルダ構造のマッピングを含む、
     * コンポーネントのさまざまなプロパティを設定します。また、階層的なフォルダデータを処理し、
     * フォルダIDとそれに対応する名前や選択状態のマップを構築します。
     *
     * @param  Request  $request  入力やルートデータを含むリクエスト。
     */
    public function mount(Request $request, ?int $ledgerDefineId = null)
    {
        if ($request->input('fromCreate')) {
            $this->dispatch('reloadParentWindow');
        }

        $ledgerDefine = new LedgerDefine;
        $ledgerDefineId ??= (int) $request->route('ledgerDefineId');

        $this->ledgerDefineRecord = $ledgerDefine->where('id', $ledgerDefineId)->firstOrNew();

        $this->title = $this->ledgerDefineRecord->title;
        $this->parentFolderId = $this->ledgerDefineRecord->folder_id;
        $this->createDescription = $this->ledgerDefineRecord->create_description;
        $this->listDescription = $this->ledgerDefineRecord->list_description;
        $this->detailDescription = $this->ledgerDefineRecord->detail_description;
        $this->workflow_enabled = (bool) $this->ledgerDefineRecord->workflow_enabled;
        // 空（フォルダーから継承）は空のまま出す。全体開示に置き換えると、触れずに保存しただけで下がる（#562）
        $this->confidentialityLevel = $this->ledgerDefineRecord->confidentiality_level ?? '';
        $this->confidentialityScopes = ConfidentialityLevelService::buildScopeChoices(
            $this->ledgerDefineRecord->confidentiality_scopes
        );

        $this->initializeFolderTree($this->parentFolderId);
    }

    public function store(): void
    {
        $this->validate();

        // 画面を開いたあとの往復は UpdateController の認可を通らないので、保存のたびに判定し直す（#561）。
        // 別のフォルダへ移すときは、移す元と移す先の両方に書き込みが要る（Q10）。
        if (Gate::denies('update', $this->ledgerDefineRecord)) {
            abort(403, __('messages.error.unauthorized'));
        }
        if ((int) $this->parentFolderId !== (int) $this->ledgerDefineRecord->folder_id) {
            $destination = Folder::find($this->parentFolderId);
            if (! $destination || ! app(UserService::class)->isWritableFolderForUser(auth()->user(), $destination)) {
                $this->addError('parentFolderId', __('messages.error.unauthorized'));

                return;
            }
        }

        // 実効の区分が下がる保存は、確認を経てから書く（#562）。ワークフローの巻き戻しより前に止める
        $destinationFolder = Folder::find($this->parentFolderId);
        $before = ConfidentialityLoweringService::effectiveBefore($this->ledgerDefineRecord, null);
        $after = ConfidentialityLoweringService::effectiveAfter($this->ledgerDefineRecord, $this->confidentialityLevel, $destinationFolder);
        if ($this->opensConfidentialityLoweringDialog($before, $after)) {
            return;
        }
        $scopesBefore = $this->ledgerDefineRecord->confidentiality_scopes;

        // --- ステップ5: ワークフロー設定変更時の処理 ---
        $originalWorkflowEnabled = (bool) $this->ledgerDefineRecord->getOriginal('workflow_enabled');
        $newWorkflowEnabled = $this->workflow_enabled;

        // 有効 -> 無効 に変更された場合の処理
        if ($originalWorkflowEnabled === true && $newWorkflowEnabled === false) {
            // 関連する進行中 Ledger のステータスを NONE に変更
            // 大量データの場合に備え、チャンクで処理するか、ジョブに投入を検討
            try {
                $count = Ledger::where('ledger_define_id', $this->ledgerDefineRecord->id)
                    ->whereIn('status', [
                        //                        WorkflowStatus::DRAFT,
                        WorkflowStatus::PENDING_INSPECTION,
                        WorkflowStatus::PENDING_APPROVAL,
                    ])
                    ->update([
                        'status' => WorkflowStatus::NONE,
                        //                        'inspector_id' => null, // 担当者等もクリア
                        //                        'approver_id' => null,
                        //                        'requested_at' => null,
                        //                        'inspected_at' => null,
                        //                        'approved_at' => null,
                        //                        'returned_at' => null,
                        //                        'comments' => null,
                        'modifier_id' => auth()->id(), // 操作者を記録
                    ]);
                if ($count > 0) {
                    $this->info(__('ledger.define.workflow_disabled_and_reset', ['count' => $count])); // メッセージ表示
                    // ToDo: 関係者への通知イベント発行 (ステップ6)
                    // event(new WorkflowDisabledEvent($this->ledgerDefineRecord));
                }
            } catch (\Exception $e) {
                Log::error("Failed to reset workflow status for LedgerDefine ID: {$this->ledgerDefineRecord->id}. Error: ".$e->getMessage());
                // エラー処理 (トースト表示など)
                $this->error(__('messages.error.generic'));

                return; // 保存処理を中断
            }
        }
        $this->ledgerDefineRecord->title = $this->title;
        $this->ledgerDefineRecord->folder_id = $this->parentFolderId;
        $this->ledgerDefineRecord->create_description = $this->createDescription;
        $this->ledgerDefineRecord->list_description = $this->listDescription;
        $this->ledgerDefineRecord->detail_description = $this->detailDescription;
        $this->ledgerDefineRecord->workflow_enabled = $this->workflow_enabled;
        // 空はフォルダーから継承する。全体開示に置き換えない（#562）
        $this->ledgerDefineRecord->confidentiality_level = $this->confidentialityLevel ?: null;
        $this->ledgerDefineRecord->confidentiality_scopes = $this->confidentialityLevel
            ? ConfidentialityLevelService::parseScopeChoices($this->confidentialityScopes)
            : null;
        $this->ledgerDefineRecord->modifier_id = auth()->id();
        // 注意の行は保存と同じトランザクションで書く。書けなければ区分も下げない
        DB::transaction(function () use ($before, $after, $scopesBefore) {
            $this->ledgerDefineRecord->save();
            if (ConfidentialityLoweringService::isLowering($before, $after)) {
                ConfidentialityLoweringService::record($this->ledgerDefineRecord, auth()->user(), $before, $after, $scopesBefore, $this->ledgerDefineRecord->confidentiality_scopes);
            }
        });
        $this->success(__('ledger.has_been_updated'));
        $this->dispatch('ledgerDefineRecordStored');

        // イベントを発行
        //        $this->dispatch('ledgerDefineRecordStored');
    }

    #[Renderless]
    public function toggleDescriptionGroup($name)
    {
        $this->descriptionGroup = $name;
        $this->dispatch('toggleDescriptionGroup', name: $name);
    }
}
