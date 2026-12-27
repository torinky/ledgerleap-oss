<?php

namespace App\Services\Bi;

use App\Enums\TagSource;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\Tag;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * IMP-06c: どの台帳を転送するか、どの分類で送るかを決めて切り替える。
 *
 * 転送の要否は confidentiality_level と同じ形で解決する。
 * 定義に値があればそれに従い、NULL ならフォルダの祖先を近い順にたどる。
 * どこにも値が無ければ「転送しない」（設計書 §4.3）。
 *
 * 切り替えはレコードを LedgerLeap の外へ出す判断であり、一度出た情報は戻せない。
 * そのためフォルダや定義を編集できることとは別の権限（manage_ledger_transfer）で守り、
 * 実行者を添えて活動記録に残す（設計書 §4.3、§9.4）。
 *
 * 分類はシステムが付けるタグとして持ち、1 定義に 1 つまでとする（設計書 §4.4、§9.3）。
 *
 */
class LedgerTransferSettingService
{
    public const MANAGE_PERMISSION = 'manage_ledger_transfer';

    public function __construct(private readonly UserService $userService) {}

    /**
     * 現在のテナントで転送の対象になっている台帳定義の ID を返す。
     *
     * フォルダと定義を 1 回ずつ読み、祖先の解決はメモリ上で行う。
     * 祖先の解決には論理削除したフォルダも含める。親を消しても子の設定の解決は変えない。
     *
     * 論理削除した定義は返さない。そのレコードはアーカイブへ移り、削除の口で伝わる。
     *
     * @return Collection<int, int>
     */
    public function enabledDefineIds(): Collection
    {
        $this->ensureTenant();

        $folders = Folder::withTrashed()
            ->get(['id', 'parent_id', 'bi_transfer_enabled'])
            ->keyBy('id');

        $resolved = [];
        $resolveFolder = function (?int $folderId) use (&$resolveFolder, &$resolved, $folders): bool {
            if ($folderId === null || ! $folders->has($folderId)) {
                return false;
            }
            if (array_key_exists($folderId, $resolved)) {
                return $resolved[$folderId];
            }
            $folder = $folders->get($folderId);
            $resolved[$folderId] = $folder->bi_transfer_enabled ?? $resolveFolder($folder->parent_id ? (int) $folder->parent_id : null);

            return $resolved[$folderId];
        };

        return LedgerDefine::query()
            ->get(['id', 'folder_id', 'bi_transfer_enabled'])
            ->filter(fn (LedgerDefine $define) => $define->bi_transfer_enabled ?? $resolveFolder((int) $define->folder_id))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values();
    }

    /**
     * フォルダの転送の既定を切り替える。NULL は親に従う。
     *
     * @throws AuthorizationException
     */
    public function setFolderTransfer(User $actor, Folder $folder, ?bool $enabled): void
    {
        $this->setTransfer($actor, $folder, $enabled);
    }

    /**
     * 台帳定義の転送を切り替える。NULL はフォルダに従う。
     *
     * @throws AuthorizationException
     */
    public function setDefineTransfer(User $actor, LedgerDefine $define, ?bool $enabled): void
    {
        $this->setTransfer($actor, $define, $enabled);
    }

    /**
     * 台帳定義の分類を返す。付いていなければ NULL。
     */
    public function patternOf(LedgerDefine $define): ?string
    {
        return Tag::query()
            ->systemSourced()
            ->where('ledger_define_id', $define->id)
            ->orderBy('id')
            ->value('name');
    }

    /**
     * 台帳定義の分類を付け替える。NULL で外す。
     *
     * 分類は索引を分けるキーになるため 1 定義に 1 つまでとし、既存の分類のタグを置き換える。
     *
     * @throws AuthorizationException
     */
    public function setPattern(User $actor, LedgerDefine $define, ?string $pattern): void
    {
        $this->ensureTenant();
        $this->authorizeManage($actor);

        $pattern = $pattern === null ? null : trim(mb_convert_kana($pattern, 'askV', 'UTF-8'));
        if ($pattern === '') {
            $pattern = null;
        }

        DB::transaction(function () use ($actor, $define, $pattern) {
            $existing = Tag::query()
                ->systemSourced()
                ->where('ledger_define_id', $define->id)
                ->lockForUpdate()
                ->orderBy('id')
                ->get();

            $old = $existing->first()?->name;
            if ($old === $pattern && $existing->count() <= 1) {
                return;
            }

            Tag::query()->whereIn('id', $existing->pluck('id'))->delete();

            if ($pattern !== null) {
                Tag::create([
                    'folder_id' => $define->folder_id,
                    'ledger_define_id' => $define->id,
                    'name' => $pattern,
                    'source' => TagSource::System,
                    'creator_id' => $actor->id,
                    'modifier_id' => $actor->id,
                ]);
            }

            $this->record($actor, $define, 'analytics_pattern', $old, $pattern);
        });
    }

    private function setTransfer(User $actor, Folder|LedgerDefine $model, ?bool $enabled): void
    {
        $this->ensureTenant();
        $this->authorizeManage($actor);

        $old = $model->bi_transfer_enabled;
        if ($old === $enabled) {
            return;
        }

        // モデルの save() を通さない。LedgerDefine の保存は版（version）を上げ、観測者も走らせるが、
        // 転送の切り替えは定義の内容の変更ではない。記録は下で実行者を添えて残す。
        DB::transaction(function () use ($actor, $model, $old, $enabled) {
            $model->newQuery()->whereKey($model->getKey())->update(['bi_transfer_enabled' => $enabled]);
            $model->bi_transfer_enabled = $enabled;
            $model->syncOriginalAttribute('bi_transfer_enabled');
            $this->record($actor, $model, 'bi_transfer_enabled', $old, $enabled);
        });
    }

    /**
     * @throws AuthorizationException
     */
    private function authorizeManage(User $actor): void
    {
        if (! $this->userService->hasPermission($actor, self::MANAGE_PERMISSION)) {
            throw new AuthorizationException('台帳の転送を切り替える権限（'.self::MANAGE_PERMISSION.'）がありません。');
        }
    }

    private function record(User $actor, Model $subject, string $attribute, mixed $old, mixed $new): void
    {
        activity('bi_transfer')
            ->causedBy($actor)
            ->performedOn($subject)
            ->event('updated')
            ->withProperties(['attribute' => $attribute, 'old' => $old, 'new' => $new])
            ->log('bi_transfer_setting_changed');
    }

    /**
     * 転送の設定はテナントの中身である。初期化の外では TenantScope が掛からず、
     * 全テナントのフォルダと定義を混ぜて解決してしまうため、入口で止める。
     */
    private function ensureTenant(): void
    {
        if (! tenancy()->initialized) {
            throw new LogicException('LedgerTransferSettingService はテナントの初期化後に呼んでください。');
        }
    }
}
