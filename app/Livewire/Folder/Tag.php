<?php

namespace App\Livewire\Folder;

use App\Livewire\BaseLivewireComponent;

class Tag extends BaseLivewireComponent
{
    public $folderId;

    public function render()
    {
        return view('livewire.folder.tag');
    }
}
