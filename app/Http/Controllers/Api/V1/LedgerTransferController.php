<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Etl\LedgerDeletionTransferRequest;
use App\Http\Requests\Api\V1\Etl\LedgerTransferRequest;
use App\Services\Bi\LedgerTransferService;
use App\Services\Bi\ReadableFolderMapService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

/**
 * ETL 向けの口（IMP-06c、#440）。台帳レコードを列名キーの型付きの形で返す。
 *
 * 1 リクエスト 1 テナントで処理する。ETL は GET /api/v1/tenants でテナントを知り、
 * テナントごとに呼ぶ（ADR 3 決定 1、2）。routes/api-content.php に置くため、
 * ドメイン形式とパス形式の両方に載り、どちらもテナント所属を確かめる（#476）。
 *
 * 返すレコードは利用者のフォルダ権限で絞らない。呼べる主体を Gate transfer-ledger-records
 * （etl:* を明示したトークンと transfer_ledger_records の権限）で絞り、閲覧の可否は
 * readable-folders の対応表で受け側が絞る（設計書 §5.3）。
 *
 * @api
 */
class LedgerTransferController extends Controller
{
    public function __construct(
        private readonly LedgerTransferService $transferService,
        private readonly ReadableFolderMapService $readableFolderMapService,
    ) {}

    #[OA\Get(
        path: '/api/v1/etl/ledgers',
        description: 'Returns records of the ledger definitions selected for transfer, typed and keyed by column name. Not filtered by the caller\'s folder permissions; use /api/v1/etl/readable-folders for document-level security. Requires a token with the explicit etl:* ability and the transfer_ledger_records permission. Unknown query parameters are rejected with 422.',
        summary: 'Transfer ledger records to ETL',
        security: [['sanctum' => []]],
        tags: ['ETL'],
        parameters: [
            new OA\Parameter(name: 'ledger_define_id', description: 'Comma-separated IDs', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'folder_id', description: 'Includes descendant folders', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'tags', description: 'Comma-separated tag names (AND)', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'updated_after', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date-time')),
            new OA\Parameter(name: 'updated_before', description: 'Defaults to now on the first page. Send meta.next unchanged for later pages.', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date-time')),
            new OA\Parameter(name: 'last_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'limit', in: 'query', required: false, schema: new OA\Schema(type: 'integer', maximum: 1000, minimum: 1)),
            new OA\Parameter(name: 'include_attachment_text', description: 'Adds attachment_text (extracted texts per column; files without text are skipped). Extraction finishes asynchronously and does not change updated_at, so incremental runs do not re-send a record whose text arrived later; re-fetch without updated_after to pick it up.', in: 'query', required: false, schema: new OA\Schema(type: 'boolean')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Records with meta.next (parameters for the next page), meta.next_run (start of the next run) and meta.scope_hash (re-fetch without updated_after when it changes). Use transfer_version with external_gte versioning.'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Not an ETL principal, or not a member of the tenant'),
            new OA\Response(response: 422, description: 'Unknown or invalid parameter'),
        ]
    )]
    public function ledgers(LedgerTransferRequest $request): JsonResponse
    {
        Gate::authorize('transfer-ledger-records');

        return response()->json($this->transferService->records($request->validated()));
    }

    #[OA\Get(
        path: '/api/v1/etl/ledger-deletions',
        description: 'Returns completed deletions in archive ID order, regardless of the transfer flag (the receiver may still hold records sent before the flag changed). Only IDs, the definition ID, deleted_at and reason are returned. transfer_version is deleted_at in UNIX seconds, for external_gte versioning. The cursor never passes an incomplete deletion; meta.blocked_by_incomplete_deletion_id names it.',
        summary: 'Transfer ledger record deletions to ETL',
        security: [['sanctum' => []]],
        tags: ['ETL'],
        parameters: [
            new OA\Parameter(name: 'last_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'limit', in: 'query', required: false, schema: new OA\Schema(type: 'integer', maximum: 1000, minimum: 1)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Deletions marked deleted=true'),
            new OA\Response(response: 403, description: 'Not an ETL principal, or not a member of the tenant'),
            new OA\Response(response: 422, description: 'Unknown or invalid parameter'),
        ]
    )]
    public function deletions(LedgerDeletionTransferRequest $request): JsonResponse
    {
        Gate::authorize('transfer-ledger-records');

        return response()->json($this->transferService->deletions($request->validated()));
    }

    #[OA\Get(
        path: '/api/v1/etl/readable-folders',
        description: 'Per-user readable folder IDs for document-level security. Computed without caches, so a permission change shows on the next call. Rebuild when meta.mapping_hash changes.',
        summary: 'Folders each user can read in the tenant',
        security: [['sanctum' => []]],
        tags: ['ETL'],
        responses: [
            new OA\Response(response: 200, description: 'Mapping'),
            new OA\Response(response: 403, description: 'Not an ETL principal, or not a member of the tenant'),
        ]
    )]
    public function readableFolders(): JsonResponse
    {
        Gate::authorize('transfer-ledger-records');

        return response()->json($this->readableFolderMapService->build());
    }

    #[OA\Get(
        path: '/api/v1/etl/schema',
        description: 'Lists the parameters each ETL endpoint accepts, the document ID format, and the column names and types per (pattern, tenant).',
        summary: 'Accepted parameters and column types per analytics pattern',
        security: [['sanctum' => []]],
        tags: ['ETL'],
        responses: [
            new OA\Response(response: 200, description: 'Schema'),
            new OA\Response(response: 403, description: 'Not an ETL principal, or not a member of the tenant'),
        ]
    )]
    public function schema(): JsonResponse
    {
        Gate::authorize('transfer-ledger-records');

        return response()->json($this->transferService->schema());
    }
}
