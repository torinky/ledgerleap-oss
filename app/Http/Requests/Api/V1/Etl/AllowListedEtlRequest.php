<?php

namespace App\Http\Requests\Api\V1\Etl;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Validator;

/**
 * ETL 向けの口が受け付ける条件を、許可リストで定める（IMP-06c、設計書 §4.11）。
 *
 * 既存の SearchRequest を継承しない。継承すると、既存 API に条件が増えたときに
 * ETL 向けの口が受け付ける範囲まで意図せず広がる。
 *
 * 許可リストに無い条件は黙って無視せず 422 で拒否し、名前を記録する。
 * 無視すると ETL は絞れたつもりで全件を持っていく。
 * 記録は設定の誤りに気付くためで、需要を測るためではない。
 *
 * 認可は条件の検証より先に行う。呼べない主体へ、条件の誤りを 422 で教えないためである。
 * 口のコントローラも同じ Gate を通す。
 */
abstract class AllowListedEtlRequest extends FormRequest
{
    /**
     * 受け付ける条件の名前。schema の口がこの一覧をそのまま返す。
     *
     * @return array<int, string>
     */
    abstract public static function allowedParameters(): array;

    public function authorize(): bool
    {
        return Gate::allows('transfer-ledger-records');
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $unknown = array_values(array_diff(array_keys($this->query()), static::allowedParameters()));
            if ($unknown === []) {
                return;
            }

            Log::channel('mcp')->warning('etl.rejected_parameters', [
                'endpoint' => $this->path(),
                'parameters' => $unknown,
                'user_id' => $this->user()?->id,
            ]);

            foreach ($unknown as $name) {
                $validator->errors()->add($name, "条件 {$name} はこの口では受け付けません。受け付ける条件は schema の口で確かめてください。");
            }
        });
    }

    /**
     * カンマ区切りの文字列でも配列でも受け取れるようにする。
     *
     * @return array<int, string>|null
     */
    protected function listInput(string $key): ?array
    {
        $value = $this->query($key);
        if ($value === null) {
            return null;
        }
        if (is_string($value)) {
            $value = explode(',', $value);
        }

        return is_array($value) ? array_values(array_filter(array_map(fn ($v) => is_string($v) ? trim($v) : $v, $value), fn ($v) => $v !== '' && $v !== null)) : null;
    }
}
