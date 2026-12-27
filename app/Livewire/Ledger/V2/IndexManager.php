<?php

namespace App\Livewire\Ledger\V2;

use App\Helpers\SearchHelper;
use App\Http\Requests\Ledger\SearchRequest;
use App\Livewire\Ledger\LedgerIndexComponent;
use App\Livewire\Traits\BuildsLedgerListSignature;
use App\Livewire\Traits\HandlesFileInspectorSelection;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Tag;
use App\Repositories\WritableFolderRepository;
use App\Services\ChangeContactService;
use App\Services\FavoriteFolderService;
use App\Services\Folder\FolderTreeDataService;
use App\Services\Ledger\ExportCacheService;
use App\Services\Ledger\LedgerDefineAggregates;
use App\Services\Ledger\LedgerDefineStatsService;
use App\Services\Ledger\LedgerListPage;
use App\Services\Ledger\LedgerListPeriod;
use App\Services\Ledger\LedgerListPreferences;
use App\Services\Ledger\LedgerListQuery;
use App\Services\Ledger\LedgerListRecords;
use App\Services\Ledger\RecordsGroupingService;
use App\Services\Ledger\ScopeExclaveResolver;
use App\Services\Ledger\SearchHistoryService;
use App\Services\Search\SearchScopeCandidateService;
use App\Services\UserService;
use App\Support\TenantAccess;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\WithPagination;

/**
 * 台帳リスト再設計（#503）の新一覧。旧 App\Livewire\Ledger\IndexManager と並置する。
 *
 * 検索、検索範囲、保存した検索、フォルダ選択の状態と処理は、旧と共有する基底クラス
 * LedgerIndexComponent にある。記録の取得は、旧一覧の RecordsTable と共有するサービス
 * （LedgerListQuery、LedgerListRecords）が行う。ここには新一覧だけの見た目の状態と描画を置く。
 * 機能は 内部の設計メモ の行ごとに足す。
 * テナントは InitializesTenantContext の #[Locked] $tenantId で保つ（基底クラスが使用）。
 *
 * @property-read array $exportSearchOptions
 * @property-read LedgerListPage $listPage
 * @property-read array $listTargets
 */
class IndexManager extends LedgerIndexComponent
{
    use BuildsLedgerListSignature;
    use HandlesFileInspectorSelection;
    use WithPagination;

    /** 1 ページの件数として許す値。ほかの値は既定（100）に直す。 */
    public const PER_PAGE_OPTIONS = LedgerListPreferences::PER_PAGES;

    /** 1 通で受け付ける対象の切り替えの件数の上限（#551）。画面側は押した分を溜めて送る。 */
    private const MAX_SCOPE_TOGGLES_PER_REQUEST = 200;

    /**
     * ページの送り方（実装計画 決定 10）。pages はデスクトップのページャ、load はモバイルの段階読み込み。
     * ブラウザが画面の配置（幅 1023px 以下）を判定して resolveStreamMode() で渡す。
     */
    #[Locked]
    public string $streamMode = 'pages';

    /** 段階読み込みで読み込んだ件数。0 は 1 ページの件数と同じ（最初の 1 回分）。 */
    #[Locked]
    public int $loaded = 0;

    /**
     * 期間（記録の作成日で絞る。LedgerListPeriod の値、空は指定なし）。URL に残す。
     * 不正値は updated フックと mount で指定なしに直す。
     */
    #[Url(as: 'period', except: '')]
    public string $period = '';

    /**
     * 「自分の」（#656）。作った人か直近で変えた人が自分のレコードだけに絞る。URL に `mine=1` で残す。
     * 絞る相手は常にログイン中の本人で、クライアントから別の利用者の ID は受けない。
     */
    #[Url(as: 'mine', except: false)]
    public bool $mine = false;

    /** 検索語の「@自分」を「自分の」の切り替えに替えたときの、残りの検索語。替えていなければ null（#656）。 */
    #[Locked]
    public ?string $mineWordSearch = null;

    /** 前回、件数を数えたときの条件の署名。同じなら件数を数え直さない（旧一覧の件数のキャッシュと同じ）。 */
    #[Locked]
    public string $listCountSignature = '';

    /**
     * 前回、数えた件数。数え直しを省くときはこの値を使う。
     * totalRecords はクライアントから書き換えられる（基底クラスのイベントの受け口もある）ので使わない。
     */
    #[Locked]
    public int $listKnownTotal = 0;

    /**
     * 前回、数えた台帳定義ごとの件数と内訳（流れの順）。件数と同じく、数え直さない回はこれを使う。
     *
     * @var array<int, array{hits: int, statuses: array<string, int>, score: float}>
     */
    #[Locked]
    public array $listDefineCounts = [];

    /** 前回の条件と並び順と 1 ページの件数の署名。変わったら 1 ページ目へ戻す。 */
    #[Locked]
    public string $listPageSignature = '';

    /** フォルダのドロワーの開閉。レールの常設ツリーとは別に、一覧へ重ねて開く（提案書 §32）。 */
    public bool $drawerOpen = false;

    /** ドロワーのピン留め（#514、モックの #railPin）。固定中は一覧を右へ寄せ、閉じる操作まで開いたままにする。 */
    public bool $drawerPinned = false;

    /**
     * 記録の描画を後回しにしているか（#514 §5-21）。
     * フォルダツリーの操作（移動、対象の切り替え）の応答では、ツリーと件数の表示を先に返し、重い記録の描画（セルごとの HTML）は
     * 次の往復（loadRecords）に回す。ツリーの操作から記録が出るまで、ツリーの表示が待たされないようにするため。
     */
    public bool $recordsPending = false;

    /** 後回しにするたびに増やす。骨組みの要素のキーに使い、続けて操作しても loadRecords が必ず走るようにする。 */
    public int $recordsPendingNonce = 0;

    /**
     * 検索オプションの「検索の方法」を既定に戻す（#514 §5-17）。専門用語と類義語はオン、意味検索と # の部分一致はオフ。
     * 並び、ステータス、期間は検索条件なので触らない（条件のクリアは clearAllConditions）。
     */
    public function resetSearchOptions(): void
    {
        // 意味検索のオフが、退避してあった類義語の状態の復元と並びの戻しを持つ。これを先に通し、
        // そのあとで既定の値を書く（先に書くと、退避した古い値で上書きされる）。
        $this->useSemanticSearch = false;
        $this->updatedUseSemanticSearch(false);

        $this->useTechnicalTerm = true;
        $this->useScopePartialMatch = false;
        $this->useSynonym = true;
        $this->initSearchContext();
        $this->resetPage();
    }

    /**
     * 畳んだレールの対象アイコンの件数印（モック v15 の #miniScopeN）。
     * 今いるフォルダ配下の全台帳数と、そのうち対象に含めた台帳数。
     * selectAllInCurrentFolder と同じ問い合わせで数える（表示だけ。算出は変えない）。
     *
     * フラグが true のときは、母集団を選択全体（今いるフォルダの部分木と飛地の部分木）へ広げる（#551、計画 §2.4）。
     * 数え方は ScopeExclaveResolver に置く。要約（FolderTree::buildScopeSummary）と同じ規則にするためである。
     *
     * @return array{included: int, total: int, excluded: array<int, string>}|null 今いるフォルダが無ければ null（印を出さない）。
     */
    private function railScopeCount(): ?array
    {
        if (empty($this->currentFolderId)) {
            return null;
        }

        // 読み取れるフォルダの台帳だけを数える。ツリーの件数（FolderTree）と同じ範囲にして、レールとツリーで食い違わせない。
        $readable = array_flip(array_map('intval', app(WritableFolderRepository::class)->getReadableFolderIds(auth()->user())));

        if ($this->scopeExclaveEnabled()) {
            $scope = app(ScopeExclaveResolver::class)->resolve(
                app(FolderTreeDataService::class)->loadFolders(),
                (int) $this->currentFolderId,
                array_map('intval', (array) $this->selectedLedgerDefineIds),
            );
            $folderIds = collect($scope['folderIds'])->filter(fn ($id) => isset($readable[(int) $id]));
        } else {
            $folderIds = Folder::descendantsAndSelf($this->currentFolderId)->pluck('id')
                ->filter(fn ($id) => isset($readable[(int) $id]));
        }

        $titles = LedgerDefine::whereIn('folder_id', $folderIds)->pluck('title', 'id');
        $ids = $titles->keys()->map(fn ($id) => (int) $id)->all();
        // 「自分の」だけのときは、選んでいなくても全部の台帳から出す（listTargets と同じ）。「0/6」「外している」と出さない（#656）。
        $selected = $this->mine && $this->nothingSelected() ? $ids : array_map('intval', (array) $this->selectedLedgerDefineIds);

        return [
            'included' => count(array_intersect($ids, $selected)),
            'total' => count($ids),
            // 外している台帳の名前（フォルダの帯に出す）。
            'excluded' => $titles->reject(fn ($title, $id) => in_array((int) $id, $selected, true))->values()->all(),
        ];
    }

    /**
     * 対象のチェックを、今いるフォルダの外のフォルダ行にも広げる切替（#551）。
     * false のときは今いるフォルダ配下だけで数える（現行のまま）。切り戻しの第一手段。
     */
    private function scopeExclaveEnabled(): bool
    {
        return (bool) config('ledgerleap.features.ledger_v2_scope_exclave');
    }

    /**
     * 飛地を残すかどうかを尋ねている移動先（#551、計画 §2.5）。null のときは尋ねていない。
     * フラグが true で、対象が今いるフォルダーの外にもあるときの移動だけで入る。
     * ダイアログはドロワーの外（この画面の根）に置く。ドロワーは backdrop-filter を持つため、
     * 中に置くと固定配置がドロワー基準になり、切り取られる。
     * 値はサーバだけが入れる（クライアントから書き換えられない）。
     */
    #[Locked]
    public ?int $movePendingFolderId = null;

    /**
     * 上の 3 択のダイアログの開閉（#551）。maryUI のモーダルが真偽の値で開閉するため、
     * 尋ねている移動先（movePendingFolderId）とは別に持つ。閉じ方（×、Esc、背景）は 3 つあり、
     * どれでも尋ねている移動先を捨てる（updatedShowMoveScopeModal）。
     * 値はクライアントからも書ける（閉じるため）。ただし尋ねている移動先はサーバだけが入れるので、
     * クライアントが true にしても、選ぶ先は無いままである。
     */
    public bool $showMoveScopeModal = false;

    /**
     * 台帳定義の作成のダイアログ（#574 X10、DF-A02 / C09 / C16）。開き方（元の台帳、複製か）はサーバだけが入れる。
     * 作る権限は開く操作で調べ、保存のたびに作成の部品（DefineCreate）が Gate で調べ直す。
     */
    public bool $showDefineCreate = false;

    #[Locked]
    public bool $defineCreateCopy = false;

    #[Locked]
    public ?int $defineCreateSource = null;

    #[Locked]
    public ?int $defineCreateFolderId = null;

    /** @param  int|null  $source  元にする台帳定義の ID（今のスペースのもの。候補に入るかは DefineCreate が判定する） */
    public function openDefineCreate(bool $copy = false, ?int $source = null): void
    {
        if (! app(UserService::class)->hasPermission(auth()->user(), 'create_ledger_defines')) {
            abort(403);
        }
        $this->defineCreateCopy = $copy;
        $this->defineCreateSource = $source;
        $this->defineCreateFolderId = $this->currentFolderId ? (int) $this->currentFolderId : null;
        $this->showDefineCreate = true;
        $this->renderForOpenedDialog();
    }

    /**
     * 今いるフォルダーに台帳の枠組みを作れるか。フォルダーの「⋯」メニュー、ツリーのメニュー、
     * 枠組みが 0 件のフォルダーの案内のボタンが、同じ判定で出し分ける。
     * 開く操作（openDefineCreate）と保存（DefineCreate::store）が、権限を改めて検査する。
     */
    public function canCreateDefineInCurrentFolder(): bool
    {
        return ! empty($this->currentFolderId)
            && app(UserService::class)->hasPermission(auth()->user(), 'create_ledger_defines');
    }

    /**
     * ダイアログやシートを開く操作は、必ずそのリクエストで描き直す。
     * ドロワーの開閉（updatedDrawerOpen）は描き直さない作りで、利用者がドロワーを開いたあと、次の往復に開閉の値が相乗りする。
     * その往復でこの操作が呼ばれると、基底の skipRender() が描画を止め、状態（show*）は true なのに
     * 中身の空のダイアログが開き、Esc でも閉じなくなっていた（0 件のフォルダーなど、他に往復が無い画面で表に出る）。
     */
    private function renderForOpenedDialog(): void
    {
        $this->forceRender();
        \Livewire\store($this)->unset('skipRender');
    }

    /** 読むパネルから承認や差し戻しをしたとき、一覧の状態の札を取り直すため、再描画させる。 */
    #[On('workflowUpdated')]
    public function onWorkflowUpdated(): void {}

    #[On('close-define-create')]
    public function closeDefineCreate(): void
    {
        $this->showDefineCreate = false;
        $this->defineCreateSource = null;
    }

    /**
     * フォルダの作成と編集のシート（#575 X11、DF-F01〜F10）。開き方（どのフォルダか、どの親の下か）はサーバだけが入れる。
     * 開く操作で作る・設定する権限を調べ、保存と削除は部品（FolderFormV2）が Gate で調べ直す。
     */
    public bool $showFolderSheet = false;

    #[Locked]
    public ?int $folderSheetId = null;

    #[Locked]
    public ?int $folderSheetParentId = null;

    /** 保存や削除のあと、フォルダーの木を作り直すための数。木の wire:key に入れる */
    #[Locked]
    public int $folderTreeVersion = 0;

    /** @param  int|null  $folderId  設定するフォルダー。null なら $parentId の下に作る */
    public function openFolderSheet(?int $folderId = null, ?int $parentId = null): void
    {
        $user = auth()->user();
        if ($folderId !== null) {
            $folder = Folder::find($folderId);
            abort_unless($folder && Gate::allows('update', $folder), 403);
        } else {
            $parent = $parentId ? Folder::find($parentId) : null;
            // 親を指定したのに見つからない（存在しない、別のスペースのフォルダ）ときは、親なしの作成に読み替えず拒否する（#576）
            abort_if($parentId && ! $parent, 403);
            abort_unless($parent ? Gate::allows('create', [Folder::class, $parent]) : $user->can('create', Folder::class), 403);
        }
        $this->folderSheetId = $folderId;
        $this->folderSheetParentId = $parentId ?? ($folderId === null ? ($this->currentFolderId ? (int) $this->currentFolderId : null) : null);
        $this->showFolderSheet = true;
        $this->renderForOpenedDialog();
    }

    #[On('close-folder-sheet')]
    public function closeFolderSheet(): void
    {
        $this->showFolderSheet = false;
        $this->folderSheetId = null;
        $this->folderSheetParentId = null;
    }

    #[On('folderSavedAndRefreshList')]
    public function refreshAfterFolderSaved(): void
    {
        $this->folderTreeVersion++;
    }

    /**
     * アクセスと権限と活動履歴のモーダル（#514、モック v15 の台帳の管理ボタン）。
     * 旧一覧の RecordsTable と同じ状態をこの画面でも持つ。旧一覧は自前のモーダルを持ち、ここには依存しない。
     */
    public bool $showPermissionModal = false;

    public bool $showActivityModal = false;

    /** 変更を頼む人だけの層（読めない台帳向け）。対象は openChangeContacts でだけ決める。 */
    public bool $showChangeContactsModal = false;

    #[Locked]
    public ?int $changeContactsDefineId = null;

    public ?string $modalTitle = null;

    public ?int $modalResourceId = null;

    public ?string $modalResourceType = null;

    /** 表示 5 段（密度と現場を 1 つにしたもの）。tight / standard / comfortable / glove / thick。 */
    public string $density = 'standard';

    /** 文字の大きさ（密度とは別の設定）。standard / large。 */
    public string $textSize = 'standard';

    /** 一覧の形。auto は初回にブラウザの pointer 判定で確定する。table / card。 */
    /** 利用者の選択（自動、表、カード）。選択欄にバインドされ、自動のまま保つ。実際の形は effectiveShape()。 */
    public string $shape = 'auto';

    /**
     * ブラウザが報告した判定（真 = タッチか狭い幅でカード）。まだ報告が無いときは null。
     * 自動のときの形は、これで決める。選択（shape）を上書きしない（#518）。
     */
    #[Locked]
    public ?bool $pointerCoarse = null;

    /** 添付の見せ方（#514）。利用者ごとに全体で 1 つ。icon / compact / full。 */
    public string $fileMode = LedgerListPreferences::FILE_MODE_DEFAULT;

    /** 列見出しの下のフィルタ入力を出すか（#514）。利用者ごとに全体で 1 つ。 */
    public bool $columnFilter = true;

    /** フォルダドロワーの幅（px）。利用者ごとに保存する（全体で 1 つ）。 */
    public int $drawerWidth = LedgerListPreferences::DRAWER_WIDTH_DEFAULT;

    /** 読むパネルの幅（px）。利用者ごとに 1 つ。引いたあとに setReadWidth で保存する。 */
    public int $readWidth = LedgerListPreferences::READ_WIDTH_DEFAULT;

    public const DRAWER_WIDTH_MIN = LedgerListPreferences::DRAWER_WIDTH_MIN;

    public const DRAWER_WIDTH_MAX = LedgerListPreferences::DRAWER_WIDTH_MAX;

    public const DENSITIES = LedgerListPreferences::DENSITIES;

    public const TEXT_SIZES = LedgerListPreferences::TEXT_SIZES;

    public const SHAPES = LedgerListPreferences::SHAPES;

    public const FILE_MODES = LedgerListPreferences::FILE_MODES;

    /**
     * 台帳定義ごとの列の設定（台帳定義 ID => hidden / widths / pin）。users.ui_preferences と同期する。
     *
     * @var array<int, array{hidden: array<int, int>, widths: array<int, int>, pin: int, folded: bool, order: array<int, int>}>
     */
    public array $columnPrefs = [];

    /**
     * 利用者設定（表示 5 段、文字の大きさ、一覧の形、列の設定）を読み込む。
     * mount() の引数やテストで既に指定された値は、保存された設定で上書きしない。
     */
    public function mount(SearchRequest $request, $folderId = null, $defineId = null)
    {
        parent::mount($request, $folderId, $defineId);

        $this->period = LedgerListPeriod::normalize($this->period);

        $prefs = app(LedgerListPreferences::class)->forUser(auth()->user());
        if ($this->density === 'standard') {
            $this->density = $prefs['density'];
        }
        if ($this->textSize === 'standard') {
            $this->textSize = $prefs['text_size'];
        }
        if ($this->shape === 'auto') {
            $this->shape = $prefs['shape'];
        }
        if ($this->fileMode === LedgerListPreferences::FILE_MODE_DEFAULT) {
            $this->fileMode = $prefs['file_mode'];
        }
        $this->columnFilter = $prefs['column_filter'];
        // 1 ページの件数。URL（?pp=）で指定があればそれを使い、無ければ利用者の設定。
        if (in_array(request()->query('pp'), [null, ''], true)) {
            $this->perPage = $prefs['per_page'];
        }
        $this->drawerWidth = $prefs['drawer_width'];
        $this->readWidth = $prefs['read_width'];
        $this->columnPrefs = $prefs['columns'];

        // 記録を消した後など、転送で受け取った完了の知らせを出す（旧の一覧は RecordsTable が出していた）。
        if (session()->has('success')) {
            $this->success(session('success'));
        }
    }

    /**
     * フォルダドロワーの幅を保存する（#514）。利用者ごとに全体で 1 つ。範囲は LedgerListPreferences が丸める。
     * 描画は不要（幅は画面側の CSS 変数が受ける）ので、保存だけして描き直さない。
     */
    public function setDrawerWidth(int $width): void
    {
        $this->drawerWidth = max(self::DRAWER_WIDTH_MIN, min(self::DRAWER_WIDTH_MAX, $width));
        $saved = $this->savePreferences(['drawer_width' => $this->drawerWidth]);
        $this->drawerWidth = $saved['drawer_width'];
        $this->skipRender();
    }

    /**
     * 読むパネルの幅を保存する（#636）。ドロワーの幅と同じ作り。範囲は LedgerListPreferences が丸める。描画は不要。
     */
    public function setReadWidth(int $width): void
    {
        $this->readWidth = max(LedgerListPreferences::READ_WIDTH_MIN, min(LedgerListPreferences::READ_WIDTH_MAX, $width));
        $saved = $this->savePreferences(['read_width' => $this->readWidth]);
        $this->readWidth = $saved['read_width'];
        $this->skipRender();
    }

    public function toggleDrawer(): void
    {
        // 固定中でも、閉じる操作では閉じて固定も外す（モックの #railClose と同じ）。
        if ($this->drawerOpen && $this->drawerPinned) {
            $this->drawerPinned = false;
            $this->drawerOpen = false;
            $this->skipRender();

            return;
        }
        $this->drawerOpen = ! $this->drawerOpen;
        $this->skipRender();
    }

    /**
     * ドロワーの開閉と固定は、画面側（Alpine）が $wire の値で先に切り替える。サーバは値を持つだけで、描き直さない。
     * 描き直すと、記録の全セルを組み直す往復（数秒）が、ドロワーを開くだけで走ってしまう。
     */
    public function updatedDrawerOpen(): void
    {
        $this->skipRender();
    }

    public function updatedDrawerPinned(): void
    {
        $this->skipRender();
    }

    /**
     * ドロワーを閉じ、固定も外す（ドロワーの ×、#514）。
     * toggleDrawer は「開く」側にも倒れるので、ホバーの一時展開（peek）中に × で呼ぶと開いたまま残っていた。
     */
    public function closeDrawer(): void
    {
        $this->drawerOpen = false;
        $this->drawerPinned = false;
        $this->skipRender();
    }

    /**
     * フォルダの移動と対象の切り替えは、ツリーの表示を先に返し、記録の描画は次の往復へ回す（recordsPending）。
     * 基底のイベントの受け口を上書きする。属性は上書き側にも付ける。
     *
     * フラグが true で、対象が今いるフォルダーの外にもあるときは、移さずに「残す / 捨てる / やめる」を尋ねる（#551、計画 §2.5）。
     * 尋ねた後の「残す」では、基底が対象を移動先へ置き換えた後に、移す前の対象へ戻す（計画 §3 S3）。
     * 基底の本体は複製しない。戻した後の値で、メタデータと対象のフォルダーの集合を作り直す。
     */
    #[On('currentFolderChangeRequested')]
    public function changeCurrentFolder($newFolderId, bool $keepScope = false, bool $force = false)
    {
        if (! $keepScope && ! $force && $this->shouldAskBeforeMoving((int) $newFolderId)) {
            $this->movePendingFolderId = (int) $newFolderId;
            $this->showMoveScopeModal = true;

            // 尋ねるだけの往復で、一覧の本体を描き直さない。押してからダイアログが出るまでの待ちを短くする。
            // 尋ねている移動先と開閉は応答の状態に載るため、画面のダイアログは開く。
            $this->skipRender();

            return;
        }

        $keptDefineIds = $keepScope ? array_map('intval', (array) $this->selectedLedgerDefineIds) : [];
        $keptFolderIds = $keepScope ? array_map('intval', (array) $this->selectedFolderIds) : [];

        parent::changeCurrentFolder($newFolderId);

        if ($keepScope) {
            // 移り先の配下も対象に足す（ダイアログの「対象に足す」）。移す前の対象をそのまま使うだけでは、
            // 押したフォルダーの配下が対象から漏れ、押してもチェックが付かない（利用者の指摘）。
            // 基底が今入れた値（移り先の配下の台帳）を読み、移す前の対象と合わせる。
            $destinationDefineIds = array_map('intval', (array) $this->selectedLedgerDefineIds);
            $merged = array_values(array_unique(array_merge($keptDefineIds, $destinationDefineIds)));
            sort($merged);
            $this->selectedLedgerDefineIds = $merged;
            // 対象のフォルダーの集合は、新しい母集団（今いるフォルダーの部分木と飛地の部分木）に、
            // 移す前に対象へ入れてあったフォルダーを足す。母集団の規則は台帳から部分木をたどるため、
            // 台帳を持たないフォルダーは母集団に出てこない。足さないと、そのチェックが外れて見える（利用者の指摘）。
            $this->selectedFolderIds = array_values(array_unique(array_merge(
                $this->scopeFolderIds((int) $this->currentFolderId, $merged),
                $keptFolderIds,
            )));
            sort($this->selectedFolderIds);
            // 基底は置き換えた後の値でメタデータを作っている。合わせた値で作り直す。
            // 見落としがちな点: 基底が dispatch した currentFolderChangedByMain は、置き換えた後の
            // newSelectedFolderIds を運んでいる。ここで作り直しても、その 1 通は再送しない。
            // 新一覧のツリーはこのイベントを購読せず、親のこの値（selectedLedgerDefineIds）を受け取って描く。
            // 購読者を増やすときは、この 1 通が移動先の集合を運ぶことを前提にしないこと。
            $this->updateSearchMetadata();
        }

        $this->deferRecords();
    }

    /** 押したフォルダを対象へ足して移る（ダイアログの「対象に足す」）。移す前の対象に、移り先の配下を足す。 */
    public function keepScopeAndMove(): void
    {
        $folderId = $this->movePendingFolderId;
        $this->movePendingFolderId = null;
        $this->showMoveScopeModal = false;

        if ($folderId !== null) {
            $this->changeCurrentFolder($folderId, true);
        }
    }

    /** 対象を移り先だけに置き換えて移る（ダイアログの「対象を置き換える」）。対象は移動先の配下すべてに戻る（現行と同じ）。 */
    public function discardScopeAndMove(): void
    {
        $folderId = $this->movePendingFolderId;
        $this->movePendingFolderId = null;
        $this->showMoveScopeModal = false;

        if ($folderId !== null) {
            $this->changeCurrentFolder($folderId, false, true);
        }
    }

    /** 移るのをやめる。今いるフォルダーも対象も変えない。 */
    public function cancelScopeMove(): void
    {
        $this->movePendingFolderId = null;
        $this->showMoveScopeModal = false;
    }

    /**
     * 3 択のダイアログを閉じたとき（#551）。×、Esc、背景のどれでも、尋ねている移動先を捨てる。
     * 尋ねたままにすると、次に別のフォルダーを押したときに古い移動先へ移ってしまう。
     */
    public function updatedShowMoveScopeModal(bool $value): void
    {
        if (! $value) {
            $this->movePendingFolderId = null;
        }
    }

    /**
     * 今いるフォルダーを移る前に確認を出すか（計画 §2.5。2026-10-18 に条件を広げた）。
     *
     * 出すのは、フラグが true で、移り先が今いるフォルダーと違い、対象が「今いるフォルダーの配下すべて」と
     * 違うときである。対象を選び直している（飛地を作った、一部だけ外した）ときに移ると、その選び直しが
     * 失われるためである。既定のまま（配下すべて）なら、移っても失うものが無いので尋ねない。
     * 対象が空のときも尋ねない。同じフォルダーをもう一度押したときは移り先が同じなので尋ねない。
     *
     * 2026-10-18 より前は、対象の台帳が今いるフォルダーの部分木の外にあるときだけ尋ねていた。
     * 台帳を持たないフォルダーを 1 つだけ選んだ場合など、部分選択でも黙って消えていた（利用者の指摘）。
     */
    private function shouldAskBeforeMoving(int $newFolderId): bool
    {
        if (! $this->scopeExclaveEnabled()) {
            return false;
        }

        if ($newFolderId === (int) $this->currentFolderId || empty($this->currentFolderId)) {
            return false;
        }

        $selectedFolderIds = array_map('intval', (array) $this->selectedFolderIds);
        $selectedDefineIds = array_map('intval', (array) $this->selectedLedgerDefineIds);
        if ($selectedFolderIds === [] && $selectedDefineIds === []) {
            return false;   // 対象が無ければ、移っても失うものが無い。
        }

        // 今いるフォルダーの配下すべて（既定の対象）と違うか。フォルダーの集合で先に見る。
        $subtreeFolderIds = Folder::descendantsAndSelf($this->currentFolderId)->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        sort($selectedFolderIds);

        if ($selectedFolderIds !== $subtreeFolderIds) {
            return true;
        }

        // フォルダーの集合が同じでも、台帳を一部だけ外している（三状態の mixed）ことがある。
        $subtreeDefineIds = LedgerDefine::whereIn('folder_id', $subtreeFolderIds)->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        sort($selectedDefineIds);

        return $selectedDefineIds !== $subtreeDefineIds;
    }

    /**
     * 対象のフォルダーの集合（今いるフォルダーの部分木と飛地の部分木）を解く（計画 §3 S3）。
     * 「対象に足す」の後、対象の台帳とフォルダーの集合を食い違わせないため、要約と同じ規則を使う（§2.4）。
     *
     * @param  array<int, int>  $defineIds  残す台帳定義 ID
     * @return array<int, int>
     */
    private function scopeFolderIds(int $currentFolderId, array $defineIds): array
    {
        $folderIds = app(ScopeExclaveResolver::class)->resolve(
            app(FolderTreeDataService::class)->loadFolders(),
            $currentFolderId,
            $defineIds,
        )['folderIds'];

        // 基底の組み立て（descendantsAndSelf()->sort()）と同じ並びにする。
        sort($folderIds);

        return $folderIds;
    }

    #[On('focusLedgerDefineRequested')]
    public function focusLedgerDefine($defineId)
    {
        parent::focusLedgerDefine($defineId);
        $this->deferRecords();
    }

    /**
     * 対象のフォルダーのトグル。フラグが true のときは、読めないフォルダーを対象へ足さない（#551、計画 §2.6）。
     * ツリーは読み取り権限で絞らずに全フォルダーを描くため、足す経路だけをサーバーで確かめる。
     * 外す経路と、選択を空にする操作（ID 1）は通す（権限が変わった後でも片付けられるように）。
     * 基底の本体は複製しない。属性は上書き側にも付ける。
     */
    #[On('folderIdToggled')]
    public function toggleFolderId($folderId)
    {
        if ($this->scopeExclaveEnabled() && ! $this->folderCanBeAdded((int) $folderId)) {
            return;
        }

        parent::toggleFolderId($folderId);
        $this->deferRecords();
    }

    /**
     * そのフォルダーを対象へ足してよいか（計画 §2.6）。
     * 基底の枝と同じ判定に合わせる。足す経路だけを確かめ、外す経路は権限を問わない。
     */
    private function folderCanBeAdded(int $folderId): bool
    {
        if ($folderId === 1) {
            return true;   // 基底では選択を空にする操作であり、足す経路ではない。
        }

        if (in_array($folderId, array_map('intval', (array) $this->selectedFolderIds))) {
            return true;   // すでに対象にあるフォルダーは、外す操作になる。
        }

        return in_array(
            $folderId,
            array_map('intval', app(WritableFolderRepository::class)->getReadableFolderIds(auth()->user())),
        );
    }

    #[On('ledgerDefineIdToggled')]
    public function toggleLedgerDefineId($ledgerDefineId)
    {
        parent::toggleLedgerDefineId($ledgerDefineId);
        $this->deferRecords();
    }

    /**
     * まとめて送られた対象の切り替えを、押した順に適用する（#551）。
     *
     * ドロワーの画面側（ledger-v2-folder-tree.js）が押した分を溜め、FolderTree::requestScopeToggles が
     * 1 通でここへ渡す。押すたびに往復すると、複数入れるほど待ち時間が積み上がるためである。
     *
     * 受け取るのは切り替えではなく、押した後に見えている状態（on = 入れたい / 外したい）。切り替えとして
     * 受けると、親と子を続けて外したときに、先に外した分で子が「外れている → 入れる」になって戻る。
     * 状態で受ければ、同じ行を何度受けても、順番が前後しても、結果は同じになる。
     * すでにその状態の行は何もしない。入れる / 外すの仕組みは単独の受け口（toggleFolderId /
     * toggleLedgerDefineId）が持つものをそのまま使い、読めないフォルダーを足さない判断もそちらに任せる。
     *
     * 受け取る値は画面から来る。種類は決め打ちの 2 つに限り、状態は真偽、ID は正の整数だけを通す。
     *
     * この 1 通は描き直しを伴わない（#[Renderless]）。押した回数だけ一覧を描き直さないためである。
     * 記録は後回し（deferRecords）になるため、次の描き直し（renderScopeChanges）で骨組みが出て、
     * 続けて本体が届く。
     *
     * @param  mixed  $ops  array<int, array{kind?: string, id?: int|string, on?: bool}>
     */
    #[On('scopeTogglesRequested')]
    #[Renderless]
    public function applyScopeToggles($ops): void
    {
        if (! is_array($ops)) {
            return;
        }

        foreach (array_slice($ops, 0, self::MAX_SCOPE_TOGGLES_PER_REQUEST) as $op) {
            if (! is_array($op) || ! is_bool($op['on'] ?? null)) {
                continue;
            }

            $rawId = $op['id'] ?? null;
            if (! is_int($rawId) || $rawId <= 0) {
                continue;   // 正の整数だけを通す。小数、文字列、配列、真偽は通さない。
            }

            $id = $rawId;

            $on = $op['on'];
            $kind = $op['kind'] ?? null;

            if ($kind === 'folder') {
                if ($on === in_array($id, array_map('intval', (array) $this->selectedFolderIds), true)) {
                    continue;   // すでに入っている / 外れている。
                }

                if ($on && $this->scopeExclaveEnabled() && ! $this->folderCanBeAdded($id)) {
                    continue;   // 足す経路だけを確かめる（S4、計画 §2.6）。外す経路は権限を問わない。
                }

                $this->toggleFolderId($id);
            } elseif ($kind === 'define') {
                if ($on === in_array($id, array_map('intval', (array) $this->selectedLedgerDefineIds), true)) {
                    continue;
                }

                $this->toggleLedgerDefineId($id);
            }
        }
    }

    /**
     * 溜まった押下の結果を、画面へ 1 回だけ描き直す（#551）。
     *
     * 押し続けている間は描き直さず、手が止まってから画面側がここを 1 通だけ呼ぶ。
     * 記録は後回し（deferRecords）になっているため、この描き直しでは骨組みが出て、
     * 続けて記録の本体が届く（骨組みの x-init が loadRecords を呼ぶ）。
     */
    #[On('scopeChangesRequested')]
    public function renderScopeChanges(): void
    {
        // 描き直すだけでよい（状態は applyScopeToggles が入れ終えている）。
    }

    private function deferRecords(): void
    {
        $this->recordsPending = true;
        $this->recordsPendingNonce++;
    }

    /** 後回しにした記録の描画を行う（骨組みの x-init が呼ぶ）。次の描画から通常どおり記録を出す。 */
    public function loadRecords(): void
    {
        $this->recordsPending = false;
    }

    /**
     * 対象の要約の「すべて」（#514）。今いるフォルダの配下すべてを対象に戻す。
     */
    #[On('ledgerScopeAllRequested')]
    public function selectAllInCurrentFolder(): void
    {
        if (empty($this->currentFolderId)) {
            return;
        }

        $this->selectedFolderIds = Folder::descendantsAndSelf($this->currentFolderId)->pluck('id')->sort()->values()->toArray();
        $this->selectedLedgerDefineIds = LedgerDefine::whereIn('folder_id', $this->selectedFolderIds)->pluck('id')->sort()->values()->toArray();
        $this->updateSearchMetadata();
        $this->deferRecords();
    }

    /**
     * 対象の要約の「直下だけ」（#514）。今いるフォルダの直下の台帳だけを対象にする。
     * 母集団が変わる操作である（2026-10-05 の回答）。
     */
    #[On('ledgerScopeDirectRequested')]
    public function selectDirectDefinesOnly(int $folderId): void
    {
        $folderId = $folderId > 0 ? $folderId : (int) $this->currentFolderId;
        if ($folderId <= 0) {
            return;
        }

        $this->selectedFolderIds = [$folderId];
        $this->selectedLedgerDefineIds = LedgerDefine::where('folder_id', $folderId)->pluck('id')->sort()->values()->toArray();
        $this->updateSearchMetadata();
        $this->deferRecords();
    }

    /**
     * 新一覧のフォルダ移動の URL（#514）。旧一覧の /ledger 系ではなく /ledger-v2 系を履歴に残す。
     */
    protected function folderChangeUrl(int $folderId): string
    {
        return $folderId === 1
            ? route('ledgerV2.index', ['tenant' => tenant()->id])
            : route('ledgerV2.byFolder', ['tenant' => tenant()->id, 'folderId' => $folderId]);
    }

    /** クライアントから書き込まれた値が一覧の見た目を壊さないよう、許す値だけを受け付ける。 */
    public function updatedDensity(): void
    {
        $this->density = in_array($this->density, self::DENSITIES, true) ? $this->density : 'standard';
        $this->savePreferences(['density' => $this->density]);
    }

    public function updatedTextSize(): void
    {
        $this->textSize = in_array($this->textSize, self::TEXT_SIZES, true) ? $this->textSize : 'standard';
        $this->savePreferences(['text_size' => $this->textSize]);
    }

    public function updatedShape(): void
    {
        $this->shape = in_array($this->shape, self::SHAPES, true) ? $this->shape : 'auto';
        $this->savePreferences(['shape' => $this->shape]);
    }

    public function updatedFileMode(): void
    {
        $this->fileMode = in_array($this->fileMode, self::FILE_MODES, true) ? $this->fileMode : LedgerListPreferences::FILE_MODE_DEFAULT;
        $saved = $this->savePreferences(['file_mode' => $this->fileMode]);
        $this->fileMode = $saved['file_mode'];
    }

    /** 列フィルタの出し入れ（検索バンドのボタン）。保存して、シェルの data 属性を描き直す。 */
    public function toggleColumnFilter(): void
    {
        $this->columnFilter = $this->savePreferences(['column_filter' => ! $this->columnFilter])['column_filter'];
    }

    /**
     * 列見出しの ⋮ メニューから、並びの向きを明示して並べ替える（#514、モック v15 の thmenu）。
     * 見出しの並び替えボタン（基底の sort）は向きを切り替えるが、メニューは昇順と降順を直接指定する。
     * 条件が変わると listPage() の署名が変わり、1 ページ目へ戻る。
     */
    public function sortColumn(string $column, string $direction, ?string $label = null): void
    {
        if (! in_array($direction, ['asc', 'desc'], true)) {
            return;
        }
        $this->orderBy = $column;
        $this->orderAsc = $direction === 'asc';
        $this->orderByLabel = $label ?? $this->getStandardSortLabel($column);
    }

    /** 列の表示と非表示を切り替える。 */
    public function toggleColumn(int $defineId, int $columnId): void
    {
        $setting = $this->columnSetting($defineId);
        $hidden = $setting['hidden'];
        $setting['hidden'] = in_array($columnId, $hidden, true)
            ? array_values(array_diff($hidden, [$columnId]))
            : [...$hidden, $columnId];
        $this->saveColumnSetting($defineId, $setting);
    }

    /** 列の幅（px）を保存する。範囲は LedgerListPreferences が丸める。 */
    public function setColumnWidth(int $defineId, int $columnId, int $width): void
    {
        $setting = $this->columnSetting($defineId);
        $setting['widths'][$columnId] = $width;
        $this->saveColumnSetting($defineId, $setting);
    }

    /**
     * 列の幅をまとめて保存する（#514）。1 列だけ保存すると、固定レイアウトになったときに
     * 未設定の列が既定幅に揃い、同じ台帳の列が同じ幅に見える。つまみを離した時点の
     * 全データ列の幅を一度に保存する。範囲は LedgerListPreferences が丸める。
     *
     * @param  array<int|string, int>  $widths  データ列 ID => 幅（px）
     */
    public function setColumnWidths(int $defineId, array $widths): void
    {
        $setting = $this->columnSetting($defineId);
        foreach ($widths as $columnId => $width) {
            if (! is_numeric($columnId) || ! is_numeric($width)) {
                continue;
            }
            $setting['widths'][(int) $columnId] = (int) $width;
        }
        $this->saveColumnSetting($defineId, $setting);
    }

    /** 先頭から固定するデータ列の数を保存する。 */
    public function setColumnPin(int $defineId, int $pin): void
    {
        $setting = $this->columnSetting($defineId);
        $setting['pin'] = $pin;
        $this->saveColumnSetting($defineId, $setting);
    }

    /**
     * 列の並び（画面の表示順だけ）を保存する。台帳定義に無い ID は捨てる。
     * 空配列なら定義の order 順へ戻る。
     *
     * @param  array<int, int|string>  $columnIds
     */
    public function setColumnOrder(int $defineId, array $columnIds): void
    {
        $define = LedgerDefine::query()->find($defineId);
        if (! $define || ! auth()->user()?->can('ledgerView', $define)) {
            return;
        }
        $valid = collect($define->column_define)->map(fn ($c) => (int) ($c->id ?? -1))->all();
        $ids = array_values(array_unique(array_filter(
            array_map('intval', array_filter($columnIds, 'is_numeric')),
            fn ($id) => in_array($id, $valid, true),
        )));
        $setting = $this->columnSetting($defineId);
        $setting['order'] = $ids;
        $this->saveColumnSetting($defineId, $setting);
    }

    /**
     * 並べ替えの受け口（wire:sort は item と position だけを渡す）。item は「台帳定義 ID:列 ID」。
     * 画面に出ている列（表示 Lv で絞った列）の中で動かし、Lv が違う列の席は動かさない。
     */
    public function moveColumn(string $item, int $position): void
    {
        // wire:sort:item の値は評価されずに文字列のまま届く（「定義ID:列ID」）。引用符が混じっても読めるよう外す。
        [$defineId, $columnId] = array_map('intval', array_pad(explode(':', trim($item, "'\" "), 2), 2, 0));
        $define = LedgerDefine::query()->find($defineId);
        if (! $define) {
            return;
        }
        $records = app(LedgerListRecords::class);
        $all = $records->applyColumnOrder(collect($define->column_define)->sortBy('order'), $this->columnSetting($defineId)['order']);
        $fullIds = $all->map(fn ($c) => (int) $c->id)->values()->all();
        $shown = $all->filter(fn ($c) => ($c->display_level ?? 3) <= (int) $this->displayLevel)->map(fn ($c) => (int) $c->id)->values()->all();
        if (! in_array($columnId, $shown, true)) {
            return;
        }
        $moved = array_values(array_diff($shown, [$columnId]));
        array_splice($moved, max(0, min($position, count($moved))), 0, [$columnId]);
        // 画面に出ている列の席へ、動かした後の順で入れ直す。
        $queue = $moved;
        foreach ($fullIds as $i => $id) {
            if (in_array($id, $shown, true)) {
                $fullIds[$i] = array_shift($queue);
            }
        }
        $this->setColumnOrder($defineId, $fullIds);
    }

    /** この台帳定義の列の設定（表示、幅、固定、並び）を初期状態へ戻す。たたみは列の設定ではないので保つ。 */
    public function resetColumns(int $defineId): void
    {
        $folded = $this->columnSetting($defineId)['folded'];
        $this->saveColumnSetting($defineId, ['hidden' => [], 'widths' => [], 'pin' => 0, 'folded' => $folded, 'order' => []]);
    }

    /**
     * 台帳ヘッダの「たたむ」の状態を保存する（実装計画 決定 11）。行を隠すだけで、件数とページの区切りは変えない。
     * 表示の切り替えは画面側（Alpine）が済ませているので、描画しない。描画すると一覧の取り直しになり、
     * 意味検索では検索そのものをやり直してしまう。状態は利用者ごと、台帳定義ごとに保存し、次に開いたときも保つ。
     */
    public function setFold(int $defineId, bool $folded): void
    {
        $setting = $this->columnSetting($defineId);
        $setting['folded'] = $folded;
        $this->saveColumnSetting($defineId, $setting);
        $this->skipRender();
    }

    /**
     * @return array{hidden: array<int, int>, widths: array<int, int>, pin: int, folded: bool, order: array<int, int>}
     */
    private function columnSetting(int $defineId): array
    {
        return ($this->columnPrefs[$defineId] ?? []) + ['hidden' => [], 'widths' => [], 'pin' => 0, 'folded' => false, 'order' => []];
    }

    private function saveColumnSetting(int $defineId, array $setting): void
    {
        $saved = $this->savePreferences(['columns' => [$defineId => $setting]]);
        $this->columnPrefs = $saved['columns'];
    }

    /**
     * 利用者設定を保存する。未認証なら何もしない。
     *
     * @param  array<string, mixed>  $patch
     * @return array<string, mixed>
     */
    private function savePreferences(array $patch): array
    {
        $user = auth()->user();
        $service = app(LedgerListPreferences::class);

        return $user ? $service->save($user, $patch) : $service->normalize($patch);
    }

    /**
     * ブラウザの判定を受け取る。自動のときの形を決める。
     * 粗いポインタ（タッチ）か、幅 1023px 以下（モバイルの配置）はカード、それ以外（マウスで広い幅）は表（決定 8、#518）。
     */
    public function resolveShape(bool $coarse): void
    {
        // 自動の選択は、選択欄に「自動」のまま残す。以前は shape を表かカードへ書き換えたため、
        // 「自動」を選ぶと選択欄が表かカードへ戻り、自動に見えなかった（#518）。
        $this->pointerCoarse = $coarse;
    }

    /**
     * 描画に使う形。選択が自動のときだけ pointer 判定で決める（報告が無ければ auto、骨組みを出す）。
     */
    public function effectiveShape(): string
    {
        if ($this->shape !== 'auto') {
            return $this->shape;
        }
        if ($this->pointerCoarse === null) {
            return 'auto';
        }

        return $this->pointerCoarse ? 'card' : 'table';
    }

    /**
     * 検索の対象になる台帳定義 ID と、その求め方。旧一覧と同じサービスで求める。
     *
     * @return array{ids: array<int, int>, mode: string}
     */
    #[Computed]
    public function listTargets(): array
    {
        $this->initSearchContext();
        $query = app(LedgerListQuery::class);
        $search = (string) $this->search;

        // 検索語があり、フォルダも台帳定義も選んでいなければグローバル検索（旧一覧と同じ判定）。
        // 「自分の」だけで開いたときも、全体から探す（#656）。何も絞らずに開いた一覧は、今までどおり空にする。
        $nothingSelected = $this->nothingSelected();
        $isGlobalSearch = $nothingSelected && ($search !== '' || $this->mine);
        $scopeDefineIds = $query->resolveScopeDefineIds(auth()->user(), $search, (bool) $this->useScopePartialMatch);
        if ($nothingSelected && $this->mine && auth()->user()) {
            // 読める台帳だけにする。マイポータルの件数と、CSV で出せるレコードに合わせる（#662）。
            $readable = $query->readableDefineIds(auth()->user());
            $scopeDefineIds = $scopeDefineIds === null ? $readable : array_values(array_intersect($scopeDefineIds, $readable));
        }

        return $query->resolveTargetDefineIds($this->selectedLedgerDefineIds, $isGlobalSearch, $scopeDefineIds);
    }

    private function nothingSelected(): bool
    {
        return empty($this->selectedLedgerDefineIds) && empty($this->selectedFolderIds);
    }

    /**
     * CSV 出力を一覧と同じ条件で絞るための検索設定（旧一覧 RecordsTable::exportSearchOptions() と同じ。§1.2、#514）。
     *
     * @return array{use_synonym: bool, use_technical_term: bool, status: string, period?: string, owner_id?: int}
     */
    #[Computed]
    public function exportSearchOptions(): array
    {
        return ExportCacheService::normalizeOptions([
            'use_synonym' => $this->useSynonym,
            'use_technical_term' => $this->useTechnicalTerm,
            'status' => $this->filterStatus,
            'period' => $this->period,
            'owner_id' => $this->ownerId(),
        ]);
    }

    /**
     * 1 ページ分の記録。リクエスト内で 1 度だけ引く。
     *
     * 条件を変える経路（検索、検索範囲、フォルダ、列フィルタ、並び替え、件数）は多く、多くが updated フックを通らない。
     * そこで、取得の直前に条件の署名を比べ、変わっていれば 1 ページ目へ戻す。初回（署名が空）は URL のページを守る。
     * 件数は、旧一覧と同じく、条件が同じなら数え直さない。意味検索は毎回数える。
     */
    #[Computed]
    public function listPage(): LedgerListPage
    {
        $search = (string) $this->search;
        $targetDefineIds = $this->listTargets['ids'];
        $semantic = config('rag.enabled', false) && $this->useSemanticSearch && $search !== '';
        $this->normalizePerPage();

        $countSignature = $this->buildTotalRecordsQuerySignature($targetDefineIds);
        $pageSignature = sha1(implode('|', [$countSignature, (string) $this->orderBy, (int) (bool) $this->orderAsc, (int) $this->perPage]));
        if ($this->listPageSignature !== '' && $this->listPageSignature !== $pageSignature) {
            $this->resetPage();
            $this->loaded = 0;
        }
        $this->listPageSignature = $pageSignature;
        // 段階読み込みは常に先頭から、読み込んだ件数だけを 1 ページとして引く。
        if ($this->streamMode === 'load' && $this->getPage() > 1) {
            $this->resetPage();
        }

        $reuseCount = ! $semantic && $this->listCountSignature === $countSignature;
        $fetch = fn (?int $knownTotal) => app(LedgerListRecords::class)->fetch(
            targetDefineIds: $targetDefineIds,
            searchContext: $this->searchContext,
            search: $search,
            filter: $this->filter,
            status: (string) $this->filterStatus,
            orderBy: (string) $this->orderBy,
            orderAsc: (bool) $this->orderAsc,
            perPage: $this->streamMode === 'load' ? $this->loadedCount() : (int) $this->perPage,
            semantic: $semantic,
            user: auth()->user(),
            knownTotal: $knownTotal,
            byDefine: true,
            knownDefineCounts: $knownTotal === null ? null : $this->listDefineCounts,
            createdRange: LedgerListPeriod::range($this->period),
            ownerId: $this->ownerId(),
        );

        $page = $fetch($reuseCount ? $this->listKnownTotal : null);
        if ($page->counted) {
            $this->listCountSignature = $countSignature;
            $this->listKnownTotal = $page->total;
            $this->listDefineCounts = $page->defineCounts ?? [];
        }

        // 共有した URL のページが、今の件数では範囲の外にある。空の一覧ではページャも消えて戻れないので、1 ページ目を出す。
        // 取り直しでも数え直す。既知の件数を渡すと、検索範囲のファセットが返らず、条件が変わるまで反映されない。
        if ($page->records->isEmpty() && $this->getPage() > 1) {
            $this->resetPage();
            $page = $fetch(null);
            $this->listCountSignature = $countSignature;
            $this->listKnownTotal = $page->total;
            $this->listDefineCounts = $page->defineCounts ?? [];
        }

        return $page;
    }

    /** 段階読み込みで読み込む件数の上限（config ledgerleap.ledger_list_v2_load_max）。超えたら条件で絞ってもらう。 */
    public function loadMax(): int
    {
        return max(1, (int) config('ledgerleap.ledger_list_v2_load_max', 1000));
    }

    /** 台帳ヘッダの内訳チップで絞れるステータス。差戻しは作成中のうち差し戻されたもの（Ledger::STATUS_RETURNED、モック v15）。 */
    public const STATUS_CHIPS = ['approved', 'pending_approval', 'pending_inspection', 'draft', Ledger::STATUS_RETURNED];

    /** 台帳の情報パネルで付けるタグ名の長さの上限（文字数）。DB は 500 だが画面の入力は短く留める。 */
    public const TAG_NAME_MAX = 100;

    /**
     * 台帳ヘッダの内訳チップから、一覧全体をそのステータスで絞る（実装計画 決定 13、モック v15 の applyStatus）。
     * 同じチップをもう一度押すと外す。他の条件とは AND で絞る。許すのは STATUS_CHIPS の値だけ。
     */
    public function toggleStatusFilter(string $status): void
    {
        if (! in_array($status, self::STATUS_CHIPS, true)) {
            return;
        }
        $this->filterStatus = $this->filterStatus === $status ? '' : $status;
    }

    /**
     * 台帳の情報パネル（#514、モック v15 の .dh-tags）からタグを付ける。
     *
     * 誰でも付け外しできる（モックの「誰でも付け外しできます」）。旧 LedgerDefine\Tags と同じく
     * 権限チェックはせず、認証済みなら付けられる。名前は trim し、空・先頭の「#」・重複を拒否し、
     * 長さを TAG_NAME_MAX に丸める。全角へ寄せて既存のタグ（LedgerDefine\Tags）と揃える。
     */
    public function addTag(int $defineId, ?string $name = null): void
    {
        if (! auth()->check()) {
            return;
        }

        $name = mb_convert_kana(trim((string) $name), 'askV', 'UTF-8');
        if ($name === '' || str_starts_with($name, '#') || str_starts_with($name, '＃')) {
            return;
        }
        $name = mb_substr($name, 0, self::TAG_NAME_MAX);
        if ($name === '') {
            return;
        }

        $define = LedgerDefine::find($defineId);
        if (! $define) {
            return;
        }

        // 重複を拒否（利用者が付けたタグに限る。同名の分類（システムのタグ）は別物、IMP-06c）。
        $exists = Tag::query()
            ->userSourced()
            ->where('ledger_define_id', $defineId)
            ->where('name', $name)
            ->exists();
        if ($exists) {
            return;
        }

        Tag::create([
            'folder_id' => $define->folder_id,
            'ledger_define_id' => $defineId,
            'name' => $name,
            'creator_id' => auth()->id(),
            'modifier_id' => auth()->id(),
        ]);
    }

    /**
     * 台帳の情報パネル（#514）からタグを外す。この定義の、利用者が付けたタグだけを消せる。
     * 分類（システムのタグ）と他の定義のタグは ID を渡されても消さない（旧 LedgerDefine\Tags と同じ）。
     */
    public function removeTag(int $defineId, int $tagId): void
    {
        Tag::query()
            ->userSourced()
            ->where('ledger_define_id', $defineId)
            ->find($tagId)
            ?->delete();
    }

    /**
     * アクセスと権限のモーダルを開く（#514、モック v15 の .dh-buttons）。
     * 基底クラスの同名メソッドは openPermissionModalRequested を発するだけで、新一覧にはこれを受ける側が無い。
     * ここでは自分の状態を直接立てて、この画面のモーダルを開く（旧一覧の RecordsTable と同じ形）。
     */
    #[On('openPermissionModal')]
    public function openPermissionModal(string $resourceType, int $resourceId, string $title): void
    {
        $name = $this->authorizedModalResourceName($resourceType, $resourceId);
        if ($name === null) {
            return;
        }

        $this->modalResourceType = $resourceType;
        $this->modalResourceId = $resourceId;
        $this->modalTitle = $name.' '.__('ledger.access_and_permissions.title');
        $this->showPermissionModal = true;
        $this->renderForOpenedDialog();
    }

    /**
     * 変更を頼む人だけの層を開く（読めない台帳向け、SC6）。openPermissionModal の ledgerView は緩めず、別の口にする。
     * 検査は、いまのテナントへのアクセスと、ID がそのテナントの台帳定義であること（他のテナントの ID は引けない）。
     * 返すのは ChangeContactService::forLedgerDefine の結果だけで、役割の権限と活動履歴、記録の中身は含めない。
     */
    public function openChangeContacts(int $defineId): void
    {
        $name = $this->authorizedContactsDefineName($defineId);
        if ($name === null) {
            return;
        }

        $this->changeContactsDefineId = $defineId;
        $this->modalTitle = $name.' '.__('ledger.change_contacts.title');
        $this->showChangeContactsModal = true;
        $this->renderForOpenedDialog();
    }

    /**
     * 頼む先の層を開いてよい定義か確かめ、題名を返す（開けなければ null）。
     * 検査は、テナントへのアクセスと、同じテナントの定義であることだけにする。一覧と同じく、閲覧者ごとには絞らない。
     * 作成者、直近の変更者、変更の権限を持つ人の名前は、同じテナントの利用者に見せる構造の情報として扱う（利用者の決定、2026-11-07）。
     * 役割ごとの権限、活動履歴、記録の中身は返さない（openPermissionModal の ledgerView は緩めていない）。
     * 根拠: 内部の設計メモ の 2026-11-07 の節、
     * 開発規約、docs/architecture/adr/001-multi-tenant-architecture-decision.md。
     */
    private function authorizedContactsDefineName(int $defineId): ?string
    {
        $tenantId = is_null($this->tenantId) ? (tenant('id') === null ? null : (string) tenant('id')) : (string) $this->tenantId;
        if (! TenantAccess::canAccessTenantId($tenantId) || $tenantId !== (string) tenant('id')) {
            return null;
        }

        $define = LedgerDefine::query()->where('tenant_id', $tenantId)->find($defineId);

        return $define ? (string) $define->title : null;
    }

    /** 層に出す頼む先。開いた対象を、描くたびに同じ検査で引き直す。 */
    public function changeContactsForModal(): ?array
    {
        if ($this->changeContactsDefineId === null || $this->authorizedContactsDefineName($this->changeContactsDefineId) === null) {
            return null;
        }
        $define = LedgerDefine::query()->with('folder')->find($this->changeContactsDefineId);

        return $define ? app(ChangeContactService::class)->forLedgerDefine($define) : null;
    }

    /**
     * 頼む先の層の描画用。情報オーナーの 2 単位（台帳の枠組みを作った人から、フォルダーの管理まで）と、問い合わせのメールの対象。
     * 開いてよい定義かは changeContactsForModal と同じ検査を通す。人数、ロール、決めている場所は返さない。
     *
     * @return array{units: list<array<string, mixed>>, abouts: array<string, array<string, mixed>>}|null
     */
    public function changeContactOwnersForModal(): ?array
    {
        if ($this->changeContactsDefineId === null || $this->authorizedContactsDefineName($this->changeContactsDefineId) === null) {
            return null;
        }
        $define = LedgerDefine::query()->with('folder')->find($this->changeContactsDefineId);
        if (! $define) {
            return null;
        }
        $folder = $define->folder;
        $abouts = ['define' => ['kind' => 'define', 'name' => (string) $define->title, 'targetId' => $define->id]];
        if ($folder) {
            $abouts['folder'] = ['kind' => 'folder', 'name' => $folder->isRoot() ? (string) __('ledger.folder.root') : (string) $folder->title, 'targetId' => $folder->id];
        }

        // 変更の権限を持つ人は、これまでの頼む先（forLedgerDefine。台帳の枠を変えられる、書き込み以上の人）のまま。誰を数えるかは変えない。
        $c = app(ChangeContactService::class)->forLedgerDefine($define);
        $none = ['creator' => null, 'modifier' => null, 'createdAt' => null, 'modifiedAt' => null, 'holders' => collect()];
        $units = [
            ['unit' => 'define', 'creator' => $c['creator'], 'modifier' => $c['modifier'], 'createdAt' => $c['createdAt'], 'modifiedAt' => $c['modifiedAt'], 'holders' => collect()],
            ['unit' => 'folder', ...$none, 'holders' => $c['holders']],
        ];

        return ['units' => $units, 'abouts' => $abouts];
    }

    /**
     * 権限と履歴のモーダルを開いてよい対象か確かめ、表示名を返す（開けなければ null）。
     * 受け口は #[On] の公開メソッドで、ブラウザから任意の種別と ID を送れる。送られた値を信用せず、
     * フォルダは読み取り可能なものだけ、台帳は閲覧権限（ledgerView）があるものだけを開く。表示名もモデルから取る。
     */
    private function authorizedModalResourceName(string $resourceType, int $resourceId): ?string
    {
        $user = auth()->user();
        if (! $user) {
            return null;
        }

        if ($resourceType === 'Folder') {
            $readable = app(WritableFolderRepository::class)->getReadableFolderIds($user);
            $folder = in_array($resourceId, array_map('intval', $readable), true) ? Folder::query()->find($resourceId) : null;

            return $folder ? ($folder->isRoot() ? __('ledger.folder.root') : (string) $folder->title) : null;
        }

        if ($resourceType === 'LedgerDefine') {
            $define = LedgerDefine::query()->find($resourceId);

            return $define && $user->can('ledgerView', $define) ? (string) $define->title : null;
        }

        return null;
    }

    /**
     * 活動履歴のモーダルを開く（#514、モック v15 の .dh-buttons）。形は openPermissionModal と同じ。
     */
    #[On('openActivityModal')]
    public function openActivityModal(string $resourceType, int $resourceId, string $title): void
    {
        $name = $this->authorizedModalResourceName($resourceType, $resourceId);
        if ($name === null) {
            return;
        }

        $this->modalResourceType = $resourceType;
        $this->modalResourceId = $resourceId;
        $this->modalTitle = $name.'の'.__('ledger.activity.title');
        $this->showActivityModal = true;
        $this->renderForOpenedDialog();
    }

    /**
     * ファイルインスペクタの選択では描き直さない。描き直すと一覧の取り直しになり、意味検索では検索をやり直す。
     * 行（カード）の強調と送りは ledger-list-v2.js が file-inspector-selection-applied で行う。
     */
    protected function rendersOnInspectorSelection(): bool
    {
        return false;
    }

    /** 段階読み込みで今読み込んでいる件数。 */
    public function loadedCount(): int
    {
        return min($this->loadMax(), max((int) $this->perPage, $this->loaded));
    }

    /** 段階読み込みで、まだ続きを読み込めるか（件数が残り、上限に達していない）。 */
    public function canLoadMore(): bool
    {
        return $this->streamMode === 'load'
            && $this->loadedCount() < $this->loadMax()
            && $this->loadedCount() < $this->listPage->total;
    }

    /**
     * ページの送り方を、ブラウザが判定した画面の配置で決める（決定 10）。変わったら先頭から出し直す。
     */
    public function resolveStreamMode(bool $mobile): void
    {
        $mode = $mobile ? 'load' : 'pages';
        if ($mode !== $this->streamMode) {
            $this->streamMode = $mode;
            $this->loaded = 0;
            $this->resetPage();
        }
    }

    /** 段階読み込みで、1 ページの件数だけ続きを読み込む（モック v15 の loadMore）。 */
    public function loadMore(): void
    {
        if ($this->streamMode !== 'load') {
            return;
        }
        $this->normalizePerPage();
        $this->loaded = min($this->loadMax(), $this->loadedCount() + (int) $this->perPage);
    }

    /**
     * まだ読み込んでいない台帳へ進む（モック v15 の jumpTo）。その台帳の先頭の 1 回分まで読み込み、
     * たたんでいれば開き、画面がその台帳の見出しまで送る（ll-scroll-to-define を JS が受ける）。
     */
    public function jumpToDefine(int $defineId): void
    {
        if ($this->streamMode !== 'load' || ! isset($this->listDefineCounts[$defineId])) {
            return;
        }
        $this->normalizePerPage();
        $start = 0;
        foreach ($this->listDefineCounts as $id => $count) {
            if ((int) $id === $defineId) {
                break;
            }
            $start += (int) $count['hits'];
        }
        // 上限より先の台帳には届かない（「このあとの台帳」にも出さない）。
        if ($start >= $this->loadMax()) {
            return;
        }
        $hits = (int) $this->listDefineCounts[$defineId]['hits'];
        $this->loaded = min($this->loadMax(), max($this->loadedCount(), $start + min($hits, (int) $this->perPage)));

        $setting = $this->columnSetting($defineId);
        if ($setting['folded']) {
            $setting['folded'] = false;
            $this->saveColumnSetting($defineId, $setting);
        }
        $this->dispatch('ll-scroll-to-define', id: $defineId);
    }

    /** 「自分の」が押されているときだけ、ログイン中の本人の ID を返す。押していなければ null（絞らない）。 */
    protected function ownerId(): ?int
    {
        return $this->mine ? (auth()->id() !== null ? (int) auth()->id() : null) : null;
    }

    /** 期間は件数の署名に入る。値は URL やクライアントから来るので、許す値に直す。 */
    public function updatedPeriod(): void
    {
        $this->period = LedgerListPeriod::normalize($this->period);
    }

    /** 件数の署名に期間を足す。期間を変えると件数を数え直し、1 ページ目へ戻る。開いたまま日をまたいでも数え直すよう、解決後の日付で持つ。 */
    protected function extraTotalRecordsSignaturePayload(): array
    {
        return ['period' => LedgerListPeriod::rangeKey(LedgerListPeriod::normalize($this->period)), 'owner' => $this->ownerId()];
    }

    /** 保存した検索と履歴に期間を含める。 */
    protected function currentSearchConditions(): array
    {
        return parent::currentSearchConditions() + ['period' => $this->period, 'mine' => $this->mine];
    }

    /** 期間だけの条件でも、保存した検索と履歴の対象にする。 */
    protected function hasMeaningfulSearchConditions(): bool
    {
        return parent::hasMeaningfulSearchConditions() || $this->period !== '' || $this->mine;
    }

    /** 保存した検索の復元。期間のキーが無い古い保存は指定なしにする。 */
    public function applySearch(array $conditions): void
    {
        // 復元できないときは親が何も変えないので、期間にも触れない。
        // 親が検索語を読むと「@自分」が「自分の」を入れるので、保存した値は先に戻す。
        if (app(SearchHistoryService::class)->canRestore($conditions)) {
            $this->period = LedgerListPeriod::normalize($conditions['period'] ?? '');
            $this->mine = (bool) ($conditions['mine'] ?? false);
        }

        parent::applySearch($conditions);
    }

    /**
     * 検索語を読む前に、「@自分」を「自分の」の切り替えに替える（#656）。
     * 検索欄、URL、保存した検索、履歴のどれから来た語も、ここを通る。
     */
    public function initSearchContext()
    {
        $this->takeMineWord();

        parent::initSearchContext();
    }

    /** 独立した語の「@自分」だけを外す。「@自分たち」のようにつながった語と、引用符の中は普通の語のまま残す。 */
    private function takeMineWord(): void
    {
        $rest = preg_replace('/"[^"]*"(*SKIP)(*FAIL)|(?<!\S)[@＠]自分(?!\S)/u', ' ', (string) $this->search, -1, $count);
        if ($rest === null || $count === 0) {
            return;
        }

        $this->search = SearchHelper::trimSearch((string) preg_replace('/\s+/u', ' ', $rest));
        $this->mine = true;
        $this->mineWordSearch = $this->search;
    }

    /** すべてクリアは期間も指定なしに戻す。 */
    public function clearAllConditions(): void
    {
        $this->period = '';
        $this->mine = false;
        parent::clearAllConditions();
    }

    /**
     * 記録の保存と権限の変更で、件数を数え直させる（旧一覧の RecordsTable::refresh と同じ契機）。
     *
     * 呼ばれたあとの描画で、現在のページの記録を取り直す（listPage はリクエストごとに引き、キャッシュを持たない）。
     * 検索、絞り込み、並び、ページは部品の状態なので変わらない。引数の記録 ID とテナントは合図の付録で、使わない
     * （何を見せるかは、取り直すサーバ側の問い合わせと権限が決める）。
     */
    #[On('ledgerStored')]
    #[On('permissions-changed')]
    public function forgetListCount(mixed $ledgerId = null, mixed $tenantId = null): void
    {
        $this->listCountSignature = '';
    }

    /** 1 ページの件数を許す値に直す。URL、保存した検索、クライアントの書き換えのどこから来ても同じ。 */
    public function updatedPerPage()
    {
        $this->normalizePerPage();
        $this->savePreferences(['per_page' => $this->perPage]);
        parent::updatedPerPage();
    }

    private function normalizePerPage(): void
    {
        if (! in_array((int) $this->perPage, self::PER_PAGE_OPTIONS, true)) {
            $this->perPage = 100;
        }
        $this->perPage = (int) $this->perPage;
    }

    /** ページャの末尾のページ番号。件数が 0 でも 1 を返す。件数はサーバが数えた値を使う。 */
    public function lastPage(): int
    {
        return max(1, (int) ceil($this->listPage->total / max(1, (int) $this->perPage)));
    }

    /**
     * 件数と検索範囲のファセットを、画面の状態へ反映する。
     *
     * 旧一覧は件数とファセットを子コンポーネントからイベントで受けるが、新一覧は 1 つのコンポーネントで
     * 自分のイベントを受けると往復が自己再生する（Issue #419）。そのため、取得した値をここで直接反映する。
     * 値が変わらなければ何も書かない。条件が変わったときだけ 1 度書くので、描画は連鎖しない。
     */
    protected function syncCountAndFacets(LedgerListPage $page): void
    {
        $this->totalRecords = $page->total;
        $this->totalRecordsLoaded = true;
        // 件数カードは wire:ignore で、イベントだけで値が変わる。listTargets の initSearchContext() が
        // 毎回 ledger-records-count-pending を送るので、ここで確定を返さないと「…」のまま固まる。
        // PHP のリスナーが無いイベントなので、往復は自己再生しない（Issue #419）。
        $this->dispatch('ledger-records-count-settled', total: $page->total);

        if ($page->facetDefineIds !== null) {
            $this->applySearchScopeFacets(app(SearchScopeCandidateService::class)->facetsForDefineIds($page->facetDefineIds));
        }
    }

    /**
     * このページに載った台帳ごとの、流れの中の範囲（モックの「このページ a〜b 件目」と続きの案内）。
     * 台帳の開始位置は listDefineCounts の順（流れの順）で数える。from と to は台帳の中の 0 始まりの位置で、to は含まない。
     *
     * @return array<int, array{from: int, to: int, hits: int}>
     */
    private function flowRanges(LedgerListPage $page): array
    {
        // 段階読み込みでは 1 ページが読み込んだ件数になるので、実際に引いたページの件数で数える。
        $perPage = max(1, (int) $page->records->perPage());
        $pageStart = ($page->records->currentPage() - 1) * $perPage;
        $pageEnd = min($page->total, $pageStart + $perPage);

        $ranges = [];
        $start = 0;
        foreach ($this->listDefineCounts as $defineId => $count) {
            $hits = (int) $count['hits'];
            $from = max($pageStart, $start);
            $to = min($pageEnd, $start + $hits);
            if ($from < $to) {
                $ranges[(int) $defineId] = ['from' => $from - $start, 'to' => $to - $start, 'hits' => $hits];
            }
            $start += $hits;
        }

        return $ranges;
    }

    /**
     * 段階読み込みで、まだ 1 件も読み込んでいない台帳（モック v15 の「このあとの台帳」）。流れの順に並べる。
     *
     * @return array<int, array{title: string, hits: int, folded: bool}>
     */
    private function laterDefines(LedgerListPage $page): array
    {
        if ($this->streamMode !== 'load') {
            return [];
        }
        $loadedEnd = min($page->total, $this->loadedCount());
        $start = 0;
        $later = [];
        foreach ($this->listDefineCounts as $defineId => $count) {
            // 読み込みの上限より先の台帳は、押しても出せないので並べない。
            if ($start >= $loadedEnd && $start < $this->loadMax()) {
                $later[(int) $defineId] = (int) $count['hits'];
            }
            $start += (int) $count['hits'];
        }
        if ($later === []) {
            return [];
        }
        $titles = LedgerDefine::query()->whereIn('id', array_keys($later))->pluck('title', 'id');

        $result = [];
        foreach ($later as $defineId => $hits) {
            $result[$defineId] = [
                'title' => (string) ($titles[$defineId] ?? ''),
                'hits' => $hits,
                'folded' => (bool) ($this->columnPrefs[$defineId]['folded'] ?? false),
            ];
        }

        return $result;
    }

    public function render()
    {
        $page = $this->listPage;
        $this->syncCountAndFacets($page);

        // Export コンポーネントに検索条件をブラウザイベントとして通知する（旧一覧 RecordsTable::render() と同じ）。
        // PHP の #[On] ではなく Alpine.js の x-on:refresh-children.window で受け取ることで
        // サーバーラウンドトリップを発生させず、セッションロック起因の遅延を防ぐ。
        $this->dispatch('refresh-children', data: [
            'keywords' => $this->keywords,
            'filter' => $this->filter,
            'options' => $this->exportSearchOptions,
        ]);

        $records = app(LedgerListRecords::class);
        // 利用者が並べ替えた順を先に適用し、非表示の除外はその後。表、カード、読むドロワーは同じ列リストを使う。
        $allColumns = $records->visibleColumns($page->defineRecords, (int) $this->displayLevel)
            ->map(fn ($columns, $defineId) => $records->applyColumnOrder($columns, $this->columnPrefs[$defineId]['order'] ?? []));
        $visibleColumns = $allColumns->map(function ($columns, $defineId) {
            $hidden = $this->columnPrefs[$defineId]['hidden'] ?? [];

            return $columns->reject(fn ($column) => in_array((int) ($column->id ?? -1), $hidden, true));
        });
        // 記録の描画を後回しにしている間は、セルの HTML を作る元になる台帳ごとの束を空にする（骨組みを出す）。
        $grouping = $this->recordsPending
            ? ['groups' => collect(), 'stats' => []]
            : app(RecordsGroupingService::class)->groupAndComputeStats($page->records, (string) $this->search !== '', $this->currentTenantId);
        // ページ内の台帳も流れの順（結果全体の平均スコア順）に出す。ページだけの平均で並べ直すと、
        // ページをまたぐ台帳が A、B、A、B のように分かれて見える（#514）。
        $flowOrder = array_flip(array_keys($this->listDefineCounts));
        $ledgerGroups = $grouping['groups']->sortBy(fn ($records, $defineId) => $flowOrder[$defineId] ?? PHP_INT_MAX);

        return view('livewire.ledger.v2.index-manager', $this->indexViewData() + [
            'ledgerPage' => $page,
            'effectiveShape' => $this->effectiveShape(),
            'ledgerGroups' => $ledgerGroups,
            'flowRanges' => $this->flowRanges($page),
            'laterDefines' => $this->laterDefines($page),
            'scoreStatsByDefineId' => collect($grouping['stats']),
            'overallStatsByDefineId' => collect(app(LedgerDefineStatsService::class)->computeOverallStats(
                $this->listTargets['ids'],
                $this->currentTenantId,
                auth()->user(),
            )),
            // 台帳の情報パネルの「最新の記録」（#514、モック v15 の .dh-facts の latestOf）。記録の updated_at の最大を
            // 定義ごとに 1 回の GROUP BY で引く（行ごと・定義ごとに問い合わせない）。値は 'Y-m-d H:i:s' 文字列か null。
            'latestRecordAtByDefineId' => $page->defineRecords->isEmpty()
                ? []
                // 台帳ごとに、索引の端の 1 件で引く（GROUP BY は記録 60 万件で 5 秒、#516）。
                : app(LedgerDefineAggregates::class)->latestUpdatedAt($page->defineRecords->keys()->all()),
            'defineRecordsById' => $page->defineRecords,
            'breadcrumbsPerDefine' => $records->breadcrumbsPerDefine($page->defineRecords),
            'allColumns' => $allColumns,
            'visibleColumns' => $visibleColumns,
            'railScope' => $this->railScopeCount(),
            'canCreateDefineHere' => $this->canCreateDefineInCurrentFolder(),
            // 畳んだレールの星の件数印。読める範囲のお気に入り（上限付きの 1 クエリ）。0 ならアイコンを不活性にする。
            'railFavoritesCount' => tenant() ? app(FavoriteFolderService::class)->listFor(auth()->user(), tenant(), 500)->count() : 0,
        ])->layout('layouts.ledger-list-v2', ['title' => __('ledger.records_title')]);
    }
}
