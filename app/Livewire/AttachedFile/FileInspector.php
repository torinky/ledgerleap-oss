<?php

namespace App\Livewire\AttachedFile;

use App\Enums\AttachedFileStatus;
use App\Helpers\AttachedFilePathHelper;
use App\Helpers\SearchHelper;
use App\Jobs\Ledger\GenerateThumbnail;
use App\Jobs\Ledger\RetryVlmProcessingJob;
use App\Livewire\BaseLivewireComponent;
use App\Livewire\Traits\InitializesTenantContext;
use App\Livewire\Traits\LogPerformance;
use App\Models\AttachedFile;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\User;
use App\Services\AttachedFile\MarkdownTableFormatter;
use App\Services\Ledger\MockAttachmentService;
use App\Services\PermissionService;
use App\Services\UserService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Mary\Traits\Toast;
use Stancl\Tenancy\Tenancy;

/**
 * Interactive file preview and inspection component.
 *
 * Renders attached files (images, PDFs, text) in an overlay panel with tabbed views
 * for raw content, OCR-extracted text, VLM descriptions, and thumbnail previews.
 * Handles secure, tenant-scoped downloads and re-processing triggers for OCR and VLM jobs.
 *
 * @property-read string|null $previewUrl
 */
class FileInspector extends BaseLivewireComponent
{
    use InitializesTenantContext;
    use LogPerformance;
    use Toast;

    protected PermissionService $permissionService;

    // ... (skip unchanged lines) ...
    /**
     * コンポーネント固有のパフォーマンスコンテキスト
     */
    protected function getPerformanceContext(): array
    {
        return [
            'file_id' => $this->fileId,
            'tab' => $this->selectedTab,
        ];
    }

    public function boot(PermissionService $permissionService)
    {
        $this->permissionService = $permissionService;
    }

    public bool $drawerOpen = false;

    public bool $isLoading = false;

    #[Url(as: 'file')]
    public ?int $fileId = null;

    public ?AttachedFile $file = null;

    public string $selectedTab = 'content';

    /** @var array<int, string> */
    public array $loadedTabs = [];

    public ?string $activeSource = null;

    /**
     * 表示ソースを利用者が自分で選んだか（Issue #433）。
     *
     * true の間は処理中の自動追従を止める。
     * クライアントから直接 true にされると追従が止まったままになるため #[Locked] とし、
     * サーバ側（switchSource() と updatedActiveSource()）でのみ立てる。
     */
    #[Locked]
    public bool $sourcePinnedByUser = false;

    /**
     * 表示ソースとして受け付ける値。
     *
     * activeSource はクライアントから更新できるため、未知の値が入るとどのペインにも
     * 一致せず本文が空のまま固定される。updatedActiveSource() で検証する。
     */
    private const SELECTABLE_SOURCES = ['vlm', 'ocr', 'tika', 'structured'];

    public string $searchKeyword = '';

    public bool $isExpanded = false; // 大規模テキストの全表示フラグ

    /** 原文表示とダウンロードで使うテーブル表記。html または pipe。 */
    public string $tableFormat = MarkdownTableFormatter::FORMAT_PIPE;

    // キャッシュ用プロパティ（WBS 5.2.1）
    protected ?string $cachedPreviewText = null;

    protected ?string $cachedPreviewBaseText = null;

    protected ?bool $cachedHasKeywordHit = null;

    protected ?string $cachedSearchKeyword = null;

    protected ?string $cachedActiveSource = null;

    public array $mockData = []; // モックデータ保持用

    public ?string $mockLedgerTitle = null;

    public ?string $mockFolderPath = null;

    public ?string $mockCreatorName = null;

    public array $previewState = [
        'showPreview' => false,
        'isImage' => false,
        'isPdf' => false,
        'shouldUseThumbnail' => false,
        'thumbnailUrl' => null,
        'originalUrl' => null,
        'previewUrl' => null,
    ];

    public bool $isInLedgerDetailPage = false; // 台帳詳細画面内かどうか

    /**
     * 詳細画面が開いている記録の ID。詳細画面の関連レコードの行から別の記録の添付を開いたとき、
     * 「アクセスと権限」の誘導が今の記録のタブへ飛ばないよう、添付の記録と見比べる（#668）。null なら比べない（今までどおり）。
     */
    #[Locked]
    public ?int $detailLedgerId = null;

    public function mount(): void
    {
        // 初期状態
        $this->drawerOpen = false;
        $this->isLoading = false;
        $this->selectedTab = 'content'; // デフォルトは「内容」タブ
        if (empty($this->loadedTabs)) {
            $this->loadedTabs = [$this->selectedTab];
        }

        if ($this->fileId !== null) {
            $this->openInspector($this->fileId);
        }
    }

    /**
     * searchKeyword更新時のフック（キャッシュクリア + パフォーマンス測定）
     */
    public function updatedSearchKeyword(): void
    {
        $startTime = microtime(true);

        $this->clearPreviewCache();

        $duration = (microtime(true) - $startTime) * 1000;

        // 既存のlogPerformanceメソッドを使用
        $this->logPerformance('search_keyword_update', $duration, [
            'keyword' => $this->searchKeyword,
            'keyword_length' => mb_strlen($this->searchKeyword),
        ]);
    }

    /**
     * activeSource更新時のフック（WBS 5.2.1: キャッシュクリア）
     */
    public function updatedActiveSource(): void
    {
        // クライアント由来の更新は検証する。未知の値はどのペインにも一致せず、
        // 本文が空のまま固定される（Issue #433）。
        if (! in_array($this->activeSource, self::SELECTABLE_SOURCES, true)) {
            $this->activeSource = $this->selectFirstAvailableSource();
            $this->clearPreviewCache();

            return;
        }

        // 正当な更新は利用者の明示的な選択なので、以降は自動追従しない。
        // switchSource() 経由でない経路（wire:model やテストの set()）もここで拾う。
        $this->sourcePinnedByUser = true;
        $this->clearPreviewCache();
    }

    /**
     * isExpanded更新時のフック（WBS 5.2.1: キャッシュクリア）
     */
    public function updatedIsExpanded(): void
    {
        $this->clearPreviewCache();
    }

    /**
     * プレビューキャッシュをクリア（WBS 5.2.1）
     */
    protected function clearPreviewCache(): void
    {
        $this->cachedPreviewText = null;
        $this->cachedPreviewBaseText = null;
        $this->cachedHasKeywordHit = null;
        $this->cachedSearchKeyword = null;
        $this->cachedActiveSource = null;
    }

    /**
     * 指定ソースのプレビューテキストを取得（全ソース一括描画用）
     *
     * 内部的に activeSource / isExpanded を一時切替してキャッシュをクリアし、
     * 全文（isExpanded=true）+ ハイライト済みテキストを返す。
     * Alpine x-show 切替で使う「事前描画」専用メソッド。
     */
    public function getTextForSource(string $source): ?string
    {
        $savedSource = $this->activeSource;
        $savedExpanded = $this->isExpanded;

        $this->activeSource = $source;
        $this->isExpanded = true; // 全文描画（CSS で高さ制御）
        $this->clearPreviewCache();

        $text = $this->getPreviewText();

        $this->activeSource = $savedSource;
        $this->isExpanded = $savedExpanded;
        $this->clearPreviewCache();

        return $text;
    }

    /**
     * 現在のファイルがモックデータかどうかを判定
     */
    private function isMockFile(): bool
    {
        if (! $this->file) {
            return false;
        }

        // モックデータの場合は exists が false かつ mockData が存在する
        return ! $this->file->exists && ! empty($this->mockData);
    }

    /**
     * Livewireのハイドレーション時（リクエスト間）の処理
     * モックデータの場合はモデルがDBにないため、手動で再構築する
     */
    public function hydrate(): void
    {
        // mockDataが存在し、かつfileIdが設定されている場合にのみ再構築
        if (! empty($this->mockData) && $this->fileId) {
            $this->reconstructMockFile();
        }
    }

    /**
     * 保持している $mockData から AttachedFile モデルを再構築する
     */
    private function reconstructMockFile(): void
    {
        $data = $this->mockData;
        $this->file = (new AttachedFile)->forceFill([
            'filename' => $data['filename'] ?? '',
            'mime' => $data['mime'] ?? '',
            'original_mime_type' => $data['original_mime_type'] ?? $data['mime'] ?? '',
            'size' => $data['size'] ?? 0,
            'created_at' => $data['created_at'] ?? now()->subDays(10),
            'updated_at' => now()->subDays(2),
            'vlm_confidence' => $data['mock_confidence'] ?? $data['confidence'] ?? 0.0,
            'vlm_markdown' => $data['mock_preview_text'] ?? $data['preview_text'] ?? null,
            'vlm_structured_data' => $data['mock_vlm_structured_data'] ?? $data['vlm_structured_data'] ?? null,
            'vlm_model' => $data['vlm_model'] ?? null,
            'finalized_source' => strtolower($data['mock_source'] ?? $data['source'] ?? 'tika'),
            'ocr_processed_at' => $data['ocr_processed_at'] ?? null,
            'tika_processed_at' => ($data['created_at'] ?? now()->subDays(10))->addSeconds(5),
            'vlm_processing_time_ms' => $data['vlm_processing_time_ms'] ?? (($data['mock_source'] ?? '') === 'VLM' ? 3500 : null),
            'processing_finalized_at' => now()->subDays(1),
        ]);
        $this->file->id = $this->fileId;
        $this->file->exists = false;

        // モック用の追加情報をセット
        $this->mockLedgerTitle = $data['mock_ledger_title'] ?? null;
        $this->mockFolderPath = $data['mock_folder_path'] ?? null;
        $this->mockCreatorName = $data['mock_creator_name'] ?? null;

        // Tikaメタデータをモックとしてシミュレート
        if (isset($data['mock_metadata'])) {
            $this->file->setRelation('ledger', (new Ledger)->forceFill([
                'content_attached' => [
                    $this->file->column_id => [
                        $this->file->hashedbasename => [
                            'meta' => $data['mock_metadata'],
                        ],
                    ],
                ],
            ]));
        }

        $this->preparePreviewState();
    }

    /**
     * Opens the file inspector overlay for a given attached file.
     *
     * Accepts an event payload that may contain a file ID, search keyword,
     * and column context for highlighting.
     *
     * @param  array|null  $payload  Event payload with optional file ID, search query, and column info
     */
    #[On('open-file-inspector')]
    public function openInspector($payload = null): void
    {
        $id = null;
        $search = null;
        $column_id = null;

        if (is_array($payload)) {
            $id = $payload['id'] ?? null;
            $search = $payload['search'] ?? null;
            $column_id = $payload['column_id'] ?? null;
            // column_idは送信されても使用しない（AttachedFile IDは一意のため）
        } else {
            $id = $payload;
        }

        if (! $id) {
            return;
        }

        if (blank($search)) {
            $search = request()->query('search')
                ?? request()->query('highlight')
                ?? request()->query('q')
                ?? null;
        }

        Log::info('FileInspector: openInspector called', [
            'id' => $id,
            'search' => $search,
        ]);

        $this->fileId = $id;
        $this->searchKeyword = $search ?? '';
        $this->file = null;
        $this->isLoading = true;
        $this->selectedTab = 'content';
        $this->loadedTabs = [$this->selectedTab];
        $this->tableFormat = MarkdownTableFormatter::FORMAT_PIPE;

        $this->dispatch(
            'file-inspector-selection-changed',
            selectedFileId: $this->fileId,
            selectedColumnId: $column_id,
            isOpen: true,
        );

        // 実データが存在するかチェック
        $realFileExists = AttachedFile::find($id) !== null;

        // 実データが存在する場合は実データを優先、存在しない場合でモックモードが有効なら場合モックデータを使用
        if (
            ! $realFileExists
            && $id >= 10001
            && $id <= 10012
            && MockAttachmentService::isEnabled()
        ) {
            // 開発環境でローディングUIを確認できるように僅かな遅延を入れる
            if (app()->environment('local')) {
                usleep(800000); // 0.8秒
            }
            $this->loadMockData($id);
            $this->drawerOpen = true;
            $this->isLoading = false;

            return;
        }

        // 実データの場合はデータをロード
        $this->loadData($id);
    }

    /**
     * 実データをロードする
     */
    public function loadData(int $id): void
    {
        try {
            /** @var User|null $currentUser */
            $currentUser = auth()->user();
            $currentTenant = tenant();

            Log::info('FileInspector: loadData started', [
                'id' => $id,
                'user_id' => $currentUser?->id,
                'user_email' => $currentUser?->email,
                'tenant_id' => $currentTenant?->id ?? tenant('id'),
                'tenancy_initialized' => app(Tenancy::class)->initialized,
            ]);

            $this->file = AttachedFile::with([
                'ledger:id,content,content_attached,ledger_define_id',
                'ledger.define:id,folder_id,title,workflow_enabled',
                'ledger.define.folder:id,title,tenant_id,parent_id',
                'creator:id,name',
                'modifier:id,name',
                'activities.causer:id,name',
            ])->findOrFail($id);

            // 権限チェック
            if (! $this->canPerformAction('read')) {
                $this->error(
                    title: __('ledger.file_inspector.messages.permission_denied_title'),
                    description: __('ledger.file_inspector.messages.permission_denied_description')
                );

                if (app()->runningUnitTests()) {
                    $this->dispatch('mary-toast', type: 'error', title: __('ledger.file_inspector.messages.permission_denied_title'));
                }

                $this->close();

                return;
            }

            Log::info('FileInspector: File loaded', [
                'file_id' => $this->file->id,
                'has_ledger' => $this->file->ledger !== null,
            ]);

            // 権限チェック: LedgerPolicy::view を使用
            // AttachedFilePolicyが空実装のため、親である台帳の権限を確認する
            if (! $this->file->ledger) {
                Log::error('FileInspector: Ledger relation is null');
                $this->error(__('ledger.vlm.result_not_found'));

                if (app()->runningUnitTests()) {
                    $this->dispatch('mary-toast', type: 'error', title: __('ledger.vlm.result_not_found'));
                }

                $this->close();

                return;
            }

            // 利用可能な最初のソースを自動選択
            $this->sourcePinnedByUser = false;
            $this->activeSource = $this->selectFirstAvailableSource();

            // サムネイル生成チェック：画像ファイルでサムネイルがない場合は生成
            $this->ensureThumbnailExists();

            $this->drawerOpen = true;
            $this->isLoading = false;
            Log::info('FileInspector: Data loaded successfully', [
                'file_id' => $id,
                'active_source' => $this->activeSource,
            ]);

            $this->preparePreviewState();
        } catch (\Exception $e) {
            Log::error('FileInspector loadData failed', [
                'id' => $id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            $this->error(__('ledger.vlm.result_not_found'));

            if (app()->runningUnitTests()) {
                $this->dispatch('mary-toast', type: 'error', title: __('ledger.vlm.result_not_found'));
            }

            $this->close();
        }
    }

    /**
     * モックデータをロードする
     */
    private function loadMockData(int $id): void
    {
        $mockFiles = MockAttachmentService::getMockFiles();
        $data = null;
        foreach ($mockFiles as $f) {
            if ($f['id'] == $id) {
                $data = $f;
                break;
            }
        }

        if (! $data) {
            $data = $mockFiles[0];
        }

        $this->mockData = $data;
        $this->reconstructMockFile();

        // 利用可能な最初のソースを自動選択
        $this->activeSource = $this->selectFirstAvailableSource();
        Log::info('FileInspector: Mock data loaded', [
            'id' => $this->file->id,
            'filename' => $this->file->filename,
            'active_source' => $this->activeSource,
        ]);
    }

    public function close(): void
    {
        $this->drawerOpen = false;
        $this->isLoading = false;
        $this->fileId = null;
        $this->file = null;
        $this->loadedTabs = [];
        $this->mockData = [];
        $this->activeSource = null;
        $this->sourcePinnedByUser = false;
        $this->searchKeyword = '';
        $this->isExpanded = false;
        $this->previewState = [
            'showPreview' => false,
            'isImage' => false,
            'isPdf' => false,
            'shouldUseThumbnail' => false,
            'thumbnailUrl' => null,
            'originalUrl' => null,
            'previewUrl' => null,
        ];
        $this->clearPreviewCache(); // WBS 5.2.1: キャッシュクリア

        $this->dispatch(
            'file-inspector-selection-changed',
            selectedFileId: null,
            selectedColumnId: null,
            isOpen: false,
        );
    }

    /**
     * サムネイルの存在を確認し、なければ生成ジョブをディスパッチ
     */
    private function ensureThumbnailExists(): void
    {
        if (! $this->file || $this->isMockFile()) {
            return;
        }

        // 画像ファイルでない場合はスキップ
        if (! str_starts_with($this->file->original_mime_type ?? $this->file->mime, 'image/')) {
            return;
        }

        // サムネイルパスをチェック
        if (! $this->file->hashedbasename) {
            return;
        }

        $thumbnailPath = AttachedFilePathHelper::getThumbnailStoragePath(
            $this->file->hashedbasename,
            $this->file->tenant_id
        );

        // サムネイルが存在しない場合は、処理中状態へ遷移できたときだけ生成ジョブをディスパッチ
        if (! Storage::disk('public')->exists($thumbnailPath)) {
            if ($this->file->status === AttachedFileStatus::OPTIMIZING) {
                Log::info(
                    'FileInspector: Thumbnail generation already in progress; skipping dispatch',
                    [
                        'file_id' => $this->file->id,
                        'filename' => $this->file->filename,
                    ]
                );

                return;
            }

            $this->file->update(['status' => AttachedFileStatus::OPTIMIZING->value]);

            GenerateThumbnail::dispatch($this->file->id);
            Log::info('FileInspector: Dispatched thumbnail generation job', [
                'file_id' => $this->file->id,
                'filename' => $this->file->filename,
            ]);
        }
    }

    protected function getFileRouteUrl(array $extraQuery = [], bool $forceDownload = false): ?string
    {
        if (! $this->file) {
            return null;
        }

        $tenantId = $this->resolveTenantId($this->file->tenant_id);
        if (! $tenantId) {
            return null;
        }

        $parameters = array_merge([
            'tenant' => $tenantId,
            'attachedFile' => $this->file->id,
            'hash' => $this->file->hashedbasename,
        ], $extraQuery);

        if ($forceDownload) {
            $parameters['original'] = true;
        }

        return route('file.download', $parameters);
    }

    protected function getThumbnailRouteUrl(): ?string
    {
        if (! $this->file || $this->isMockFile()) {
            return null;
        }

        $mime = $this->file->original_mime_type ?? $this->file->mime ?? '';
        if (! str_starts_with($mime, 'image/') || ! $this->file->hashedbasename) {
            return null;
        }

        $thumbnailPath = AttachedFilePathHelper::getThumbnailStoragePath(
            $this->file->hashedbasename,
            $this->file->tenant_id
        );

        if (! Storage::disk('public')->exists($thumbnailPath)) {
            return null;
        }

        return $this->getFileRouteUrl(['thumbnail' => true]);
    }

    protected function preparePreviewState(): void
    {
        if (! $this->file) {
            $this->previewState = [
                'showPreview' => false,
                'isImage' => false,
                'isPdf' => false,
                'shouldUseThumbnail' => false,
                'thumbnailUrl' => null,
                'originalUrl' => null,
                'previewUrl' => null,
            ];

            return;
        }

        $mime = strtolower((string) ($this->file->original_mime_type ?? $this->file->mime ?? ''));
        $isImage = str_starts_with($mime, 'image/');
        $isPdf = $this->isPdf();
        $showPreview = $isImage || $isPdf;
        $shouldUseThumbnail = ! $this->isMockFile() && (($this->file->size ?? 0) >= 1048576);

        $thumbnailUrl = $this->getThumbnailRouteUrl();

        $originalUrl = null;
        $previewUrl = null;

        if ($showPreview) {
            if ($this->isMockFile()) {
                if ($isImage) {
                    $originalUrl = $this->getMockImagePreviewUrl();
                } elseif ($isPdf) {
                    $originalUrl = '#pdf-preview';
                }

                $previewUrl = $originalUrl;
            } else {
                $originalUrl = $this->getFileRouteUrl();
                $previewUrl = $thumbnailUrl ?: $originalUrl;
            }
        }

        $this->previewState = [
            'showPreview' => $showPreview,
            'isImage' => $isImage,
            'isPdf' => $isPdf,
            'shouldUseThumbnail' => $shouldUseThumbnail,
            'thumbnailUrl' => $thumbnailUrl,
            'originalUrl' => $originalUrl,
            'previewUrl' => $previewUrl,
        ];
    }

    /**
     * ソースを切り替える（ローディングUIを表示するため専用メソッド）
     */
    public function switchSource(string $source): void
    {
        if (config('ledgerleap.debug.file_inspector_diag_logs')) {
            Log::debug('[RT-DIAG] switchSource called', [
                'from' => $this->activeSource,
                'to' => $source,
                'file_id' => $this->fileId,
            ]);
        }

        $this->activeSource = $source;
        $this->sourcePinnedByUser = true; // 以降は自動追従しない（Issue #433）
        $this->isExpanded = false;
        $this->skipRender(); // 全ソース事前描画のため morph 不要 (#284 Issue③)
        $this->dispatch('source-switched');
    }

    public function updatedSelectedTab(string $tab): void
    {
        $this->markTabLoaded($tab);
    }

    protected function markTabLoaded(string $tab): void
    {
        if (! in_array($tab, $this->loadedTabs, true)) {
            $this->loadedTabs[] = $tab;
        }
    }

    public function isTabLoaded(string $tab): bool
    {
        return in_array($tab, $this->loadedTabs, true);
    }

    /**
     * 再処理を実行
     */
    public function retryProcessing(): void
    {
        if (! $this->canPerformAction('retry')) {
            $this->error(__('ledger.file_inspector.messages.permission_denied_title'));

            if (app()->runningUnitTests()) {
                $this->dispatch('mary-toast', type: 'error', title: __('ledger.file_inspector.messages.permission_denied_title'));
            }

            return;
        }

        $this->file->retryProcessing();

        $this->success(__('ledger.file_inspector.messages.retry_started'));

        if (app()->runningUnitTests()) {
            $this->dispatch('mary-toast', type: 'success', title: __('ledger.file_inspector.messages.retry_started'));
        }

        $this->dispatch('file-processing-started', fileId: $this->file->id);
        $this->close();
    }

    /**
     * VLM再処理を実行（管理者用）
     */
    public function retryVlmProcessing(): void
    {
        if (! $this->canPerformAction('admin_retry')) {
            $this->error(__('ledger.file_inspector.messages.permission_denied_title'));

            if (app()->runningUnitTests()) {
                $this->dispatch('mary-toast', type: 'error', title: __('ledger.file_inspector.messages.permission_denied_title'));
            }

            return;
        }

        RetryVlmProcessingJob::dispatch($this->file);

        $this->success(__('ledger.file_inspector.messages.vlm_retry_started'));

        if (app()->runningUnitTests()) {
            $this->dispatch('mary-toast', type: 'success', title: __('ledger.file_inspector.messages.vlm_retry_started'));
        }

        $this->dispatch('file-processing-started', fileId: $this->file->id);
        $this->close();
    }

    /**
     * 台帳詳細画面の「アクセスと権限」タブにナビゲートし、インスペクタを閉じる
     *
     * コンテキストに応じて動作を変更：
     * - 台帳詳細画面内: タブ切り替えのみ（同一ページ内）
     * - その他の画面: 別タブで詳細画面を開く
     */
    /** 開いている添付が、いま詳細画面に出ている記録のものか。別の記録の添付なら、詳細画面のタブへは飛ばさない。 */
    #[Computed]
    public function inThisDetail(): bool
    {
        return $this->isInLedgerDetailPage
            && ($this->detailLedgerId === null || (int) $this->file?->ledger_id === $this->detailLedgerId);
    }

    public function navigateToPermissionsTab(): void
    {
        if (! $this->file || ! $this->file->ledger) {
            $this->close();

            return;
        }

        // 台帳詳細画面内の場合は、イベントでタブ切り替え
        if ($this->inThisDetail) {
            $this->dispatch('navigate-to-ledger-tab', tab: 'permissions');
            $this->close();

            return;
        }

        // その他の画面からの場合は、別タブで開くためのイベントをディスパッチ
        $url = route('ledger.show', [
            'tenant' => $this->resolveTenantId($this->file->tenant_id),
            'ledgerId' => $this->file->ledger_id,
            'tab' => 'permissions',
        ]);

        // 検索キーワードが存在する場合は引き継ぐ
        if (! empty($this->searchKeyword)) {
            $url .= '&highlight='.urlencode($this->searchKeyword);
        }

        $this->dispatch('open-in-new-tab', url: $url);
        $this->close();
    }

    /**
     * 現在のユーザーの権限を取得
     */
    #[Computed]
    public function userPermissions(): array
    {
        if (! $this->file || $this->isMockFile()) {
            return [
                'read' => true,
                'write' => false,
                'delete' => false,
                'download' => true,
                'retry' => false,
                'admin_retry' => false,
                'is_admin' => false,
                'folder_permission' => null,
            ];
        }

        $ledger = $this->file->ledger;

        // If ledger is null, we cannot determine permissions based on it.
        if (! $ledger) {
            return [
                'read' => false,
                'write' => false,
                'delete' => false,
                'download' => false,
                'retry' => false,
                'admin_retry' => false,
                'is_admin' => false,
                'folder_permission' => null,
            ];
        }

        // 管理者権限（manage_attachments）
        $hasManageAttachment = Gate::allows('manage_attachments');

        return [
            'read' => Gate::allows('view', $ledger),
            'write' => Gate::allows('update', $ledger),
            'delete' => false, // 履歴保持のため、ここからは削除させない仕様
            'download' => Gate::allows('view', $ledger),
            'retry' => (Gate::allows('update', $ledger) || $hasManageAttachment) && $this->file->canUserRequestRetry(),
            'admin_retry' => $hasManageAttachment && $this->file->canAdminRetry(),
            'is_admin' => $hasManageAttachment,
            'folder_permission' => $this->getFolderPermission(),
        ];
    }

    /**
     * 権限タブへのURLを生成（検索ワードなどのコンテキストを含む）
     */
    #[Computed]
    public function permissionsTabUrl(): ?string
    {
        if (! $this->file || ! $this->file->ledger_id) {
            return null;
        }

        $params = [
            'tenant' => $this->resolveTenantId($this->file->tenant_id),
            'ledgerId' => $this->file->ledger_id,
            'tab' => 'permissions',
        ];

        // 検索キーワードが存在する場合は引き継ぐ
        if (! empty($this->searchKeyword)) {
            $params['highlight'] = $this->searchKeyword;
        }

        return route('ledger.show', $params);
    }

    /**
     * アクセス可能なロールと権限のリストを取得
     */
    #[Computed]
    public function accessRoles(): Collection
    {
        if (! $this->file || $this->isMockFile() || ! $this->file->ledger) {
            return collect();
        }

        return $this->permissionService->getAccessRolesWithPermissions(
            $this->file->ledger_id,
            'Ledger'
        );
    }

    /**
     * アクセス可能な組織と権限のリストを取得
     */
    #[Computed]
    public function accessOrganizations(): Collection
    {
        if (! $this->file || $this->isMockFile() || ! $this->file->ledger) {
            return collect();
        }

        return $this->permissionService->getAccessOrganizationsWithPermissions(
            $this->file->ledger_id,
            'Ledger'
        );
    }

    #[Computed]
    public function accessUsers(): Collection
    {
        if (! $this->file || $this->isMockFile() || ! $this->file->ledger) {
            return collect();
        }

        $paginator = $this->permissionService->getAccessUsers(
            $this->file->ledger_id,
            'Ledger',
            null
        );

        return collect($paginator->items());
    }

    /**
     * 指定されたアクションが実行可能か判定
     */
    public function canPerformAction(string $action): bool
    {
        $perms = $this->userPermissions();

        return $perms[$action] ?? false;
    }

    /**
     * 現在のソースのテキストを、選択中のテーブル表記で組み立てて返す。
     *
     * purpose は raw / copy / download:<type> のいずれかで、呼び出し元の Alpine が使い分ける。
     */
    public function requestPreviewText(string $purpose = 'copy'): void
    {
        if (! $this->file) {
            $this->dispatch('preview-text-ready', purpose: $purpose, text: '', filename: null);

            return;
        }

        $text = $this->getPreviewText(false) ?? '';

        if ($this->activeSource === 'vlm') {
            $text = app(MarkdownTableFormatter::class)->apply($text, $this->tableFormat) ?? '';
        }

        $this->dispatch(
            'preview-text-ready',
            purpose: $purpose,
            text: $text,
            filename: $this->file->original_filename ?? $this->file->filename ?? 'preview'
        );
    }

    /**
     * 原文表示のテーブル表記を切り替え、切り替え後のテキストを返す。
     */
    public function setTableFormat(string $format): void
    {
        $this->tableFormat = MarkdownTableFormatter::normalizeFormat($format);

        $this->requestPreviewText('raw');
    }

    public function getFolderPermission(): ?string
    {
        /** @var User|null $user */
        $user = auth()->user();
        if (! $user || ! $this->file || ! $this->file->ledger?->define?->folder || $this->isMockFile()) {
            return null;
        }
        /** @var Folder|null $folder */
        $folder = $this->file->ledger->define->folder;
        $userService = app(UserService::class);

        if ($userService->isManageableFolderForUser($user, $folder)) {
            return 'admin';
        }
        if ($userService->canApproveInFolder($user, $folder)) {
            return 'approve';
        }
        if ($userService->canInspectInFolder($user, $folder)) {
            return 'inspect';
        }
        if ($userService->isWritableFolderForUser($user, $folder)) {
            return 'write';
        }
        if ($userService->isReadableFolderForUser($user, $folder)) {
            return 'read';
        }

        return null;
    }

    /**
     * 利用可能な最初のソースを選択する
     */
    private function selectFirstAvailableSource(): string
    {
        // 優先順位: vlm -> tika -> structured
        // 'ocr' は候補に含めない。content.blade.php が本文を用意するのは
        // vlm / tika / structured の 3 つだけで、OCR のペインが存在しないため、
        // activeSource が 'ocr' になると本文が空のまま復帰しない（Issue #433）。
        // OCR のテキストは Tika 再抽出を経て tika ソースから読める。
        $priority = ['vlm', 'tika', 'structured'];

        foreach ($priority as $source) {
            $status = $this->getSourceStatus($source);
            if ($status === 'completed') {
                return $source;
            }
        }

        // どれもない場合はtikaをデフォルトとする
        return 'tika';
    }

    public function getPreviewText(bool $withHighlight = true): ?string
    {

        if (! $this->file) {
            return null;
        }

        $text = $this->getPreviewBaseText($withHighlight);

        if (! $text) {
            return null;
        }

        // 2. 段階的ロード（大規模テキスト対応）: とりあえず先頭10,000文字で制限
        $limit = 10000;
        $isTruncated = ! $this->isExpanded && mb_strlen($text) > $limit;
        if ($isTruncated && $withHighlight) {
            $text = mb_substr($text, 0, $limit)."\n\n... (テキストが長いため省略されました。全表示ボタンで確認できます) ...";
        }

        // 3. ハイライト処理 (HTML出力用のみ)
        if ($withHighlight && ! empty($this->searchKeyword)) {
            $keywords = SearchHelper::extractKeywords($this->searchKeyword);

            if (! empty($keywords)) {
                // vlm (Markdown) と structured (JSON) の場合はエスケープせず、それ以外はエスケープしてハイライト
                $shouldEscape = ! in_array($this->activeSource, ['vlm', 'structured']);
                $text = SearchHelper::highlight($text, $keywords, 'bg-yellow-200 text-black px-0.5 rounded', $shouldEscape);
            }
        }

        if ($withHighlight) {
            $this->cachedPreviewText = $text;
            $this->cachedSearchKeyword = $this->searchKeyword;
            $this->cachedActiveSource = $this->activeSource;
        }

        return $text;
    }

    protected function getPreviewBaseText($withHighlight): ?string
    {
        $startTime = microtime(true);

        if ($this->cachedPreviewBaseText !== null && $this->cachedActiveSource === $this->activeSource) {
            return $this->cachedPreviewBaseText;
        }

        if ($this->isMockFile()) {
            // モックデータの場合はソース固有のテキストがあれば優先
            $baseText = $this->mockData['mock_preview_text'] ?? '';
            $text = match ($this->activeSource) {
                'vlm' => $this->mockData['mock_vlm_text'] ?? ("【AI解析結果】\n".$baseText."\n\n※この内容はVLMによって生成された要約です。"),
                'ocr' => $this->mockData['mock_ocr_text'] ?? ("【文字認識結果】\n".$baseText),
                'tika' => $this->mockData['mock_tika_text'] ?? ("【システム抽出結果】\n".$baseText),
                'structured' => isset($this->mockData['mock_vlm_structured_data'])
                    ? collect($this->mockData['mock_vlm_structured_data'])->toJson(JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
                    : null,
                default => $baseText,
            };
        } else {
            $text = match ($this->activeSource) {
                'vlm' => $this->file->hasMeaningfulVlmMarkdown()
                    ? $this->file->vlm_markdown
                    : ($this->file->getOcrTikaFormattedText('ocr')
                        ?? $this->file->getOcrTikaFormattedText('tika')),
                'ocr', 'tika' => $this->file->getOcrTikaFormattedText($this->activeSource),
                'structured' => $this->file->vlm_structured_data
                    ? collect($this->file->vlm_structured_data)->toJson(JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
                    : null,
                default => null,
            };
        }

        if (! $text) {
            $duration = (microtime(true) - $startTime) * 1000;
            Log::info('[FileInspector Performance] getPreviewText (no text)', [
                'duration_ms' => round($duration, 2),
                'source' => $this->activeSource,
            ]);

            return null;
        }

        // 2. 段階的ロード（大規模テキスト対応）: とりあえず先頭10,000文字で制限
        $limit = 10000;
        $isTruncated = ! $this->isExpanded && mb_strlen($text) > $limit;
        if ($isTruncated && $withHighlight) {
            $text = mb_substr($text, 0, $limit)."\n\n... (テキストが長いため省略されました。全表示ボタンで確認できます) ...";
        }

        // 3. ハイライト処理 (HTML出力用のみ)
        if ($withHighlight && ! empty($this->searchKeyword)) {
            $keywords = SearchHelper::extractKeywords($this->searchKeyword);

            if (! empty($keywords)) {
                // vlm (Markdown) と structured (JSON) の場合はエスケープせず、それ以外はエスケープしてハイライト
                $shouldEscape = ! in_array($this->activeSource, ['vlm', 'structured']);
                $text = SearchHelper::highlight($text, $keywords, 'bg-yellow-200 text-black px-0.5 rounded', $shouldEscape);
            }
        }

        return $text;
    }

    /**
     * 各抽出ソースの状態を取得する（UI用）
     *
     * @return string completed|processing|missing|error
     */
    public function getSourceStatus(string $source): string
    {
        if (! $this->file) {
            return 'missing';
        }

        // モックデータの場合
        if ($this->isMockFile()) {
            if (empty($this->mockData)) {
                return 'missing';
            }

            return match ($source) {
                'vlm' => $this->mockData['mock_vlm_status'] ?? (($this->mockData['mock_vlm_text'] ?? null) ? 'completed' : 'missing'),
                'ocr' => $this->mockData['mock_ocr_status'] ?? (($this->mockData['mock_ocr_text'] ?? null) ? 'completed' : 'missing'),
                'tika' => $this->mockData['mock_tika_status'] ?? (($this->mockData['mock_tika_text'] ?? null) ? 'completed' : 'missing'),
                'structured' => ! empty($this->mockData['mock_vlm_structured_data']) ? 'completed' : 'missing',
                default => 'missing',
            };
        }

        // 本番データの場合
        return match ($source) {
            'vlm' => $this->getVlmStatus(),
            'ocr' => $this->getOcrStatus(),
            'tika' => $this->getTikaStatus(),
            'structured' => ! empty($this->file->vlm_structured_data) ? 'completed' : 'missing',
            default => 'missing',
        };
    }

    /**
     * VLMソースの状態を詳細に判定
     */
    private function getVlmStatus(): string
    {
        // VLMテキストが存在するか確認（空文字列やnullでない）
        if (! empty($this->file->vlm_markdown)) {
            return 'completed';
        }

        // 失敗記録があれば error。
        // VLM 無効環境ではジョブ投入時に即座に vlm_failed_at が記録されるため、
        // これを見ないと VLM が永遠に「処理中」表示になる（Issue #433 W7）
        if ($this->file->vlm_failed_at !== null) {
            // 最終化前かつ VLM/OCR 対象の場合、個別失敗は暫定的に「処理中」とする。
            // 一覧/カード側の AttachedFile::getDisplayStatus() と同じルール（Issue #433 不整合修正）。
            if (! $this->file->processing_finalized_at && $this->file->isVlmOrOcrTarget()) {
                return 'processing';
            }

            return 'error';
        }

        // VLM処理時間が記録されていれば処理は実行されたが結果がない = missing
        if ($this->file->vlm_processing_time_ms !== null) {
            return 'missing';
        }

        // 処理確定日時があり、VLM信頼度がnullなら処理中または未処理
        if ($this->file->processing_finalized_at) {
            // 最終化済みでVLMがないなら、VLM処理はスキップされた = missing
            return 'missing';
        }

        // vlm_confidence が null = まだ処理されていない = processing
        if ($this->file->vlm_confidence === null && ! $this->file->processing_finalized_at) {
            return 'processing';
        }

        // その他の場合はmissing
        return 'missing';
    }

    /**
     * OCRソースの状態を判定
     */
    private function getOcrStatus(): string
    {
        // 失敗記録があれば error（Issue #433 W7）
        if ($this->file->ocr_failed_at !== null) {
            // 最終化前かつ VLM/OCR 対象の場合、個別失敗は暫定的に「処理中」とする。
            // 一覧/カード側の AttachedFile::getDisplayStatus() と同じルール（Issue #433 不整合修正）。
            if (! $this->file->processing_finalized_at && $this->file->isVlmOrOcrTarget()) {
                return 'processing';
            }

            return 'error';
        }

        // OCR処理日時があり、実際にテキストが抽出されているか確認
        if ($this->file->ocr_processed_at) {
            $ocrText = $this->file->getOcrTikaFormattedText('ocr');

            return ! empty($ocrText) ? 'completed' : 'missing';
        }

        // 処理確定済みだがOCR日時がない場合はmissing
        if ($this->file->processing_finalized_at) {
            return 'missing';
        }

        return 'processing';
    }

    /**
     * Tikaソースの状態を判定
     */
    private function getTikaStatus(): string
    {
        // Tika の失敗は tika_failed_at カラムが無く status enum でのみ記録される
        if ($this->file->status === AttachedFileStatus::TIKA_FAILED) {
            // 最終化前かつ VLM/OCR 対象の場合、個別失敗は暫定的に「処理中」とする。
            // 一覧/カード側の AttachedFile::getDisplayStatus() と同じルール（Issue #433 不整合修正）。
            if (! $this->file->processing_finalized_at && $this->file->isVlmOrOcrTarget()) {
                return 'processing';
            }

            return 'error';
        }

        // Tika処理日時があり、実際にテキストが抽出されているか確認
        if ($this->file->tika_processed_at) {
            $tikaText = $this->file->getOcrTikaFormattedText('tika');

            return ! empty($tikaText) ? 'completed' : 'missing';
        }

        // 処理確定済みだがTika日時がない場合はmissing
        if ($this->file->processing_finalized_at) {
            return 'missing';
        }

        // Tikaは基本的に常に処理されるはずだが、まだの場合はprocessing
        return 'processing';
    }

    /**
     * 処理中アラートの進捗チップ表示用に、適用ソースごとの状態を返す（Issue #433）
     *
     * ファイルタイプによって実行されるエンジンが異なるため、
     * AttachedFile::applicableExtractionSources() を分母にして
     * 適用されないソースはチップ自体を表示しない（W4）。
     *
     * @return array<int, array{source: string, state: string}>
     */
    public function extractionChipStates(): array
    {
        if (! $this->file) {
            return [];
        }

        $applicable = $this->file->applicableExtractionSources();

        return collect(['vlm', 'ocr', 'tika'])
            ->filter(fn (string $source): bool => in_array($source, $applicable, true))
            ->map(function (string $source): array {
                $state = match ($this->getSourceStatus($source)) {
                    'completed' => 'completed',
                    'processing' => 'processing',
                    'error' => 'failed',
                    // missing = 実行されたが出力なし（テキスト付き PDF の最適化のみ等、W8）
                    default => 'not_applicable',
                };

                return ['source' => $source, 'state' => $state];
            })
            ->values()
            ->all();
    }

    /**
     * いずれかの適用ソースが処理中かを判定（wire:poll の開始条件、Issue #433 W2）
     *
     * 適用ソースのみを見る（W4）。Office 文書のように VLM/OCR ジョブ自体が
     * 投入されないファイルで、getSourceStatus() の推測上の「processing」に
     * 引っ張られてアラートが消えなくなることを防ぐ。
     */
    public function isAnySourceProcessing(): bool
    {
        foreach ($this->file?->applicableExtractionSources() ?? [] as $source) {
            if ($this->getSourceStatus($source) === 'processing') {
                return true;
            }
        }

        return false;
    }

    /**
     * 処理中アラートの本文を、適用ソースから動的に組み立てる（Issue #433 W1）
     */
    public function processingAlertMessage(): string
    {
        $labels = [
            'vlm' => __('ledger.file_inspector.source.vlm'),
            'ocr' => __('ledger.file_inspector.source.ocr'),
            'tika' => __('ledger.file_inspector.source.tika'),
        ];

        $applicable = $this->file?->applicableExtractionSources() ?? [];
        // array_intersect は第一引数のキーを保持するため、array_values で詰め直す
        $names = array_values(array_map(
            fn (string $source): string => $labels[$source] ?? $source,
            array_intersect(['vlm', 'ocr', 'tika'], $applicable)
        ));

        if (count($names) === 1) {
            return __('ledger.file_inspector.status.processing_message_single', ['source' => $names[0]]);
        }

        return __('ledger.file_inspector.status.processing_message_parallel', ['sources' => implode('、', $names)]);
    }

    /**
     * 現在表示中のテキストに検索キーワードが含まれているか（キャッシング対応 WBS 5.2.1）
     */
    #[Computed]
    public function hasKeywordHit(): bool
    {
        $startTime = microtime(true);

        if (empty($this->searchKeyword)) {
            return false;
        }

        // キャッシュチェック
        if (
            $this->cachedHasKeywordHit !== null &&
            $this->cachedSearchKeyword === $this->searchKeyword &&
            $this->cachedActiveSource === $this->activeSource
        ) {
            $duration = (microtime(true) - $startTime) * 1000;
            Log::info('[FileInspector Performance] hasKeywordHit (cache hit)', [
                'duration_ms' => round($duration, 2),
                'result' => $this->cachedHasKeywordHit,
            ]);

            return $this->cachedHasKeywordHit;
        }

        // ハイライトなし（生テキスト）を取得してチェック
        $text = $this->getPreviewText(false);
        if (! $text) {
            $this->cachedHasKeywordHit = false;
            $this->cachedSearchKeyword = $this->searchKeyword;
            $this->cachedActiveSource = $this->activeSource;

            return false;
        }

        $keywords = SearchHelper::extractKeywords($this->searchKeyword);

        $result = SearchHelper::hasHit($text, $keywords);

        // キャッシュに保存
        $this->cachedHasKeywordHit = $result;
        $this->cachedSearchKeyword = $this->searchKeyword;
        $this->cachedActiveSource = $this->activeSource;

        $duration = (microtime(true) - $startTime) * 1000;
        Log::info('[FileInspector Performance] hasKeywordHit (cache miss)', [
            'duration_ms' => round($duration, 2),
            'text_length' => mb_strlen($text),
            'keywords_count' => count($keywords),
            'result' => $result,
        ]);

        return $result;
    }

    public function toggleExpand(): void
    {
        $this->isExpanded = ! $this->isExpanded;
    }

    /**
     * プレビューテキストを取得（computed property）
     */
    #[Computed]
    public function previewText(): ?string
    {
        return $this->getPreviewText(true);
    }

    /**
     * テキストが長すぎて展開ボタンが必要か判定
     */
    #[Computed]
    public function canExpand(): bool
    {
        $plainText = $this->getPreviewText(false);

        return $plainText && mb_strlen($plainText) > 10000;
    }

    /**
     * ファイルがプレビュー可能か判定
     */
    #[Computed]
    public function showPreview(): bool
    {
        return $this->isImage() || $this->isPdf();
    }

    /**
     * 利用可能な取得形式を返す
     */
    #[Computed]
    public function availableFormats(): array
    {
        if (! $this->file) {
            return ['text'];
        }

        $formats = ['text'];
        $mime = strtolower((string) ($this->file->original_mime_type ?? $this->file->mime ?? ''));

        if (! empty($this->file->vlm_markdown)) {
            $formats[] = 'markdown';
        }

        if ($this->isStructuredMimeType($mime) || ! empty($this->file->vlm_structured_data)) {
            $formats[] = 'structured';
            $formats[] = 'json';
        }

        if ($this->isVisualMimeType($mime)) {
            $formats[] = 'visual';
        }

        return array_values(array_unique($formats));
    }

    /**
     * ファイルが画像か判定
     */
    #[Computed]
    public function isImage(): bool
    {
        if (! $this->file) {
            return false;
        }
        $mime = $this->file->original_mime_type ?? $this->file->mime ?? '';

        return str_starts_with($mime, 'image/');
    }

    /**
     * ファイルがPDFか判定
     */
    #[Computed]
    public function isPdf(): bool
    {
        if (! $this->file) {
            return false;
        }

        $mime = strtolower((string) ($this->file->original_mime_type ?? $this->file->mime ?? ''));
        $filename = strtolower((string) ($this->file->original_filename ?? $this->file->filename ?? ''));

        return in_array($mime, ['application/pdf', 'application/x-pdf'], true)
            || str_ends_with($filename, '.pdf');
    }

    private function isVisualMimeType(string $mime): bool
    {
        return str_starts_with($mime, 'image/') || $mime === 'application/pdf';
    }

    private function isStructuredMimeType(string $mime): bool
    {
        return $mime === 'application/json';
    }

    /**
     * サムネイルを使用すべきか判定（1MB以上の場合）
     */
    #[Computed]
    public function shouldUseThumbnail(): bool
    {
        if (! $this->file || $this->isMockFile()) {
            return false;
        }

        // 1MB (1,048,576 bytes) を閾値とする
        return ($this->file->size ?? 0) >= 1048576;
    }

    /**
     * サムネイル用のURLを取得
     */
    #[Computed]
    public function thumbnailUrl(): ?string
    {
        return $this->getThumbnailRouteUrl();
    }

    /**
     * オリジナルファイルのURLを取得
     */
    #[Computed]
    public function originalUrl(): ?string
    {
        if (! $this->file) {
            return null;
        }

        if ($this->isMockFile()) {
            return $this->previewUrl;
        }

        return $this->getFileRouteUrl();
    }

    /**
     * ダウンロード用のURLを取得
     */
    #[Computed]
    public function downloadUrl(): ?string
    {
        if (! $this->file || $this->isMockFile()) {
            return null;
        }

        return $this->getFileRouteUrl([], true);
    }

    /**
     * プレビュー用のURLを取得
     */
    #[Computed]
    public function previewUrl(): ?string
    {
        if (! $this->file) {
            return null;
        }

        // プレビュー不可のファイルはnullを返す
        if (! $this->showPreview()) {
            return null;
        }

        // モックデータの場合
        if ($this->isMockFile()) {
            if ($this->isImage()) {
                return $this->getMockImagePreviewUrl();
            }

            if ($this->isPdf()) {
                return '#pdf-preview';
            }

            return null;
        }

        // 画像で、かつサムネイルを表示すべき条件を満たし、サムネイルが存在する場合
        $thumbnailUrl = $this->thumbnailUrl();
        if ($this->isImage() && $this->shouldUseThumbnail() && $thumbnailUrl) {
            return $this->thumbnailUrl();
        }

        // 通常はダウンロードルートをそのままプレビューに使う
        return $this->originalUrl();
    }

    private function getMockImagePreviewUrl(): string
    {
        $imageLabel = urlencode($this->file->original_filename ?? 'Image');

        return 'https://via.placeholder.com/600x400/4CAF50/FFFFFF?text='.$imageLabel;
    }

    /**
     * 全ての処理（VLM/OCR/Tika）が失敗したかを判定
     */
    public function isAllProcessingFailed(): bool
    {
        if (! $this->file) {
            return false;
        }

        $vlmFailed = $this->getSourceStatus('vlm') === 'error' ||
                     ($this->file->processing_finalized_at && $this->getSourceStatus('vlm') === 'missing');
        $ocrFailed = $this->getSourceStatus('ocr') === 'error' ||
                     ($this->file->processing_finalized_at && $this->getSourceStatus('ocr') === 'missing');
        $tikaFailed = $this->getSourceStatus('tika') === 'error' ||
                      ($this->file->processing_finalized_at && $this->getSourceStatus('tika') === 'missing');

        return $vlmFailed && $ocrFailed && $tikaFailed;
    }

    /**
     * 処理タイムアウトが発生したかを判定
     */
    public function isProcessingTimedOut(): bool
    {
        if (! $this->file) {
            return false;
        }

        // モックデータのタイムアウト判定
        if ($this->isMockFile() && ! empty($this->mockData)) {
            $ocrStatus = $this->mockData['mock_ocr_status'] ?? null;
            $vlmStatus = $this->mockData['mock_vlm_status'] ?? null;

            return $ocrStatus === 'timeout' || $vlmStatus === 'timeout';
        }

        // タイムアウト閾値（デフォルト24時間）
        $timeoutHours = config('ledgerleap.processing_timeout_hours', 24);

        // 最終化されていない かつ 作成から閾値以上経過
        if (! $this->file->processing_finalized_at) {
            $hoursElapsed = $this->file->created_at?->diffInHours(now()) ?? 0;

            return $hoursElapsed >= $timeoutHours;
        }

        return false;
    }

    /**
     * Tika処理のみ失敗し、VLM/OCRは成功したかを判定
     */
    public function isTikaOnlyFailed(): bool
    {
        if (! $this->file) {
            return false;
        }

        $vlmStatus = $this->getSourceStatus('vlm');
        $ocrStatus = $this->getSourceStatus('ocr');
        $tikaStatus = $this->getSourceStatus('tika');

        $vlmOrOcrSuccess = ($vlmStatus === 'completed') || ($ocrStatus === 'completed');
        $tikaFailed = $tikaStatus === 'error' ||
                      ($this->file->processing_finalized_at && $tikaStatus === 'missing');

        return $vlmOrOcrSuccess && $tikaFailed;
    }

    /**
     * 自動リカバリの途中かを判定（retry_count が 1 以上かつ上限未満）。
     */
    public function isAutoRecoveryInProgress(): bool
    {
        if (! $this->file) {
            return false;
        }

        if ($this->file->processing_finalized_at) {
            return false;
        }

        $retryCount = (int) $this->file->retry_count;
        $maxRetry = (int) config('ledgerleap.hang_monitor.max_retry', 3);

        return $retryCount >= 1 && $retryCount < $maxRetry;
    }

    /**
     * 自動リカバリが上限に達し、自動では復旧しない状態かを判定。
     */
    public function isAutoRecoveryExhausted(): bool
    {
        if (! $this->file) {
            return false;
        }

        if ($this->file->processing_finalized_at) {
            return false;
        }

        $retryCount = (int) $this->file->retry_count;
        $maxRetry = (int) config('ledgerleap.hang_monitor.max_retry', 3);
        if ($retryCount < $maxRetry) {
            return false;
        }

        // 上限到達でも、最後の自動再投入が監視の閾値（既定 70 分）以内なら
        // その再投入が進行中であり「復旧失敗」とはまだ言えない。
        // このウィンドウは isProcessing 分岐（処理中スピナー）に委ねる。
        $lastRetriedAt = $this->file->last_retried_at;
        if ($lastRetriedAt) {
            $thresholdMinutes = (int) config('ledgerleap.hang_monitor.threshold_minutes', 70);

            if ($lastRetriedAt->gte(now()->subMinutes($thresholdMinutes))) {
                return false;
            }
        }

        return true;
    }

    /**
     * MIMEタイプが不明または対応していないかを判定
     */
    public function isUnknownMimeType(): bool
    {
        if (! $this->file) {
            return false;
        }

        $mime = $this->file->original_mime_type ?? $this->file->mime;

        // MIMEタイプがない
        if (empty($mime)) {
            return true;
        }

        // 処理対象外のMIMEタイプ
        $unsupportedTypes = [
            'application/zip',
            'application/x-rar-compressed',
            'application/x-7z-compressed',
            'application/x-tar',
            'application/x-gzip',
            'video/',
            'audio/',
        ];

        foreach ($unsupportedTypes as $type) {
            if (str_starts_with($mime, $type)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 処理の進行に合わせて activeSource を追従させる（Issue #433）。
     *
     * activeSource は loadData() で一度だけ決まる。処理中に開くと、まだ完了していない
     * ソースへ固定され、後から VLM や Tika が完了しても本文が切り替わらない。
     * 内容タブの wire:poll から明示的に呼ぶ。
     *
     * render() から呼んではならない。public プロパティへの代入は再描画ループを招く
     * （`開発規約` の render() Read-Only、Evidence: #243）。
     *
     * 利用者が自分でタブを選んだ後（sourcePinnedByUser）は追従しない。
     * 読んでいる本文が勝手に入れ替わるほうが害が大きい。
     * 表示ソースを選ぶだけで、認可の判断には一切関与しない。
     */
    public function followBestAvailableSource(): void
    {
        if ($this->sourcePinnedByUser || ! $this->file || $this->isMockFile()) {
            return;
        }

        $best = $this->selectFirstAvailableSource();

        if ($best === $this->activeSource) {
            return;
        }

        // 完了しているソースにだけ寄せる。フォールバックの tika へ戻さない
        if ($this->getSourceStatus($best) !== 'completed') {
            return;
        }

        $this->activeSource = $best;
    }

    public function render()
    {

        if (config('ledgerleap.debug.file_inspector_diag_logs')) {
            Log::debug('[FI-DIAG] render called', [
                'activeSource' => $this->activeSource,
                'file_id' => $this->fileId,
                'previewUrl' => $this->previewState['previewUrl'] ?? null,
                'trace' => collect(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 8))
                    ->pluck('function')
                    ->slice(0, 8)
                    ->implode(' -> '),
            ]);
        }

        return \view('livewire.attached-file.file-inspector');
    }
}
