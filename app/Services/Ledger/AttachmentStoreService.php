<?php

namespace App\Services\Ledger;

use App\Enums\AttachedFileStatus;
use App\Helpers\AttachedFilePathHelper;
use App\Helpers\HashedBasenameGenerator;
use App\Jobs\Ledger\ProcessAttachedFile;
use App\Models\AttachedFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * 添付ファイルの保存と、AttachedFile レコードの作成・処理ジョブの投入を担う（#498 §2.9、スプリント 4c）。
 *
 * 画面（Livewire\Ledger\CreateColumn）と、管理者のコマンド（ledger-import:attach-files）が共有する。
 * 画面の保存手順（ハッシュ名の割り当て、保存先、MIME の判定、UPLOADED から始める）をそのまま持つ。
 * 呼び出し側はテナントを初期化しておくこと（保存先のパスがテナント ID を含む）。
 */
class AttachmentStoreService
{
    /**
     * ファイルを台帳定義の保管領域へ書き、AttachedFile の属性を返す。レコードはまだ作らない。
     *
     * 画面の保存はレコードを台帳の保存後に作るため、保存とレコード作成を分けている。
     *
     * @param  string|null  $originalName  利用者に見せる名前。省略時はアップロード元の名前
     * @return array{originalName: string, hashedBaseName: string, path: string, attributes: array<string, mixed>}
     */
    public function store(UploadedFile $file, int $ledgerDefineId, int $columnId = 0, ?string $originalName = null): array
    {
        $generator = app(HashedBasenameGenerator::class);
        $hashedBasename = $generator->generateWithRetry($file);
        $fullPath = AttachedFilePathHelper::getAttachmentPath($ledgerDefineId, $hashedBasename);

        // 大きなファイルをメモリへ載せない（管理者のコマンドは画面より大きなファイルを置きうる）。
        $stream = fopen($file->getRealPath(), 'rb');
        if ($stream === false) {
            throw new \RuntimeException('ファイルを開けません: '.$file->getClientOriginalName());
        }
        try {
            Storage::disk('public')->put($fullPath, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $storedFilePath = Storage::disk('public')->path($fullPath);
        $mimeType = finfo_file($finfo, $storedFilePath);
        finfo_close($finfo);
        Log::info('File MIME Type detected by finfo_file: '.$mimeType);
        Log::info('Stored File Path: '.$storedFilePath);
        Log::info('File Real Path (Temporary): '.$file->getRealPath());

        $name = $originalName ?? $file->getClientOriginalName();

        return [
            'originalName' => $name,
            'hashedBaseName' => $hashedBasename,
            'path' => $fullPath,
            'attributes' => [
                'filename' => $name,
                'hashedbasename' => $hashedBasename,
                'path' => $fullPath,
                'mime' => $mimeType,
                'size' => Storage::disk('public')->size($fullPath),
                'status' => AttachedFileStatus::UPLOADED->value,
                'contain_content' => false,
                'optimized' => false,
                'column_id' => $columnId,
            ],
        ];
    }

    /**
     * store() の属性から AttachedFile を作る。処理ジョブは $dispatch が真のときだけ積む。
     *
     * トランザクションの中で作る呼び出し側は $dispatch を偽にし、コミットの後で dispatchProcessing() を呼ぶ
     * （コミット前にジョブが走ると、レコードが見えず黙って落ちる）。
     *
     * @param  array<string, mixed>  $attributes  store() の 'attributes'
     */
    public function createRecord(array $attributes, int $ledgerId, int $ledgerDefineId, ?int $userId, bool $dispatch = true): AttachedFile
    {
        Log::info('[AttachmentStoreService@createRecord] newAttachedFile before create:', $attributes);

        $attachedFile = AttachedFile::create(array_merge($attributes, [
            'ledger_id' => $ledgerId,
            'ledger_define_id' => $ledgerDefineId,
            'creator_id' => $userId,
            'modifier_id' => $userId,
        ]));

        if ($dispatch) {
            $this->dispatchProcessing($attachedFile);
        }

        return $attachedFile;
    }

    /**
     * 抽出の処理（Tika / OCR / VLM。RAG の索引は抽出の後に自分で積まれる）を投入する。
     */
    public function dispatchProcessing(AttachedFile $attachedFile): void
    {
        Bus::batch([
            new ProcessAttachedFile($attachedFile),
        ])->dispatch();
    }
}
