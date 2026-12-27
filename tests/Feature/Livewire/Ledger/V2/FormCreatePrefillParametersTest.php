<?php

namespace Tests\Feature\Livewire\Ledger\V2;

use App\Livewire\Ledger\V2\FormCreate;
use Tests\Feature\Livewire\Ledger\PrefillParametersTest;
use Tests\Traits\GrantsTenantAccess;

/**
 * 旧の PrefillParametersTest を、新しいフォーム（FormCreate）に向けて通す（#526 F5）。
 * 型ごとの検証、日付の既定、事前入力は、画面が替わっても同じ結果でなければならない。
 */
class FormCreatePrefillParametersTest extends PrefillParametersTest
{
    use GrantsTenantAccess;

    protected function setUp(): void
    {
        parent::setUp();
        $this->allowTenantAccess($this->getTenant());
    }

    /** 新しいフォームは、チェックボックスの値を選んだ表示名の並びに直して持つ（#564）。 */
    protected function expectedCheckboxContent(array $labels): array
    {
        return array_values($labels);
    }

    protected function formClass(): string
    {
        return FormCreate::class;
    }
}
