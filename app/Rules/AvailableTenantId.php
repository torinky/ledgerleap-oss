<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * スペース ID が URL の先頭（`/{tenant}/…`）で使えるかを調べる。
 *
 * 使えない ID でもスペースは作れてしまい、作った後に画面を開けなくなるため、作る前に止める。
 */
class AvailableTenantId implements ValidationRule
{
    /** ドメイン（`{id}.localhost`）の 1 区間にも使うため、その上限に合わせる。 */
    private const int MAX_LENGTH = 63;

    /** 空文字も調べる。 */
    public bool $implicit = true;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || strlen($value) > self::MAX_LENGTH || ! preg_match('/\A[a-z0-9]([a-z0-9-]*[a-z0-9])?\z/', $value)) {
            $fail(__('tenant.id_invalid', ['max' => self::MAX_LENGTH]));

            return;
        }

        if ($this->isUsedByAnotherUrl($value)) {
            $fail(__('tenant.id_reserved', ['id' => $value]));
        }
    }

    /** `/login` のような固定の URL か、公開フォルダーのファイルとぶつかるか。 */
    private function isUsedByAnotherUrl(string $id): bool
    {
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (Str::before(ltrim($route->uri(), '/'), '/') === $id) {
                return true;
            }
        }

        return file_exists(public_path($id));
    }
}
