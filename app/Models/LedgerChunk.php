<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $ledger_id
 * @property int $ledger_define_id
 * @property int $folder_id
 * @property int|null $attached_file_id Source attached file ID (NULL if from ledger content)
 * @property int $chunk_index
 * @property string $chunk_text
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property array<array-key, mixed>|null $embedding flags "COLUMN_VECTOR", type "Float"
 * @property-read AttachedFile|null $attachedFile
 * @property-read Folder|null $folder
 * @property-read Ledger|null $ledger
 * @property-read LedgerDefine|null $ledgerDefine
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerChunk newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerChunk newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerChunk query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerChunk whereAttachedFileId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerChunk whereChunkIndex($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerChunk whereChunkText($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerChunk whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerChunk whereEmbedding($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerChunk whereFolderId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerChunk whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerChunk whereLedgerDefineId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerChunk whereLedgerId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerChunk whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class LedgerChunk extends Model
{
    protected $fillable = [
        'ledger_id',
        'ledger_define_id',
        'folder_id',
        'attached_file_id',
        'chunk_index',
        'chunk_text',
        'embedding',
    ];

    protected $casts = [
        'embedding' => 'array',
    ];

    public function ledger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class);
    }

    public function attachedFile(): BelongsTo
    {
        return $this->belongsTo(AttachedFile::class);
    }

    public function ledgerDefine(): BelongsTo
    {
        return $this->belongsTo(LedgerDefine::class);
    }

    public function folder(): BelongsTo
    {
        return $this->belongsTo(Folder::class);
    }
}
