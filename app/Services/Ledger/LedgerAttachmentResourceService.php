<?php

namespace App\Services\Ledger;

use App\Helpers\SearchHelper;
use App\Models\AttachedFile;
use App\Models\Ledger;
use Illuminate\Database\Eloquent\Model;

class LedgerAttachmentResourceService
{
    private const ATTACHMENT_TEXT_PREVIEW_LIMIT = 500;

    private const ATTACHMENT_LINE_PREVIEW_LIMIT = 10;

    private const ATTACHMENT_MAX_STRUCTURED_ITEMS = 50;

    public function buildAttachmentEnvelope(
        Ledger $ledger,
        AttachedFile $attachedFile,
        ?string $inlineVisualBase64 = null
    ): array {
        $ledger->loadMissing([
            'attachedFiles' => fn ($query) => $query->orderBy('column_id')->orderBy('id'),
        ]);

        $attachedFiles = collect($ledger->getRelation('attachedFiles') ?? []);
        $position = $attachedFiles->search(
            static fn ($item): bool => $item instanceof AttachedFile && (int) $item->id === (int) $attachedFile->id
        );

        $order = $position === false ? 1 : $position + 1;
        $total = max($attachedFiles->count(), 1);
        $fileInfo = $this->resolveFileInfo($ledger, $attachedFile);
        $mimeType = $this->resolveAttachmentMimeType($fileInfo, $attachedFile);
        $availableFormats = $this->resolveAttachmentAvailableFormats($fileInfo, $attachedFile, $mimeType);
        $deliveryMode = $this->resolveAttachmentDeliveryMode($availableFormats);
        $resourceTemplate = 'ledgerleap://ledger/{tenant}/{ledger}/attachments/{attachment}';
        $resourceUri = $this->buildResourceUri($ledger, $attachedFile);

        return [
            'resource_template' => $resourceTemplate,
            'resource_uri' => $resourceUri,
            'access_guide' => $this->buildAttachmentAccessGuide($ledger, $attachedFile, $resourceUri),
            'attachment_id' => $attachedFile->id,
            'filename' => $attachedFile->filename ?: ($fileInfo['name'] ?? $fileInfo['filename'] ?? trans('common.unknown', [], 'ja')),
            'name' => $attachedFile->filename ?: ($fileInfo['name'] ?? $fileInfo['filename'] ?? trans('common.unknown', [], 'ja')),
            'role' => $order === 1 ? 'primary' : 'supporting',
            'order' => $order,
            'source' => $this->resolveAttachmentSource($fileInfo, $attachedFile),
            'mime_type' => $mimeType,
            'delivery_mode' => $deliveryMode,
            'available_formats' => $availableFormats,
            'routes' => $this->buildAttachmentRoutes($ledger, $attachedFile),
            'payloads' => $this->buildAttachmentPayloads(
                $fileInfo,
                $attachedFile,
                $ledger,
                $mimeType,
                $availableFormats,
                $inlineVisualBase64
            ),
            'size' => $fileInfo['size'] ?? $attachedFile->size ?? 0,
            'size_formatted' => $this->formatFileSize((int) ($fileInfo['size'] ?? $attachedFile->size ?? 0)),
            'mime' => $mimeType,
            'column_id' => $attachedFile->column_id,
            'hash' => $attachedFile->hashedbasename,
            'total_attachments' => $total,
        ];
    }

    public function buildResourceUri(Ledger $ledger, AttachedFile $attachedFile): string
    {
        return sprintf(
            'ledgerleap://ledger/%s/%s/attachments/%s',
            (string) $ledger->tenant_id,
            (string) $ledger->id,
            (string) $attachedFile->id
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function buildAttachmentAccessGuide(Ledger $ledger, AttachedFile $attachedFile, ?string $resourceUri = null): array
    {
        $resourceUri ??= $this->buildResourceUri($ledger, $attachedFile);
        $mimeType = $this->resolveAttachmentMimeType($this->resolveFileInfo($ledger, $attachedFile), $attachedFile);
        $routeContext = $this->resolveAttachmentRouteContext($ledger, $attachedFile);
        $downloadUrl = $routeContext['tenant_id'] !== null && $routeContext['attachment_id'] !== null
            ? route('file.download', [
                'tenant' => $routeContext['tenant_id'],
                'attachedFile' => $routeContext['attachment_id'],
                'original' => true,
            ])
            : null;

        return [
            'resource_type' => 'mcp_resource',
            'read_via' => 'resources/read',
            'uri' => $resourceUri,
            'instructions' => [
                'ledgerleap://... は HTTP URL ではなく MCP resource URI です。',
                'MCP クライアントでは `resources/read` に `resource_uri` をそのまま渡して読み込んでください。例: `resources/read(uri="ledgerleap://ledger/{tenant}/{ledger}/attachments/{attachment}")`。',
                'MCP トークンはクライアント側で認証済みセッションとして渡してください。HTTP 直接取得のときは `Authorization: Bearer <MCP_TOKEN>` と `Accept: application/json` を付けると、未認証時は HTTP エラーになります。',
                '実行環境に合わせて主方法を選べます。画像・LLM へ直渡ししたい場合は `delivery_options.inline_base64`、相手先端末でローカル保存したい場合は `delivery_options.download_url` を選んでください。',
                'base64 で受け取りたい場合は `ReadMcpResourceTool` で `include_blob=true` を指定してください。',
                'HTTP で取得したい場合は `routes.download` / `delivery_options.download_url` を使ってください。例: `curl -H "Authorization: Bearer <MCP_TOKEN>" -H "Accept: application/json" -L -o output.bin "{download_url}"`。',
                'HTTP の `routes.download` は認証済みセッション前提です。未認証の場合はログイン HTML にリダイレクトされることがあります。',
            ],
            'fallback_routes' => [
                'download' => $downloadUrl,
                'inspector' => route('ledger.show', [
                    'tenant' => $ledger->tenant_id,
                    'ledgerId' => $ledger->id,
                    'file' => $attachedFile->id,
                ]),
            ],
            'delivery_options' => [
                'inline_base64' => [
                    'available' => $this->isVisualMimeType($mimeType),
                    'payload_path' => 'payloads.visual.base64',
                    'recommended_for' => 'LLM や画像解析ツールへ直接渡したい場合',
                    'how_to_use' => 'ReadMcpResourceTool で include_blob=true を指定して受け取る',
                ],
                'download_url' => [
                    'available' => $downloadUrl !== null,
                    'payload_path' => 'routes.download.url',
                    'url' => $downloadUrl,
                    'recommended_for' => '相手先端末で wget / curl によりローカル保存したい場合',
                    'how_to_use' => '相手先端末のコンソールで wget / curl を実行して保存する',
                    'auth_hint' => 'MCP トークンを渡した認証済みリクエストで取得する',
                    'request_headers' => [
                        'Authorization' => 'Bearer <MCP_TOKEN>',
                        'Accept' => 'application/json',
                    ],
                    'browser_behavior' => 'ブラウザからは通常の login redirect を維持する。MCP では Accept: application/json を付けて HTTP エラー応答にする。',
                ],
            ],
            'note' => 'resource_uri は Continue.dev などの MCP クライアント向け、delivery_options は実行環境に応じて主方法を選ぶための案内です。',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveFileInfo(Ledger $ledger, AttachedFile $attachedFile): array
    {
        $contentAttached = $ledger->content_attached ?? [];
        $columnContent = data_get($contentAttached, $attachedFile->column_id, []);

        if (is_array($columnContent) && isset($columnContent[$attachedFile->hashedbasename])) {
            $fileInfo = $columnContent[$attachedFile->hashedbasename];

            return is_array($fileInfo) ? $fileInfo : (array) $fileInfo;
        }

        foreach ($contentAttached as $columnItems) {
            if (! is_array($columnItems) || ! isset($columnItems[$attachedFile->hashedbasename])) {
                continue;
            }

            $fileInfo = $columnItems[$attachedFile->hashedbasename];

            return is_array($fileInfo) ? $fileInfo : (array) $fileInfo;
        }

        return [];
    }

    private function resolveAttachmentSource(array $fileInfo, AttachedFile $attachedFile): string
    {
        return $attachedFile->finalized_source
            ?? ($fileInfo['source'] ?? null)
            ?? ($fileInfo['meta']['source'] ?? null)
            ?? 'unknown';
    }

    private function resolveAttachmentMimeType(array $fileInfo, ?AttachedFile $attachedFile): string
    {
        return $attachedFile?->original_mime_type
            ?? $attachedFile?->mime
            ?? ($fileInfo['mime_type'] ?? null)
            ?? ($fileInfo['mime'] ?? null)
            ?? 'application/octet-stream';
    }

    /**
     * @return array<int, string>
     */
    private function resolveAttachmentAvailableFormats(
        array $fileInfo,
        ?AttachedFile $attachedFile,
        string $mimeType
    ): array {
        $formats = ['text'];

        if ($attachedFile?->hasVlmResult()) {
            $formats[] = 'markdown';
        }

        if (
            $this->isStructuredMimeType($mimeType)
            || ! empty($attachedFile?->vlm_structured_data)
            || ! empty($fileInfo['pages'])
            || ! empty($fileInfo['text_blocks'])
            || ! empty($fileInfo['key_value_pairs'])
        ) {
            $formats[] = 'structured';
            $formats[] = 'json';
        }

        if ($this->isVisualMimeType($mimeType)) {
            $formats[] = 'visual';
        }

        return array_values(array_unique($formats));
    }

    private function resolveAttachmentDeliveryMode(array $availableFormats): string
    {
        return $availableFormats[0] ?? 'text';
    }

    /**
     * @param  array<int, string>  $availableFormats
     * @return array<string, array<string, mixed>>
     */
    private function buildAttachmentPayloads(
        array $fileInfo,
        ?AttachedFile $attachedFile,
        ?Ledger $ledger,
        string $mimeType,
        array $availableFormats,
        ?string $inlineVisualBase64 = null
    ): array {
        return [
            'text' => $this->buildTextPayload($fileInfo, $attachedFile),
            'structured' => $this->buildStructuredPayload(
                $fileInfo,
                $attachedFile,
                in_array('structured', $availableFormats, true)
            ),
            'visual' => $this->buildVisualPayload(
                $ledger,
                $attachedFile,
                $mimeType,
                in_array('visual', $availableFormats, true),
                $inlineVisualBase64
            ),
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function buildAttachmentRoutes(?Ledger $ledger, ?AttachedFile $attachedFile): array
    {
        $context = $this->resolveAttachmentRouteContext($ledger, $attachedFile);
        $canBuildDownload = $context['tenant_id'] !== null && $context['attachment_id'] !== null;
        $canBuildInspector = $canBuildDownload && $context['ledger_id'] !== null;

        return [
            'download' => [
                'available' => $canBuildDownload,
                'url' => $canBuildDownload
                    ? route('file.download', [
                        'tenant' => $context['tenant_id'],
                        'attachedFile' => $context['attachment_id'],
                        'original' => true,
                    ])
                    : null,
            ],
            'inspector' => [
                'available' => $canBuildInspector,
                'url' => $canBuildInspector
                    ? route('ledger.show', [
                        'tenant' => $context['tenant_id'],
                        'ledgerId' => $context['ledger_id'],
                        'file' => $context['attachment_id'],
                    ])
                    : null,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildTextPayload(array $fileInfo, ?AttachedFile $attachedFile): array
    {
        $rawText = $attachedFile?->vlm_markdown
            ?? $fileInfo['meta']['content']
            ?? $fileInfo['content']
            ?? null;

        if (! is_string($rawText) || trim($rawText) === '') {
            return [
                'available' => true,
                'text' => null,
                'lines' => [],
                'truncated' => false,
            ];
        }

        $normalizedText = trim($rawText);
        $truncated = mb_strlen($normalizedText) > self::ATTACHMENT_TEXT_PREVIEW_LIMIT;
        $previewText = mb_substr($normalizedText, 0, self::ATTACHMENT_TEXT_PREVIEW_LIMIT);
        $previewLines = preg_split('/\R/u', $previewText) ?: [];
        $lineLimited = count($previewLines) > self::ATTACHMENT_LINE_PREVIEW_LIMIT;
        $previewLines = array_slice($previewLines, 0, self::ATTACHMENT_LINE_PREVIEW_LIMIT);

        return [
            'available' => true,
            'text' => $previewText,
            'lines' => array_map(
                static fn (string $line, int $index): array => [
                    'line_number' => $index + 1,
                    'text' => $line,
                ],
                $previewLines,
                array_keys($previewLines)
            ),
            'truncated' => $truncated || $lineLimited,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildStructuredPayload(array $fileInfo, ?AttachedFile $attachedFile, bool $available): array
    {
        $structuredData = is_array($attachedFile?->vlm_structured_data) ? $attachedFile->vlm_structured_data : [];

        $rawPages = $this->normalizeStructuredPayloadSection(
            $structuredData['pages'] ?? $fileInfo['pages'] ?? []
        );
        $rawTextBlocks = $this->normalizeStructuredPayloadSection(
            $structuredData['text_blocks'] ?? $fileInfo['text_blocks'] ?? []
        );
        $rawKeyValuePairs = $this->normalizeStructuredPayloadSection(
            $structuredData['key_value_pairs'] ?? $fileInfo['key_value_pairs'] ?? []
        );

        $limit = self::ATTACHMENT_MAX_STRUCTURED_ITEMS;

        $pages = array_slice($rawPages, 0, $limit);
        $textBlocks = array_slice($rawTextBlocks, 0, $limit);
        $keyValuePairs = array_slice($rawKeyValuePairs, 0, $limit);

        return [
            'available' => $available,
            'pages' => $pages,
            'pages_truncated' => count($rawPages) > $limit,
            'pages_total_count' => count($rawPages),
            'text_blocks' => $textBlocks,
            'text_blocks_truncated' => count($rawTextBlocks) > $limit,
            'text_blocks_total_count' => count($rawTextBlocks),
            'key_value_pairs' => $keyValuePairs,
            'key_value_pairs_truncated' => count($rawKeyValuePairs) > $limit,
            'key_value_pairs_total_count' => count($rawKeyValuePairs),
            'confidence' => $attachedFile?->vlm_confidence,
            'optional_fields' => [
                'page_index' => $this->sectionContainsField([$rawPages, $rawTextBlocks, $rawKeyValuePairs], 'page_index'),
                'bbox' => $this->sectionContainsField([$rawPages, $rawTextBlocks, $rawKeyValuePairs], 'bbox'),
                'source_span' => $this->sectionContainsField([$rawPages, $rawTextBlocks, $rawKeyValuePairs], 'source_span'),
                'confidence' => $attachedFile?->vlm_confidence !== null
                    || $this->sectionContainsField([$rawPages, $rawTextBlocks, $rawKeyValuePairs], 'confidence'),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildVisualPayload(
        ?Ledger $ledger,
        ?AttachedFile $attachedFile,
        string $mimeType,
        bool $available,
        ?string $inlineBase64 = null
    ): array {
        $context = $this->resolveAttachmentRouteContext($ledger, $attachedFile);
        $canBuildVisual = $available
            && $context['tenant_id'] !== null
            && $context['attachment_id'] !== null;

        return [
            'available' => $canBuildVisual,
            'mime_type' => $mimeType,
            'signed_url' => $canBuildVisual && $inlineBase64 === null
                ? route('file.download', [
                    'tenant' => $context['tenant_id'],
                    'attachedFile' => $context['attachment_id'],
                ])
                : null,
            'base64' => $inlineBase64,
            'expires_at' => null,
            'auth_required' => true,
        ];
    }

    /**
     * @return array{tenant_id:int|string|null, ledger_id:int|string|null, attachment_id:int|string|null}
     */
    private function resolveAttachmentRouteContext(?Ledger $ledger, ?AttachedFile $attachedFile): array
    {
        return [
            'tenant_id' => $ledger?->tenant_id ?? $attachedFile?->tenant_id,
            'ledger_id' => $ledger?->id ?? $attachedFile?->ledger_id,
            'attachment_id' => $attachedFile?->id,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function normalizeStructuredPayloadSection(mixed $section): array
    {
        if (! is_array($section)) {
            return [];
        }

        return array_values(array_map(
            static fn ($item): array => is_array($item) ? $item : (array) $item,
            array_filter($section, static fn ($item): bool => is_array($item) || is_object($item))
        ));
    }

    /**
     * @param  array<int, array<int, array<string, mixed>>>  $sections
     */
    private function sectionContainsField(array $sections, string $field): bool
    {
        foreach ($sections as $section) {
            foreach ($section as $item) {
                if ($this->arrayContainsField($item, $field)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function arrayContainsField(array $payload, string $field): bool
    {
        if (array_key_exists($field, $payload)) {
            return true;
        }

        foreach ($payload as $value) {
            if (is_array($value) && $this->arrayContainsField($value, $field)) {
                return true;
            }
        }

        return false;
    }

    private function isVisualMimeType(string $mimeType): bool
    {
        return str_starts_with($mimeType, 'image/') || $mimeType === 'application/pdf';
    }

    private function isStructuredMimeType(string $mimeType): bool
    {
        return $mimeType === 'application/json';
    }

    private function formatFileSize(int $bytes): string
    {
        if ($bytes === 0) {
            return '0 B';
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $exp = floor(log($bytes) / log(1024));
        $exp = min($exp, count($units) - 1);

        $size = $bytes / (1024 ** $exp);

        return round($size, 2).' '.$units[$exp];
    }

    /**
     * content_attached を添付レコードとして列挙しやすい形に正規化する。
     *
     * @return array<int, array{column_id:int|string, hash:string, file_info:array}>
     */
    public function normalizeAttachmentEntries(array|object $contentAttached): array
    {
        $attachments = [];

        foreach ($contentAttached as $columnId => $files) {
            if (empty($files) || ! is_array($files)) {
                continue;
            }

            foreach ($files as $hash => $fileInfo) {
                if (! is_array($fileInfo)) {
                    if (is_object($fileInfo)) {
                        $fileInfo = (array) $fileInfo;
                    } else {
                        continue;
                    }
                }

                $attachments[] = [
                    'column_id' => $columnId,
                    'hash' => (string) $hash,
                    'file_info' => $fileInfo,
                ];
            }
        }

        return $attachments;
    }

    public function attachmentLookupKey(int|string $columnId, string $hash): string
    {
        return $columnId.'|'.$hash;
    }

    /**
     * Format content_attached data into a user-friendly structure.
     *
     * @param  array|object  $contentAttached  The content_attached data from the ledger
     * @param  iterable<int, AttachedFile>  $attachedFiles  Related attached file models
     * @param  array  $highlights  Search highlight keywords for is_hit detection
     * @return array Array of attachment information
     */
    public function formatAttachments(
        array|object $contentAttached,
        iterable $attachedFiles = [],
        ?Ledger $ledger = null,
        bool $includePayloads = false,
        array $highlights = [],
    ): array {
        $normalizedEntries = $this->normalizeAttachmentEntries($contentAttached);
        $lookup = collect($normalizedEntries)
            ->keyBy(fn (array $entry): string => $this->attachmentLookupKey($entry['column_id'], $entry['hash']));
        $orderedEntries = [];

        foreach ($attachedFiles as $attachedFile) {
            if (! $attachedFile instanceof AttachedFile) {
                continue;
            }

            $key = $this->attachmentLookupKey($attachedFile->column_id, $attachedFile->hashedbasename);
            if ($lookup->has($key)) {
                $orderedEntries[] = [
                    'entry' => $lookup->get($key),
                    'attached_file' => $attachedFile,
                    'ledger' => $ledger,
                ];
                $lookup = $lookup->except([$key]);
            }
        }

        foreach ($lookup as $entry) {
            $orderedEntries[] = [
                'entry' => $entry,
                'attached_file' => null,
                'ledger' => $ledger,
            ];
        }

        $total = count($orderedEntries);
        $attachments = [];
        foreach ($orderedEntries as $index => $orderedEntry) {
            $attachments[] = $this->buildAttachmentRecord(
                entry: $orderedEntry['entry'],
                attachedFile: $orderedEntry['attached_file'],
                ledger: $orderedEntry['ledger'],
                order: $index + 1,
                total: $total,
                includePayloads: $includePayloads,
                highlights: $highlights,
            );
        }

        return $attachments;
    }

    /**
     * 添付 1 件分の表示データを構築する。
     */
    public function buildAttachmentRecord(
        array $entry,
        ?AttachedFile $attachedFile,
        ?Ledger $ledger,
        int $order,
        int $total,
        bool $includePayloads = false,
        array $highlights = [],
    ): array {
        $fileInfo = $entry['file_info'];
        $resolvedName = $attachedFile?->filename
            ?? $fileInfo['name']
            ?? $fileInfo['filename']
            ?? trans('common.unknown', [], 'ja');

        $mimeType = $this->resolveAttachmentMimeType($fileInfo, $attachedFile);

        $source = $attachedFile?->finalized_source
            ?? $fileInfo['source']
            ?? $fileInfo['meta']['source']
            ?? 'unknown';

        $record = [
            'attachment_id' => $attachedFile?->id,
            'filename' => $resolvedName,
            'name' => $resolvedName,
            'role' => $order === 1 ? 'primary' : 'supporting',
            'order' => $order,
            'source' => $source,
            'mime_type' => $mimeType,
            'size' => $fileInfo['size'] ?? 0,
            'size_formatted' => $this->formatFileSize($fileInfo['size'] ?? 0),
            'mime' => $mimeType,
            'column_id' => $entry['column_id'],
            'hash' => $entry['hash'],
            'total_attachments' => $total,
        ];

        if (! empty($highlights)) {
            $isHit = SearchHelper::isFileDataHit($fileInfo, $highlights);
            $record['is_hit'] = $isHit;
            if ($isHit) {
                $record['matched_keywords'] = $this->findMatchedKeywords($fileInfo, $highlights);
            } else {
                $record['matched_keywords'] = [];
            }
        } else {
            $record['is_hit'] = false;
            $record['matched_keywords'] = [];
        }

        if ($includePayloads) {
            $availableFormats = $this->resolveAttachmentAvailableFormats($fileInfo, $attachedFile, $mimeType);
            $deliveryMode = $this->resolveAttachmentDeliveryMode($availableFormats);

            $record['resource_template'] = $attachedFile ? 'ledgerleap://ledger/{tenant}/{ledger}/attachments/{attachment}' : null;
            $record['resource_uri'] = $attachedFile && $ledger instanceof Model
                ? $this->buildResourceUri($ledger, $attachedFile)
                : null;
            $record['access_guide'] = $attachedFile && $ledger instanceof Model
                ? $this->buildAttachmentAccessGuide($ledger, $attachedFile)
                : null;
            $record['delivery_mode'] = $deliveryMode;
            $record['available_formats'] = $availableFormats;
            $record['routes'] = $this->buildAttachmentRoutes($ledger, $attachedFile);
            $record['payloads'] = $this->buildAttachmentPayloads($fileInfo, $attachedFile, $ledger, $mimeType, $availableFormats);
        }

        return $record;
    }

    /**
     * @param  array  $fileInfo  content_attached 内のファイル情報
     * @param  array  $keywords  ハイライト用キーワード
     * @return array<int, string> マッチしたキーワードの配列
     */
    public function findMatchedKeywords(array $fileInfo, array $keywords): array
    {
        $matched = [];

        $searchTexts = array_filter([
            $fileInfo['name'] ?? null,
            $fileInfo['filename'] ?? null,
            $fileInfo['extracted_text'] ?? null,
            $fileInfo['text'] ?? null,
            $fileInfo['ocr_text'] ?? null,
            $fileInfo['content'] ?? null,
            $fileInfo['meta']['content'] ?? null,
        ], static fn ($v): bool => is_string($v) && $v !== '');

        foreach ($keywords as $keyword) {
            foreach ($searchTexts as $text) {
                if (mb_stripos((string) $text, (string) $keyword) !== false) {
                    $matched[] = $keyword;
                    break;
                }
            }
        }

        return array_values(array_unique($matched));
    }
}
