<?php

namespace App\Exceptions;

use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Stancl\Tenancy\Exceptions\RouteIsMissingTenantParameterException;
use Stancl\Tenancy\Exceptions\TenantCouldNotBeIdentifiedByPathException;
use Stancl\Tenancy\Exceptions\TenantCouldNotBeIdentifiedOnDomainException;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * The list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        $this->reportable(function (Throwable $e) {
            //
        });

        $this->renderable(function (RouteIsMissingTenantParameterException $e, $request) {
            // HTMLレスポンスを期待するリクエストの場合のみリダイレクト
            if (! $request->expectsJson()) {
                return redirect()->route('login')
                    ->with('info', __('messages.info.login_again_for_tenant'));
            }
        });

        // REST でテナントを解決できない要求は、500 ではなく JSON の 404 で返す（ADR 3 決定 3、#476）。
        // ドメイン形式（/api/v1/*）は中央ドメインや未登録のドメインで、パス形式（/{tenant}/api/v1/*）は
        // 存在しないテナントで起きる。画面の要求の扱いは変えない。
        $this->renderable(function (TenantCouldNotBeIdentifiedOnDomainException|TenantCouldNotBeIdentifiedByPathException $e, $request) {
            if ($request->is('api/*') || $request->is('*/api/*')) {
                return response()->json(['message' => 'Tenant could not be identified.'], 404);
            }
        });
    }
}
