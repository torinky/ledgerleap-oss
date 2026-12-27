<?php

namespace App\Livewire\Traits;

use App\Exceptions\LedgerEditConflictException;
use App\Models\Ledger;
use App\Services\Ledger\LedgerEditConflictService;
use App\Services\Ledger\LedgerImportActivityService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;

/**
 * 編集画面の保存が、画面を開いたあとの別の変更を黙って上書きしないようにする（#501）。
 *
 * 使う側（CreateColumn）に `#[Locked] public int $baseLatestDiffId` と `$ledgerId`、`$ledgerRecord`、
 * `$ledgerDefineId`、`$content` がある前提である。
 *
 * 流れ:
 * - 保存の入口で haltBeforeSave() を呼ぶ。取り込みの実行中の確認と、版の衝突の先読みをここで行う
 * - 書き込みの呼び出しには expectedLatestDiffId() を渡し、LedgerEditConflictException を handleEditConflict() で受ける
 * - 書き込みが成功したら afterLedgerWritten() を呼ぶ。基準の版を進め、上書きと取り込み中の編集の記録を残す
 */
trait HandlesEditConflict
{
    /** 衝突のダイアログの表示。 */
    public bool $showEditConflict = false;

    /** ダイアログに出す内容（LedgerEditConflictService::describe の戻り値）。 */
    #[Locked]
    public array $editConflict = [];

    /** 衝突または確認で止めた保存の関数名。ブラウザから書き換えられない。 */
    #[Locked]
    public string $pendingSaveAction = '';

    /** 上書きを選んだ衝突の記録の材料。保存が成功したときに活動記録へ書く。 */
    #[Locked]
    public array $overrideContext = [];

    /** 取り込みの実行中の確認ダイアログの表示。 */
    public bool $showImportConfirm = false;

    /** 実行中の取り込み（なければ null）。編集画面上部の注意に使う。 */
    #[Locked]
    public ?int $activeImportId = null;

    /** 確認を経て保存した取り込みの番号。この要求の中だけで持つ。 */
    protected ?int $importEditRunId = null;

    protected bool $importConfirmedThisRequest = false;

    /** 確認ダイアログ経由で再実行してよい保存の関数名。 */
    private const SAVE_ACTIONS = ['saveChanges', 'saveDirectly', 'saveDraft', 'saveChangesAndReturnToDraft', 'requestInspection'];

    /**
     * 上書きでやり直す関数。既定は止めた関数そのものである。
     * 状態で振り分ける画面（ModifyColumn）は、相手の変更で状態が変わっていることがあるため、振り分けの入口へ戻す。
     */
    protected function overrideActionFor(string $action): string
    {
        return $action;
    }

    /**
     * 保存の書き込みへ渡す期待値。新規作成の最初の保存（レコードがまだ無い）は照合しない。
     */
    protected function expectedLatestDiffId(): ?int
    {
        return $this->ledgerId ? $this->baseLatestDiffId : null;
    }

    /**
     * 画面を開いた時点の版を、書き込みの結果に合わせて進める。
     * 上書きと、取り込みの実行中の編集の活動記録もここで残す。
     *
     * @param  bool  $wroteContent  内容を書いたか。点検依頼のような遷移は内容を書かないため、上書きの記録は残さず次の保存へ持ち越す
     */
    protected function afterLedgerWritten(?Ledger $ledger, bool $wroteContent = true): void
    {
        if ($ledger === null) {
            return;
        }

        $user = Auth::user();

        if ($wroteContent && $this->overrideContext !== []) {
            activity()
                ->performedOn($ledger)
                ->causedBy($user)
                ->event('ledger_edit_conflict_overridden')
                ->withProperties(array_merge(['severity' => 'warning'], $this->overrideContext))
                ->log(__('ledger.activity.event.ledger_edit_conflict_overridden'));
            $this->overrideContext = [];
        }

        if ($this->importEditRunId !== null) {
            activity()
                ->performedOn($ledger)
                ->causedBy($user)
                ->event('ledger_edited_during_import')
                ->withProperties([
                    'severity' => 'warning',
                    'ledger_import_id' => $this->importEditRunId,
                ])
                ->log(__('ledger.activity.event.ledger_edited_during_import'));
            $this->importEditRunId = null;
        }

        $this->baseLatestDiffId = (int) $ledger->latest_diff_id;
        $this->pendingSaveAction = '';
    }

    /**
     * 保存の入口で呼ぶ。止めたら true（呼び出し側は何もせず戻る）。
     * 先に版の衝突を先読みし、次に取り込みの実行中を確かめる。
     * 先読みは添付の保存より前に衝突を知らせるためで、書き込みの側の照合は残る。
     */
    protected function haltBeforeSave(string $action): bool
    {
        if (! $this->ledgerId) {
            return false;
        }

        $this->importEditRunId = null;

        $current = Ledger::query()->find($this->ledgerId);
        if ($current !== null) {
            try {
                LedgerEditConflictException::assertUnchanged($current, $this->baseLatestDiffId);
            } catch (LedgerEditConflictException $e) {
                $this->handleEditConflict($e, $action);

                return true;
            }
        }

        $run = app(LedgerImportActivityService::class)->activeRunFor((int) $this->ledgerDefineId);
        $this->activeImportId = $run?->id;
        if ($run === null) {
            return false;
        }

        if (! $this->importConfirmedThisRequest) {
            $this->pendingSaveAction = $action;
            $this->showImportConfirm = true;

            return true;
        }

        $this->importEditRunId = $run->id;

        return false;
    }

    /**
     * 衝突のダイアログを開く。保存は行われていない。
     */
    protected function handleEditConflict(LedgerEditConflictException $e, string $action): void
    {
        $this->editConflict = app(LedgerEditConflictService::class)->describe($e, $this->content);
        $this->pendingSaveAction = $action;
        // まだ保存していない上書きの記録（overrideContext）は消さない。次の上書きでまとめる。
        $this->showEditConflict = true;

        // 編集中の確認モーダルが開いていれば閉じる（ダイアログが重ならないように）
        if (property_exists($this, 'confirmingEdit')) {
            $this->confirmingEdit = false;
        }
    }

    /**
     * 「上書きして保存」。今の版を期待値にして同じ保存をやり直す。
     * 待つ間にさらに進んでいれば、もう一度ダイアログが開く。
     */
    public function overrideConflict(): void
    {
        $action = $this->overrideActionFor($this->pendingSaveAction);
        if ($this->editConflict === [] || ! in_array($action, self::SAVE_ACTIONS, true)) {
            return;
        }

        $columnIds = array_values(array_map(
            fn (array $c) => $c['id'],
            array_filter($this->editConflict['columns'], fn (array $c) => $c['kind'] !== LedgerEditConflictService::KIND_MINE)
        ));
        // まだ保存していない上書きが先にあれば、それとまとめる。基準は最初の版、上書きした版と経路は最新、列は合わせる。
        $previous = $this->overrideContext;
        $this->overrideContext = [
            'base_diff_id' => (int) ($previous['base_diff_id'] ?? $this->editConflict['base_diff_id']),
            'overwritten_diff_id' => (int) $this->editConflict['current_diff_id'],
            'overwritten_change_source' => $this->editConflict['change_source'],
            'overwritten_ledger_import_id' => (int) $this->editConflict['ledger_import_id'],
            'column_ids' => array_values(array_unique(array_merge($previous['column_ids'] ?? [], $columnIds))),
        ];
        $this->baseLatestDiffId = (int) $this->editConflict['current_diff_id'];
        $this->showEditConflict = false;
        $this->editConflict = [];

        // 上書きの記録（overrideContext）は、書き込みが成功したとき（afterLedgerWritten）にだけ書いて空にする。
        // 基準の版はここで進めるため、確認（取り込みの実行中、点検中の編集）で止まって閉じたり、失敗したりしても
        // 記録を残しておく。消すと、次の保存がダイアログも warning も無しに相手の変更を上書きする（#501 §2.4）。
        $this->{$action}();
    }

    /**
     * 「閉じる」。何もせず画面に戻る。自分の変更は画面に残る。
     * まだ保存していない上書きの記録は残す（基準の版が進んでいるため、次の保存で記録する）。
     */
    public function closeConflict(): void
    {
        $this->showEditConflict = false;
        $this->editConflict = [];
        $this->pendingSaveAction = '';
    }

    /**
     * 「読み直す」。自分の変更を捨てて今の内容で開き直す。
     * 新規作成の画面は URL にレコードを持たないため、再読み込みでは空の画面になる。保存済みのレコードの編集画面へ移す。
     */
    public function reloadAfterConflict(): void
    {
        $this->closeConflict();
        $this->overrideContext = []; // 自分の変更を捨てるため、上書きもしない
        if ($this->ledgerId) {
            $this->redirect(route('ledger.edit', [
                'tenant' => $this->ledgerRecord->tenant_id ?? tenant()?->id,
                'ledgerId' => $this->ledgerId,
            ]));

            return;
        }
        $this->js('window.location.reload()');
    }

    /** 取り込みの実行中の確認で「それでも保存する」。 */
    public function confirmImportSave(): void
    {
        $action = $this->pendingSaveAction;
        $this->showImportConfirm = false;
        if (! in_array($action, self::SAVE_ACTIONS, true)) {
            return;
        }

        $this->importConfirmedThisRequest = true;
        try {
            $this->{$action}();
        } finally {
            $this->importConfirmedThisRequest = false;
        }
    }

    public function cancelImportConfirm(): void
    {
        $this->showImportConfirm = false;
        $this->pendingSaveAction = '';
        // overrideContext は残す。上書きを選んだ後の確認を閉じても基準の版は進んでいるため、次の保存で記録する。
    }
}
