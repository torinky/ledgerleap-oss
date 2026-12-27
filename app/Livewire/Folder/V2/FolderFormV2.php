<?php

namespace App\Livewire\Folder\V2;

use App\Enums\FolderPermissionType;
use App\Filament\Resources\FolderResource;
use App\Filament\Resources\FolderResource\RelationManagers\RoleFolderPermissionRelationManager;
use App\Livewire\Folder\FolderForm;
use App\Models\Folder;
use App\Services\ConfidentialityLevelService;
use App\Services\Ledger\LedgerListPreferences;
use App\Services\PermissionService;
use App\Support\LedgerListUrl;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Locked;

/**
 * フォルダの作成と編集 v2（#542 X11、DF-F01〜F10、A04、G06）。
 *
 * 保存、検証、権限の判定（mount、save、deleteFolder）は旧の FolderForm と同じ経路を通す（#561、#562）。
 * 親の候補は管理できるフォルダーだけで、編集では自分と子孫を除く。これも旧の部品が持つ。
 * ここでは見た目（シートと全画面の出し分け）と、保存のあとの続きの語、アクセスと権限の読むだけの一覧を足す。
 *
 * 開き方（シートか全画面か）は親が決めるので #[Locked]。識別子（folderId）とモード（isCreating）は
 * 旧の部品で #[Locked] になっている。書き込みの操作は開いたときの判定を信用せず、保存と削除のたびに Gate で調べ直す。
 */
class FolderFormV2 extends FolderForm
{
    /** 元の画面（新しい一覧）の上のシートとして開いているか。URL で直接開いたときは false（全画面） */
    #[Locked]
    public bool $modal = false;

    /** 「変更 N」と離れる確認の基準。サーバーにある元の値（編集は保存済みのフォルダー、作成は空の既定）。引き継いだ下書きは含めない */
    #[Locked]
    public array $baseline = [];

    /** 保存したのが作成か。保存のあとの続きの語を分ける（作成のあとは「もう 1 つ作成」） */
    #[Locked]
    public bool $justCreated = false;

    /** 「すべて見る」で重ねる、中央の「アクセスと権限」を開いているか。一覧のチップのメニューから開くのと同じ部品を出す */
    public bool $showAccessModal = false;

    public function mount(): void
    {
        // シートは一覧の /livewire/update の中で組み立てられ、ルートにテナントの ID が無い。今のテナントを覚えておく
        $this->tenantId ??= tenant()?->getTenantKey();

        // 別のスペースのフォルダーや、無いフォルダーの ID で開いても、作成の画面へ化けさせない
        if ($this->folderId !== null && ! Folder::find($this->folderId)) {
            abort(404);
        }

        parent::mount();

        $this->baseline = [
            'title' => $this->title,
            'parentId' => $this->parentId,
            'confidentialityLevel' => $this->confidentialityLevel,
            'confidentialityScopes' => $this->confidentialityScopes,
            'selectedInspectorRoleIds' => $this->selectedInspectorRoleIds,
            'selectedApproverRoleIds' => $this->selectedApproverRoleIds,
        ];

        // 全画面へ移るときに、シートで入力していた内容を引き継ぐ（1 回だけ）。シートは持ち越し元なので読まない
        if (! $this->modal) {
            $this->applyCarriedDraft();
        }
    }

    /**
     * 「全画面」で移る先へ、入力中の内容を渡す下書きの置き場所。URL に入力を載せず、セッションに 1 回だけ使える形で置く。
     * 利用者、スペース、開く先（編集はフォルダー、作成は親）で分けるので、別のフォルダーの画面には入らない。
     */
    private function draftKey(?int $folderId, ?int $parentId): string
    {
        return 'folder_sheet_draft.'.auth()->id().'.'.($this->tenantId ?? tenant()?->getTenantKey()).'.'.($folderId !== null ? 'edit:'.$folderId : 'new:'.(int) $parentId);
    }

    /**
     * 下書きの値は信用しない。親は候補（管理できるフォルダー）、ロールは選べるロール、公開範囲は候補か自由入力の名前に入るものだけを入れる。
     * 保存のときの権限と検証は、いつもどおりやり直す。
     */
    private function applyCarriedDraft(): void
    {
        $key = $this->draftKey($this->isCreating ? null : $this->folderId, $this->isCreating ? $this->parentId : null);
        $draft = Session::pull($key);
        if (! is_array($draft)) {
            return;
        }
        if (is_string($draft['title'] ?? null)) {
            $this->title = mb_substr($draft['title'], 0, 255);
        }
        $parentIds = $this->availableParentFolders->filter(fn ($o) => ! ($o['disabled'] ?? false))->pluck('id')->map(fn ($id) => $id === null ? null : (int) $id)->all();
        if (array_key_exists('parentId', $draft)) {
            $want = $draft['parentId'] === null || $draft['parentId'] === '' ? null : (is_numeric($draft['parentId']) ? (int) $draft['parentId'] : false);
            if ($want !== false && in_array($want, $parentIds, true)) {
                $this->parentId = $want;
            }
        }
        if (in_array($draft['confidentialityLevel'] ?? null, ['', 'public', 'internal', 'confidential', 'secret'], true)) {
            $this->confidentialityLevel = $draft['confidentialityLevel'];
        }
        if (is_array($draft['confidentialityScopes'] ?? null)) {
            $known = collect(ConfidentialityLevelService::allScopes())->pluck('id')->map(fn ($id) => (string) $id)->all();
            $this->confidentialityScopes = collect($draft['confidentialityScopes'])
                ->filter(fn ($c) => is_string($c) && (in_array($c, $known, true) || (str_starts_with($c, ConfidentialityLevelService::SCOPE_TEXT_PREFIX) && mb_strlen($c) <= 255)))
                ->unique()->values()->all();
        }
        $roleIds = $this->availableRoles->pluck('id')->map(fn ($id) => (int) $id)->all();
        foreach (['selectedInspectorRoleIds', 'selectedApproverRoleIds'] as $prop) {
            if (is_array($draft[$prop] ?? null)) {
                $this->{$prop} = collect($draft[$prop])->filter(fn ($id) => is_numeric($id) && in_array((int) $id, $roleIds, true))->map(fn ($id) => (int) $id)->unique()->values()->all();
            }
        }
    }

    /** シートの「全画面」。変更があれば入力を下書きに置いて、単独の画面へ移る（なければ今までどおり、ただ移る） */
    public function openFullScreen(bool $carry = false): void
    {
        abort_unless($this->modal, 403);
        $exists = ! $this->isCreating && $this->folder->exists;
        $parentId = $exists ? null : ($this->parentId ? (int) $this->parentId : null);
        $url = $this->fullScreenUrl();
        abort_if($url === null, 404);
        // 移る先のキーは、編集はフォルダー、作成は URL の親（選び直す前の親ではなく、今の選択）で分ける
        $key = $this->draftKey($exists ? $this->folder->id : null, $parentId);
        Session::forget($key);
        if ($carry) {
            Session::put($key, [
                'title' => $this->title,
                'parentId' => $this->parentId,
                'confidentialityLevel' => $this->confidentialityLevel,
                'confidentialityScopes' => $this->confidentialityScopes,
                'selectedInspectorRoleIds' => $this->selectedInspectorRoleIds,
                'selectedApproverRoleIds' => $this->selectedApproverRoleIds,
            ]);
        }
        $this->redirect($url);
    }

    private function fullScreenUrl(): ?string
    {
        $tenantKey = tenant()?->getTenantKey() ?? $this->tenantId;
        if (! $tenantKey) {
            return null;
        }
        $exists = ! $this->isCreating && $this->folder->exists;

        return $exists
            ? route('folder.edit', ['tenant' => $tenantKey, 'folder' => $this->folder->id])
            : route('folder.create', ['tenant' => $tenantKey, 'parentId' => $this->parentId ?: null]);
    }

    public function save(): void
    {
        $wasCreating = $this->isCreating;
        $this->justSaved = false;
        $this->justCreated = false;
        parent::save();
        $this->justCreated = $wasCreating && $this->justSaved;
    }

    /** 「もう 1 つ作成」。直前の編集の識別子を持ち越さない */
    public function resetFormForNew(): void
    {
        $this->folderId = null;
        $this->justCreated = false;
        parent::resetFormForNew();
    }

    /** シートを閉じる（親が受ける）。全画面では使わない */
    public function close(): void
    {
        $this->dispatch('close-folder-sheet');
    }

    public function deleteFolder(): void
    {
        parent::deleteFolder();
        if ($this->formDisabled && $this->modal) {
            $this->close();
        }
    }

    /**
     * アクセスと権限の読むだけの一覧（DF-G06）。権限を変える操作はここに置かず、管理画面（Filament）へ道だけを出す。
     *
     * @return array{rows: Collection<int, array{name: string, labels: string, inherited: bool}>, more: int, total: int}
     */
    private function accessRows(): array
    {
        if ($this->isCreating || ! $this->folder->exists) {
            return ['rows' => collect(), 'more' => 0, 'total' => 0];
        }
        $rows = app(PermissionService::class)->getAccessRolesWithPermissions($this->folder->id, 'Folder')
            ->map(fn ($r) => [
                'name' => (string) $r->role->name,
                'labels' => (string) $r->permissions->map(fn (FolderPermissionType $p) => $p->label())->implode('・'),
                'inherited' => (bool) $r->is_inherited,
            ])
            ->values();

        return ['rows' => $rows->take(6), 'more' => max(0, $rows->count() - 6), 'total' => $rows->count()];
    }

    public function render()
    {
        $parent = $this->parentId ? Folder::find($this->parentId) : null;
        $exists = ! $this->isCreating && $this->folder->exists;
        $user = auth()->user();
        $deleteBlock = null;
        if ($exists) {
            $deleteBlock = $this->folder->children()->exists()
                ? 'ledger.folder_v2.delete_blocked_children'
                : ($this->folder->ledgerDefines()->exists() ? 'ledger.folder_v2.delete_blocked_defines' : null);
        }

        // 見出しの上の経路（スペースと、フォルダーの道筋。モック v13、R-E02）。作成は親の中に作る
        $pathNames = ($exists ? $this->folder->ancestors()->get()->push($this->folder) : ($parent ? $parent->ancestors()->get()->push($parent) : collect()))
            ->map(fn (Folder $f) => $f->isRoot() ? __('ledger.folder.root') : (string) $f->title)->implode(' / ');
        $tenantKey = tenant()?->getTenantKey();
        $fullUrl = $this->fullScreenUrl();

        $listUrl = LedgerListUrl::byFolder($this->folder->id ?? $this->parentId ?? 1);

        return view('livewire.folder.v2.folder-form-v2', [
            'confidentialityLevelOptions' => ConfidentialityLevelService::selectOptionsWithInherit('ledger.confidentiality.inherit.from_parent'),
            'confidentialityScopeOptions' => ConfidentialityLevelService::scopeOptionsWith($this->confidentialityScopes),
            'inheritedLevelLabel' => ConfidentialityLevelService::getEffectiveLevel($parent ?? new Folder)['label'],
            'access' => $this->accessRows(),
            'canDelete' => $exists && $user->can('delete', $this->folder),
            'deleteBlock' => $deleteBlock,
            'density' => app(LedgerListPreferences::class)->forUser($user)['density'],
            'listUrl' => $listUrl,
            'spaceName' => (string) (tenant()?->name ?: $tenantKey),
            'pathLabel' => $exists || ! $parent ? $pathNames : __('ledger.folder_v2.create_in', ['path' => $pathNames]),
            'fullUrl' => $fullUrl,
            'adminUrl' => $exists && $user->can('update', $this->folder) && $user->can('viewAny', Folder::class)
                // 「フォルダー権限」の欄を選んで開く（Filament v5 は欄の位置を `relation` のクエリで受け取る）
                ? route('filament.admin.resources.folders.edit', [
                    'tenant' => tenant()->getTenantKey(),
                    'record' => $this->folder->id,
                    'relation' => (string) array_search(RoleFolderPermissionRelationManager::class, FolderResource::getRelations(), true),
                ])
                : null,
        ]);
    }
}
