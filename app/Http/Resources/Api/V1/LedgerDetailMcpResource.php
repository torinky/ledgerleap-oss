<?php

namespace App\Http\Resources\Api\V1;

use App\Services\Ledger\LedgerAttachmentResourceService;
use Illuminate\Http\Request;

class LedgerDetailMcpResource extends LedgerDetailResource
{
    public bool $includeAttachmentPayloads = false;

    /**
     * @var array<int, int>
     */
    public array $attachmentIds = [];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $data = parent::toArray($request);

        unset($data['content_attached']);

        $service = app(LedgerAttachmentResourceService::class);

        $this->resource->loadMissing([
            'attachedFiles' => fn ($query) => $query->orderBy('column_id')->orderBy('id'),
        ]);

        $contentAttached = $this->content_attached ?? [];
        $attachedFiles = $this->resource->getRelation('attachedFiles') ?? [];

        $includePayloads = $this->includeAttachmentPayloads;

        $data['attachments'] = $service->formatAttachments(
            $contentAttached,
            $attachedFiles,
            $this->resource,
            $includePayloads
        );

        if ($this->attachmentIds !== [] && ! $includePayloads) {
            $data['attachments'] = $this->expandSelectedAttachmentPayloads(
                $data['attachments'],
                $contentAttached,
                $attachedFiles,
                $service
            );
        }

        return $data;
    }

    /**
     * @param  array<int, array<string, mixed>>  $attachments
     * @return array<int, array<string, mixed>>
     */
    private function expandSelectedAttachmentPayloads(
        array $attachments,
        array|object $contentAttached,
        iterable $attachedFiles,
        LedgerAttachmentResourceService $service
    ): array {
        $idSet = array_flip($this->attachmentIds);

        return array_map(function (array $att) use ($idSet, $service, $contentAttached, $attachedFiles) {
            if (! isset($att['attachment_id']) || ! isset($idSet[$att['attachment_id']])) {
                return $att;
            }

            $fullAttachments = $service->formatAttachments(
                $contentAttached,
                $attachedFiles,
                $this->resource,
                true
            );

            foreach ($fullAttachments as $full) {
                if (($full['attachment_id'] ?? null) === $att['attachment_id']) {
                    return array_merge($att, array_intersect_key($full, array_flip([
                        'payloads', 'routes', 'resource_uri', 'resource_template',
                        'access_guide', 'delivery_mode', 'available_formats',
                    ])));
                }
            }

            return $att;
        }, $attachments);
    }
}
