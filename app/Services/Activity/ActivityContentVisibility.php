<?php

namespace App\Services\Activity;

use App\Models\AttachedFile;
use App\Models\CustomActivity;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDeletion;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\UserService;

/**
 * 活動履歴の内容層（変更内容・コメント・検索語・詳細リンク）の可視判定を集約する。
 *
 * ADD-11b（設計書 `内部の設計メモ`）。
 * 行の存在はフォルダ権限なしで見せ、内容だけを条件付きにする。
 *
 * 関門を掛ける種別は次の理由で絞ってある（2026-08-01 のユーザー合意）。
 *
 * 1. 守るべきものは台帳レコードの中身であって構造ではない（設計書 §1.1）。
 *    フォルダ、台帳定義、ユーザー、ロール、組織、権限の変更は構造の変更である。
 * 2. 台帳レコードだけが活動履歴とは別に変更内容を確認できる画面を持つ
 *    （LedgerDiffViewer / ShowDiff / LedgerHistoryManager）。実測の結果、
 *    それ以外の種別は活動履歴が唯一の確認手段であり、ここで伏せると
 *    組織の中から確認する手立てが無くなる。
 *
 * 検索記録だけは例外的に絞る。読めないフォルダを対象にした検索の検索語は、
 * その利用者が本来触れない情報を指しているためである。
 */
class ActivityContentVisibility
{
    /** @var array<int, int>|null */
    private ?array $readableFolderIds = null;

    private ?int $readableFolderIdsUserId = null;

    /** @var array<int, bool> 利用者 ID ごとの監査の権限の有無 */
    private array $auditors = [];

    /** @var array<int, int|null> 台帳定義 ID ごとのフォルダ ID */
    private array $folderIdsByDefine = [];

    /** @var array<int, int|string|null> 削除済み台帳 ID ごとの台帳定義 ID（墓標から引く） */
    private array $deletedLedgerDefineIds = [];

    public function __construct(
        private readonly WritableFolderRepository $folders,
        private readonly UserService $users,
    ) {}

    /**
     * この行の内容層を表示してよいかを返す。
     */
    public function canView(CustomActivity $activity, ?User $user): bool
    {
        // 監査の権限を持つ人は全ての内容を見る（ADR 4、ADR 5）。
        if ($user instanceof User && $this->isAuditor($user)) {
            return true;
        }

        $gate = $this->gateFor($activity);

        if ($gate->isOpen()) {
            return true;
        }

        if (! $user instanceof User) {
            return false;
        }

        return match ($gate->type) {
            'folders' => $this->hasAllFolders($gate->folderIds, $user),
            'permissions' => $this->users->hasPermission($user, $gate->permissions),
            'closed' => false,
            default => true,
        };
    }

    /**
     * この行に掛ける関門を返す。
     *
     * 種別を増やすときはこのメソッドだけを触る。
     */
    public function gateFor(CustomActivity $activity): ContentGate
    {
        // 検索記録は subject を持たないため event で判別する。
        // 対象フォルダは SearchHistoryService::canRestore() と同じく f と cf の和で見る。
        if ($activity->subject_type === null && $activity->event === 'searched') {
            $conditions = (array) (($activity->properties['conditions'] ?? []) ?: []);

            return ContentGate::folders(array_merge(
                (array) ($conditions['f'] ?? []),
                array_filter([(int) ($conditions['cf'] ?? 0)]),
            ));
        }

        // 台帳レコードとその添付ファイルだけが「台帳レコードの中身」である。
        // 対象が削除済みでもフォルダを辿り、辿れなければ閉じる（Issue #470）。
        // 以前は subject が null になると下の default で open に倒れ、
        // アーカイブで物理削除した台帳の変更内容が誰にでも見えていた。
        if (in_array($activity->subject_type, [Ledger::class, AttachedFile::class], true)) {
            $folderId = $this->contentFolderIdFor($activity);

            return $folderId === null ? ContentGate::closed() : ContentGate::folders([$folderId]);
        }

        $subject = $activity->subject;

        return match (true) {
            // 以下は構造の変更であり、かつ活動履歴が唯一の確認手段のため関門を設けない。
            // 種別ごとの閲覧権限へ紐づけるならこの分岐を ContentGate::permissions() に差し替える。
            $subject instanceof LedgerDefine,
            $subject instanceof Folder => ContentGate::open(),

            default => ContentGate::open(),
        };
    }

    private function isAuditor(User $user): bool
    {
        return $this->auditors[$user->id] ??= $this->users->hasPermission($user, ActivityRowScope::AUDIT_PERMISSION);
    }

    /**
     * 台帳レコードまたは添付ファイルの行が属するフォルダ ID を返す。辿れなければ null。
     *
     * 台帳定義は論理削除されうるため withTrashed で引く。
     * 台帳レコードは LedgerArchiveService が物理削除するため、その場合は墓標（ledger_deletions）の
     * ledger_define_id から辿る。
     */
    private function contentFolderIdFor(CustomActivity $activity): ?int
    {
        $subject = $activity->subject;

        if ($subject instanceof Ledger || $subject instanceof AttachedFile) {
            // 呼び出し側が先に読んだ定義があれば使う。論理削除された定義は relation が null を返すため、
            // そのときだけ withTrashed で引き直す。
            $define = $subject->relationLoaded('define') ? $subject->define : null;
            if ($define instanceof LedgerDefine) {
                return (int) $define->folder_id;
            }

            return $this->folderIdOfDefine((int) $subject->ledger_define_id);
        }

        if ($activity->subject_type !== Ledger::class) {
            return null;
        }

        $key = (int) $activity->subject_id;
        if (! array_key_exists($key, $this->deletedLedgerDefineIds)) {
            $this->deletedLedgerDefineIds[$key] = LedgerDeletion::query()
                ->where('ledger_id', $key)
                ->value('ledger_define_id');
        }

        $defineId = $this->deletedLedgerDefineIds[$key];

        return $defineId === null ? null : $this->folderIdOfDefine((int) $defineId);
    }

    /**
     * 台帳定義（論理削除を含む）のフォルダ ID。同じリクエストの中では覚えておく。
     *
     * 画面は 1 行につき複数回判定するため、覚えておかないと行数の数倍のクエリになる。
     */
    private function folderIdOfDefine(int $defineId): ?int
    {
        if (! array_key_exists($defineId, $this->folderIdsByDefine)) {
            $folderId = LedgerDefine::withTrashed()->whereKey($defineId)->value('folder_id');
            $this->folderIdsByDefine[$defineId] = $folderId === null ? null : (int) $folderId;
        }

        return $this->folderIdsByDefine[$defineId];
    }

    /**
     * 指定フォルダすべてに READ 権限があるかを返す。
     *
     * 一部しか読めない状態で内容を見せると、読めないフォルダ側の情報が混ざる。
     * 検索が複数フォルダを跨ぐ場合があるため、いずれかではなくすべてを要求する。
     *
     * @param  array<int, int>  $folderIds
     */
    private function hasAllFolders(array $folderIds, User $user): bool
    {
        $readable = $this->readableFolderIds($user);

        return $readable !== [] && array_diff($folderIds, $readable) === [];
    }

    /**
     * READ 権限のあるフォルダ ID を返す。
     *
     * WritableFolderRepository はキャッシュ済みで、1 リクエストにつき 1 回しか引かない。
     * 行数に比例したクエリにはならない。
     *
     * @return array<int, int>
     */
    private function readableFolderIds(User $user): array
    {
        if ($this->readableFolderIds !== null && $this->readableFolderIdsUserId === $user->id) {
            return $this->readableFolderIds;
        }

        $this->readableFolderIdsUserId = $user->id;

        return $this->readableFolderIds = array_map('intval', $this->folders->getReadableFolderIds($user));
    }
}
