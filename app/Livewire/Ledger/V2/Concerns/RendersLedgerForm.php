<?php

namespace App\Livewire\Ledger\V2\Concerns;

use App\Enums\FolderPermissionType;
use App\Enums\WorkflowStatus;
use App\Helpers\LedgerDefineBackgroundImageUrlHelper;
use App\Livewire\Ledger\V2\IndexManager;
use App\Models\AttachedFile;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\Ledger;
use App\Policies\LedgerDefinePolicy;
use App\Rules\UniqueAutoNumber;
use App\Services\ConfidentialityLevelService;
use App\Services\Ledger\FormAttachmentPresenter;
use App\Services\Ledger\FormSaveSummary;
use App\Services\Ledger\LedgerDiffProcessor;
use App\Services\Ledger\LedgerImportActivityService;
use App\Services\Ledger\LedgerListPreferences;
use App\Services\Ledger\RecordDisplayName;
use App\Services\LedgerDefine\ReferencePdfPages;
use App\Services\NumberingService;
use App\Services\TenantAccessService;
use App\Services\UserService;
use App\Support\CheckboxValue;
use App\Support\LedgerListUrl;
use Fruitcake\LaravelDebugbar\Facades\Debugbar;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * 台帳フォーム再設計（#521）の新しいフォームの共有処理。作成（FormCreate）と編集（FormEdit）が使う。
 *
 * 保存、検証、添付、担当者の選択は継承元（CreateColumn / ModifyColumn）の処理をそのまま通す。
 * 入れ物（単独画面かシートか）は $inSheet だけで分け、中身の描画は 1 つのビュー（livewire.ledger.v2.form）にある。
 */
trait RendersLedgerForm
{
    /** 一覧の上のシートで開いているか。見出しと閉じ方だけが変わる（決定 17）。 */
    #[Locked]
    public bool $inSheet = false;

    /** 保存して続けて作成の途中か。シートでは success() が、閉じる代わりに開き直す。リクエストをまたがない。 */
    protected bool $continueInSheet = false;

    /** この呼び出しで、元の一覧へ「保存した」と知らせ済みか。リクエストごとに戻る（公開しない）。 */
    protected bool $storedAnnounced = false;

    /** 点検の依頼の下書き保存が版の衝突で止まった。ダイアログで上書きしても、依頼はやり直しになるので、そのことを添える。 */
    #[Locked]
    public bool $requestDroppedByConflict = false;

    /** 表示 5 段と文字の大きさ。新一覧の利用者設定を読む（§5.1）。 */
    /**
     * 編集の出発点（detail か list）。「閉じる」と依頼後の行き先に使う。URL の ?from= で渡し、ブラウザーの履歴には頼らない。
     * 行き先は、下の editReturnUrl() がサーバで作る。ここには URL を持たない（任意の URL へ飛ばせない）。
     */
    #[Url(as: 'from', history: false)]
    public string $from = '';

    public string $density = 'standard';

    public string $textSize = 'standard';

    /**
     * 画面が送っている最中の添付の件数（#527 の段階 3、計画 §5.6）。
     *
     * 件数は画面（Alpine）だけが知っており、次の保存の呼び出しに載せて届く（`$wire.$set(…, false)` は往復を足さない）。
     * ボタンの無効をすり抜けた保存（二重押し、将来のキーボード操作）を、サーバ側でも止めるための値で、
     * 認可の根拠ではない。クライアントが書き換えられるので、`haltBeforeSave` が拒むだけにとどめる。
     */
    public int $uploadingCount = 0;

    /**
     * いま開いている保存前の確認の種類（`save` `draft` `request` `pending`。空は「今の状態の保存」）。
     * クライアントが書き換えられるので、確定のたびに `allowedConfirmActions()` で確かめる。
     */
    public string $confirmAction = '';

    /**
     * 点検の依頼（`request`）の確認で選んだ担当者（#527 の段階 2b）。`WorkflowAssigneeSelect` と束縛する。
     * クライアントが書き換えられるので、確定のたびに `assigneeProblem()` で確かめる。
     */
    public ?int $requestAssigneeId = null;

    /**
     * 採番が重なって振り直したとき、確認の中に出す知らせ（#527 の決定 20）。確認を開くたびに消す。
     */
    public ?string $autoNumberNotice = null;

    /** 点検の依頼に添える、担当者へのコメント（任意）。 */
    public ?string $requestComment = null;

    /**
     * 記録のテナントに利用者が属しているかを確かめる。属していなければ 403。
     *
     * シートは /livewire/update から部品を mount するので、InitializeTenancyByPath と
     * EnsureAuthenticatedUserHasCurrentTenantAccess を通らない（#352）。中間処理と同じ判定をここで行う。
     * シートでは、一覧のテナント（$expectedTenantId）と記録のテナントが違うときも開かない（404）。
     */
    protected function assertTenantAccess(string $recordTenantId, ?string $expectedTenantId): void
    {
        abort_if($expectedTenantId !== null && $expectedTenantId !== $recordTenantId, 404);

        $user = auth()->user();
        $hasAccess = $user !== null && app(TenantAccessService::class)
            ->getAccessibleTenants($user)
            ->contains(fn ($tenant): bool => $tenant->getTenantKey() === $recordTenantId);
        abort_unless($hasAccess, 403);
    }

    protected function initForm(bool $inSheet): void
    {
        // Debugbar が下端の保存バーを覆うため、新しいフォームでは切る（F3 の試作と同じ。#510）。
        if (class_exists(Debugbar::class)) {
            Debugbar::disable();
        }

        // チェックボックスの入力部品は、選んだ表示名の並びを持つ。読み込んだ値や事前入力が対応表（{"a": true}）なら並びに直す（#564）。
        foreach ($this->ledgerDefineRecord->column_define ?? [] as $column) {
            if ($column->type === 'chk' && isset($this->content[$column->id])) {
                $this->content[$column->id] = CheckboxValue::labels($this->content[$column->id]);
            }
        }

        $this->inSheet = $inSheet;
        $prefs = app(LedgerListPreferences::class)->forUser(auth()->user());
        $this->density = $prefs['density'];
        $this->textSize = $prefs['text_size'];
    }

    /**
     * 入力欄の wire:model の修飾子。項目は離れたときに送り、select、radio、checkbox は change で送る。
     *
     * Livewire 4 の `.blur` と `.change` は、画面側の値を写す時機だけを決め、サーバへは送らない。
     * 送るには `.live` の後ろに置く（`wire:model.live.blur`）。livewire.esm.js の shouldSendNetwork が isLive で決まる（4.4.7）。
     * 打鍵ごとの `.live` は、数値 1 つで 5 回の往復を生むので使わない（F3 の §8.1）。
     */
    public function wireModelFor(string $kind): string
    {
        return in_array($kind, ['select', 'radio', 'checkbox'], true) ? 'wire:model.live.change' : 'wire:model.live.blur';
    }

    /**
     * 項目の更新のあと、前後ともエラーの無い往復では描き直しを省く（F3 の §8.1。応答は 400KB から 13KB になった）。
     * 省いた往復では、進捗と目次の件数がサーバの描画では変わらない。F5 で画面側（Alpine）で数える。
     */
    protected function skipRenderIfQuiet(string $propertyName, bool $hadError): void
    {
        // 項目（content.*）の更新だけ。表示や文字の設定の更新は、画面を描き直す。
        if (str_starts_with($propertyName, 'content.') && ! $hadError && ! isset($this->validationErrors[$propertyName])) {
            $this->skipRender();
        }
    }

    /**
     * 点検待ちと承認待ちのときだけ「作成中に戻る」保存として扱う。
     *
     * 承認済みは編集できない（negative-boundaries P1 UC1、P2 UC1）。
     */
    public function isPendingWorkflowStatus(): bool
    {
        return in_array($this->ledgerRecord?->status, [
            WorkflowStatus::PENDING_INSPECTION,
            WorkflowStatus::PENDING_APPROVAL,
        ], true);
    }

    /**
     * アップロード中の添付があれば、どの保存も拒む（旧の確認より先に見る）。
     *
     * 送っている最中のファイルは、保存の時点でまだ記録に入らない。黙って保存すると、添付が付いたつもりの記録ができる。
     * 版の衝突と取り込みの確認は、旧のクラスの `haltBeforeSave` が持つので、続けて呼ぶ。
     */
    protected function haltBeforeSave(string $action): bool
    {
        if ($this->uploadingCount > 0) {
            $this->error(__('ledger.form_v2.save_blocked_uploading', ['count' => $this->uploadingCount]));

            return true;
        }

        return parent::haltBeforeSave($action);
    }

    /**
     * 作成者以外が直すときは「代理の編集」として扱う（SC4、PUCS §2.3 UC1）。
     *
     * 履歴は実行者の名前で残る（`Auth::id()` を渡す）。代理のときだけ、修正の理由を必須にする。
     * 本人の編集では任意のまま。正本 `WorkFlow.md` §3 が「任意推奨」で、
     * 1 項目の誤記直しを止めないため（SC3）。
     */
    public function isProxyEdit(): bool
    {
        return $this->ledgerRecord !== null
            && (int) $this->ledgerRecord->creator_id !== (int) Auth::id();
    }

    /**
     * 今の状態と画面で、確認を出せる保存の種類（計画 §5.5、決定 21）。
     *
     * - `save`: ワークフローの無い台帳の保存（作成も編集も）
     * - `draft`: 作成中の保存。ふだんは確認を出さず、取り込みの実行中と代理の編集のときだけ出す
     * - `continue`: 作成だけ。保存してから、同じ台帳の空の作成画面を開く（ワークフローがあれば作成中で保存する）
     * - `request`: 作成中（または新規）から点検を依頼する。担当者の選択を確認に含め、下書き保存と依頼を 1 回の確定でつなぐ
     * - `pending`: 点検待ちと承認待ちの保存。作成中に戻る
     *
     * 承認済みは空。確認を開いている間に状態が変わると、確定のときに「許す種類」から外れ、黙らず伝える。
     * 種類は公開プロパティ（クライアントが書き換えられる）なので、確定のたびにここで確かめる。
     *
     * @return list<string>
     */
    protected function allowedConfirmActions(): array
    {
        $workflow = (bool) $this->ledgerDefineRecord?->workflow_enabled;
        if (! $workflow) {
            if ($this->ledgerRecord === null) {
                return ['save', 'continue'];
            }

            return $this->ledgerRecord->isLocked() ? [] : ['save'];
        }

        if ($this->ledgerRecord === null) {
            return ['draft', 'request', 'continue'];
        }

        return match ($this->ledgerRecord->status) {
            WorkflowStatus::DRAFT => ['draft', 'request'],
            WorkflowStatus::NONE => ['draft'],
            WorkflowStatus::PENDING_INSPECTION, WorkflowStatus::PENDING_APPROVAL => ['pending'],
            default => [],
        };
    }

    /** 種類を指定しない入口（旧の「保存」）は、今の状態の保存へ振り分ける。 */
    protected function defaultConfirmAction(): string
    {
        $workflow = (bool) $this->ledgerDefineRecord?->workflow_enabled;

        return match (true) {
            ! $workflow => 'save',
            $this->isPendingWorkflowStatus() => 'pending',
            default => 'draft',
        };
    }

    /** 旧の経路（版の衝突の上書き）が `confirmingEdit` だけを立てたときも、確認は種類を持つ。 */
    public function currentConfirmAction(): string
    {
        return $this->confirmAction !== '' ? $this->confirmAction : $this->defaultConfirmAction();
    }

    /**
     * いまの利用者が、この保存をしてよいか（編集は更新権限、作成は作成権限）。
     *
     * 公開プロパティも `/livewire/update` も、mount の検査を通らない。確認を出さない下書き保存の近道も含め、
     * 保存の入口のたびに確かめる（レビュー #527 の指摘 1。開発規約 の「Livewire の表示制御プロパティを認可の根拠にしない」）。
     */
    protected function canSaveNow(): bool
    {
        if ($this->ledgerRecord !== null) {
            return ! Gate::denies('update', $this->ledgerRecord);
        }

        return $this->ledgerDefineRecord !== null
            && app(LedgerDefinePolicy::class)->ledgerCreate(Auth::user(), $this->ledgerDefineRecord);
    }

    /** 確認を閉じたら（Esc、背景の押下、戻る）、種類も捨てる。古い種類が、次に旧の経路が開く確認へ残らないように。 */
    public function updatedConfirmingEdit(bool $value): void
    {
        if (! $value) {
            $this->confirmAction = '';
            $this->requestAssigneeId = null;
            $this->requestComment = null;
            $this->autoNumberNotice = null;
        }
    }

    /**
     * 選んだ担当者を点検者にしてよいかを確かめ、だめなら理由の文言を返す（よければ null）。
     *
     * 候補の絞り込みは `WorkflowAssigneeSelect` が行うが、選択は公開プロパティ（クライアントが書き換えられる）で届く。
     * 候補に出す元と同じ根拠（フォルダの点検の権限、またはフォルダが指定する点検のロール）で、サーバ側でも確かめる。
     */
    protected function assigneeProblem(): ?string
    {
        if ($this->requestAssigneeId === null) {
            return __('ledger.form_v2.confirm_assignee_required');
        }

        $folder = Folder::find($this->ledgerDefineRecord?->folder_id);
        $eligible = $folder !== null && (
            app(UserService::class)->getUsersWithFolderPermission($folder, FolderPermissionType::INSPECT, '', $this->requestAssigneeId)
                ->isNotEmpty()
            || $folder->requiredInspectorRoles->contains(
                fn ($role) => $role->users()->whereKey($this->requestAssigneeId)->exists()
            )
        );

        return $eligible ? null : __('ledger.form_v2.confirm_assignee_invalid');
    }

    /**
     * 作成の保存のとき、重なった採番を次の番号へ振り直す（#527 の決定 20、N14）。
     *
     * 画面を開いたときの「次の番号」は初期値にすぎず、保存までに別の人が同じ番号で保存することがある。
     * 重なったときは、黙って保存せず、振り直した番号を確認の中で知らせ、確かめてからもう一度確定してもらう。
     * 作成だけ（編集は自分の番号を持つ）。重なりの判定は、保存の検証と同じ `UniqueAutoNumber`。
     *
     * @return bool 振り直したか（true なら保存せずに止める）
     */
    protected function reassignDuplicateAutoNumbers(): bool
    {
        if ($this->ledgerRecord !== null) {
            return false;
        }

        $notes = [];
        foreach ($this->ledgerDefineRecord->column_define as $column) {
            if ($column->type !== 'auto_number' || ! $column->unique) {
                continue;
            }
            $current = $this->content[$column->id] ?? null;
            if (! (new UniqueAutoNumber((int) $this->ledgerDefineId, $column, null))->isDuplicate($current)) {
                continue;
            }
            $next = app(NumberingService::class)->getNextNumber($column, (int) $this->ledgerDefineId);
            $this->content[$column->id] = $next;
            $notes[] = __('ledger.form_v2.autonumber_reassigned', ['name' => $column->name, 'old' => $current, 'new' => $next]);
        }

        $this->autoNumberNotice = $notes === [] ? null : implode("\n", $notes);

        return $notes !== [];
    }

    /**
     * 保存して続けて作成の確定（#527 の段階 4、決定 4 と 15）。作成だけ。
     *
     * ワークフローがあれば作成中で保存し、なければ保存して、同じ台帳の空の作成画面を開く。
     * 空の画面は開き直しなので、次の採番も取り直される。
     */
    protected function saveAndContinue(): void
    {
        // シートの中では、閉じずに空の作成フォームへ開き直す（success() が受ける。#530 F8 S6）。
        $this->continueInSheet = true;
        $createUrl = route('ledger.create', ['tenant' => $this->tenantId, 'ledgerDefineId' => $this->ledgerDefineId]);

        if ($this->ledgerDefineRecord->workflow_enabled) {
            $this->draftWritten = false;
            $this->saveDraft();
            if ($this->draftWritten) {
                $this->success(__('ledger.form_v2.saved_continue'), redirectTo: $createUrl);
            }

            return;
        }

        $this->redirectAfterSave = $createUrl;
        $this->saveDirectly();
    }

    /**
     * 点検の依頼の確定: 下書き保存と点検の依頼を、続けて 1 回で行う（旧の requestInspection は 2 つに分けた）。
     *
     * 下書き保存が書けなかった（検証、衝突、取り込みの確認）なら、依頼はしない。
     * 依頼だけが失敗したときは、下書きは保存済みのまま、画面に留まる（担当者を選び直して、もう一度依頼できる）。
     */
    protected function saveDraftAndRequestInspection(int $assigneeId, ?string $comment): void
    {
        $this->draftWritten = false;
        $this->requestDroppedByConflict = false;
        $this->saveDraft();

        if (! $this->draftWritten || $this->ledgerId === null) {
            $this->requestDroppedByConflict = $this->showEditConflict;

            return;
        }

        try {
            $result = $this->workflowService->requestInspection($this->ledgerId, (int) Auth::id(), $assigneeId, $comment);
            $this->afterLedgerWritten($result, wroteContent: false); // 遷移で版が進むため、続けて保存しても衝突にしない
            $this->ledgerRecord = $result;
            $this->success(
                __('ledger.workflow.inspection_requested_message'),
                redirectTo: $this->editReturnUrl() ?? route('ledger.show', ['tenant' => $this->tenantId, 'ledgerId' => $this->ledgerId])
            );
        } catch (\Throwable $e) {
            Log::error('Inspection request failed after draft save: '.$e->getMessage());
            // 下書きは書けている。何が残ったかを伝える（#527 の N7）。
            $this->error(__('ledger.form_v2.request_failed_saved'));
        }
    }

    /**
     * 失敗のトースト。保存の途中の予期せぬ失敗は、旧の画面と同じ汎用の文で届く。
     * 新しい画面では、入力が端末に残っていることと、もう一度できることを添える（モックの「保存の結果」、PM-H15）。
     * 汎用の文だけを置き換える。理由のある失敗（権限、検証、衝突）の文は、そのまま出す。
     */
    public function error(
        string $title,
        ?string $description = null,
        ?string $position = null,
        string $icon = 'o-x-circle',
        string $css = 'alert-error',
        int $timeout = 3000,
        ?string $redirectTo = null,
        bool $noProgress = false,
        ?string $progressClass = null,
    ) {
        if ($title === __('messages.error.generic')) {
            $title = __('ledger.form_v2.save_failed_kept');
            $timeout = max($timeout, 6000);
        }

        return parent::error($title, $description, $position, $icon, $css, $timeout, $redirectTo, $noProgress, $progressClass);
    }

    /** 内容の検証だけ（添付や理由は別）。保存の入口と同じ規則で、誤りは画面の表示に反映して投げ直す。 */
    protected function validateContentBeforeConfirm(): void
    {
        $contentRules = array_filter(
            $this->rules(),
            fn ($key) => str_starts_with($key, 'content.'),
            ARRAY_FILTER_USE_KEY
        );
        try {
            $this->validate($contentRules);
        } catch (ValidationException $e) {
            $this->updateValidationState($e->errors());
            throw $e;
        }
    }

    /**
     * 保存前の確認 1 枚を開く（#527 の段階 2、計画 §5.5）。
     *
     * 保存の入口をここに集める。内容の検証が通ってから確認を開く（モックの `tryAction` と同じ）。
     * 取り込みの実行中は、同じ 1 枚に注意を載せる。`activeImportId` は mount のときにしか入らない
     * （ModifyColumn:109）ので、開いてから始まった取り込みを見落とさないよう、ここで引き直す
     * （コードレビュー #527 の F1）。
     * 下書き保存は画面に留まりあとで直せるので、取り込み中と代理の編集でなければ、確認を出さずに保存する。
     */
    public function openSaveConfirm(string $action = ''): void
    {
        $this->requestDroppedByConflict = false;

        if (! $this->canSaveNow()) {
            $this->error(__('messages.error.unauthorized'));

            return;
        }

        $action = $action !== '' ? $action : $this->defaultConfirmAction();

        // 種類はクライアントから渡る。今の状態で許す種類だけを通す。
        if (! in_array($action, $this->allowedConfirmActions(), true)) {
            if ($this->ledgerRecord?->isLocked()) {
                $this->error(__('ledger.workflow.cannot_edit_approved'));
            }

            return;
        }

        // アップロード中は確認も開かない（開いても、確定で拒まれる）
        if ($this->uploadingCount > 0) {
            $this->error(__('ledger.form_v2.save_blocked_uploading', ['count' => $this->uploadingCount]));

            return;
        }

        $this->resetValidation(['editReason', 'requestAssigneeId']);
        $this->requestAssigneeId = null;
        $this->requestComment = null;
        $this->autoNumberNotice = null;

        if (isset($this->ledgerDefineId)) {
            $this->activeImportId = app(LedgerImportActivityService::class)
                ->activeRunFor((int) $this->ledgerDefineId)?->id;
        }

        // 重なった採番は、検証（重複は誤り）にかかる前に振り直す。知らせは確認の中に出す（決定 20）。
        $reassigned = $this->reassignDuplicateAutoNumbers();

        if ($action !== 'draft') {
            $this->validateContentBeforeConfirm();
        }

        if ($action === 'draft' && ! $reassigned && ! $this->activeImportId && ! $this->isProxyEdit()) {
            // 理由の欄を出さない保存に、書き換えた理由を載せない
            $this->editReason = null;
            $this->saveDraft();

            return;
        }

        $this->confirmAction = $action;
        $this->confirmingEdit = true;
    }

    /**
     * 確認に載せるもの（保存後の状態、変更の一覧、入力した値、理由の欄の出し方）。表示のためだけで、何も書かない。
     *
     * 変更の一覧は、今の画面の値と、保存済みの記録（開き直せば出る値）を比べる。
     * 「空」の規則は履歴タブの差分と同じ（`FormSaveSummary`）。
     *
     * @return array<string, mixed>
     */
    public function confirmSummary(): array
    {
        $action = $this->currentConfirmAction();
        $edit = $this->ledgerRecord !== null;
        $proxy = $this->isProxyEdit();
        $reasonShown = $action === 'pending' || ($action === 'draft' && $proxy);

        $columns = collect($this->ledgerDefineRecord->column_define)->reject(fn ($c) => $c->isHidden())->values();
        $summary = new FormSaveSummary($columns);

        $original = $edit
            ? $this->ledgerDefineRecord->normalizeByColumnDefine($this->ledgerRecord->content ?? [])
            : [];

        $rows = [];
        $filled = [];
        if ($edit) {
            $rows = $summary->changes($original, $this->content, $this->fileDeltas($columns, $original));
        } else {
            $filled = $summary->filled($this->content, $this->newFileCounts($columns));
        }

        // 版は、内容が変わるときだけ上がる（WorkflowService::saveDraft と saveEditedRecord）。変更が無ければ現行版のまま。
        $version = ((int) ($this->ledgerRecord?->version ?? 0)) + ($edit && $rows === [] ? 0 : 1); // @phpstan-ignore nullsafe.neverNull (作成側では ledgerRecord が null になる)

        $required = $columns->filter(fn ($c) => (bool) $c->required);
        $requiredDone = $required->filter(function ($c) {
            $v = $this->content[$c->id] ?? null;

            return app(LedgerDiffProcessor::class)->normalizeEmptyValue($v) !== null;
        })->count();

        [$label, $icon] = match ($action) {
            'pending' => [__('ledger.form_v2.confirm_ok_pending'), 'o-arrow-uturn-left'],
            'draft' => [__('ledger.form_v2.confirm_ok_draft'), 'o-document-arrow-down'],
            'request' => [__('ledger.form_v2.confirm_ok_request'), 'o-paper-airplane'],
            'continue' => [__('ledger.form_v2.confirm_ok_continue'), 'o-plus'],
            default => [__('ledger.form_v2.confirm_ok_save'), 'o-check'],
        };

        return [
            'action' => $action,
            'after' => match (true) {
                $action === 'pending' => __('ledger.form_v2.confirm_after_pending', ['version' => $version]),
                $action === 'request' => __('ledger.form_v2.confirm_after_request'),
                $action === 'continue' => __($this->ledgerDefineRecord->workflow_enabled
                    ? 'ledger.form_v2.confirm_after_continue_draft'
                    : 'ledger.form_v2.confirm_after_continue_save'),
                $action === 'draft' && $edit => __('ledger.form_v2.confirm_after_draft_edit', ['version' => $version]),
                $action === 'draft' => __('ledger.form_v2.confirm_after_draft_create'),
                $edit => __('ledger.form_v2.confirm_after_save_edit', ['version' => $version]),
                default => __('ledger.form_v2.confirm_after_save_create'),
            },
            'edit' => $edit,
            'changes' => $rows,
            'filled' => $filled,
            'requiredTotal' => $required->count(),
            'requiredDone' => $requiredDone,
            'fileCount' => array_sum($this->newFileCounts($columns)),
            'proxy' => $proxy,
            'returnsToDraft' => $action === 'pending',
            'assigneeShown' => $action === 'request',
            'canContinue' => $this->ledgerRecord === null && ! in_array($action, ['draft', 'continue'], true)
                && in_array('continue', $this->allowedConfirmActions(), true),
            'reasonShown' => $reasonShown,
            'reasonRequired' => $reasonShown && $proxy,
            'label' => $label,
            'icon' => $icon,
        ];
    }

    /**
     * 添付の列ごとの差（開いたときの件数と、足す名前と外す名前）。
     *
     * @param  Collection<int, ColumnDefine>  $columns
     * @param  array<int, mixed>  $original
     * @return array<int, array{before: int, added: list<string>, removed: list<string>}>
     */
    protected function fileDeltas($columns, array $original): array
    {
        $deltas = [];
        foreach ($columns->where('type', 'files') as $column) {
            $id = (int) $column->id;
            $saved = is_array($original[$id] ?? null) ? $original[$id] : [];
            $gone = $this->deletedContent[$id] ?? [];

            $deltas[$id] = [
                'before' => count($saved),
                'added' => $this->newFileNames($id),
                'removed' => array_values(array_map(
                    fn ($hash) => (string) ($saved[$hash] ?? $hash),
                    array_filter($gone, fn ($hash) => array_key_exists($hash, $saved))
                )),
            ];
        }

        return $deltas;
    }

    /** @return list<string> */
    protected function newFileNames(int $columnId): array
    {
        $names = [];
        foreach ((array) ($this->content[$columnId] ?? []) as $key => $file) {
            if ($file instanceof TemporaryUploadedFile) {
                $names[] = $file->getClientOriginalName();
            }
        }

        return $names;
    }

    /**
     * 作成の確認で数える添付（まだ保存されていないので、アップロード済みの一時ファイル）。
     *
     * @param  Collection<int, ColumnDefine>  $columns
     * @return array<int, int>
     */
    protected function newFileCounts($columns): array
    {
        $counts = [];
        foreach ($columns->where('type', 'files') as $column) {
            $counts[(int) $column->id] = count($this->newFileNames((int) $column->id));
        }

        return $counts;
    }

    /**
     * 保存前の確認 1 枚の「確定」（#527 の N1 と段階 2、計画 §5.5）。
     *
     * 既存の確認（点検待ちと承認待ちの編集理由、取り込みの実行中の保存）を、この 1 枚にまとめている。
     * 取り込みの確認は、この 1 枚を出している間に済ませておく。
     * haltBeforeSave が 2 枚目の確認を出さないよう、実行前に「確認した」と見せる。
     */
    public function runConfirmedSave(): void
    {
        $this->requestDroppedByConflict = false;

        // 公開プロパティはクライアントから書き換えられるので、保存の資格はここで確かめる
        // （`/livewire/update` はコントローラの権限検査を通らない。開発規約 の「Livewire の表示制御プロパティを認可の根拠にしない」）。
        if (! $this->canSaveNow()) {
            $this->error(__('messages.error.unauthorized'));

            return;
        }

        // 確認を開いている間に、別の人が承認したり差し戻したりしたなら、黙って何もしないで終わらせない。
        $action = $this->currentConfirmAction();
        if (! in_array($action, $this->allowedConfirmActions(), true)) {
            $this->confirmingEdit = false;
            $this->confirmAction = '';
            $this->error(__('ledger.form_v2.confirm_stale'));

            return;
        }

        if ($this->uploadingCount > 0) {
            $this->error(__('ledger.form_v2.save_blocked_uploading', ['count' => $this->uploadingCount]));

            return;
        }

        // 代理の編集は、次の確認者に伝わる理由を必須にする（本人の編集は任意）。理由の欄を出す保存だけ。
        // 止めるのはこの確認の確定だけ。旧画面と共有する保存の処理は理由を求めない。
        // 版の衝突から上書きを選んだ経路は、確定の前にここを通っているので同じ。
        $summary = $this->confirmSummary();
        if (! $summary['reasonShown']) {
            // 理由の欄を出さない保存に、書き換えた理由を載せない（履歴に残る理由は、欄を出した保存だけ）
            $this->editReason = null;
        }
        if ($summary['reasonRequired'] && trim((string) $this->editReason) === '') {
            $this->addError('editReason', __('ledger.form_v2.reason_required'));

            return;
        }

        // 点検の依頼は、担当者の選択が必須（クライアントが書き換えられるので、権限もここで確かめる）。
        if ($action === 'request' && ($problem = $this->assigneeProblem()) !== null) {
            $this->addError('requestAssigneeId', $problem);

            return;
        }

        // 採番が、開いているあいだに別の人の保存と重なったなら、次の番号へ振り直して、確認に知らせる。保存は確かめてから。
        if ($this->reassignDuplicateAutoNumbers()) {
            return;
        }

        // 開くあいだに別の取り込みが始まったなら、注意を出し直す。一度しか確認させない。
        if (isset($this->ledgerDefineId)) {
            $run = app(LedgerImportActivityService::class)->activeRunFor((int) $this->ledgerDefineId);
            if ($run !== null && $run->id !== $this->activeImportId) {
                $this->activeImportId = $run->id;

                return;
            }
        }

        // 閉じてから保存する。保存が検証や衝突で止まっても、確認が結果の表示を覆わない。
        $assigneeId = $this->requestAssigneeId;
        $comment = trim((string) $this->requestComment) !== '' ? trim((string) $this->requestComment) : null;
        $this->confirmingEdit = false;
        $this->confirmAction = '';
        $this->requestAssigneeId = null;
        $this->requestComment = null;
        $this->importConfirmedThisRequest = true;

        try {
            match ($action) {
                'request' => $this->saveDraftAndRequestInspection((int) $assigneeId, $comment),
                'continue' => $this->saveAndContinue(),
                'pending' => $this->saveChangesAndReturnToDraft(), // @phpstan-ignore method.notFound (編集側の ModifyColumn だけが持つ。作成側は 'pending' を出さない)
                'draft' => $this->saveDraft(),
                'save' => $this->saveDirectly(),
                default => null,
            };

            // 作成中へ戻す保存は、遷移先を持たない（今の画面に留まる）。シートでは、書けたなら閉じる。
            if ($action === 'pending' && $this->inSheet && $this->storedAnnounced) {
                $this->closeSheetAfterSave();
            }
        } finally {
            $this->importConfirmedThisRequest = false;
        }
    }

    /**
     * 狭い幅の確認にある「保存して続けて作成」（保存バーに置けないので、確認の中に置く。決定 15）。
     * 種類を差し替えて、そのまま確定する。許す種類かどうかは `runConfirmedSave` が確かめる。
     */
    public function continueFromConfirm(): void
    {
        if (! in_array('continue', $this->allowedConfirmActions(), true)) {
            return;
        }

        $this->confirmAction = 'continue';
        $this->runConfirmedSave();
    }

    /**
     * 保存前の確認 1 枚の「やめる」。何も保存しない。
     *
     * 取り込みの確認が残っていると、次の保存でまた出てしまうため、まとめて消す。
     */
    public function cancelSaveConfirm(): void
    {
        $this->resetValidation(['editReason', 'requestAssigneeId']);
        $this->confirmAction = '';
        $this->requestAssigneeId = null;
        $this->requestComment = null;
        $this->autoNumberNotice = null;
        $this->confirmingEdit = false;
        $this->cancelImportConfirm();
    }

    /**
     * 保存で記録を書いたあと、画面の添付の一覧へ知らせる。
     *
     * 追加した添付は、保存で初めて AttachedFile の行（状態と追加者）を持つ。保存のあとも画面に残る保存（下書き）では、
     * 一覧の「保存前」の行を、保存済みの行へ入れ替える必要がある。イベントはこの往復のあとに届くので、
     * 画面が取り直す時点で、保存の中の AttachedFile の作成は終わっている。
     */
    protected function afterLedgerWritten(?Ledger $ledger, bool $wroteContent = true): void
    {
        parent::afterLedgerWritten($ledger, $wroteContent);

        $this->announceLedgerStored($ledger);

        if ($ledger !== null && $wroteContent) {
            // 引数名を component にすると、Livewire が宛先の部品として扱う。
            $this->dispatch('ll-attachments-saved', formId: $this->getId());
        }
    }

    /**
     * 記録が書けたことを、開いた元の一覧へ知らせる（#530 F8 S3、PM-H14）。合図だけで、表示するデータは運ばない。
     *
     * シートの中: 同じ画面の一覧（IndexManager の #[On('ledgerStored')]）へ Livewire のイベントで送る。
     * 単独画面: 別タブの一覧へ BroadcastChannel で送る（画面遷移の前に投げる。無いブラウザでは何もしない）。
     * 1 回の呼び出しで複数回書いても（下書き保存と点検の依頼）、知らせは 1 回。
     */
    protected function announceLedgerStored(?Ledger $ledger): void
    {
        if ($ledger === null || $this->storedAnnounced) {
            return;
        }
        $this->storedAnnounced = true;

        if ($this->inSheet) {
            $this->dispatch('ledgerStored', ledgerId: $ledger->id, tenantId: $this->tenantId);

            return;
        }

        $this->js(sprintf(
            'window.llLedgerStored && window.llLedgerStored.post(%s, %d)',
            json_encode((string) $this->tenantId, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP),
            $ledger->id,
        ));
    }

    /**
     * シートの保存が済んだので閉じる（ホストの @ll-form-sheet-leave.window が受ける）。画面遷移はしない。
     */
    protected function closeSheetAfterSave(): void
    {
        $this->dispatch('ll-form-sheet-leave');
    }

    /**
     * シートの保存は画面遷移をしない。遷移先の指定（詳細画面、続けて作成の空の画面）は捨て、シートを閉じる。
     * 単独画面は今の行き先のまま。
     */
    public function success(
        string $title,
        ?string $description = null,
        ?string $position = null,
        string $icon = 'o-check-circle',
        string $css = 'alert-success',
        int $timeout = 3000,
        ?string $redirectTo = null,
        bool $noProgress = false,
        ?string $progressClass = null,
    ) {
        if ($this->inSheet && $redirectTo !== null) {
            $redirectTo = null;
            if ($this->continueInSheet) {
                // 値は持ち越さない。ホストが新しい作成フォームを置き直す（§2-11）。
                $this->dispatch('ll-form-sheet-reopen');
            } else {
                $this->closeSheetAfterSave();
            }
        }

        return parent::success($title, $description, $position, $icon, $css, $timeout, $redirectTo, $noProgress, $progressClass);
    }

    /**
     * 添付の列の、保存済みの行（モック v1.4 の一覧の元）。編集だけ。作成は空。
     * 今回の追加（アップロード中を含む）は、画面側の FilePond のイベントから描く。
     *
     * @return array<int, array<string, mixed>>
     */
    public function formAttachmentRows(int $columnId): array
    {
        $ledgerId = $this->ledgerRecord?->id;
        // アップロード中の整数キーが混じっても、ハッシュ名（文字列）だけで引く。
        $saved = is_array($this->content[$columnId] ?? null)
            ? array_filter($this->content[$columnId], fn ($name, $hash) => is_string($hash), ARRAY_FILTER_USE_BOTH)
            : [];

        if (! $ledgerId || $saved === []) {
            return [];
        }

        $files = AttachedFile::query()
            ->where('ledger_id', $ledgerId)
            ->whereIn('hashedbasename', array_keys($saved))
            ->with('creator')
            ->get()
            ->keyBy('hashedbasename');

        $rows = [];
        foreach ($saved as $hash => $name) {
            $file = $files->get($hash);
            if ($file) {
                $rows[] = FormAttachmentPresenter::row($file, (string) $name, $this->tenantId ?? null);
            }
        }

        return $rows;
    }

    /**
     * 外す予定にした保存済みの添付を、外すのをやめる（保存するまでは何も確定していない）。
     *
     * 外す操作（handleFileRemoval）は deletedContent に積むだけで、論理削除は保存の時に行う。ここはその積みを戻す。
     * 渡されたハッシュ名は、このレコードが今持つ添付に限る。
     */
    public function cancelFileRemoval(int $columnId, string $hashedBasename): void
    {
        $column = collect($this->ledgerDefineRecord->column_define)->firstWhere('id', $columnId);

        if (! $column || ! isset($this->ledgerRecord->content[$columnId][$hashedBasename])) {
            return;
        }

        $this->deletedContent[$columnId] = array_values(array_diff($this->deletedContent[$columnId] ?? [], [$hashedBasename])); // @phpstan-ignore property.notFound (編集側の ModifyColumn だけが持つ)
        $this->updateColumnFiles($column); // @phpstan-ignore method.notFound (同上)
        $this->updateContentStatusLabel($column, true);
    }

    /**
     * 処理の状態を追いかける（画面が一定の間隔で呼ぶ）。このレコードの添付だけを返す。
     * Livewire のアクションは直接呼べるので、渡された ID はこのレコードに属するものだけに絞る。
     *
     * @param  array<int, int|string>  $attachmentIds
     * @return array<int, array<string, mixed>>
     */
    public function refreshAttachmentStates(array $attachmentIds): array
    {
        $ledgerId = $this->ledgerRecord?->id;
        $ids = array_slice(array_values(array_filter(array_map('intval', $attachmentIds))), 0, 200);

        if (! $ledgerId || $ids === []) {
            return [];
        }

        return AttachedFile::query()
            ->where('ledger_id', $ledgerId)
            ->whereIn('id', $ids)
            ->get()
            ->mapWithKeys(fn (AttachedFile $file): array => [$file->id => FormAttachmentPresenter::state($file, $this->tenantId ?? null)])
            ->all();
    }

    /**
     * 失敗した添付の処理をやり直す。このレコードの添付で、編集の権限があるときだけ。
     *
     * @return array<string, mixed>|null やり直したあとの状態。やり直せなければ null
     */
    public function retryAttachment(int $attachmentId): ?array
    {
        // 絞り込みは、開いた記録（ledgerRecord）で行う。公開プロパティの値は信用しない。
        $ledgerId = $this->ledgerRecord?->id;
        $file = $ledgerId ? AttachedFile::query()->where('ledger_id', $ledgerId)->where('id', $attachmentId)->first() : null;

        // 失敗した添付だけをやり直す。画面は失敗のときしか出さないが、サーバも見る（完了済みを再処理に戻させない）。
        if (! $file || FormAttachmentPresenter::groupOf($file->status) !== FormAttachmentPresenter::GROUP_ERROR || Gate::denies('update', $this->ledgerRecord)) {
            $this->error(__('ledger.uploadedFile.retry_failed'));

            return null;
        }

        try {
            $file->retryProcessing();
        } catch (\Throwable $e) {
            report($e);
            $this->error(__('ledger.uploadedFile.retry_failed'));

            return null;
        }

        return FormAttachmentPresenter::state($file->refresh(), $this->tenantId ?? null);
    }

    /**
     * 参考画像を持つ列の一覧（F7、計画 §2-3）。見える列のうち `file.path` を持つ列だけで、画像の無い列は含めない。
     *
     * `kind` は `image`、`pdf`（ページ画像が作り置き済み）、`pdf-pending`（`pages` が 0。サムネイルと文だけ出し、ビューアは開かない）。
     * URL は配信のコントローラへ向く（権限は `LedgerDefinePolicy::viewReference`）。画面（Alpine）へは URL だけを渡し、往復は起こさない。
     *
     * @return array<int, array{columnId: int, title: string, kind: string, thumbUrl: string, fullUrl: string, pageUrls: array<int, string>}>
     */
    protected function referenceItems(): array
    {
        $tenantId = $this->tenantId ?? tenant('id');
        $items = [];

        foreach ($this->getGroupedColumns()->flatten(1) as $column) {
            $path = data_get($column->file, 'path');
            if (empty($path)) {
                continue;
            }

            $columnId = (int) $column->id;
            $isPdf = ReferencePdfPages::isPdf($path);
            $pages = $isPdf ? (int) data_get($column->file, 'pages', 0) : 0;
            $pageUrls = LedgerDefineBackgroundImageUrlHelper::pageUrls($this->ledgerDefineId, $columnId, $pages, $tenantId);

            $items[] = [
                'columnId' => $columnId,
                'title' => (string) (data_get($column->file, 'title') ?: $column->name),
                'kind' => ! $isPdf ? 'image' : ($pages > 0 ? 'pdf' : 'pdf-pending'),
                'thumbUrl' => LedgerDefineBackgroundImageUrlHelper::thumbnailUrl($this->ledgerDefineId, $columnId, $tenantId),
                'fullUrl' => LedgerDefineBackgroundImageUrlHelper::downloadUrl($this->ledgerDefineId, $columnId, $tenantId),
                'pageUrls' => $pageUrls,
            ];
        }

        return $items;
    }

    /**
     * 編集から戻る先。出発点が一覧なら一覧（元の記録の行を ?focus= で示す）、詳細か不明ならその記録の詳細。
     * 旧の一覧へは戻さない。作成の画面には出発点が無いので null（今までどおり）。
     */
    protected function editReturnUrl(): ?string
    {
        if ($this->ledgerId === null || ! isset($this->ledgerRecord)) {
            return null;
        }

        if ($this->from === 'list') {
            return LedgerListUrl::byDefine($this->ledgerDefineRecord->id, (string) $this->tenantId, ['focus' => $this->ledgerId]);
        }

        return route('ledger.show', ['tenant' => $this->tenantId, 'ledgerId' => $this->ledgerId]);
    }

    /**
     * パンくずの最後に足す、記録の名前（詳細へのリンク）。編集の画面だけ。
     *
     * @return array{label: string, url: string}|null
     */
    protected function editRecordCrumb(): ?array
    {
        if ($this->ledgerId === null || ! isset($this->ledgerRecord)) {
            return null;
        }

        $columns = collect($this->ledgerDefineRecord->column_define)->reject(fn (ColumnDefine $column) => $column->isHidden())->values();
        $name = app(RecordDisplayName::class)->describe($this->ledgerRecord, $columns, (string) $this->ledgerDefineRecord->title);

        return ['label' => $name->text(), 'url' => route('ledger.show', ['tenant' => $this->tenantId, 'ledgerId' => $this->ledgerId])];
    }

    protected function renderForm(string $mode): View
    {
        return view('livewire.ledger.v2.form', [
            'groupedColumns' => $this->getGroupedColumns(),
            'referenceItems' => $this->referenceItems(),
            'mode' => $mode,
            'returnUrl' => $mode === 'edit' ? $this->editReturnUrl() : null,
            'recordCrumb' => $mode === 'edit' ? $this->editRecordCrumb() : null,
            'breadcrumbs' => $this->formBreadcrumbs(),
            'confidentiality' => $this->formConfidentiality(),
            'canEditConfidentiality' => (bool) auth()->user()?->can('update', $this->ledgerDefineRecord),
        ]);
    }

    /**
     * フォルダの経路（祖先から台帳定義の直上まで）。旧の CreateController / UpdateController と同じ作り。
     *
     * @return array<int, Folder>
     */
    protected function formBreadcrumbs(): array
    {
        $folderId = $this->ledgerDefineRecord->folder_id;
        $folder = $folderId ? Folder::with('ancestors')->find($folderId) : null;

        return $folder ? [...$folder->ancestors->all(), $folder] : [];
    }

    /**
     * 台帳定義の実効の機密区分。公開のときは null。
     *
     * @return array<string, mixed>|null
     */
    protected function formConfidentiality(): ?array
    {
        $level = ConfidentialityLevelService::getEffectiveLevel($this->ledgerDefineRecord);

        return $level && $level['level'] !== 'public' ? $level : null;
    }

    /** 新しいフォームは、検証の結果をトーストで重ねない（項目の棒と文、保存を試みたときの一覧で示す）。 */
    protected function quietValidation(): bool
    {
        return true;
    }

    /** 利用者メニューの「表示」。新一覧と同じ利用者設定へ保存し、フォームもその値で描く。 */
    public function updatedDensity(): void
    {
        $this->density = in_array($this->density, IndexManager::DENSITIES, true) ? $this->density : 'standard';
        app(LedgerListPreferences::class)->save(auth()->user(), ['density' => $this->density]);
    }

    /** 利用者メニューの「文字」。 */
    public function updatedTextSize(): void
    {
        $this->textSize = in_array($this->textSize, IndexManager::TEXT_SIZES, true) ? $this->textSize : 'standard';
        app(LedgerListPreferences::class)->save(auth()->user(), ['text_size' => $this->textSize]);
    }
}
