<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * 添付の列の、新しい添付の形式と大きさを検査する（#565）。
 *
 * 列の値は、保存済みの添付（ハッシュ名 => 元の名前）と新しい添付（一時アップロード）が混ざった配列である。
 * 保存済みの添付は、列の設定より前に付いたものも残すため、ここでは見ない。
 */
class ColumnFileConstraint implements ValidationRule
{
    /**
     * @param  list<string>  $mimeTypes  許す MIME。空なら形式を問わない
     */
    public function __construct(
        private readonly array $mimeTypes,
        private readonly int $maxSizeKb,
        private readonly ?string $acceptLabel,
    ) {}

    /**
     * @param  Closure(string): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_array($value)) {
            return;
        }

        foreach ($value as $file) {
            if (! $file instanceof UploadedFile) {
                continue;
            }

            $name = $file->getClientOriginalName();

            if ($this->mimeTypes !== [] && ! in_array($file->getMimeType(), $this->mimeTypes, true)) {
                $fail(__('ledger.form_v2.files.invalid_type', ['name' => $name, 'accept' => (string) $this->acceptLabel]));

                return;
            }

            if ($file->getSize() > $this->maxSizeKb * 1024) {
                $fail(__('ledger.form_v2.files.too_large', ['name' => $name, 'size' => intdiv($this->maxSizeKb, 1024)]));

                return;
            }
        }
    }
}
