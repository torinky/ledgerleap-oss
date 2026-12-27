<?php

namespace Tests\Feature\Livewire\Ledger\V2;

use App\Livewire\Ledger\V2\FormCreate;
use App\Models\Folder;
use App\Models\LedgerDefine;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Livewire\Ledger\CreateColumnValidationTest;
use Tests\Traits\GrantsTenantAccess;

/**
 * 旧の CreateColumnValidationTest を、新しいフォーム（FormCreate）に向けて通す（#526 F5）。
 * 型ごとの検証、日付の既定、事前入力は、画面が替わっても同じ結果でなければならない。
 */
class FormCreateValidationTest extends CreateColumnValidationTest
{
    use GrantsTenantAccess;

    protected function setUp(): void
    {
        parent::setUp();
        $this->allowTenantAccess($this->getTenant());
    }

    /**
     * 旧は、エラーが解消されたときにトーストを出す。新しいフォームは出さない（#526 F5 の決定。棒と項目の下の文で示す）。
     */
    #[Test]
    public function it_dispatches_toast_notification_when_errors_are_fixed()
    {
        $folder = Folder::create(['title' => 'F', 'tenant_id' => $this->tenant->id, 'creator_id' => $this->user->id, 'modifier_id' => $this->user->id]);
        $this->assignFolderPermission($folder);
        $define = LedgerDefine::factory()->create([
            'folder_id' => $folder->id, 'tenant_id' => $this->tenant->id, 'workflow_enabled' => false,
            'column_define' => [['id' => 1, 'name' => 'Field 1', 'type' => 'text', 'order' => 1, 'required' => true]],
        ]);

        Livewire::test($this->formClass(), ['ledgerDefineId' => $define->id])
            ->set('content.1', '')
            ->assertHasErrors(['content.1'])
            ->set('content.1', 'Value 1')
            ->assertHasNoErrors()
            ->assertNotDispatched('mary-toast');
    }

    protected function formClass(): string
    {
        return FormCreate::class;
    }
}
