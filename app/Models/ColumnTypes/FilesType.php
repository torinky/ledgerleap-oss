<?php

namespace App\Models\ColumnTypes;

use App\Rules\ColumnFileConstraint;
use App\Services\Ledger\FormAttachmentPresenter;

/**
 * 添付の列。列の設定（`options`）に、許す形式、1 つの大きさ、件数の上限を持てる（#565）。
 *
 * 設定はどれも任意で、無ければ今までどおり全体の上限（Livewire の一時アップロードの規則）だけで断る。
 * 許す形式は、モックの「許す形式」の 3 択に合わせ、`image`、`pdf`、`null`（指定なし）だけを受ける。
 * MIME と拡張子の対応はここに 1 か所で持ち、FilePond とサーバの検査の両方へ同じ値を渡す。
 */
class FilesType implements InputType
{
    /** 許す形式の選び方ごとの MIME と拡張子。 */
    public const ACCEPT_PRESETS = [
        'image' => ['mimes' => ['image/jpeg', 'image/png'], 'extensions' => ['jpg', 'jpeg', 'png']],
        'pdf' => ['mimes' => ['application/pdf'], 'extensions' => ['pdf']],
    ];

    public ?string $accept;

    public ?int $maxSizeMb;

    public ?int $maxFiles;

    public function __construct(array $options = [])
    {
        $accept = $options['accept'] ?? null;
        $this->accept = is_string($accept) && isset(self::ACCEPT_PRESETS[$accept]) ? $accept : null;
        $this->maxSizeMb = self::positiveIntOrNull($options['max_size_mb'] ?? null);
        $this->maxFiles = self::positiveIntOrNull($options['max_files'] ?? null);
    }

    public function getName(): string
    {
        return 'files';
    }

    public function getLabel(): string
    {
        return __('ledger.form.files');
    }

    public function hasOptions(): bool
    {
        // Based on old $useOptionsTypes, 'files' does not use options.
        return false;
    }

    public function shouldConvertToJson(): bool
    {
        // Based on old $shouldConvert2JsonTypes, 'files' converts to JSON.
        return true;
    }

    public function convertToText($value)
    {
        // プロジェクト規約（二重エンコード厳禁）に基づき、配列の場合はそのまま返す。
        // キャスト (AsColumnArrayJson) がシリアライズを担当するため。
        if (is_array($value)) {
            return $value;
        }

        return (string) $value;
    }

    public function restoreFromString($value)
    {
        if (empty($value)) {
            return [];
        }

        if (is_string($value) && (str_starts_with($value, '[') || str_starts_with($value, '{'))) {
            try {
                return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                return [$value];
            }
        }

        if (is_array($value)) {
            return $value;
        }

        return [$value];
    }

    public function isHidden(): bool
    {
        return false;
    }

    /**
     * 件数は、フォームが検査の前に残す添付と新しい添付を 1 つの配列にまとめる（`ModifyColumn::prepareForValidation`）ので、
     * 配列の要素の数で数える。形式と大きさは新しい添付にだけ当てる（保存済みの添付は、設定の前に付いたものも残す）。
     */
    public function getValidationRules(): array
    {
        $rules = ['array'];

        if ($this->maxFiles !== null) {
            $rules[] = 'max:'.$this->maxFiles;
        }

        if ($this->hasConstraints()) {
            $rules[] = new ColumnFileConstraint($this->acceptedMimeTypes(), $this->maxSizeKb(), $this->acceptLabel());
        }

        return $rules;
    }

    /** 設定が 1 つでもあるか。無い列は、フォームに制約の文を出さない。 */
    public function hasConstraints(): bool
    {
        return $this->accept !== null || $this->maxSizeMb !== null || $this->maxFiles !== null;
    }

    /** @return list<string> */
    public function acceptedMimeTypes(): array
    {
        return $this->accept === null ? [] : self::ACCEPT_PRESETS[$this->accept]['mimes'];
    }

    /** 1 つの大きさの上限（KB）。列の設定は全体の上限を超えられない。 */
    public function maxSizeKb(): int
    {
        $globalKb = FormAttachmentPresenter::maxUploadKb();

        return $this->maxSizeMb === null ? $globalKb : min($this->maxSizeMb * 1024, $globalKb);
    }

    public function acceptLabel(): ?string
    {
        return match ($this->accept) {
            'image' => __('ledger.form_v2.files.limit_accept_image'),
            'pdf' => __('ledger.form_v2.files.limit_accept_pdf'),
            default => null,
        };
    }

    /**
     * 入力画面に出す制約の文（「画像（JPG、PNG）。1つ20MBまで、5件まで」）。設定が無ければ null。
     * 大きさは、列で決めたときだけ出す（全体の上限は、超えたときに理由として出る）。
     */
    public function constraintText(): ?string
    {
        if (! $this->hasConstraints()) {
            return null;
        }

        $limits = [];
        if ($this->maxSizeMb !== null) {
            $limits[] = __('ledger.form_v2.files.limit_size', ['size' => intdiv($this->maxSizeKb(), 1024)]);
        }
        if ($this->maxFiles !== null) {
            $limits[] = __('ledger.form_v2.files.limit_count', ['count' => $this->maxFiles]);
        }

        $parts = array_filter([$this->acceptLabel(), $limits === [] ? null : implode('、', $limits)]);

        return implode('。', $parts);
    }

    /** 契約とフォームへ渡す設定。値の無い項目も null で返す。 */
    public function settings(): array
    {
        return [
            'accept' => $this->accept,
            'max_size_mb' => $this->maxSizeMb,
            'max_files' => $this->maxFiles,
        ];
    }

    private static function positiveIntOrNull(mixed $value): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        $int = (int) $value;

        return $int >= 1 ? $int : null;
    }
}
