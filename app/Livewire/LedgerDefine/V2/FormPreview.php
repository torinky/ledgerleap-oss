<?php

namespace App\Livewire\LedgerDefine\V2;

use App\Livewire\Ledger\V2\Concerns\RendersLedgerForm;
use App\Livewire\Ledger\V2\FormCreate;
use App\Models\ColumnDefine;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Policies\LedgerDefinePolicy;
use App\Support\CheckboxValue;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * 台帳定義とフォルダ v2（#542 X8）の入力画面のプレビュー。台帳フォーム v2 の部品を「プレビューモード」で描く。
 *
 * プレビューは何も保存しない。保存の入口（store、saveDirectly、saveDraft、確認の確定、点検の依頼ほか）は、継承元が公開しているので
 * 全部ここで空にする。「入力内容を確認」は検証だけを行う（tryValidate）。
 * 保存していない定義は、編集の画面が同じ端末のローカルの領域で渡し（BroadcastChannel）、applyDraft で受ける。
 * 受けた列は書き込まない。この画面に載るのは、開いた人が定義を更新できる台帳だけ（mount と applyDraft の両方で確かめる）。
 * 記録を選んだときは、その記録の値を読むだけで書かない。選べる記録は LedgerPolicy::view で絞る（Q19）。
 */
class FormPreview extends FormCreate
{
    use RendersLedgerForm;

    /** 画面が送れる列の数の上限。送り主は編集の画面だが、公開の更新で誰でも書けるので縛る。 */
    private const MAX_COLUMNS = 300;

    /** プレビューで選べる記録の数。新しく作った順（Q19）。 */
    private const RECORD_LIMIT = 20;

    /** 保存していない列。編集の画面の `columns` と同じ形（列 ID をキーにした配列）。空なら保存済みの定義で描く。 */
    public array $draftColumns = [];

    public ?string $draftTitle = null;

    public ?string $draftCreateDescription = null;

    public ?string $draftListDescription = null;

    public ?string $draftDetailDescription = null;

    /** 選んでいる記録の ID。0 は新規（空）。読むだけで、書き込みには使わない。 */
    public int $recordId = 0;

    public string $recordQuery = '';

    /** 「入力内容を確認」を押したか。検証の結果を出し始める印。 */
    public bool $tried = false;

    /**
     * 選べる記録（開いたときに 1 回だけ引く）。列の変更を映す往復のたびに、記録を引き直さない。
     * クライアントが書き換えられるが、選ぶたびに selectRecord が LedgerPolicy::view で判定し直すので、ここは表示だけに使う。
     *
     * @var array<int, array{id: int, label: string}>
     */
    public array $recordChoices = [];

    #[Locked]
    public int $draftSeq = 0;

    /**
     * 最初の応答でフォームを描かず、骨組みだけを返す（単独の画面だけ。試験は描く）。
     * 描く内容（保存していない定義）は、画面が最初の合図で受け取るので、保存済みの定義で 1 度描いてから描き直す無駄をなくす。
     * 描くのは applyDraft か showSaved が呼ばれてから。
     */
    #[Locked]
    public bool $deferRender = false;

    public function mount(int $ledgerDefineId, LedgerDefinePolicy $ledgerDefinePolicy, array $prefillParams = [], bool $inSheet = false, ?string $expectedTenantId = null, bool $deferRender = false): void
    {
        $this->deferRender = $deferRender;
        $define = LedgerDefine::withoutTenancy()->findOrFail($ledgerDefineId);
        $this->assertTenantAccess((string) $define->tenant_id, $expectedTenantId);
        $this->ledgerDefineId = $ledgerDefineId;
        $this->ledgerDefineRecord = LedgerDefine::findOrFail($ledgerDefineId);
        $this->tenantId = $this->ledgerDefineRecord->tenant_id;
        $this->authorizePreview();

        $this->initPreviewContent();
        $this->recordChoices = $this->selectableRecords();
        $this->initBackgroundImages();
        $this->initRequireColumns();
        $this->initializeGroups();
        $this->initForm(false);
        $this->updateProgress();
    }

    /** 定義を更新できる人だけ。DefineEdit を開ける判定と同じ。 */
    private function authorizePreview(): void
    {
        abort_if(Gate::denies('update', $this->ledgerDefineRecord), 403);
    }

    /** 往復のたびにモデルは保存済みの定義に戻るので、未保存の列を載せ直す。 */
    public function hydrate(): void
    {
        $this->applyDraftToRecord();
    }

    /**
     * 編集の画面から届いた、保存していない定義を受ける。保存はしない。
     *
     * @param  array<int|string, array<string, mixed>>  $columns
     */
    public function applyDraft(array $columns, ?string $title = null, ?string $createDescription = null, ?string $listDescription = null, ?string $detailDescription = null): void
    {
        $this->authorizePreview();

        $clean = [];
        foreach ($columns as $column) {
            if (! isset($column['id']) || ! is_numeric($column['id'])) {
                continue;
            }
            $type = (string) ($column['type'] ?? '');
            if (! array_key_exists($type, ColumnDefine::typeLabels())) {
                continue;
            }
            $clean[(int) $column['id']] = $column;
            if (count($clean) >= self::MAX_COLUMNS) {
                break;
            }
        }

        $this->draftColumns = $clean;
        $this->draftTitle = $title !== null ? mb_substr($title, 0, 255) : null;
        $this->draftCreateDescription = $createDescription !== null ? mb_substr($createDescription, 0, 5000) : null;
        $this->draftListDescription = $listDescription !== null ? mb_substr($listDescription, 0, 5000) : null;
        $this->draftDetailDescription = $detailDescription !== null ? mb_substr($detailDescription, 0, 5000) : null;
        $this->deferRender = false;
        $this->draftSeq++;
        $this->applyDraftToRecord();
        $this->syncContentWithColumns();
        $this->initBackgroundImages();
        $this->initRequireColumns();
        $this->initializeGroups();
        $this->tried = false;
        $this->validationErrors = [];
        $this->errorsByGroup = [];
    }

    private function applyDraftToRecord(): void
    {
        if ($this->draftColumns === []) {
            return;
        }
        // 並びは列の order に従う（編集のツリーと同じ順）。列 ID をキーにした配列は、ブラウザを往復するたびに ID の昇順へ戻るので、描く直前に並べ直す。
        $ordered = $this->draftColumns;
        uasort($ordered, fn ($a, $b) => [(int) ($a['order'] ?? 0), (int) $a['id']] <=> [(int) ($b['order'] ?? 0), (int) $b['id']]);
        $this->ledgerDefineRecord->column_define = array_values($ordered);
        if ($this->draftTitle !== null) {
            $this->ledgerDefineRecord->title = $this->draftTitle;
        }
        if ($this->draftCreateDescription !== null) {
            $this->ledgerDefineRecord->create_description = $this->draftCreateDescription;
        }
        if ($this->draftListDescription !== null) {
            $this->ledgerDefineRecord->list_description = $this->draftListDescription;
        }
        if ($this->draftDetailDescription !== null) {
            $this->ledgerDefineRecord->detail_description = $this->draftDetailDescription;
        }
    }

    /** 列の追加と削除に、入力中の値を合わせる。残る列の値は保つ。 */
    private function syncContentWithColumns(): void
    {
        $defaults = $this->defaultContent();
        $next = [];
        foreach ($defaults as $id => $default) {
            $next[$id] = array_key_exists($id, $this->content) ? $this->content[$id] : $default;
        }
        $this->content = $next;
    }

    /** @return array<int, mixed> */
    private function defaultContent(): array
    {
        $out = [];
        foreach ($this->ledgerDefineRecord->column_define ?? [] as $column) {
            // 採番は、最後の番号を探すために全記録を読む（NumberingService）ので、プレビューでは空にする。
            $out[$column->id] = in_array($column->type, ['files', 'chk'], true) ? [] : '';
        }

        return $out;
    }

    private function initPreviewContent(): void
    {
        $this->content = $this->defaultContent();
        $this->initializeDateDefaults();
    }

    /**
     * 記録を選ぶ。読むだけ。0 は新規（空）。
     * 選べるのは、この台帳の、開いた人が LedgerPolicy::view で閲覧できる記録だけ（Q19）。
     */
    public function selectRecord(int $id): void
    {
        $this->authorizePreview();
        $this->tried = false;
        $this->validationErrors = [];
        $this->errorsByGroup = [];

        if ($id === 0) {
            $this->recordId = 0;
            $this->initPreviewContent();

            return;
        }

        $ledger = Ledger::query()
            ->where('ledger_define_id', $this->ledgerDefineId)
            ->whereKey($id)
            ->first();
        $ledger?->setRelation('define', $this->ledgerDefineRecord);
        if (! $ledger || Gate::denies('view', $ledger)) {
            $this->recordId = 0;
            $this->error(__('ledger.define_v2.preview.record_unavailable'));

            return;
        }

        $this->recordId = $ledger->id;
        $values = (array) $ledger->content;
        $this->content = [];
        foreach ($this->defaultContent() as $columnId => $default) {
            $value = $values[$columnId] ?? $default;
            // 添付は、記録の添付ファイルを読まずに空にする（プレビューは添付を扱わない）。
            $column = $this->getColumnById((int) $columnId);
            if ($column?->type === 'files') {
                $value = [];
            } elseif ($column?->type === 'chk') {
                $value = CheckboxValue::labels($value);
            }
            $this->content[$columnId] = $value;
        }
    }

    /** 番号で探す。この台帳の、閲覧できる記録だけを開く。 */
    public function findRecord(): void
    {
        $id = (int) preg_replace('/\D/', '', $this->recordQuery);
        if ($id > 0) {
            $this->selectRecord($id);
        }
    }

    /**
     * 選べる記録。新しく作った順（id の降順）に、閲覧できるものだけを RECORD_LIMIT 件。
     * 更新日時の降順にしない。台帳の列に (ledger_define_id, updated_at) の索引が無く、数万件の台帳では全件の並べ替えになる
     * （一時表で 25,000 件の台帳を測ると 364ms、id の降順は索引の逆走査で 5ms）。それ以外の記録は、番号で探す（findRecord）。
     * 閲覧の判定は 1 件ずつ LedgerPolicy::view を通す。多めに読んで絞るので、見えない記録が続いても 20 件に届く。
     *
     * @return array<int, array{id: int, label: string}>
     */
    private function selectableRecords(): array
    {
        $firstColumn = collect($this->ledgerDefineRecord->column_define ?? [])->first();
        $rows = Ledger::query()
            ->where('ledger_define_id', $this->ledgerDefineId)
            ->orderByDesc('id')
            ->limit(self::RECORD_LIMIT * 3)
            ->get();

        $out = [];
        foreach ($rows as $ledger) {
            // 閲覧の判定は定義の側にある。1 件ごとに定義を引き直さない。
            $ledger->setRelation('define', $this->ledgerDefineRecord);
            if (Gate::denies('view', $ledger)) {
                continue;
            }
            $hint = $firstColumn ? $ledger->content[$firstColumn->id] ?? '' : '';
            $hint = is_array($hint) ? '' : mb_strimwidth((string) $hint, 0, 24, '…');
            $out[] = ['id' => $ledger->id, 'label' => trim('#'.$ledger->id.' '.$hint)];
            if (count($out) >= self::RECORD_LIMIT) {
                break;
            }
        }

        return $out;
    }

    /** 「入力内容を確認」。必須と形式の検証だけを行い、結果を画面に出す。何も書かない。 */
    public function tryValidate(): void
    {
        $this->tried = true;
        try {
            $this->validateContentBeforeConfirm();
        } catch (ValidationException) {
            // 誤りは updateValidationState が画面の表示に反映済み。
        }
    }

    /** 保存していない定義が無いとき（新しいタブで直に開いたとき）、保存済みの定義で描く。 */
    public function showSaved(): void
    {
        $this->authorizePreview();
        $this->deferRender = false;
    }

    public function render(): View
    {
        if ($this->deferRender) {
            return view('livewire.ledger-define.v2.preview-shell');
        }

        return $this->renderForm('preview');
    }

    protected function renderForm(string $mode): View
    {
        return view('livewire.ledger.v2.form', [
            'groupedColumns' => $this->getGroupedColumns(),
            'referenceItems' => $this->referenceItems(),
            'mode' => 'preview',
            'breadcrumbs' => [],
            'confidentiality' => null,
            'canEditConfidentiality' => false,
            'previewRecords' => $this->recordChoices,
        ]);
    }

    // ---- 保存の入口を空にする（プレビューは何も書かない） ----

    public function store(): void {}

    public function saveDirectly(): void {}

    public function saveDraft(): void {}

    public function requestInspection(): void {}

    public function openSaveConfirm(string $action = ''): void
    {
        $this->tryValidate();
    }

    public function runConfirmedSave(): void {}

    public function continueFromConfirm(): void {}

    public function handleAssigneeSelected(int $userId, string $roleType): void {}

    public function handleRequestInspectionWithComment(string $actionType, int $ledgerId, ?string $comment): void {}

    public function finishUpload(string $name, string $tmpPath, $isMultiple): void {}

    public function addAttachedFileRecord(): void {}
}
