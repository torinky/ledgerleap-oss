<?php

namespace App\Mcp\Resources;

use App\Mcp\Traits\AuthenticatedMcpTool;
use App\Models\AttachedFile;
use App\Models\Ledger;
use App\Services\Ledger\LedgerAttachmentBinaryResourceService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Contracts\HasUriTemplate;
use Laravel\Mcp\Server\Resource;
use Laravel\Mcp\Support\UriTemplate;

class LedgerAttachmentBinaryResource extends Resource implements HasUriTemplate
{
    use AuthenticatedMcpTool;

    protected string $name = 'ledgerleap-ledger-attachment-binary';

    protected string $title = 'LedgerLeap Ledger Attachment Binary Resource';

    protected string $description = 'Binary attachment resource for Continue.dev and MCP clients. Use MCP resources/read for ledgerleap://.../blob URIs.';

    protected string $mimeType = 'application/octet-stream';

    public function __construct(
        private readonly LedgerAttachmentBinaryResourceService $attachmentBinaryResourceService,
    ) {}

    public function uriTemplate(): UriTemplate
    {
        return new UriTemplate('ledgerleap://ledger/{tenant}/{ledger}/attachments/{attachment}/blob');
    }

    public function handle(Request $request): Response
    {
        $user = $this->authenticateOrError();
        if ($user instanceof Response) {
            return $user;
        }

        $tenantId = (string) $request->get('tenant', '');
        $ledgerId = $request->get('ledger');
        $attachmentId = $request->get('attachment');

        if ($tenantId === '' || ! is_numeric($ledgerId) || ! is_numeric($attachmentId)) {
            return Response::error('Invalid attachment binary resource request. tenant, ledger, and attachment are required.');
        }

        $currentTenantId = tenant('id');
        if ($currentTenantId === null) {
            // 入口（AuthenticatedMcpTool）がテナントを初期化してから呼ぶ（#478）。
            // ここは直接呼ばれた場合の備えである。未初期化では TenantScope が効かず、
            // テナントをまたいだ読み取りになるため閉じる。
            return Response::error('Attachment binary resource requires an initialized tenant. Set MCP_TENANT for the stdio transport.');
        }

        if ((string) $currentTenantId !== $tenantId) {
            return Response::error("Attachment binary resource tenant mismatch: requested {$tenantId}, current {$currentTenantId}.");
        }

        $ledger = Ledger::query()
            ->with([
                'attachedFiles' => fn ($query) => $query->orderBy('column_id')->orderBy('id'),
            ])
            ->find($ledgerId);

        if (! $ledger) {
            return Response::error("Ledger [{$ledgerId}] was not found for tenant [{$tenantId}].");
        }

        if ((string) $ledger->tenant_id !== $tenantId) {
            return Response::error("Ledger [{$ledgerId}] does not belong to tenant [{$tenantId}].");
        }

        // 画面の添付ダウンロード（AttachedFileDownloadController）と同じ判定。
        if (Gate::forUser($user)->denies('view', $ledger)) {
            return Response::error("Ledger [{$ledgerId}] is not readable by the current user.");
        }

        $attachment = $ledger->attachedFiles
            ->first(fn (AttachedFile $file): bool => (string) $file->id === (string) $attachmentId);

        if (! $attachment instanceof AttachedFile) {
            return Response::error("Attachment [{$attachmentId}] was not found on ledger [{$ledgerId}].");
        }

        if ((string) $attachment->tenant_id !== $tenantId) {
            return Response::error("Attachment [{$attachmentId}] does not belong to tenant [{$tenantId}].");
        }

        try {
            $bytes = $this->attachmentBinaryResourceService->readAttachmentBytes($attachment);
        } catch (\InvalidArgumentException $exception) {
            Log::warning('[MCP Attachment Binary Resource] Unable to read attachment bytes', [
                'tenant' => $tenantId,
                'ledger_id' => $ledgerId,
                'attachment_id' => $attachmentId,
                'message' => $exception->getMessage(),
            ]);

            return Response::error($exception->getMessage());
        }

        $path = $this->attachmentBinaryResourceService->resolveAttachmentPath($attachment);
        $mimeType = $this->attachmentBinaryResourceService->resolveAttachmentMimeType($attachment, $path);
        $this->mimeType = $mimeType;

        return Response::blob($bytes);
    }
}
