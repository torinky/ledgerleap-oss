<?php

namespace App\Livewire\Ledger\V2;

use App\Livewire\Ledger\CreateColumn;
use App\Livewire\Ledger\V2\Concerns\RendersLedgerForm;
use App\Models\LedgerDefine;
use App\Policies\LedgerDefinePolicy;
use App\Services\UserService;
use Illuminate\Contracts\View\View;

/**
 * 台帳フォーム再設計（#521）の新しい作成フォーム。単独画面とシートの両方で使う。
 *
 * 本番の作成画面（CreateController）は create_ledgers の権限を見てから部品を出す。
 * シートは Livewire の更新から直接 mount されるので、テナントへの所属と同じ判定を mount で行う（計画 §6.2）。
 */
class FormCreate extends CreateColumn
{
    use RendersLedgerForm;

    /**
     * 保存前の確認が開いているか（#527 の段階 2）。編集の `ModifyColumn` が持つ同名のプロパティと同じ働きで、
     * 作成にも確認を出すため、ここにも持つ。理由の欄は作成には出さない（`editReason` は使わない）。
     */
    public bool $confirmingEdit = false;

    public ?string $editReason = null;

    public function mount(int $ledgerDefineId, LedgerDefinePolicy $ledgerDefinePolicy, array $prefillParams = [], bool $inSheet = false, ?string $expectedTenantId = null): void
    {
        $define = LedgerDefine::withoutTenancy()->findOrFail($ledgerDefineId);
        $this->assertTenantAccess((string) $define->tenant_id, $expectedTenantId);
        abort_unless(app(UserService::class)->hasPermission(auth()->user(), 'create_ledgers'), 403);

        parent::mount($ledgerDefineId, $ledgerDefinePolicy, $prefillParams);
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
            if (! $column->isHidden()) {
                $this->updateContentStatusLabel($column);
            }
        }

        return $this->renderForm('create');
    }
}
