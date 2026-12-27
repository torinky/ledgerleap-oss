<?php

namespace App\Models;

use App\Enums\LedgerImportAttachmentStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * CSV 取り込みで見つかった「添付待ち」のファイル名を表す（#498 §2.9、§2.10）。
 *
 * ファイル名だけの値は content に入れず、この行に pending として残す。
 * `ledger-import:attach-files` コマンド（スプリント 4）がフォルダ内のファイルと
 * ファイル名で突き合わせ、添付を作って status を進める。
 *
 * @property int $id
 * @property string|null $tenant_id
 * @property int $ledger_import_id
 * @property int $ledger_id
 * @property int $column_id
 * @property string $filename CSV に書かれたファイル名
 * @property LedgerImportAttachmentStatus|null $status pending / attached / missing / duplicate
 * @property int $attached_file_id 作った添付。0 は未作成
 * @property int $source_attached_file_id 付け直しの複製元（#498 §7、ADR 8）。0 は添付待ち（複製元を持たない）
 * @property string $hashedbasename 付け直しで新しく割り当てるハッシュ名の控え
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Tenant|null $tenant
 *
 * @method static \Database\Factories\LedgerImportAttachmentFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerImportAttachment newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerImportAttachment newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerImportAttachment query()
 *
 * @mixin \Eloquent
 */
class LedgerImportAttachment extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'ledger_import_id',
        'ledger_id',
        'column_id',
        'filename',
        'status',
        'attached_file_id',
        'source_attached_file_id',
        'hashedbasename',
    ];

    protected $casts = [
        'status' => LedgerImportAttachmentStatus::class,
    ];
}
