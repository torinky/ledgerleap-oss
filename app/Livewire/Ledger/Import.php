<?php

namespace App\Livewire\Ledger;

use App\Enums\LedgerImportAttachmentStatus;
use App\Enums\LedgerImportMode;
use App\Enums\LedgerImportStatus;
use App\Imports\LedgerImport;
use App\Imports\LedgerImportPreflight;
use App\Jobs\Ledger\FinalizeLedgerImportJob;
use App\Livewire\BaseLivewireComponent;
use App\Livewire\Traits\InitializesTenantContext;
use App\Models\ColumnTypes\FilesType;
use App\Models\LedgerDefine;
use App\Models\LedgerImportAttachment;
use App\Models\LedgerImportRun;
use App\Models\User;
use App\Services\Ledger\LedgerImportNotifier;
use App\Services\TenantAccessService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Locked;
use Livewire\WithFileUploads;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * CSV 取り込みの入口・ダイアログ・進行の表示（#498 §3 スプリント 3、3b）。
 *
 * 台帳一覧の見出し（エクスポートの隣）に組み込む常設のコンポーネントで、自身が
 * 「CSVをインポート」ボタンと、maryUI のモーダルによる 3 段のダイアログ（取り込み方とファイル →
 * 点検と確認 → 進行と結果）の両方を持つ。取り込みの判断はキューへ入れる前に済ませ、
 * 開始後は判断を求めない（計画書 §2.7）。
 *
 * 旧ページ（/ledger/import/{id}、ImportController）は一覧へリダイレクトし、
 * このコンポーネントをクエリ（openImport / openImportRun）で開いた状態にする。
 */
class Import extends BaseLivewireComponent
{
    use InitializesTenantContext;
    use WithFileUploads;

    #[Locked]
    public $ledgerDefine;

    #[Locked]
    public ?int $ledgerDefineId = null;

    /**
     * 画面にどのモードを出すかの表示用。実行時の認可は authorizeImport() が別に確かめる。
     *
     * @var array<int, bool> モード => 実行できるか
     */
    #[Locked]
    public array $allowedModes = [];

    public $importFile;

    public $batchId;

    public $importing = false;

    public $importFinished = false;

    public $importMode = LedgerImport::MODE_UPDATE;

    protected $listeners = ['refreshComponent' => '$refresh'];

    /**
     * モーダルの開閉。旧 URL からのリダイレクトや通知のリンクで true になる（#498 §3 スプリント 3b）。
     */
    public bool $showModal = false;

    /**
     * モーダルのタブ。import: 取り込む、history: 履歴。
     */
    public string $activeTab = 'import';

    /**
     * ダイアログの段。1: 取り込み方とファイル、2: 点検と確認、3: 進行と結果。
     */
    public int $step = 1;

    /**
     * 今表示している取り込み（ledger_imports.id）。画面を開き直しても、この定義の最新の
     * 取り込みの状態が分かるようにするため mount() で読む（#498 §3 スプリント 3）。
     * クライアントから書き換えられても認可には関わらないが、表示の根拠を固定するため Locked にする。
     */
    #[Locked]
    public ?int $currentRunId = null;

    /**
     * ledger_imports.status の値（queued / running / completed / failed）。null は取り込み未実施。
     */
    public ?string $runStatus = null;

    /**
     * 完了した取り込みの結果の件数（ledger_imports.result）。分類ごとの件数を画面に出す。
     *
     * @var array<string, int>|null
     */
    public ?array $runResult = null;

    public ?string $runError = null;

    /**
     * 取り込みの後ろで走る RAG の索引の状態（null / running / completed）。取り込みの完了とは
     * 別の表現にするため（#498 §11.2）。
     */
    public ?string $ragState = null;

    /**
     * この台帳に無い ID のため取り込まなかった行の数（#499）。完了後の結果表示に使う。
     */
    public int $rejectedRows = 0;

    public ?int $runProgressPercent = null;

    /**
     * 進行中の取り込みの残り時間の目安（「残り 約 2 分」）。出せないときは null（#498 §3 スプリント 3b 設計 7）。
     */
    public ?string $runRemainingLabel = null;

    public int $runProcessedRows = 0;

    public int $runTotalRows = 0;

    public ?string $runFilename = null;

    public ?string $runStartedAt = null;

    public ?string $runFinishedAt = null;

    public ?string $runUserName = null;

    /**
     * ファイルを選んだ時点の点検結果。取り込みの前に 1 度だけ判断させるために使う（#499）。
     *
     * @var array{}|array{counts: array<string, int|array<string,int>|bool>, owner_change_samples: list<array{ledger_id: int, field: string, from: string, to: string, to_outside: bool}>, duplicate_samples: list<array{id: int, lines: list<int>}>, row_count: int}
     */
    #[Locked]
    public array $preflight = [];

    /**
     * 作成者・更新者の書き換えを確認したか。ファイルかモードが変わると取り消す。
     */
    public bool $ownerChangeAcknowledged = false;

    /**
     * 承認済みレコードの値の書き換えを確認したか（#498 §2.4）。作成者・更新者の書き換えの確認とは別に持つ
     * （計画書 §3 スプリント 3 の決めてはいけないこと）。件数が 0 のときはチェックボックス自体を出さない。
     */
    public bool $approvedValueChangeAcknowledged = false;

    /**
     * 取り込み先の定義を解決し、この画面を開けるかを確かめる。
     *
     * 台帳一覧の見出し（components/ledgerDefine/header.blade.php）に常設で埋め込むため、
     * 定義の ID は呼び出し側から明示的に受け取る。旧ページ経路（ページのルート）にも対応する。
     */
    public function mount(Request $request, int|string|null $ledgerDefineId = null)
    {
        $this->ledgerDefine = LedgerDefine::query()
            ->whereKey($ledgerDefineId ?? $request->route('ledgerDefineId'))
            ->firstOrFail();
        $this->ledgerDefineId = $this->ledgerDefine->id;

        // どのモードでも行を作るため、作成の権限が無ければ画面を開かせない（#499）。
        // 呼び出し側（header.blade.php）は $canCreate が真のときだけこのコンポーネントを描画する。
        $this->authorize('ledgerCreate', $this->ledgerDefine);

        $user = auth()->user();
        foreach ([LedgerImport::MODE_UPDATE, LedgerImport::MODE_DESTOROY, LedgerImport::MODE_INSERT] as $mode) {
            $this->allowedModes[$mode] = collect(self::abilitiesFor($mode))
                ->every(fn (string $ability) => $user->can($ability, $this->ledgerDefine));
        }
        // 既定の「更新して新規登録」を実行できない利用者には、実行できるモードを選んでおく。
        if (! $this->allowedModes[LedgerImport::MODE_UPDATE]) {
            $this->importMode = LedgerImport::MODE_INSERT;
        }

        // 画面を開き直しても、この定義の最新の取り込みの状態が分かるようにする（#498 §3 スプリント 3）。
        // 進行中の取り込みがあれば、ここで分かるため新しく選び直させない。
        $latestRun = LedgerImportRun::query()
            ->where('ledger_define_id', $this->ledgerDefine->id)
            ->latest('id')
            ->first();
        if ($latestRun) {
            $this->currentRunId = $latestRun->id;
            $this->applyRunState($latestRun);
        }

        $this->applyOpenRequest($request);
    }

    /**
     * 旧 URL のリダイレクト（openImport）と、通知・常駐トーストのリンク（openImportRun）から
     * モーダルを開いた状態にする（#498 §3 スプリント 3b 設計 2、5）。
     */
    private function applyOpenRequest(Request $request): void
    {
        $params = self::openRequestParams($request);
        $openRunId = (int) ($params['openImportRun'] ?? 0);
        if ($openRunId > 0) {
            $run = LedgerImportRun::query()
                ->where('id', $openRunId)
                ->where('ledger_define_id', $this->ledgerDefine->id)
                ->first();
            if ($run !== null) {
                $this->currentRunId = $run->id;
                $this->applyRunState($run);
                $this->showModal = true;
                $this->step = 3;

                return;
            }
        }

        if ((int) ($params['openImport'] ?? 0) === $this->ledgerDefine->id) {
            $this->showModal = true;
            // 旧 URL は取り込みの入口だった。進行中のときだけその段を出し、それ以外は 1 段目から。
            $this->step = $this->importing ? 3 : 1;
        }
    }

    /**
     * モーダルを開くクエリ（openImport / openImportRun）を読む（#498 §3 スプリント 3b 設計 2、5）。
     *
     * このコンポーネントはページの初回描画ではマウントされず、その後に届く Livewire の更新要求で
     * マウントされる（実機で確認）。更新要求の Request には元のページのクエリが無いため、
     * 更新要求の Referer に載る元の URL から読む。Referer にも無いときはクエリ無しとして扱う。
     * 開く対象は mount() で認可済みのこの定義の取り込みに限るため、Referer を偽られても越えられない。
     *
     * @return array<string, mixed>
     */
    private static function openRequestParams(Request $request): array
    {
        $query = $request->query();
        if (isset($query['openImportRun']) || isset($query['openImport'])) {
            return $query;
        }

        $referer = (string) $request->header('referer', '');
        if ($referer === '') {
            return $query;
        }

        parse_str((string) parse_url($referer, PHP_URL_QUERY), $refererQuery);

        return $refererQuery;
    }

    public function render()
    {
        $historyRuns = $this->activeTab === 'history' ? $this->loadHistory() : collect();

        return view('livewire.ledger.import', [
            'historyRuns' => $historyRuns,
            'remainingAttachments' => $this->remainingAttachmentCounts($historyRuns->pluck('id')->push($this->currentRunId)->filter()->all()),
        ]);
    }

    /**
     * 取り込みごとの、今も片付いていない添付待ち（pending、missing、duplicate）の件数。
     * attached と cancelled は数えない。管理者のコマンドで片付けると減る。表示中の取り込みの ID で 1 回だけ数える。
     *
     * @param  list<int>  $runIds
     * @return array<int, int> 取り込みの ID => 件数
     */
    protected function remainingAttachmentCounts(array $runIds): array
    {
        if ($runIds === []) {
            return [];
        }

        return LedgerImportAttachment::query()
            ->whereIn('ledger_import_id', $runIds)
            ->whereIn('status', [
                LedgerImportAttachmentStatus::PENDING->value,
                LedgerImportAttachmentStatus::MISSING->value,
                LedgerImportAttachmentStatus::DUPLICATE->value,
            ])
            ->selectRaw('ledger_import_id, COUNT(*) as total')
            ->groupBy('ledger_import_id')
            ->pluck('total', 'ledger_import_id')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    /**
     * この定義の直近の取り込み（#498 §3 スプリント 3b 設計 6）。他の利用者の分も見える。
     */
    protected function loadHistory()
    {
        return LedgerImportRun::query()
            ->where('ledger_define_id', $this->ledgerDefine->id)
            ->with('user')
            ->latest('id')
            ->limit(20)
            ->get();
    }

    /**
     * モーダルの題に添えるフォルダの位置（#498 §3 スプリント 3b 画面案 B〜E）。
     * 直属のフォルダ名だけを出す（祖先までの折り返しの表示は決めてよいことの範囲で見送った）。
     */
    public function folderLabel(): ?string
    {
        return $this->ledgerDefine->folder?->title;
    }

    public function openModal(): void
    {
        $this->showModal = true;
        $this->activeTab = 'import';
        // 入口のボタンは新しい取り込みを始める。進行中のときだけその段（進行と結果）を出す。
        // 終わった取り込みの結果は通知のリンク（openImportRun）から開く。
        $this->step = $this->importing ? 3 : 1;
    }

    public function closeModal(): void
    {
        // 進行中でも常に閉じられる（計画書 §3 スプリント 3b 設計 3）。取り込み自体は止まらない。
        $this->showModal = false;
    }

    public function switchTab(string $tab): void
    {
        if (in_array($tab, ['import', 'history'], true)) {
            $this->activeTab = $tab;
        }
    }

    /**
     * 1 段目から 2 段目（点検と確認）へ進む。ファイルと点検結果が揃っていなければ進めない。
     */
    public function goToPreflightStep(): void
    {
        if (! $this->importFile || $this->preflight === []) {
            return;
        }
        $this->step = 2;
    }

    public function backToFileStep(): void
    {
        $this->step = 1;
    }

    /**
     * 「ファイルを選び直す」。点検結果と確認をすべて捨てて 1 段目へ戻る。
     */
    public function resetFile(): void
    {
        $this->importFile = null;
        $this->preflight = [];
        $this->ownerChangeAcknowledged = false;
        $this->approvedValueChangeAcknowledged = false;
        $this->step = 1;
    }

    /**
     * 別の CSV を取り込む（結果の段から 1 段目へ）。表示中の取り込みの記録はそのままにする。
     */
    public function startAnother(): void
    {
        // 進行中は新しい取り込みを始めさせない。同じ台帳への取り込みは同時に 1 つまで（§2.7）。
        // 画面は進行中のとき 1 段目を出さないが、状態がずれても始められないようにここでも止める。
        if ($this->importing) {
            return;
        }

        $this->currentRunId = null;
        $this->runStatus = null;
        $this->runResult = null;
        $this->runError = null;
        $this->importing = false;
        $this->importFinished = false;
        $this->resetFile();
    }

    /**
     * 取り込みの進行と結果を、ledger_imports の行から読む（#498 §3 スプリント 3）。
     *
     * 旧実装は行ごとの進捗をキャッシュキー（total_rows_{定義ID} 等）から読んでいたが、
     * チャンクのジョブが書かなくなったため完了を検知できなかった（下調べメモ §8）。
     * queued / running / completed / failed は ledger_imports.status で判定する。
     */
    public function updateImportProgress(): void
    {
        if ($this->currentRunId === null) {
            return;
        }

        $run = LedgerImportRun::find($this->currentRunId);
        if ($run === null) {
            return;
        }

        $this->applyRunState($run);
    }

    /**
     * ledger_imports の 1 行から画面の表示状態を組み立てる。mount() と updateImportProgress() が共有する。
     */
    private function applyRunState(LedgerImportRun $run): void
    {
        $this->runStatus = $run->status?->value;
        $this->importing = $run->status?->isInProgress() ?? false;
        $this->importFinished = in_array($run->status, [LedgerImportStatus::COMPLETED, LedgerImportStatus::FAILED], true);
        $this->runResult = is_array($run->result) ? $run->result : null;
        $this->runError = $run->error;
        $this->rejectedRows = (int) ($run->result['rejected'] ?? 0);
        $this->runProgressPercent = $run->estimatedProgressPercent();
        $this->runRemainingLabel = $this->estimateRemainingLabel($run);
        $this->runProcessedRows = $run->estimatedProcessedRows();
        $this->runTotalRows = $run->total_rows;
        $this->runFilename = $run->original_filename;
        $this->runStartedAt = $run->started_at?->format('Y-m-d H:i');
        $this->runFinishedAt = $run->finished_at?->format('Y-m-d H:i');
        $this->runUserName = $run->user?->name;
        $this->ragState = $run->ragIndexState();
    }

    /**
     * 進行中の取り込みの残り時間の目安を、開始からの経過と処理済みの行数から外挿する
     * （#498 §3 スプリント 3b 設計 7）。開始時刻か処理済みの行数が無いときは出せないため null を返す。
     */
    private function estimateRemainingLabel(LedgerImportRun $run): ?string
    {
        // 区切りの間は数え下げ、確定のたびに見込み直す（LedgerImportRun::estimatedRemainingSeconds()）。
        $remaining = $run->estimatedRemainingSeconds();
        if ($remaining === null) {
            return null;
        }

        return $remaining >= 60
            ? __('ledger.import_modal.remaining_minutes', ['minutes' => (int) ceil($remaining / 60)])
            : __('ledger.import_modal.remaining_seconds', ['seconds' => $remaining]);
    }

    /**
     * CSV から台帳レコードを取り込む（#498 スプリント 2）。
     *
     * 判断はファイルを選んだ時点の点検（runPreflight）で済ませておき、ここでは確かめるだけにする。
     * 取り込みの途中や後で判断を求めない（計画書 §2.7）。
     */
    public function importExcelCSV()
    {
        // Livewire の更新はルートのミドルウェアを通らず、モードも画面から書き換えられる。実行のたびに確かめる（#499）。
        $this->authorizeImport((int) $this->importMode);

        $this->resetErrorBag('ownerChangeAcknowledged');
        $this->resetErrorBag('approvedValueChangeAcknowledged');
        if (! $this->importFile) {
            return;
        }

        // 点検が済んでいなければ（通常の操作では起きない）ここで点検し、判断を求めて止める。
        if ($this->preflight === []) {
            $this->runPreflight();
        }

        // CSV 内で ID が重複する行があると、書き込み側が 2 行目以降を対象外にするため
        // 利用者の意図と結果がずれうる。重複を含む CSV は取り込ませない（#498 §3）。
        if (($this->preflight['counts']['duplicate_id'] ?? 0) > 0) {
            $this->addError('importFile', __('ledger.import_preflight.duplicate_blocks_import'));

            return;
        }

        // 既存行の作成者・更新者を別の利用者へ書き換える CSV は、利用者が確認するまで取り込まない。
        // 確認を経ずに呼ばれても、書き換えは取り込み側が注意の活動記録に残す。
        if (($this->preflight['counts']['owner_changed'] ?? 0) > 0 && ! $this->ownerChangeAcknowledged) {
            $this->addError('ownerChangeAcknowledged', __('ledger.import_preflight.acknowledge_required'));

            return;
        }

        // 承認済みレコードの値の書き換えは、作成者・更新者の書き換えとは別の確認を要る（#498 §2.4）。
        // 承認は外さずに書くため、利用者が越えることを許したうえで注意として記録する。
        if (($this->preflight['counts']['changed_approved'] ?? 0) > 0 && ! $this->approvedValueChangeAcknowledged) {
            $this->addError('approvedValueChangeAcknowledged', __('ledger.import_preflight.approved_change_acknowledge_required'));

            return;
        }

        // 同じ定義への取り込みは同時に 1 つまで（計画書 §2.7）。存在の確認と行の作成の間に
        // ファイルの保存（I/O）が挟まるため、確認だけでは 2 人が同時に始めると両方通る。
        // 定義ごとの鍵で囲み、確認から作成までを直列化する。
        $run = $this->createRunUnderLock((int) $this->importMode);
        if ($run === null) {
            // 進行中の取り込みがある場合と、取り込みは無いのに鍵だけが取れない場合（添付のコマンドの実行中、
            // またはコマンドが強制終了して鍵が残った場合）とで、案内を分ける。
            $this->addError('importFile', $this->createBlockedByLock
                ? __('ledger.import_preflight.busy_by_lock')
                : __('ledger.import_preflight.already_running'));

            return;
        }

        $mode = (int) $this->importMode;
        $absolutePath = Storage::disk('local')->path($run->stored_path);

        $import = new LedgerImport($this->ledgerDefine, $mode, $run->id, (int) auth()->id());

        // 点検（非 queue の chunked 取り込み）は同じ facade の Reader の garbageCollect() で
        // spreadsheet を unset する。同じプロセスで続けて queue 取り込みをすると、チェーンに載る
        // AfterImportJob がその Reader をシリアライズするときに失敗する（Laravel-Excel #4157）。
        // facade を捨てて新しい Reader（spreadsheet が未設定の状態）を使わせる。
        Excel::clearResolvedInstance();

        // チャンクのジョブが失敗した場合は LedgerImport::failed() が status を failed にする
        // （tries = 1 のため再試行しない。#498 §2.8）。締めのジョブはそのときは走らない。
        try {
            Excel::queueImport($import, $absolutePath, null, \Maatwebsite\Excel\Excel::CSV)
                ->chain([new FinalizeLedgerImportJob($run->id)]);
        } catch (Throwable $e) {
            $run->update([
                'status' => LedgerImportStatus::FAILED,
                'error' => $e->getMessage(),
                'finished_at' => now(),
            ]);
            app(LedgerImportNotifier::class)->notifyFailed($run->fresh());
            throw $e;
        }

        $this->currentRunId = $run->id;
        $this->applyRunState($run->fresh());
        $this->batchId = $run->id;
        $this->step = 3;
        $this->dispatch('refreshComponent');
        // 常駐トースト（ImportProgressToast）へ、進行中の一覧を読み直すよう起こす
        // （#498 §3 スプリント 3b 設計 4）。poll の次回を待たせない。
        $this->dispatch('import-started');

        $this->importFile = null;
        $this->preflight = [];
        $this->ownerChangeAcknowledged = false;
        $this->approvedValueChangeAcknowledged = false;
    }

    /**
     * 取り込みの行を、定義ごとの排他の下で作る（計画書 §2.7）。
     *
     * 「同じ定義への取り込みは同時に 1 つまで」は、存在の確認と行の作成の間で満たす必要がある。
     * 間にファイルの保存（I/O）が挟まるため、確認と作成を直列化してから作る。他の要求が先に
     * 作っていたら null を返す。鍵は取り込みの実行中ではなく作成の瞬間だけ保持すればよい。
     */
    private bool $createBlockedByLock = false;

    private function createRunUnderLock(int $mode): ?LedgerImportRun
    {
        $this->createBlockedByLock = false;
        $lock = Cache::lock("ledger-import:{$this->ledgerDefine->id}", 30);

        try {
            return $lock->block(5, function () use ($mode): ?LedgerImportRun {
                $inProgress = LedgerImportRun::query()
                    ->where('ledger_define_id', $this->ledgerDefine->id)
                    ->whereIn('status', [LedgerImportStatus::QUEUED, LedgerImportStatus::RUNNING])
                    ->exists();
                if ($inProgress) {
                    return null;
                }

                $storedPath = $this->importFile->store('imports/csv/'.$this->ledgerDefine->tenant_id, 'local');

                return LedgerImportRun::create([
                    'tenant_id' => $this->ledgerDefine->tenant_id,
                    'ledger_define_id' => $this->ledgerDefine->id,
                    'user_id' => auth()->id(),
                    'mode' => LedgerImportMode::fromLegacyMode($mode),
                    'original_filename' => $this->importFile->getClientOriginalName(),
                    'stored_path' => $storedPath,
                    'status' => LedgerImportStatus::QUEUED,
                    'acknowledgements' => [
                        'approved_value_change' => $this->approvedValueChangeAcknowledged,
                    ],
                    'preflight' => $this->preflight,
                    'total_rows' => (int) ($this->preflight['row_count'] ?? 0),
                ]);
            });
        } catch (LockTimeoutException) {
            // 鍵が取れない。進行中の取り込みの有無は鍵の中でしか確かめていないため、呼び出し側で文言を分ける。
            $this->createBlockedByLock = true;

            return null;
        }
    }

    public function updatedImportFile(): void
    {
        $this->runPreflight();
    }

    public function updatedImportMode(): void
    {
        $this->runPreflight();
    }

    /**
     * 選んだファイルとモードで何が起きるかを、書き込まずにまとめて数える。
     *
     * ファイルかモードが変わるたびに数え直し、前の確認は取り消す。確認は今の内容に対してだけ有効にする。
     */
    protected function runPreflight(): void
    {
        $this->ownerChangeAcknowledged = false;
        $this->approvedValueChangeAcknowledged = false;
        $this->resetErrorBag('ownerChangeAcknowledged');
        $this->resetErrorBag('approvedValueChangeAcknowledged');
        $this->preflight = [];

        $mode = (int) $this->importMode;
        if (! $this->importFile || self::abilitiesFor($mode) === null) {
            return;
        }

        $preflight = new LedgerImportPreflight($this->ledgerDefine, $mode, auth()->id());
        Excel::import($preflight, $this->importFile, null, \Maatwebsite\Excel\Excel::CSV);

        $this->preflight = [
            'counts' => $preflight->counts(),
            'owner_change_samples' => $this->describeOwnerChanges($preflight->ownerChangeSamples()),
            'duplicate_samples' => $preflight->duplicateSamples(),
            'row_count' => $preflight->rowCount(),
        ];
    }

    /**
     * 点検結果に出す行へ、利用者の名前を添える。
     *
     * このテナントに所属していない利用者の名前は出さない。別テナントの利用者の ID を入れた行を見分けられるようにする。
     *
     * @param  list<array{ledger_id: int, field: string, from: int, to: int}>  $changes
     * @return list<array{ledger_id: int, field: string, from: string, to: string, to_outside: bool}>
     */
    protected function describeOwnerChanges(array $changes): array
    {
        $ids = collect($changes)->flatMap(fn (array $c) => [$c['from'], $c['to']])->unique()->values();
        $users = User::query()->whereKey($ids)->get()->keyBy('id');
        $tenantKey = $this->ledgerDefine->tenant_id;
        $access = app(TenantAccessService::class);
        $inTenant = $users->map(fn (User $user) => $access->getAccessibleTenants($user)
            ->contains(fn ($tenant) => (string) $tenant->getTenantKey() === (string) $tenantKey));

        $label = fn (int $id): string => ($inTenant[$id] ?? false)
            ? "{$users[$id]->name} (ID {$id})"
            : __('ledger.import_owner_change.outside_user', ['id' => $id]);

        return array_map(fn (array $c) => [
            'ledger_id' => $c['ledger_id'],
            'field' => $c['field'],
            'from' => $label($c['from']),
            'to' => $label($c['to']),
            'to_outside' => ! ($inTenant[$c['to']] ?? false),
        ], $changes);
    }

    /**
     * 見本の CSV（見出しと、値の書き方を示す行）をダウンロードする（#498 §3 スプリント 3b 設計 9）。
     *
     * 添付ファイルの列があれば、2 つの書き方の例を載せる（#498 スプリント 4a、ADR 8）。
     * - `|` 区切りのファイル名（複数可）。実際の分類（LedgerImportRowClassifier::resolveFilesColumnValue()）
     *   と同じ区切り方に揃える。
     * - エクスポートした CSV そのままの JSON の形。この行はそのまま取り込んでも意味を持たない
     *   架空のハッシュ名なので、添付待ちとして扱われる（外の見出しとしての例に留める）。
     */
    public function downloadSampleCsv(): StreamedResponse
    {
        $this->authorize('ledgerCreate', $this->ledgerDefine);

        $columnDefines = $this->ledgerDefine->column_define->sortBy('order')->values();
        $headers = $columnDefines->pluck('name')->toArray();
        $headers[] = '[[[id]]]';
        $headers[] = '[[[created_at]]]';
        $headers[] = '[[[updated_at]]]';

        $sampleRow = [];
        $jsonSampleRow = [];
        foreach ($columnDefines as $columnDefine) {
            $isFiles = $columnDefine->getInputType() instanceof FilesType;
            $sampleRow[] = $isFiles
                ? __('ledger.import_sample_csv.example_files')
                : __('ledger.import_sample_csv.example_value');
            $jsonSampleRow[] = $isFiles
                ? __('ledger.import_sample_csv.example_files_json')
                : __('ledger.import_sample_csv.example_value');
        }
        // id は空欄（新規として扱われる）、日時も空欄（取り込んだ時刻が使われる）にしておく。
        $sampleRow[] = '';
        $sampleRow[] = '';
        $sampleRow[] = '';
        $jsonSampleRow[] = '';
        $jsonSampleRow[] = '';
        $jsonSampleRow[] = '';

        $hasFilesColumn = $columnDefines->contains(fn ($columnDefine) => $columnDefine->getInputType() instanceof FilesType);
        $rows = $hasFilesColumn ? [$headers, $sampleRow, $jsonSampleRow] : [$headers, $sampleRow];

        $csv = implode("\r\n", array_map([$this, 'toCsvLine'], $rows))."\r\n";
        $filename = $this->ledgerDefine->title.'_'.__('ledger.import_sample_csv.filename_suffix').'.csv';

        // 既存のエクスポート（LedgerExport::getCsvSettings()）と同じく BOM は付けない。
        return response()->streamDownload(
            fn () => print $csv,
            $filename,
            ['Content-Type' => 'text/csv; charset=UTF-8']
        );
    }

    private function toCsvLine(array $fields): string
    {
        $fh = fopen('php://temp', 'r+');
        fputcsv($fh, $fields);
        rewind($fh);
        $line = rtrim((string) stream_get_contents($fh), "\r\n");
        fclose($fh);

        return $line;
    }

    /**
     * 取り込みのモードごとに、定義への権限を確かめる。
     *
     * 上書きは既存行を書き換え、入れ替えは既存行をすべて削除のアーカイブへ移す。
     */
    protected function authorizeImport(int $mode): void
    {
        $abilities = self::abilitiesFor($mode);

        if ($abilities === null) {
            abort(403);
        }

        foreach ($abilities as $ability) {
            $this->authorize($ability, $this->ledgerDefine);
        }
    }

    /**
     * モードごとに要る定義への権限。知らないモードには null を返す。
     *
     * @return list<string>|null
     */
    protected static function abilitiesFor(int $mode): ?array
    {
        return LedgerImport::abilitiesFor($mode);
    }
}
