<?php

namespace App\Services\Mcp;

use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Laravel\Sanctum\Events\TokenAuthenticated;
use Laravel\Sanctum\Guard;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * stdio の MCP で受け取ったトークンを、HTTP と同じ決まりで受け入れる（#655）。
 *
 * stdio には要求が無く、Sanctum のガードを通らない。期限の検査（`expires_at` と
 * `sanctum.expiration`）と `last_used_at` の更新を書き写すと、Sanctum を上げたときに HTTP とずれる。
 * そのため Sanctum のガードを継承し、同じ処理を呼ぶ。
 */
class StdioTokenGuard extends Guard
{
    public function __construct(AuthFactory $auth)
    {
        parent::__construct(
            $auth,
            config('sanctum.expiration'),
            null,
            config('sanctum.last_used_at', true),
        );
    }

    /**
     * トークンが有効なら、最後に使った日時を進めて true を返す。期限が切れていれば何も書かずに false を返す。
     */
    public function accept(PersonalAccessToken $accessToken): bool
    {
        if (! $this->isValidAccessToken($accessToken)) {
            return false;
        }

        event(new TokenAuthenticated($accessToken));

        if ($this->trackLastUsedAt) {
            $this->updateLastUsedAt($accessToken);
        }

        return true;
    }
}
