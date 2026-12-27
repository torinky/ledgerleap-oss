<?php

namespace App\Livewire\Ledger\V2;

use App\Livewire\Ledger\ModifyColumn;
use App\Livewire\Ledger\V2\Concerns\RendersLedgerForm;
use App\Models\Ledger;
use App\Policies\LedgerDefinePolicy;
use Illuminate\Contracts\View\View;

/**
 * 台帳フォーム再設計（#521）の新しい編集フォーム。単独画面とシートの両方で使う。
 *
 * ModifyColumn::mount() が見るのは閲覧の権限（ledgerView）だけで、編集の権限（update）は
 * 本番では UpdateController::edit() が見ている。シートは Livewire の更新から直接 mount されるので、
 * テナントへの所属と編集の権限を mount で確かめる（計画 §6.2、§11）。
 */
class FormEdit extends ModifyColumn
{
    use RendersLedgerForm;

    public function mount(int $ledgerId, LedgerDefinePolicy $ledgerDefinePolicy, array $prefillParams = [], bool $inSheet = false, ?string $expectedTenantId = null): void
    {
        $ledger = Ledger::withoutTenancy()->where('ledgers.id', $ledgerId)->firstOrFail();
        $this->assertTenantAccess((string) $ledger->tenant_id, $expectedTenantId);
        abort_if(auth()->user()->cannot('update', $ledger), 403);

        parent::mount($ledgerId, $ledgerDefinePolicy, $prefillParams);
        $this->initForm($inSheet);
    }

    public function updated($propertyName): void
    {
        $hadError = isset($this->validationErrors[$propertyName]);
        parent::updated($propertyName);
        $this->skipRenderIfQuiet($propertyName, $hadError);
    }

    public function render(): View
    {
        foreach ($this->ledgerDefineRecord->column_define as $column) {
            $this->updateContentStatusLabel($column);
        }

        return $this->renderForm('edit');
    }
}
