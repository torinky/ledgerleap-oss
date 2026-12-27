<?php

namespace App\Mcp\Traits;

use App\Enums\ActivityChannel;
use App\Enums\FolderPermissionType;
use App\Enums\TokenAbility;
use App\Models\ApiKey;
use App\Models\Folder;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\ActivityChannelContext;
use App\Services\ActivityGroupContext;
use App\Services\Mcp\StdioTokenGuard;
use App\Support\TenantAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Resource;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Laravel\Sanctum\Contracts\HasAbilities;

/**
 * MCPツール用共通認証トレイト
 *
 * 全てのMCPツールで統一された認証と権限チェックを提供します。
 */
trait AuthenticatedMcpTool
{
    /**
     * 認証済みユーザーを取得
     *
     * 利用者を特定し、テナントが未初期化なら MCP_TENANT で 1 テナントに固定してから返す（ADR 3 決定 5、#478）。
     *
     * @throws \Exception
     */
    protected function authenticateUser(): User
    {
        $user = $this->resolveAuthenticatedUser();

        // テナントを固定する。両分岐を抜けた後に置くのは、stdio の 2 回目以降が
        // 「認証済み」の分岐を通るためである。分岐の内側だけに置くと、最初の固定が
        // 失敗したあとの呼び出しが固定を通らず、テナントをまたいで読めてしまう。
        $this->initializeTenancyFromEnvironment();

        // MCP 経路であることを activity 記録用に設定
        app(ActivityChannelContext::class)->set(ActivityChannel::Mcp);

        // ADD-11: この MCP ツール呼び出しを 1 系列として発行する
        app(ActivityGroupContext::class)->start();

        return $user;
    }

    /**
     * HTTP のミドルウェアか stdio の環境変数から、認証済みユーザーを特定します。
     *
     * stdio は 1 つの認証状態で呼び出しを続ける。前の呼び出しで認証した利用者が残っていても、
     * 環境変数のトークンを毎回引き直す。そうしないと、動いている間に切れた期限や取り消しが効かない（#655）。
     *
     * @throws \Exception MCP_AUTH_TOKEN が未設定、トークンが無効か期限切れ、能力が足りないとき
     */
    private function resolveAuthenticatedUser(): User
    {
        $authenticatedUser = Auth::user();

        if ($authenticatedUser instanceof User && ! $this->wasAuthenticatedFromEnvironment($authenticatedUser)) {
            $this->ensureAuthenticatedUserHasMcpAccess($authenticatedUser);
            Auth::setUser($authenticatedUser);

            return $authenticatedUser;
        }

        $token = getenv('MCP_AUTH_TOKEN');
        if (! $token) {
            throw new \Exception(
                'Authentication failed: MCP_AUTH_TOKEN environment variable is not set. '
                .'Please set the MCP_AUTH_TOKEN in your .env file with a valid Sanctum token.'
            );
        }

        $accessToken = ApiKey::findToken($token);
        if (! $accessToken) {
            throw new \Exception(
                'Authentication failed: The provided token is invalid or has been revoked. '
                .'Please generate a new token using: php artisan demo:generate-mcp-token'
            );
        }

        if (! $accessToken->tokenable) {
            throw new \Exception(
                'Authentication failed: The token is not associated with any user. '
                .'Please generate a new token using: php artisan demo:generate-mcp-token'
            );
        }

        $user = $accessToken->tokenable;
        if (! $user instanceof User) {
            throw new \Exception('Authentication failed: The token is associated with an invalid user type.');
        }

        if (! app(StdioTokenGuard::class)->accept($accessToken)) {
            throw new \Exception(
                'Authentication failed: The provided token has expired or has been stopped. '
                .'Please issue a new token and set it to MCP_AUTH_TOKEN.'
            );
        }

        $this->ensureTokenAllowsThisCall($accessToken);

        // トークンを利用者に付けておく。付けないと、2 回目以降の呼び出しが「トークンの無い認証」に
        // 見えて能力を確かめずに通り、読むだけのキーで書き込みのツールを呼べてしまう（#654）。
        Auth::setUser($user->withAccessToken($accessToken));
        app()->instance('mcp.stdio.user', $user);

        return $user;
    }

    /**
     * 前の呼び出しで、環境変数のトークンから認証した利用者かを返す。
     */
    private function wasAuthenticatedFromEnvironment(User $user): bool
    {
        return app()->bound('mcp.stdio.user') && app('mcp.stdio.user') === $user;
    }

    /**
     * テナントが未初期化なら、環境変数 MCP_TENANT のテナントを初期化する（ADR 3 決定 5、#478）。
     *
     * stdio はテナントを解決するミドルウェアを持たない。利用者を特定したあとに
     * ここで 1 テナントに固定し、以後のツールとリソースをそのテナントで動かす。
     * MCP HTTP のテナントは InitializeTenancyByPath か InitializeTenancyByDomain が
     * 初期化するので、ここは何もせずに戻る。
     *
     * @throws \Exception MCP_TENANT が未設定、利用者が所属しない、初期化に失敗したとき
     */
    protected function initializeTenancyFromEnvironment(): void
    {
        if (tenancy()->initialized) {
            return;
        }

        $tenantId = getenv('MCP_TENANT');

        if (! is_string($tenantId) || $tenantId === '') {
            throw new \Exception(
                'Tenant initialization failed: MCP_TENANT environment variable is not set. '
                .'Set MCP_TENANT in your .env file to the tenant id returned by GET /api/v1/tenants.'
            );
        }

        if (! TenantAccess::canAccessTenantId($tenantId)) {
            throw new \Exception(
                "Tenant initialization failed: the authenticated user does not belong to tenant [{$tenantId}]."
            );
        }

        try {
            tenancy()->initialize($tenantId);
        } catch (\Throwable $e) {
            Log::channel('mcp')->warning('[MCP Authentication] Failed to initialize tenant', [
                'tenant' => $tenantId,
                'message' => $e->getMessage(),
            ]);

            throw new \Exception("Tenant initialization failed: tenant [{$tenantId}] could not be initialized.");
        }
    }

    /**
     * 認証済みユーザーに関連づくSanctumトークン能力を検証
     *
     * HTTP transport では auth:sanctum によりユーザーが解決されるため、
     * currentAccessToken() がある場合は、そのトークンの能力を確かめる。
     * セッション認証やテストの actingAs() など、現在トークンが無い経路は後方互換のため許可する。
     *
     * @throws \Exception
     */
    protected function ensureAuthenticatedUserHasMcpAccess(User $user): void
    {
        if (! method_exists($user, 'currentAccessToken')) {
            return;
        }

        $currentAccessToken = $user->currentAccessToken();

        if ($currentAccessToken === null) {
            return;
        }

        $this->ensureTokenAllowsThisCall($currentAccessToken);
    }

    /**
     * トークンの能力が、このツールかリソースの呼び出しを許すかを確かめる（#654）。
     *
     * stdio と HTTP の両方がここを通る。
     *
     * @throws \Exception 能力が足りないとき
     */
    private function ensureTokenAllowsThisCall(HasAbilities $token): void
    {
        if (TokenAbility::allowsMcp($token, $this->changesState())) {
            return;
        }

        if (TokenAbility::allowsMcp($token, false)) {
            throw new \Exception(
                'Permission denied: The token is read-only and cannot call a tool that changes data. '
                .'Please use a token with mcp:* ability.'
            );
        }

        throw new \Exception(
            'Authentication failed: The authenticated token does not have MCP access permissions. '
            .'Please generate a token with mcp:* ability, or read:* for read-only access.'
        );
    }

    /**
     * この呼び出しが状態を変えるかを返す。
     *
     * 読むだけと言えるのは、MCP のリソースと、#[IsReadOnly] を付けたツールである。
     * 付け忘れたツールは書き込みとして扱い、読むだけのキーを拒む側に倒す。
     */
    private function changesState(): bool
    {
        if ($this instanceof Resource) {
            return false;
        }

        $attribute = (new \ReflectionClass(static::class))->getAttributes(IsReadOnly::class)[0] ?? null;

        return $attribute?->newInstance()->value !== true;
    }

    /**
     * フォルダに対する権限をチェック
     *
     * @param  string  $permission  (READ, WRITE, ADMIN)
     */
    protected function checkFolderPermission(User $user, Folder $folder, string $permission): bool
    {
        $repository = app(WritableFolderRepository::class);

        // 文字列権限をEnumに変換
        $permissionEnum = match (strtoupper($permission)) {
            'READ' => FolderPermissionType::READ,
            'WRITE' => FolderPermissionType::WRITE,
            'ADMIN' => FolderPermissionType::ADMIN,
            default => throw new \InvalidArgumentException("Invalid permission: {$permission}")
        };

        $accessibleFolderIds = $repository->getAccessibleFolderIds($user, $permissionEnum);

        return in_array($folder->id, $accessibleFolderIds);
    }

    /**
     * 認証エラーレスポンスを生成
     */
    protected function authenticationError(string $message = 'Authentication failed'): Response
    {
        return Response::error($message);
    }

    /**
     * 権限エラーレスポンスを生成
     */
    protected function permissionError(string $message = 'Permission denied'): Response
    {
        return Response::error($message);
    }

    /**
     * 認証とエラーハンドリングを統合したヘルパー
     *
     * @return User|Response User オブジェクトまたはエラーレスポンス
     */
    protected function authenticateOrError()
    {
        try {
            return $this->authenticateUser();
        } catch (\Exception $e) {
            return $this->authenticationError($e->getMessage());
        }
    }

    /**
     * フォルダ権限チェックと権限エラーハンドリングのヘルパー
     *
     * @return bool|Response true または権限エラーレスポンス
     */
    protected function checkFolderPermissionOrError(User $user, Folder $folder, string $permission)
    {
        if (! $this->checkFolderPermission($user, $folder, $permission)) {
            return $this->permissionError("Insufficient permission ({$permission}) for folder: {$folder->name}");
        }

        return true;
    }

    /**
     * 予期しない例外を安全にレスポンス化する
     *
     * 例外の詳細（メッセージ・クラス・スタックトレース）はファイル専用の
     * mcp ログチャンネルにのみ記録し、MCPクライアントには分類済みの
     * 安全なメッセージのみを返す。SQL文やファイルパスなどの内部情報が
     * クライアントに漏洩することを防ぐ。
     *
     * @param  string  $context  ログに残す発生箇所の識別子（クラス名など）
     */
    protected function safeErrorResponse(\Throwable $e, string $context): Response
    {
        Log::channel('mcp')->error("[{$context}] {$e->getMessage()}", [
            'exception' => get_class($e),
            'trace' => $e->getTraceAsString(),
        ]);

        return Response::error($this->classifyExceptionMessage($e));
    }

    /**
     * 例外の種類に応じてクライアントへ返す安全なメッセージを決定
     */
    protected function classifyExceptionMessage(\Throwable $e): string
    {
        if ($e instanceof ValidationException) {
            return trans('ledger.error.validation_failed');
        }

        if ($e instanceof AuthorizationException) {
            return trans('ledger.error.permission_denied');
        }

        return trans('ledger.error.operation_failed');
    }
}
