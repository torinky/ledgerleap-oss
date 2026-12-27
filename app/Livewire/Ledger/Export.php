<?php

namespace App\Livewire\Ledger;

use App\Livewire\BaseLivewireComponent;
use App\Livewire\Traits\InitializesTenantContext;
use App\Models\LedgerDefine;
use App\Services\Ledger\ExportCacheService;
use App\Services\Ledger\LedgerExportService;
use Illuminate\Support\Facades\Bus;
use Livewire\Attributes\Locked;
use Mary\Traits\Toast;

/**
 * Ledgerのエクスポートを管理するLivewireコンポーネント
 */
class Export extends BaseLivewireComponent
{
    use InitializesTenantContext;
    use Toast;

    public $batchId;

    public $exporting = false;

    public $exportFinished = false;

    #[Locked]
    public $exportFilename = 'transactions.csv';

    public $keywords = [];

    public $filter = [];

    /**
     * 一覧の検索設定（同義語、専門用語、状態の絞り込み）。CSV 出力を一覧と揃えるために持つ（#485）。
     *
     * @var array<string, mixed>
     */
    public array $options = [];

    // 往復で別の定義へ差し替えられないように固定する（Issue #473）。
    #[Locked]
    public ?int $ledgerDefineId = null;

    /**
     * コンポーネントをマウントするメソッド
     *
     * @param  int  $ledgerDefineId  Ledger定義のID
     * @param  string  $keywords  キーワード情報（JSON形式）
     * @param  string  $filter  フィルター情報（JSON形式）
     * @param  string|null  $ledgerDefineTitle  Ledger定義のタイトル（省略時はDB取得）
     * @param  LedgerDefine|null  $ledgerDefine  呼び出し元で読み込み済みの定義。定義の数だけ再取得しないために受け取る（Issue #489）
     * @param  array<string, mixed>  $options  一覧の検索設定（#485）
     */
    public function mount($ledgerDefineId, $keywords, $filter, $ledgerDefineTitle = null, ?LedgerDefine $ledgerDefine = null, array $options = [])
    {
        $this->ledgerDefineId = $ledgerDefineId;
        $this->keywords = is_array($keywords) ? $keywords : json_decode($keywords ?? '[]', true);
        $this->filter = is_array($filter) ? $filter : json_decode($filter ?? '[]', true);
        $this->options = ExportCacheService::normalizeOptions($options);

        // Livewire の /livewire/update リクエストでは route に {tenant} がないため、
        // 初回 mount 時に tenantId を明示的に保存しておく（開発規約 Pattern B）
        if (is_null($this->tenantId)) {
            $this->tenantId = request()->route()?->originalParameters()['tenant'] ?? null;
        }

        // mount の引数はサーバー側の描画でしか渡らないため、クライアントからは差し替えられない。
        // ID が食い違うときだけ取り直し、認可は常にこの ID の定義に対して掛ける。
        if ($ledgerDefine?->getKey() !== $this->ledgerDefineId) {
            $ledgerDefine = LedgerDefine::findOrFail($this->ledgerDefineId);
        }
        app(LedgerExportService::class)->authorize(auth()->user(), $ledgerDefine);

        $cacheService = app(ExportCacheService::class);
        $this->exportFilename = $cacheService->buildFilename(
            $this->ledgerDefineId,
            $this->keywords,
            $this->filter,
            $this->options
        );

        // 既に同じ条件のCSVが存在すれば、初回レンダリング時からダウンロードボタンを表示
        if ($cacheService->exists($this->exportFilename)) {
            $this->exportFinished = true;
        }
    }

    /**
     * エクスポートを開始する
     *
     * Alpine.js から現在の keywords / filter / options を引数として受け取る。
     * 引数が渡されなかった場合だけ mount 時に保存した値を使う。
     *
     * 空の配列は「検索語を消した」ことを表すので、mount 時の値に戻さない。
     * このコンポーネントは一覧を検索し直しても mount し直さないため、戻すと消す前の条件で出力していた（#485）。
     *
     * @param  array|null  $keywords  検索キーワード（Alpine.js 側の最新値）
     * @param  array|null  $filter  フィルター条件（Alpine.js 側の最新値）
     * @param  array<string, mixed>|null  $options  一覧の検索設定（Alpine.js 側の最新値）
     */
    public function export(?array $keywords = null, ?array $filter = null, ?array $options = null)
    {
        if ($keywords !== null) {
            $this->keywords = $keywords;
        }
        if ($filter !== null) {
            $this->filter = $filter;
        }
        if ($options !== null) {
            $this->options = ExportCacheService::normalizeOptions($options);
        }

        // 認可、キャッシュの確認、ジョブの投入は LedgerExportService に集約する（Issue #473）。
        $result = app(LedgerExportService::class)->start(
            auth()->user(),
            $this->ledgerDefineId,
            $this->keywords,
            $this->filter,
            $this->options
        );

        $this->exportFilename = $result['filename'];

        // 既に同じ条件のCSVが存在すれば、バッチ生成をスキップして即ダウンロード可能にする
        if ($result['batch_id'] === null) {
            $this->exporting = false;
            $this->exportFinished = true;
            $this->success(__('ledger.export_ready'));

            return;
        }

        $this->exporting = true;
        $this->exportFinished = false;
        $this->batchId = $result['batch_id'];
    }

    public function getExportBatchProperty()
    {
        if (! $this->batchId) {
            return null;
        }

        return Bus::findBatch($this->batchId);
    }

    public function getDownloadUrlProperty(): string
    {
        // /livewire/update では tenant() が null のため、$this->tenantId を優先し、
        // 万が一 null の場合は LedgerDefine からフォールバックする（Pattern A）
        $tenantId = $this->resolveTenantId();
        if (is_null($tenantId)) {
            $tenantId = LedgerDefine::find($this->ledgerDefineId)?->tenant_id;
        }

        return route('ledger.export.download', [
            'tenant' => $tenantId,
            'ledgerDefineId' => $this->ledgerDefineId,
            'filename' => $this->exportFilename,
        ]);
    }

    public function updateExportProgress()
    {
        if ($this->exportFinished) {
            return;
        }

        $this->exportFinished = $this->exportBatch->finished();

        if ($this->exportFinished) {
            $this->exporting = false;
            $this->success(__('ledger.export_ready'));
        }
    }

    public function render()
    {
        return view('livewire.ledger.export');
    }
}
