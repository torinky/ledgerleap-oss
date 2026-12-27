<?php

namespace App\Livewire\Ledger\V2;

use App\Jobs\Ledger\RunImportPreflightJob;
use App\Livewire\Ledger\Import;
use App\Services\Ledger\LedgerImportCheckCsv;
use App\Services\Ledger\LedgerImportPreflightStore;
use App\Services\Ledger\LedgerListPreferences;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use SplFileObject;
use Throwable;

/**
 * CSV の取り込みを、新一覧（ledger_v2）の右のドロワーで開く（#637、G2-b4）。
 *
 * 取り込みの判断、認可、同時実行の鍵、進み具合の読み取りは親の {@see Import} をそのまま使う。
 * ここで足すのは、ドロワーの見た目（view）と、確認（点検）が終わらなかったときの扱いだけである。
 * 旧の一覧（ledger_v2 が OFF）は親のダイアログのまま残す。
 *
 * 確認は裏の処理（RunImportPreflightJob）で動かし、画面は確認中を出して結果を待つ。同期だと、行数の多い CSV で
 * 要求の時間切れになった。10万行の上限は、読み始める前に行数を数えて断る（上限は MAX_ROWS）。
 * 読めなかったときは、確認できなかった旨を出し、ファイルを選び直す道を残す（モックの checkfail）。
 *
 * 確認の結果は、テナント、定義、利用者、取り込み方、ファイルの中身のハッシュに結びつけて置く
 * （LedgerImportPreflightStore）。ファイルか取り込み方が変われば、前の確認は使わない。
 * 取り込みの実行は、今のファイルと取り込み方に対する確認が済んでいるときだけ通す。
 */
class ImportDrawer extends Import
{
    /** 取り込める行数の上限（見出しを除く）。画面の文言「最大 10万行」と同じ数。 */
    public const MAX_ROWS = LedgerImportPreflightStore::MAX_ROWS;

    /** 確認が終わらなかったか。ファイルを選び直すまで残る。 */
    public bool $checkFailed = false;

    /** 確認できなかった理由。too_many_rows（上限超え）、unreadable（読めなかった）、timeout（混み合って終わらなかった）。 */
    public ?string $checkFailedReason = null;

    /** ファイル入力の作り直しの印。選び直しのたびに増やし、同じ名前のファイルでも change が届くようにする。 */
    public int $fileInputNonce = 0;

    /** 待っている確認の ID。画面だけが持ち、クライアントからは書き換えられない。結果を受け取ると null に戻る。 */
    #[Locked]
    public ?string $checkId = null;

    /** 確認を依頼した時刻（秒）。裏の処理が動いていないときに、待ち続けないための印。 */
    #[Locked]
    public ?int $checkRequestedAt = null;

    /** 今の確認が結びついているファイルの中身のハッシュと取り込み方。取り込みの実行が、今のものと照らす。 */
    #[Locked]
    public ?string $checkedFileHash = null;

    #[Locked]
    public ?int $checkedMode = null;

    /** ワーカーが確認を始めてから、結果を待つ最大の秒数。順番待ちの間は数えない。 */
    public const CHECK_RUN_TIMEOUT_SECONDS = 600;

    /** 依頼してから、ワーカーが始めるまで待つ最大の秒数。ワーカーが止まっているときに、待ち続けないための上限。 */
    public const CHECK_QUEUE_WAIT_TIMEOUT_SECONDS = 1800;

    /**
     * 対象のレコードの例（種類ごと。LedgerImportPreflight::targetSamples()）。
     *
     * 既存のレコードの値を含むので $preflight とは分ける。$preflight は取り込みの記録（ledger_imports）へ
     * そのまま保存され、混ぜると値が確認の後も残る。
     *
     * @var array<string, list<array<string, mixed>>>
     */
    #[Locked]
    public array $targetSamples = [];

    /** 結果を受け取った確認の ID。「確認結果の CSV」の受け取りと、確認を捨てるときに使う（#633）。 */
    #[Locked]
    public ?string $completedCheckId = null;

    /** 「確認結果の CSV」に載っているレコードの数。0 ならファイルは無い。 */
    #[Locked]
    public int $checkCsvRecords = 0;

    /** 「確認結果の CSV」の受け取り先。無ければ null。権限は受け取る時に判定し直す。 */
    public function checkCsvUrl(): ?string
    {
        if ($this->completedCheckId === null || $this->checkCsvRecords === 0) {
            return null;
        }

        return route('ledger.import-check.download', [
            'tenant' => $this->ledgerDefine->tenant_id,
            'ledgerDefineId' => $this->ledgerDefine->id,
            'checkId' => $this->completedCheckId,
        ]);
    }

    /** 確認を待っているか（依頼済みで、結果も失敗もまだ受け取っていない）。 */
    public function isChecking(): bool
    {
        return $this->checkId !== null && $this->preflight === [] && ! $this->checkFailed;
    }

    public function render()
    {
        $historyRuns = $this->activeTab === 'history' ? $this->loadHistory() : collect();

        return view('livewire.ledger.v2.import-drawer', [
            'historyRuns' => $historyRuns,
            'remainingAttachments' => $this->remainingAttachmentCounts($historyRuns->pluck('id')->push($this->currentRunId)->filter()->all()),
            'dialogId' => 'import-drawer-'.$this->ledgerDefineId,
            'checkCsvUrl' => $this->checkCsvUrl(),
            'density' => app(LedgerListPreferences::class)->forUser(auth()->user())['density'],
        ]);
    }

    /**
     * 取り込みを実行する。ドロワーでは、確認が済んでいないファイルを取り込ませない。
     *
     * 親は、確認が空なら確認をやり直し、失敗なら例外で止まる前提で書かれている。ここでは確認の失敗を握って
     * 空にしてあるので、そのまま親へ渡すと、ID の重複と作成者の書き換えの関門が件数 0 として通る。
     * クライアントから直に呼ばれても、確認が失敗か空のときは実行しない（認可は親と同じに先に確かめる）。
     */
    public function importExcelCSV()
    {
        $this->authorizeImport((int) $this->importMode);

        if (! $this->importFile) {
            return;
        }

        if ($this->checkFailed || $this->preflight === [] || ! $this->checkMatchesCurrentSelection()) {
            $this->addError('importFile', __('ledger.import_drawer.check_required'));

            return;
        }

        $response = parent::importExcelCSV();

        // 取り込みを始めて 3 段目へ進むと、親が確認の結果を捨てる。値を含む例と CSV も同じときに捨てる。
        if ($this->step === 3) {
            $this->dropStoredCheck();
            $this->targetSamples = [];
        }

        return $response;
    }

    /**
     * 点検（確認）を依頼する。行数の上限を先に調べ、確認は裏の処理に任せる。
     *
     * ファイルか取り込み方が変わるたびに呼ばれ、前の確認は結果ごと捨てる。依頼がその場で終わっていれば
     * （キューが同期のとき）、同じ要求の中で結果を受け取る。行数を数えられないとき
     * （ファイルの場所が取れない、開けない）や、依頼できなかったときは、読めなかった扱いにする。
     */
    protected function runPreflight(): void
    {
        $this->discardCheck();

        $mode = (int) $this->importMode;
        if (! $this->importFile || static::abilitiesFor($mode) === null) {
            return;
        }

        try {
            $path = (string) $this->importFile->getRealPath();
            $rows = $this->countCsvRows($path);
            if ($rows > self::MAX_ROWS) {
                $this->resetFile();
                $this->checkFailed = true;
                $this->checkFailedReason = 'too_many_rows';

                return;
            }

            $fileHash = hash_file('sha256', $path);
            if ($fileHash === false) {
                throw new \RuntimeException('取り込みのファイルのハッシュが取れません。');
            }

            $binding = LedgerImportPreflightStore::binding(
                (string) $this->ledgerDefine->tenant_id,
                (int) $this->ledgerDefine->id,
                (int) auth()->id(),
                $mode,
                $fileHash,
            );
            $checkId = (string) Str::uuid();

            app(LedgerImportPreflightStore::class)->begin($checkId, $binding);
            $this->checkId = $checkId;
            $this->checkRequestedAt = now()->timestamp;
            $this->checkedFileHash = $fileHash;
            $this->checkedMode = $mode;

            RunImportPreflightJob::dispatch($checkId, $binding, $path);
        } catch (Throwable $e) {
            report($e);
            $this->failCheck('unreadable');

            return;
        }

        // 同期のキューなどで、もう終わっていれば、この要求の中で受け取る。
        $this->pollCheck();
    }

    /**
     * 待っている確認の結果を受け取る。確認中の間、画面が一定の間隔で呼ぶ。
     *
     * 結果は、テナント、定義、利用者、取り込み方、ファイルの中身のハッシュが今の選択と一致するときだけ使う。
     * 失敗か、待ちすぎたときは、確認できなかった扱いにする。
     */
    public function pollCheck(): void
    {
        if (! $this->isChecking()) {
            return;
        }

        $record = app(LedgerImportPreflightStore::class)->read((string) $this->checkId, $this->currentBinding());

        $status = $record['status'] ?? null;

        if ($status === LedgerImportPreflightStore::STATUS_FAILED) {
            $this->failCheck($record['reason'] ?? 'unreadable');

            return;
        }

        if ($status !== LedgerImportPreflightStore::STATUS_DONE) {
            if ($this->waitedTooLong($record)) {
                $this->failCheck('timeout');
            }

            return;
        }

        $result = $record['result'];
        $this->preflight = [
            'counts' => $result['counts'],
            'owner_change_samples' => $this->describeOwnerChanges($result['owner_change_samples']),
            'duplicate_samples' => $result['duplicate_samples'],
            'row_count' => $result['row_count'],
        ];
        $this->targetSamples = $result['target_samples'] ?? [];
        $this->completedCheckId = $this->checkId;
        $this->checkCsvRecords = (int) ($result['check_csv']['records'] ?? 0);
        $this->checkId = null;
        $this->checkRequestedAt = null;
    }

    /**
     * 待ちすぎたか。始まっていれば始めた時刻から、まだなら依頼した時刻から数える。
     * 順番待ちの間に、始まってからの期限は進まない。
     *
     * @param  array<string, mixed>|null  $record
     */
    private function waitedTooLong(?array $record): bool
    {
        $now = now()->timestamp;

        if (($record['status'] ?? null) === LedgerImportPreflightStore::STATUS_RUNNING) {
            return $now - (int) ($record['started_at'] ?? $now) > self::CHECK_RUN_TIMEOUT_SECONDS;
        }

        return $this->checkRequestedAt !== null && $now - $this->checkRequestedAt > self::CHECK_QUEUE_WAIT_TIMEOUT_SECONDS;
    }

    /**
     * 今の選択（ファイルの中身と取り込み方）が、確認を依頼したときと同じか。
     * 取り込みの実行の直前に照らし、別のファイルや別の取り込み方の確認で通さない。
     */
    private function checkMatchesCurrentSelection(): bool
    {
        if (! $this->importFile || $this->checkedFileHash === null || $this->checkedMode === null) {
            return false;
        }

        $path = (string) $this->importFile->getRealPath();

        return $this->checkedMode === (int) $this->importMode
            && is_file($path)
            && hash_equals($this->checkedFileHash, (string) hash_file('sha256', $path));
    }

    /**
     * @return array{tenant_id: string, ledger_define_id: int, user_id: int, mode: int, file_hash: string}
     */
    private function currentBinding(): array
    {
        return LedgerImportPreflightStore::binding(
            (string) $this->ledgerDefine->tenant_id,
            (int) $this->ledgerDefine->id,
            (int) auth()->id(),
            (int) $this->checkedMode,
            (string) $this->checkedFileHash,
        );
    }

    /** 前の確認を結果ごと捨てる。選び直しと取り込み方の変更で、前の確認を使わせない。 */
    private function discardCheck(): void
    {
        $this->dropStoredCheck();
        $this->ownerChangeAcknowledged = false;
        $this->approvedValueChangeAcknowledged = false;
        $this->resetErrorBag('ownerChangeAcknowledged');
        $this->resetErrorBag('approvedValueChangeAcknowledged');
        $this->preflight = [];
        $this->targetSamples = [];
        $this->checkFailed = false;
        $this->checkFailedReason = null;
        $this->checkId = null;
        $this->checkRequestedAt = null;
        $this->checkedFileHash = null;
        $this->checkedMode = null;
    }

    private function failCheck(string $reason): void
    {
        // 上限を超えたファイルは、選び直しになる。同期のときと同じく、ファイルを外す。
        if ($reason === 'too_many_rows') {
            $this->resetFile();
        }

        $this->dropStoredCheck();
        $this->preflight = [];
        $this->targetSamples = [];
        $this->checkId = null;
        $this->checkRequestedAt = null;
        $this->checkedFileHash = null;
        $this->checkedMode = null;
        $this->checkFailed = true;
        $this->checkFailedReason = $reason;
    }

    /** 置いてある確認の結果と「確認結果の CSV」を消す。待っている途中の確認も、終わったときに残らなくなる。 */
    private function dropStoredCheck(): void
    {
        $id = $this->checkId ?? $this->completedCheckId;
        if ($id !== null && $this->checkedFileHash !== null) {
            app(LedgerImportCheckCsv::class)->discard($id, $this->currentBinding());
        }
        $this->completedCheckId = null;
        $this->checkCsvRecords = 0;
    }

    public function resetFile(): void
    {
        parent::resetFile();
        $this->fileInputNonce++;
        $this->discardCheck();
    }

    /**
     * 見出しを除いたデータ行の数。引用符の中の改行は 1 行として数える。
     */
    private function countCsvRows(string $path): int
    {
        if ($path === '' || ! is_file($path)) {
            throw new \RuntimeException('取り込みのファイルの場所が取れません。');
        }

        $file = new SplFileObject($path, 'r');
        $file->setFlags(SplFileObject::READ_CSV | SplFileObject::READ_AHEAD | SplFileObject::SKIP_EMPTY | SplFileObject::DROP_NEW_LINE);
        $count = 0;
        foreach ($file as $row) {
            if ($row === [null] || $row === false) {
                continue;
            }
            $count++;
            // 上限を 1 行でも超えたら、残りは数えない。
            if ($count > self::MAX_ROWS + 1) {
                break;
            }
        }

        return max(0, $count - 1);
    }
}
