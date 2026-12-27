<?php

namespace App\Services\Ledger;

use App\Enums\AttachedFileStatus;
use App\Jobs\Ledger\ProcessAttachedFile;
use App\Models\AttachedFile;
use App\Models\LedgerDefine;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

/**
 * CSV 取り込みの添付ファイル列で、同じ台帳定義の保管領域にある添付を複製して付け直す（#498 スプリント 4a、ADR 8）。
 *
 * 範囲は取り込み先と同じ台帳定義に限る。テナント全体や定義の外へは広げない（ADR 8 選択肢 D、
 * `LedgerDefinePolicy::ledgerView()` の閲覧権限で守っている境界を越えないため）。
 * 複製はファイルを共有せず、行ごとに別の実体を持つ（元の行で添付を消しても複製側は残る）。
 */
class LedgerImportAttachmentReuseService
{
    /**
     * この状態で processing_finalized_at が書かれていても、抽出の結果は使えない
     * （レビュー F2）。Tika/OCR/VLM が失敗のまま終わった状態で、進める処理が無い。
     * これらは「写せない成果物」として扱い、複製先で最初から抽出をやり直す。
     *
     * @var list<AttachedFileStatus>
     */
    private const NOT_READY_STATUSES = [
        AttachedFileStatus::TIKA_FAILED,
        AttachedFileStatus::OCR_FAILED,
        AttachedFileStatus::THUMBNAIL_FAILED,
        AttachedFileStatus::PROCESSING_FAILED,
        AttachedFileStatus::VLM_FAILED,
        AttachedFileStatus::OPTIMIZE_FAILED,
        AttachedFileStatus::EXTRACTION_FAILED,
    ];

    /**
     * 付け直しの候補を 1 回のクエリで引く（同じ台帳定義、削除されていない、保管領域に主要ファイルがある）。
     *
     * チャンクの全行のハッシュ名をまとめて渡す想定で、行ごとに問い合わせない
     * （計画書 §3 スプリント 4a「付け直しの候補を引く処理」）。
     *
     * @param  list<string>  $hashedBasenames
     * @return array<string, AttachedFile> ハッシュ名をキーにした候補
     */
    public function findCandidates(int $ledgerDefineId, array $hashedBasenames): array
    {
        $hashedBasenames = array_values(array_unique(array_filter(
            $hashedBasenames,
            static fn (string $hash) => $hash !== ''
        )));

        if ($hashedBasenames === []) {
            return [];
        }

        $disk = Storage::disk('public');
        $candidates = [];

        foreach (
            AttachedFile::query()
                ->where('ledger_define_id', $ledgerDefineId)
                ->whereIn('hashedbasename', $hashedBasenames)
                ->get() as $file
        ) {
            if ($file->path !== '' && $disk->exists($file->path)) {
                $candidates[$file->hashedbasename] = $file;
            }
        }

        return $candidates;
    }

    /**
     * 付け直し先の新しいハッシュ名を割り当てる。
     *
     * App\Helpers\HashedBasenameGenerator::generateRaw() は Carbon::now() の秒未満の精度に頼るため、
     * テストで時刻を固定すると同じチャンク内の複数の複製が同じ名前になりうる。ここでは壁時計時刻と
     * 乱数を混ぜ、時刻の凍結に影響されない値を作る。
     */
    public function newHashedBasename(AttachedFile $source, int $ledgerId, int $columnId): string
    {
        $extension = pathinfo($source->hashedbasename, PATHINFO_EXTENSION);
        if ($extension === '') {
            $extension = pathinfo((string) $source->filename, PATHINFO_EXTENSION);
        }

        $seed = implode('|', [
            $source->hashedbasename,
            $ledgerId,
            $columnId,
            microtime(true),
            random_int(0, PHP_INT_MAX),
        ]);

        $basename = hash('sha256', $seed);

        return $extension !== '' ? $basename.'.'.$extension : $basename;
    }

    /**
     * ファイルと抽出の成果物を複製し、新しい AttachedFile を作る。
     *
     * 複製元のディレクトリはそのまま（同じ台帳定義のため変わらない）で、ファイル名だけ
     * 新しいハッシュ名に差し替える。抽出の成果物（vlm_markdown、tika 等のメタ列）は値として
     * そのまま写し、再抽出はしない（費用が大きいため。計画書メモ §12.4）。
     *
     * 主要ファイルまたはオリジナルファイルが保管領域から消えていて複製できなかった場合は、
     * 新しい添付だけ ProcessAttachedFile へ回して抽出をやり直す（計画書 §3 契約）。
     *
     * @return array{attachedFile: AttachedFile, reprocessed: bool}
     */
    public function duplicate(
        AttachedFile $source,
        LedgerDefine $ledgerDefine,
        int $ledgerId,
        int $columnId,
        int $operatorId,
        string $newHashedBasename,
    ): array {
        $disk = Storage::disk('public');
        $oldStem = pathinfo($source->hashedbasename, PATHINFO_FILENAME);
        $newStem = pathinfo($newHashedBasename, PATHINFO_FILENAME);

        $reprocessNeeded = false;
        $newPath = $source->path;

        if ($oldStem !== '' && $source->path !== '' && $disk->exists($source->path)) {
            $newPath = $this->replaceStem($source->path, $oldStem, $newStem);
            $disk->copy($source->path, $newPath);
        } else {
            // 候補の絞り込み（findCandidates）で exists() を確かめているため通常は起きないが、
            // 絞り込みと複製の間にファイルが消える余地はある。
            $reprocessNeeded = true;
        }

        $newOriginalPath = null;
        if (is_string($source->original_file_path) && $source->original_file_path !== '') {
            if ($disk->exists($source->original_file_path)) {
                $newOriginalPath = $this->replaceStem($source->original_file_path, $oldStem, $newStem);
                $disk->copy($source->original_file_path, $newOriginalPath);
            } else {
                $reprocessNeeded = true;
            }
        }

        $this->duplicateVlmImages($source->hashedbasename, $newHashedBasename, (string) $source->tenant_id);

        // レビュー F2: 複製元がまだ抽出の途中（processing_finalized_at が null）か、
        // 抽出が失敗のまま終わっている（NOT_READY_STATUSES）と、抽出の列は使えない値のまま
        // 複製されてしまい、進める処理が無いまま「処理中」で止まる。抽出の列は写さず、
        // 新しい添付を UPLOADED から始めて ProcessAttachedFile に最初から抽出をやり直させる。
        $sourceReady = $source->processing_finalized_at !== null
            && ! in_array($source->status, self::NOT_READY_STATUSES, true);
        if (! $sourceReady) {
            $reprocessNeeded = true;
        }

        $attachedFile = AttachedFile::create([
            'filename' => $source->filename,
            'hashedbasename' => $newHashedBasename,
            'ledger_define_id' => $ledgerDefine->id,
            'ledger_id' => $ledgerId,
            'column_id' => $columnId,
            'mime' => $source->mime,
            'path' => (string) $newPath,
            'size' => $source->size,
            'status' => $sourceReady ? $source->status->value : AttachedFileStatus::UPLOADED->value,
            'contain_content' => $sourceReady ? (bool) $source->contain_content : false,
            'optimized' => $sourceReady ? (bool) $source->optimized : false,
            'creator_id' => $operatorId,
            'modifier_id' => $operatorId,
            'original_file_path' => $newOriginalPath,
            'original_mime_type' => $source->original_mime_type,
            'vlm_markdown' => $sourceReady ? $source->vlm_markdown : null,
            'vlm_structured_data' => $sourceReady ? $source->vlm_structured_data : null,
            'vlm_model' => $sourceReady ? $source->vlm_model : null,
            'vlm_confidence' => $sourceReady ? $source->vlm_confidence : null,
            'vlm_processing_time_ms' => $sourceReady ? $source->vlm_processing_time_ms : null,
            'vlm_processed_at' => $sourceReady ? $source->vlm_processed_at : null,
            'tika_processed_at' => $sourceReady ? $source->tika_processed_at : null,
            'vlm_failed_at' => $sourceReady ? $source->vlm_failed_at : null,
            'ocr_processed_at' => $sourceReady ? $source->ocr_processed_at : null,
            'ocr_failed_at' => $sourceReady ? $source->ocr_failed_at : null,
            'processing_finalized_at' => $sourceReady ? $source->processing_finalized_at : null,
            'finalized_source' => $sourceReady ? $source->finalized_source : null,
        ]);

        if ($reprocessNeeded) {
            Bus::batch([new ProcessAttachedFile($attachedFile)])->dispatch();
        }

        return ['attachedFile' => $attachedFile, 'reprocessed' => $reprocessNeeded];
    }

    private function replaceStem(string $path, string $oldStem, string $newStem): string
    {
        if ($oldStem === '') {
            return $path;
        }

        $directory = dirname($path);
        $basename = basename($path);
        $newBasename = str_replace($oldStem, $newStem, $basename);

        return ($directory !== '.' ? $directory.'/' : '').$newBasename;
    }

    /**
     * VLM 抽出で切り出した画像（local ディスク）を、ある場合だけ複製する。
     */
    private function duplicateVlmImages(string $oldHashedBasename, string $newHashedBasename, string $tenantId): void
    {
        if ($tenantId === '') {
            return;
        }

        $disk = Storage::disk('local');
        $oldDir = 'tenants/'.$tenantId.'/Ledger/vlm-images/'.$oldHashedBasename;
        if (! $disk->exists($oldDir)) {
            return;
        }

        $newDir = 'tenants/'.$tenantId.'/Ledger/vlm-images/'.$newHashedBasename;
        foreach ($disk->files($oldDir) as $file) {
            $disk->copy($file, $newDir.'/'.basename($file));
        }
    }
}
