<?php

namespace App\Mcp\Tools;

use App\Helpers\ActivityLogFormatter;
use App\Mcp\Helpers\TranslationHelper;
use App\Mcp\Traits\AuthenticatedMcpTool;
use App\Mcp\Traits\TruncatableResponse;
use App\Models\AttachedFile;
use App\Models\CustomActivity;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\User;
use App\Services\Activity\ActivityContentVisibility;
use App\Services\Activity\ActivityRowScope;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\HtmlString;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * アクティビティログ取得MCPツール
 *
 * システム全体またはフィルタリングされたアクティビティログを取得し、
 * 既存の翻訳キーとActivityLogFormatterを活用した自然な日本語で表示します。
 */
#[IsReadOnly]
class GetActivityLogTool extends Tool
{
    use AuthenticatedMcpTool;
    use TruncatableResponse;

    protected string $description = <<<'MARKDOWN'
        Get activity logs with filtering options and Japanese translations
MARKDOWN;

    public function schema(JsonSchema $schema): array
    {
        return [
            'limit' => $schema->integer()->description('The maximum number of logs to return. Default: 50.')->default(50),
            'format' => $schema->string()->description('Response format: "raw" (default) or "summary".')->enum(['raw', 'summary'])->default('raw'),
            'ledger_id' => $schema->integer()->description('Filter logs by ledger ID.'),
            'folder_id' => $schema->integer()->description('Filter logs by folder ID (includes logs for ledgers in that folder).'),
            'user_id' => $schema->integer()->description('Filter logs by the user who performed the action.'),
            'event_type' => $schema->string()->description('Filter by event type (e.g., "created", "updated", "status_updated").'),
            'start_date' => $schema->string()->description('Filter logs from this date (YYYY-MM-DD).'),
            'end_date' => $schema->string()->description('Filter logs up to this date (YYYY-MM-DD).'),
        ];
    }

    public function handle(Request $request): Response
    {
        // authenticateOrError() は認証失敗時に説明的な安全なメッセージを持つ
        // Response をそのまま返す（詳細をクライアントへ見せてよい既知の失敗のため）
        $user = $this->authenticateOrError();
        if ($user instanceof Response) {
            return $user;
        }

        try {
            // フィルタパラメータ
            $limit = (int) $request->get('limit', 50);
            $format = $request->get('format', 'raw');
            $ledgerId = $request->get('ledger_id') ? (int) $request->get('ledger_id') : null;
            $folderId = $request->get('folder_id') ? (int) $request->get('folder_id') : null;
            $userId = $request->get('user_id') ? (int) $request->get('user_id') : null;
            $eventType = $request->get('event_type');
            $startDate = $request->get('start_date');
            $endDate = $request->get('end_date');

            // アクティビティログを取得
            $activities = $this->getActivities(
                $user,
                $limit,
                $ledgerId,
                $folderId,
                $userId,
                $eventType,
                $startDate,
                $endDate
            );

            // レスポンス構築
            $response = $this->buildActivityLogResponse($activities, $format);
            $response = $this->truncateIfNeeded($response);

            return Response::json($response);
        } catch (\Throwable $e) {
            return $this->safeErrorResponse($e, self::class);
        }
    }

    /**
     * アクティビティログを取得
     */
    private function getActivities(
        User $user,
        int $limit,
        ?int $ledgerId,
        ?int $folderId,
        ?int $userId,
        ?string $eventType,
        ?string $startDate,
        ?string $endDate
    ): array {
        $query = CustomActivity::query()
            ->with(['causer:id,name', 'subject'])
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc');

        // ADR 5（Issue #474）: 行の範囲を画面と同じサービスで絞る。
        // 監査は全行、それ以外は書けるフォルダ、管理対象、本人の検索記録。
        app(ActivityRowScope::class)->apply($query, $user);

        // フィルタリング
        if ($ledgerId) {
            $query->where('subject_type', Ledger::class)
                ->where('subject_id', $ledgerId);
        }

        if ($folderId) {
            // フォルダに関連する台帳のアクティビティを取得
            $folderLedgerIds = Ledger::whereHas('define', function ($q) use ($folderId) {
                $q->where('folder_id', $folderId);
            })->pluck('id');

            $query->where(function ($q) use ($folderId, $folderLedgerIds) {
                $q->where(function ($subQ) use ($folderId) {
                    $subQ->where('subject_type', Folder::class)
                        ->where('subject_id', $folderId);
                })
                    ->orWhere(function ($subQ) use ($folderLedgerIds) {
                        $subQ->where('subject_type', Ledger::class)
                            ->whereIn('subject_id', $folderLedgerIds);
                    });
            });
        }

        if ($userId) {
            $query->where('causer_id', $userId);
        }

        if ($eventType) {
            $query->where('event', $eventType);
        }

        if ($startDate) {
            $query->where('created_at', '>=', $startDate);
        }

        if ($endDate) {
            $query->where('created_at', '<=', $endDate.' 23:59:59');
        }

        $activities = $query->limit($limit)->get();

        // 内容層の判定（ActivityContentVisibility）は読み込み済みの定義を使い、行ごとの問い合わせを避ける。
        $activities->loadMorph('subject', [
            Ledger::class => ['define'],
            AttachedFile::class => ['define'],
        ]);

        // ADD-11b と同じく、行（メタデータ層）は返し、内容層だけをフォルダの READ 権限で伏せる（Issue #470）。
        // 判定は画面の ActivityHistoryDisplay と同じ ActivityContentVisibility に委ねる。
        $visibility = app(ActivityContentVisibility::class);

        return $activities->map(function (CustomActivity $activity) use ($visibility, $user) {
            return $this->formatActivityForResponse($activity, $visibility->canView($activity, $user));
        })->toArray();
    }

    /**
     * 1 行を応答の形へ整える。
     *
     * 内容層（変更内容、コメント、詳細リンク、検索記録の検索語）は `$canViewContent` が偽なら伏せ、
     * `content_restricted` を真にする。伏せたのか記録が無いのかを利用者が区別できるようにするためである。
     */
    private function formatActivityForResponse(CustomActivity $activity, bool $canViewContent): array
    {
        if (! $canViewContent) {
            return [
                'id' => $activity->id,
                'log_name' => $activity->log_name,
                // 検索記録の description は検索語を、添付の description はファイル名を含むため内容層として伏せる
                // （ActivityHistoryDisplay::restrictedSearchLabels() と同じ扱い）。
                'description' => ($activity->subject_type === null && $activity->event === 'searched')
                    || $activity->subject_type === AttachedFile::class ? null : $activity->description,
                'event' => $activity->event,
                'event_label' => ActivityLogFormatter::getOperationDescription($activity),
                'subject_type' => $activity->subject_type,
                'subject_id' => $activity->subject_id,
                // 添付のファイル名は拡張子だけを残す（ADR 5、Issue #474）
                'subject_display' => ActivityLogFormatter::getSubjectDisplay($activity, true),
                'causer_id' => $activity->causer_id,
                'causer_name' => ActivityLogFormatter::getCauserDisplayName($activity),
                'properties' => null,
                'changes' => null,
                'changes_html' => null,
                'comment' => null,
                'created_at' => $activity->created_at->toISOString(),
                'created_at_formatted' => $activity->created_at->format('Y-m-d H:i:s'),
                'subject_link' => null,
                'content_restricted' => true,
            ];
        }

        $changes = ActivityLogFormatter::formatChanges($activity);
        $changesHtml = $changes instanceof HtmlString ? $changes->toHtml() : (string) $changes;
        $changesText = strip_tags($changesHtml);

        // getSubjectDetailLinkはroute()を呼び出すためエラーが発生する可能性がある
        try {
            $subjectLink = ActivityLogFormatter::getSubjectDetailLink($activity);
        } catch (\Exception $e) {
            $subjectLink = null;
        }

        return [
            'id' => $activity->id,
            'log_name' => $activity->log_name,
            'description' => $activity->description,
            'event' => $activity->event,
            'event_label' => ActivityLogFormatter::getOperationDescription($activity),
            'subject_type' => $activity->subject_type,
            'subject_id' => $activity->subject_id,
            'subject_display' => ActivityLogFormatter::getSubjectDisplay($activity),
            'causer_id' => $activity->causer_id,
            'causer_name' => ActivityLogFormatter::getCauserDisplayName($activity),
            'properties' => $activity->properties,
            'changes' => $changesText,
            'changes_html' => $changesHtml,
            'comment' => ActivityLogFormatter::formatComment($activity),
            'created_at' => $activity->created_at->toISOString(),
            'created_at_formatted' => $activity->created_at->format('Y-m-d H:i:s'),
            'subject_link' => $subjectLink,
            'content_restricted' => false,
        ];
    }

    /**
     * アクティビティログレスポンスの構築
     */
    private function buildActivityLogResponse(array $activities, string $format): array
    {
        $activityCount = count($activities);

        $summary = trans('ledger.statistics.activity_count', ['count' => $activityCount]);

        $displayFields = TranslationHelper::activityDisplayFields();

        if ($format === 'summary') {
            return TranslationHelper::buildMcpResponse(
                $summary,
                $displayFields,
                [
                    'activities' => $activities,
                    'total_count' => $activityCount,
                ]
            );
        }

        return [
            '__summary__' => $summary,
            '__display_fields__' => $displayFields,
            'activities' => $activities,
            'total_count' => $activityCount,
        ];
    }
}
