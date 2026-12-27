<?php

namespace App\Services\AttachedFile;

use App\Helpers\AttachedFilePathHelper;
use App\Models\AttachedFile;
use Illuminate\Support\Facades\Storage;

/**
 * VLM抽出結果の画像参照を読み手ごとに解決する。
 *
 * vlm_markdown の `![](images/xxxx.jpg)` は実体のない相対リンクとして保存されている。
 * 保存値は無加工のまま残し、整形表示だけがこのクラスを通して
 * `route('file.vlm-image', ...)` へ書き換える。
 * 原文表示・コピー・Markdown ダウンロード・MCP リソース応答は書き換えない。
 *
 * 画像が保存されていない添付ファイル（既存レコードなど）では、
 * 書き換え後のリンクも 404 になるため、参照ごと除去して壊れた画像枠を出さない。
 *
 * @see MarkdownTableFormatter について: テーブル表記の読み手ごと切替は別クラス。互いに依存しない。
 */
class VlmImageResolver
{
    /**
     * Markdown 中の画像参照を解決する。
     *
     * - 保存済みの画像がある場合: `images/<name>` を `route('file.vlm-image', ...)` へ書き換える。
     * - 保存済みでない画像参照: `![](...)` ごと除去する。
     * - それ以外の Markdown は原寸で返す。
     *
     * 実体の有無は参照ごとに Storage::exists() を叩かず、ディレクトリのファイル一覧を
     * 1 回取得して判定する（内容タブの再描画ごとに N 回のディスクアクセスを避ける）。
     */
    public function resolve(?string $markdown, AttachedFile $attachedFile, ?string $tenantId = null): ?string
    {
        if (! is_string($markdown) || $markdown === '') {
            return $markdown;
        }

        $tenantId = $tenantId ?? $attachedFile->tenant_id;
        $existing = $this->existingImageNames($attachedFile, $tenantId);

        return preg_replace_callback(
            '/!\[([^\]]*)\]\(images\/([A-Za-z0-9._-]+)\)/',
            function (array $matches) use ($attachedFile, $tenantId, $existing): string {
                $safeName = basename($matches[2]);
                if (! AttachedFilePathHelper::isValidVlmImageName($safeName) || ! in_array($safeName, $existing, true)) {
                    return '';
                }

                $route = route('file.vlm-image', [
                    'tenant' => $tenantId,
                    'attachedFile' => $attachedFile->id,
                    'name' => $safeName,
                ]);

                return '!['.$matches[1].']('.$route.')';
            },
            $markdown
        ) ?? $markdown;
    }

    /**
     * その添付ファイルに保存済みの VLM 画像ファイル名の一覧を返す。
     *
     * 画像ディレクトリが無い場合（tenant_id 解決失敗を含む）は空配列を返し、
     * 呼び出し側がすべての参照を除去する形に落ちる。
     *
     * @return array<int, string>
     */
    private function existingImageNames(AttachedFile $attachedFile, string|int $tenantId): array
    {
        $hashedBasename = $attachedFile->hashedbasename;
        if (! $hashedBasename) {
            return [];
        }

        $sample = AttachedFilePathHelper::getVlmImageStoragePath($hashedBasename, 'x', $tenantId);
        $dir = dirname($sample);
        if ($dir === '.' || ! Storage::disk('local')->exists($dir)) {
            return [];
        }

        return array_map('basename', Storage::disk('local')->files($dir));
    }
}
