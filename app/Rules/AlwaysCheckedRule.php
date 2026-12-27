<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** 値が空のときも検査する。クロージャーだけの規則は、選択を空にした保存で検査されない。 */
class AlwaysCheckedRule implements ValidationRule
{
    public bool $implicit = true;

    /** @param  Closure(string, mixed, Closure): void  $check */
    public function __construct(private readonly Closure $check) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        ($this->check)($attribute, $value, $fail);
    }
}
