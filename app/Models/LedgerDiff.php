<?php

namespace App\Models;

use App\Casts\AsColumnArrayJson;
use App\Casts\AsColumnDefinesArrayJson;
use App\Enums\LedgerDiffChangeSource;
use App\Enums\WorkflowStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * @method create(array $array)
 *
 * @property int $id
 * @property string|null $tenant_id
 * @property int $ledger_id
 * @property int $version
 * @property int $ledger_define_id
 * @property int $creator_id
 * @property int $modifier_id
 * @property Collection|mixed $column_define
 * @property WorkflowStatus $status
 * @property int|null $inspector_id
 * @property int|null $approver_id
 * @property Carbon|null $requested_at
 * @property Carbon|null $inspected_at
 * @property Carbon|null $approved_at
 * @property Carbon|null $returned_at
 * @property string|null $comments
 * @property array<array-key, mixed> $completed_inspector_role_ids このDiff作成時点で内容に対し点検完了した必須点検ロールIDの配列
 * @property array<array-key, mixed> $completed_approver_role_ids このDiff作成時点で内容に対し承認完了した必須承認ロールIDの配列
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property mixed|null $content flags "COLUMN_VECTOR"
 * @property-read User|null $approver
 * @property-read User|null $creator
 * @property-read LedgerDefine|null $define
 * @property-read User|null $inspector
 * @property-read Ledger|null $ledger
 * @property-read User|null $modifier
 * @property-read Tenant|null $tenant
 *
 * @method static \Database\Factories\LedgerDiffFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDiff newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDiff newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDiff query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDiff whereApprovedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDiff whereApproverId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDiff whereColumnDefine($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDiff whereComments($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDiff whereCompletedApproverRoleIds($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDiff whereCompletedInspectorRoleIds($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDiff whereContent($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDiff whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDiff whereCreatorId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDiff whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDiff whereInspectedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDiff whereInspectorId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDiff whereLedgerDefineId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDiff whereLedgerId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDiff whereModifierId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDiff whereRequestedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDiff whereReturnedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDiff whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDiff whereTenantId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDiff whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|LedgerDiff whereVersion($value)
 *
 * @mixin \Eloquent
 */
class LedgerDiff extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $casts = [
        'content' => AsColumnArrayJson::class,
        'column_define' => AsColumnDefinesArrayJson::class,
        // --- ワークフロー関連 ---
        'status' => WorkflowStatus::class, // Enum キャスト
        'requested_at' => 'datetime',
        'inspected_at' => 'datetime',
        'approved_at' => 'datetime',
        'returned_at' => 'datetime',
        'completed_inspector_role_ids' => 'array',
        'completed_approver_role_ids' => 'array',
        // --- 取り込み関連（#498 §2.3） ---
        'change_source' => LedgerDiffChangeSource::class,
        'source_updated_at' => 'datetime',
    ];

    protected $fillable = [
        'content', 'ledger_id', 'column_define', 'ledger_define_id',
        'creator_id', 'modifier_id',
        // --- ワークフロー関連  ---
        'status',
        'inspector_id',
        'approver_id',
        'requested_at',
        'inspected_at',
        'approved_at',
        'returned_at',
        'comments',
        'version',
        'created_at', 'updated_at',
        'completed_inspector_role_ids',
        'completed_approver_role_ids',
        // --- 取り込み関連（#498 §2.3） ---
        'change_source',
        'ledger_import_id',
        'import_row',
        'source_updated_at',
    ];

    /**
     * Ledger モデルへのリレーションを定義します。(修正)
     */
    public function ledger(): BelongsTo // メソッド名を単数形に (Laravelの慣習) & 戻り値の型ヒント追加
    {
        // 第一引数: 関連モデルクラス
        // 第二引数: このモデル(LedgerDiff)が持つ外部キーカラム名
        // 第三引数: 関連モデル(Ledger)の主キーカラム名 (通常は 'id' なので省略可)
        return $this->belongsTo(Ledger::class, 'ledger_id');
    }

    /**
     * LedgerDefine モデルへのリレーションを定義します。
     *
     * @return BelongsTo
     */
    public function define()
    {
        return $this->belongsTo(LedgerDefine::class, 'ledger_define_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    public function modifier()
    {
        return $this->belongsTo(User::class, 'modifier_id');
    }

    public function inspector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inspector_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_id');
    }

    /**
     * この版を作った CSV 取り込み（#498 §2.3）。取り込み以外の版は ledger_import_id = 0 で、
     * 一致する ledger_imports 行が無いため null になる（Mroonga のストレージモードは NULL を
     * 0 として扱うため、既定値を 0 にしている）。
     */
    public function importRun(): BelongsTo
    {
        return $this->belongsTo(LedgerImportRun::class, 'ledger_import_id');
    }
}
