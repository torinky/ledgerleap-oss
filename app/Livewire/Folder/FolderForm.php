<?php

namespace App\Livewire\Folder;

use App\Enums\FolderPermissionType;
use App\Livewire\BaseLivewireComponent;
use App\Livewire\Traits\AddsConfidentialityScopeText;
use App\Livewire\Traits\ConfirmsConfidentialityLowering;
use App\Livewire\Traits\InitializesTenantContext;
use App\Models\Folder;
use App\Models\Role;
use App\Services\ConfidentialityLevelService;
use App\Services\ConfidentialityLoweringService;
use App\Services\UserService;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Mary\Traits\Toast;

class FolderForm extends BaseLivewireComponent
{
    use AddsConfidentialityScopeText;
    use ConfirmsConfidentialityLowering;
    use InitializesTenantContext;
    use Toast;

    protected function confirmedConfidentialityLoweringSave(): void
    {
        $this->save();
    }

    #[Locked]
    public ?Folder $folder = null; // Livewireがルートモデルバインディング (編集時) または new Folder() (作成時) をセット

    // 識別とモードは保存の対象を決めるので、クライアントから書き換えさせない（#561）
    #[Locked]
    public ?int $folderId = null;

    public ?int $parentId = null; // Livewireがルートパラメータ {parentId?} (作成時) をセット

    public string $title = '';

    public array $selectedInspectorRoleIds = [];

    public array $selectedApproverRoleIds = [];

    public SupportCollection $availableParentFolders;

    public SupportCollection $availableRoles;

    #[Locked]
    public bool $isCreating = false;

    // 空は親フォルダーから継承する。既定は継承（#562）
    public string $confidentialityLevel = '';

    public array $confidentialityScopes = [];

    // --- 削除確認モーダル用 ---
    public bool $confirmingFolderDeletion = false;

    // --- 状態管理用フラグ ---
    public bool $formDisabled = false; // 削除後にフォームを無効化するため

    public bool $justSaved = false; // 保存直後かどうかのフラグ

    protected function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'parentId' => [
                Rule::requiredIf(fn () => $this->isCreating && Folder::count() > 0), // 最初のフォルダ作成時は親不要
                'nullable',
                'integer',
                Rule::exists('folders', 'id')->whereNot('id', $this->folderId ?? 0),
            ],
            'confidentialityLevel' => ['nullable', 'string', 'in:public,internal,confidential,secret'],
            'confidentialityScopes' => ['nullable', 'array'],
            'confidentialityScopes.*' => ['string'],
            'selectedInspectorRoleIds' => ['array'],
            'selectedInspectorRoleIds.*' => ['integer', 'exists:roles,id'],
            'selectedApproverRoleIds' => ['array'],
            'selectedApproverRoleIds.*' => ['integer', 'exists:roles,id'],
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'title' => __('ledger.folder.form.label.title'),
            'parentId' => __('ledger.folder.form.label.parent_id'),
            'confidentialityLevel' => __('ledger.confidentiality.level.label'),
            'confidentialityScopes' => __('ledger.confidentiality.scope.label'),
            'selectedInspectorRoleIds' => __('ledger.workflow.required_inspector_roles'),
            'selectedApproverRoleIds' => __('ledger.workflow.required_approver_roles'),
        ];
    }

    // mountメソッドの引数を削除
    public function mount(): void
    {
        if ($this->folderId) {
            $this->folder = Folder::find($this->folderId);
        }

        // Livewireによるプロパティバインディングの後に、folderプロパティがセットされていることを確認
        // ただし、新規作成時はLivewireがnew Folder()をセットするため、existsはfalse
        if (! isset($this->folder) || ! $this->folder instanceof Folder) {
            $this->folder = new Folder;
        }

        // isCreating フラグを先に設定
        $this->isCreating = ! $this->folder->exists;

        // 認可チェック
        if ($this->isCreating) { // 新規作成モード
            $canCreate = auth()->user()->can('create', Folder::class);
            if (! $canCreate) {
                abort(403, __('messages.error.unauthorized'));
            }
        } else { // 編集モード
            $canUpdate = auth()->user()->can('update', $this->folder);
            if (! $canUpdate) {
                abort(403, __('messages.error.unauthorized'));
            }
            $this->tenantId = $this->folder->tenant_id;
        }

        $this->availableParentFolders = collect();
        $this->availableRoles = collect();

        if ($this->folder->exists) {
            $this->folderId = $this->folder->id; // ★ 追加
            // 編集モードの初期化
            $this->title = $this->folder->title;
            $this->parentId = $this->folder->parent_id;
            $this->selectedInspectorRoleIds = $this->folder->requiredInspectorRoles()->pluck('roles.id')->toArray();
            $this->selectedApproverRoleIds = $this->folder->requiredApproverRoles()->pluck('roles.id')->toArray();
            // 空（親フォルダーから継承）は空のまま出す（#562）
            $this->confidentialityLevel = $this->folder->confidentiality_level ?? '';
            $this->confidentialityScopes = ConfidentialityLevelService::buildScopeChoices($this->folder->confidentiality_scopes);
        } else {
            // 新規作成モードの初期化
            if (is_null($this->parentId) && Folder::count() > 0) {
                $this->parentId = Folder::whereIsRoot()->first()?->id;
            }
            $this->title = '';
            $this->selectedInspectorRoleIds = [];
            $this->selectedApproverRoleIds = [];
        }

        $this->loadAvailableParents();
        $this->loadAvailableRoles();
        //        $this->tenantId = tenant()?->id;

        // 管理できないフォルダが URL で親に指定されたときは、選ばずに開く（#561）
        if ($this->isCreating && $this->parentId && ! in_array($this->parentId, $this->selectableParentIds(), true)) {
            $this->parentId = null;
        }
    }

    /**
     * 親の候補を、利用者が管理できるフォルダに絞る（#561）
     *
     * 管理できるフォルダの祖先は、階層の形を保つため選べない行として残す。
     * 「親なし」は、フォルダがまだ無いときと、ルートのフォルダ自身を編集するときだけ出す。
     */
    protected function loadAvailableParents(): void
    {
        $allFolders = Folder::orderBy('_lft')->get();
        $manageableIds = auth()->user() && $allFolders->isNotEmpty()
            ? app(UserService::class)->folderIdsWithPermission(auth()->user(), $allFolders, FolderPermissionType::ADMIN)
            : [];
        $pathIds = Folder::ancestorIdsWithin($allFolders, $manageableIds);
        $tree = $allFolders->toTree(); // ルートノードのコレクションを取得
        $options = [];

        if ($allFolders->isEmpty() || (! $this->isCreating && ! $this->parentId)) {
            $options[] = ['id' => null, 'name' => __('ledger.folder.form.option.no_parent')];
        }

        $traverse = function ($nodes, $prefix = '') use (&$traverse, &$options, $manageableIds, $pathIds) {
            foreach ($nodes as $node) {
                // 編集時、自分自身とその子孫は親として選択肢に含めない
                if (! $this->isCreating && $this->folder->exists && ($node->id === $this->folder->id || $node->isDescendantOf($this->folder))) {
                    continue;
                }
                // 今の親は、管理できなくても選べる（動かさずに保存できるように）
                $isManageable = in_array($node->id, $manageableIds, true)
                    || (! $this->isCreating && $node->id === $this->folder->parent_id);
                if (! $isManageable && ! in_array($node->id, $pathIds, true)) {
                    continue;
                }
                $options[] = ['id' => $node->id, 'name' => $prefix.' '.$node->title, 'disabled' => ! $isManageable];
                if ($node->children->isNotEmpty()) {
                    $traverse($node->children, $prefix.str_repeat(' ', 2).'-'); // インデントを調整
                }
            }
        };
        $traverse($tree);
        $this->availableParentFolders = collect($options);
    }

    /**
     * 親の候補のうち、選べるフォルダの ID を返す
     *
     * @return array<int, int>
     */
    protected function selectableParentIds(): array
    {
        return $this->availableParentFolders
            ->reject(fn ($option) => $option['disabled'] ?? false)
            ->pluck('id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * 保存してよいかを、保存のたびに判定し直す（#561）
     *
     * 作成は親の管理、編集は対象の管理、別の親へ移すときは移す先の管理が要る。
     * ルートへ移すことは、画面からは許さない。
     */
    private function canSaveToParent(): bool
    {
        $user = auth()->user();
        $parent = $this->parentId ? Folder::find($this->parentId) : null;

        if ($this->isCreating) {
            // 最初の 1 件だけは親なしで作る
            return $parent
                ? $user->can('create', [Folder::class, $parent])
                : Folder::count() === 0 && $user->can('create', Folder::class);
        }

        if (! $user->can('update', $this->folder)) {
            return false;
        }
        if ((int) $this->parentId === (int) $this->folder->parent_id) {
            return true;
        }

        return $parent && $user->can('create', [Folder::class, $parent]);
    }

    // ロール選択肢をロードするメソッド
    protected function loadAvailableRoles(): void
    {
        $this->availableRoles = Role::orderBy('name')
            ->get(); /*            ->map(function ($role) {
                // MaryUI Select 用の形式: ['id' => ..., 'name' => ...]
                return ['id' => $role->id, 'name' => $role->name]; // Roleモデルのnameをそのまま使用
            })*/
    }

    public function save(): void
    {
        $this->validate();

        if (! $this->isCreating) {
            // 更新時は、Livewireのプロパティのデシリアライズ問題を避けるため、
            // DBから最新のモデルを取得し直してからプロパティをセットする
            $this->folder = Folder::find($this->folderId);
        }
        if (! $this->folder || ! $this->canSaveToParent()) {
            $this->addError('parentId', __('messages.error.unauthorized'));

            return;
        }

        // 実効の区分が下がる保存は、確認を経てから書く（#562）。親を変えて継承が軽くなるときも含む
        $parent = $this->parentId ? Folder::find($this->parentId) : null;
        $before = ConfidentialityLoweringService::effectiveBefore($this->isCreating ? null : $this->folder, $parent);
        $after = ConfidentialityLoweringService::effectiveAfter($this->folder, $this->confidentialityLevel, $parent);
        if ($this->opensConfidentialityLoweringDialog($before, $after, cascades: ! $this->isCreating)) {
            return;
        }
        $scopesBefore = $this->folder->confidentiality_scopes;

        DB::beginTransaction();
        try {
            $this->folder->title = $this->title;
            // 空は親フォルダーから継承する。全体開示に置き換えない（#562）
            $this->folder->confidentiality_level = $this->confidentialityLevel ?: null;
            $this->folder->confidentiality_scopes = $this->confidentialityLevel
                ? ConfidentialityLevelService::parseScopeChoices($this->confidentialityScopes)
                : null;
            $this->folder->modifier_id = Auth::id();
            $isNewRecordBeforeSave = $this->isCreating; // 保存前の状態を保持
            if ($this->isCreating) {
                $this->folder->creator_id = Auth::id();
                // tenant() が null でないことを確認してから tenant_id を設定
                //                if (tenancy()->tenant) { // Stancl\Tenancy のヘルパー関数 tenancy() を使用
                if ($this->tenantId) {
                    //                    $this->folder->tenant_id = tenancy()->tenant->id;
                    $this->folder->tenant_id = $this->tenantId;
                } else {
                    // テナントコンテキストがない場合の処理 (エラーログ、またはデフォルト値の設定など)
                    Log::warning('Attempted to create folder without tenant context.');
                    // 必要に応じてエラーをスローするか、処理を中断する
                    $this->error(__('ledger.messages.error.no_tenant_context'));

                    return;
                }
            }
            //            dd($this->folder);

            // 2. フォルダの保存 (NestedSetの操作)
            if ($this->isCreating) {
                if ($this->parentId) {
                    $parent = Folder::find($this->parentId);
                    if ($parent) {
                        // $this->folder->appendToNode($parent)->save(); // これでも良い
                        $this->folder->parent_id = $parent->id;
                        $this->folder->save(); // parent_id をセットして save
                    } else {
                        if (Folder::count() === 0) {
                            $this->folder->saveAsRoot();
                        } else {
                            DB::rollBack();
                            $this->error(__('ledger.messages.error.parent_folder_not_found'));

                            return;
                        }
                    }
                } else {
                    if (Folder::count() > 0) {
                        DB::rollBack();
                        $this->addError('parentId', __('validation.required', ['attribute' => __('ledger.folder.form.label.parent_id')]));

                        return;
                    }
                    $this->folder->saveAsRoot();
                }
            } else { // 更新の場合
                // タイトルなどの基本情報をまず保存
                $this->folder->save();

                // 親が変更されたか確認し、変更されていれば移動
                if ($this->folder->getOriginal('parent_id') != $this->parentId) {
                    if ($this->parentId) {
                        $newParent = Folder::find($this->parentId);
                        if ($newParent && ! $newParent->isDescendantOf($this->folder) && $newParent->id !== $this->folder->id) {
                            // $this->folder->appendToNode($newParent)->save(); // これでも良い
                            $this->folder->parent_id = $newParent->id;
                            $this->folder->save(); // parent_id を変更して save
                        } else {
                            DB::rollBack();
                            $this->error(__('ledger.messages.error.invalid_parent_folder_selection'));

                            return;
                        }
                    } else { // 親が null に設定された = ルートに移動
                        if (! $this->folder->isRoot()) {
                            $this->folder->saveAsRoot();
                        }
                    }
                }
            }

            // 3. 必須ロールの同期処理 (フォルダの保存が成功した後)
            // 既存の関連を一度クリアしてから新しい関連を attach する
            $this->folder->requiredInspectorRoles()->wherePivot('type', 'inspector')->detach();
            if (! empty($this->selectedInspectorRoleIds)) {
                $inspectorAttachData = [];
                foreach ($this->selectedInspectorRoleIds as $roleId) {
                    $inspectorAttachData[$roleId] = ['type' => 'inspector'];
                }
                $this->folder->requiredInspectorRoles()->attach($inspectorAttachData);
            }

            $this->folder->requiredApproverRoles()->wherePivot('type', 'approver')->detach();
            if (! empty($this->selectedApproverRoleIds)) {
                $approverAttachData = [];
                foreach ($this->selectedApproverRoleIds as $roleId) {
                    $approverAttachData[$roleId] = ['type' => 'approver'];
                }
                $this->folder->requiredApproverRoles()->attach($approverAttachData);
            }

            // 注意の行は保存と同じトランザクションで書く。書けなければ区分も下げない
            if (ConfidentialityLoweringService::isLowering($before, $after)) {
                ConfidentialityLoweringService::record($this->folder, Auth::user(), $before, $after, $scopesBefore, $this->folder->confidentiality_scopes);
            }

            DB::commit();

            $this->success($this->isCreating ?
                __('ledger.folder.form.message.created_successfully') :
                __('ledger.folder.form.message.updated_successfully'));

            if ($isNewRecordBeforeSave) {
                // ★ 新規作成後は、フォームをリセットして「続けて新規作成」できる状態にするか、
                //    編集モードに移行して現在のフォルダを表示し続けるか選択できる。
                //    ここでは編集モードに移行する。
                $this->isCreating = false;
                // 続けて保存するとき、save() は folderId で読み直す
                $this->folderId = $this->folder->id;
                // $this->folder は保存されたインスタンスになっている
                //                 $this->mount(); // 再マウントしてフォーム値を更新
            } else {
                // 更新後は現在の編集状態を維持
                $this->folder->refresh();
                //                 $this->mount();
            }
            $this->justSaved = true; // 保存直後フラグを立てる
            $this->dispatch('folderSavedAndRefreshList', folderId: $this->folder->id); // 親ウィンドウのリスト更新用イベント
        } catch (\Exception $e) {
            // 注意の行と区分の変更を一緒に戻す（#562）
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            Log::error('Folder save failed: '.$e->getMessage(), [
                'folder_title' => $this->title,
                'parent_id' => $this->parentId,
                'exception' => $e,
            ]);
            $this->error(__('ledger.messages.error.save_failed'), $e->getMessage());
        }
    }

    /**
     * 削除確認モーダルを表示する
     */
    public function confirmFolderDeletion(): void
    {
        if ($this->isCreating || ! $this->folder->exists) {
            return;
        }
        if (Gate::denies('delete', $this->folder)) {
            $this->error(__('messages.error.unauthorized'));

            return;
        }

        if ($blockMessage = $this->folder->deleteBlockMessage()) {
            $this->warning($blockMessage);

            return;
        }
        $this->confirmingFolderDeletion = true;
    }

    /**
     * フォルダを削除する
     */
    public function deleteFolder(): void
    {
        if ($this->isCreating || ! $this->folder->exists) {
            return;
        }
        // 確認のモーダルを経ずに呼ばれても、削除の権限を判定し直す（#561）
        if (Gate::denies('delete', $this->folder)) {
            $this->error(__('messages.error.unauthorized'));
            $this->confirmingFolderDeletion = false;

            return;
        }

        if ($this->folder->deleteBlockMessage() !== null) {
            $this->warning(__('ledger.folder.form.warning.cannot_delete_if_children_exist'));
            $this->confirmingFolderDeletion = false;

            return;
        }

        try {
            DB::beginTransaction();
            // 関連する必須ロール設定も削除 (belongsToMany の sync([]) でも可)
            $this->folder->requiredInspectorRoles()->detach();
            $this->folder->requiredApproverRoles()->detach();
            $this->folder->delete(); // NestedSet が適切に処理
            DB::commit();

            $this->success(__('ledger.folder.form.message.deleted_successfully'));
            $this->dispatch('folderDeleted'); // イベント発行
            $this->formDisabled = true; // ★ フォームを無効化
            $this->dispatch('folderSavedAndRefreshList'); // 親ウィンドウのリスト更新用イベント

            // 削除後は一覧に戻るなどの処理
            // return redirect()->route('folders.index'); // 仮のルート
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Folder deletion failed: '.$e->getMessage(), ['folder_id' => $this->folder->id]);
            $this->error(__('ledger.messages.error.delete_failed'), $e->getMessage());
        } finally {
            $this->confirmingFolderDeletion = false;
        }
    }

    /**
     * フォームを初期状態にリセットする (続けて新規作成用)
     */
    public function resetFormForNew(): void
    {
        $this->folder = new Folder;
        $this->title = '';
        // 親IDは最後に選択したものを維持するか、クリアするか、URLから再取得するか
        // ここでは最後に選択したものを維持する例
        // $this->parentId = null; // または $this->parentId = request()->input('parent_id', Folder::whereIsRoot()->first()?->id);
        $this->selectedInspectorRoleIds = [];
        $this->selectedApproverRoleIds = [];
        $this->confidentialityLevel = '';
        $this->confidentialityScopes = [];
        $this->isCreating = true;
        $this->formDisabled = false;
        $this->justSaved = false;
        $this->resetValidation();
        $this->loadAvailableParents(); // 親フォルダリストも再読み込み
    }

    public function render()
    {
        $confidentialityLevelOptions = ConfidentialityLevelService::selectOptionsWithInherit('ledger.confidentiality.inherit.from_parent');
        $confidentialityScopeOptions = ConfidentialityLevelService::scopeOptionsWith($this->confidentialityScopes);
        $parent = $this->parentId ? Folder::find($this->parentId) : null;

        return view('livewire.folder.folder-form', [
            'confidentialityLevelOptions' => $confidentialityLevelOptions,
            'confidentialityScopeOptions' => $confidentialityScopeOptions,
            'inheritedLevelLabel' => ConfidentialityLevelService::getEffectiveLevel($parent ?? new Folder)['label'],
        ])->layout('layouts.app', ['title' => __('ledger.folder.settings')]);
    }
}
