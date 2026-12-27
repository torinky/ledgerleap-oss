<?php

namespace App\Livewire\Ledger;

class IndexManager extends LedgerIndexComponent
{
    public function render()
    {
        return view('livewire.ledger.index-manager', $this->indexViewData())
            ->layout('layouts.appWithDrawer', ['title' => __('ledger.records_title')]);
    }
}
