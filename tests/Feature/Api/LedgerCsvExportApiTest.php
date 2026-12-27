<?php

use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Stancl\Tenancy\Facades\Tenancy;
use Tests\Traits\GrantsTenantAccess;

uses(GrantsTenantAccess::class);

beforeEach(function () {
    config(['tenancy.central_domains' => ['127.0.0.1']]);
    $this->tenant = Tenant::create();
    $this->tenant->domains()->create(['domain' => 'localhost']);
    Tenancy::initialize($this->tenant);
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->user = User::factory()->create();
    $this->token = $this->user->createToken('test-token')->plainTextToken;
    $this->grantTenantAccess($this->user, $this->tenant);
});

// 旧 `GET /api/ledger/{ledgerDefineId}/download-excel-csv` はフォルダ権限を確かめずに
// 読めないフォルダの台帳を CSV で返していた（Issue #469）。呼び出し元が無いため口ごと削除した。
// CSV 出力は Web の `Livewire\Ledger\Export` と `LedgerExportDownloadController` が担う。
test('ledgers in unreadable folders cannot be exported through the removed csv api', function () {
    $unreadableFolder = Folder::factory()->for($this->tenant)->create([
        'creator_id' => $this->user->id,
        'modifier_id' => $this->user->id,
    ]);
    $define = LedgerDefine::factory()->create(['folder_id' => $unreadableFolder->id]);
    Ledger::factory()->create([
        'ledger_define_id' => $define->id,
        'content' => ['SECRET-MARKER-469', 'x'],
        'creator_id' => $this->user->id,
        'modifier_id' => $this->user->id,
    ]);

    $response = $this->withToken($this->token)
        ->get("/api/ledger/{$define->id}/download-excel-csv");

    $response->assertNotFound();
    expect((string) $response->getContent())->not->toContain('SECRET-MARKER-469');
});
