<?php

namespace Tests\Feature\Livewire\Ledger\V2;

use App\Livewire\Ledger\V2\FormCreate;
use Tests\Feature\Livewire\Ledger\CreateColumnInputTypeValidationTest;
use Tests\Traits\GrantsTenantAccess;

/**
 * 旧の CreateColumnInputTypeValidationTest を、新しいフォーム（FormCreate）に向けて通す（#526 F5）。
 * 型ごとの検証、日付の既定、事前入力は、画面が替わっても同じ結果でなければならない。
 */
class FormCreateInputTypeValidationTest extends CreateColumnInputTypeValidationTest
{
    use GrantsTenantAccess;

    protected function setUp(): void
    {
        parent::setUp();
        $this->allowTenantAccess($this->getTenant());
    }

    protected function formClass(): string
    {
        return FormCreate::class;
    }
}
