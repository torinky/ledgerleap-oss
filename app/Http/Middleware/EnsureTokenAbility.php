<?php

namespace App\Http\Middleware;

use App\Enums\TokenAbility;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API キーが、並べた能力のどれかを持つことを求める（#654）。
 *
 * Sanctum の CheckForAnyAbility は理由の文が「Invalid ability provided.」だけで、
 * 何が足りないかを利用者に伝えないため、自前で返す。
 * 画面のセッションで認証した要求は TransientToken かトークン無しになり、今までどおり通る。
 */
class EnsureTokenAbility
{
    /**
     * ルートに付ける指定を組み立てる。
     */
    public static function anyOf(TokenAbility ...$abilities): string
    {
        return self::class.':'.implode(',', array_column($abilities, 'value'));
    }

    public function handle(Request $request, Closure $next, string ...$abilities): Response
    {
        $token = $request->user()?->currentAccessToken();

        if ($token === null || collect($abilities)->contains(fn (string $ability): bool => $token->can($ability))) {
            return $next($request);
        }

        return response()->json([
            'message' => 'This API token is not allowed to perform this request. Required token ability: '
                .implode(' or ', $abilities).'.',
        ], 403);
    }
}
