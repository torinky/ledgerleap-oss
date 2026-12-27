<?php

namespace Database\Factories;

use App\Enums\LedgerImportAttachmentStatus;
use App\Models\LedgerImportAttachment;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LedgerImportAttachment>
 */
class LedgerImportAttachmentFactory extends Factory
{
    protected $model = LedgerImportAttachment::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $tenant = tenancy()->initialized ? tenancy()->tenant : Tenant::factory()->create();

        return [
            'tenant_id' => $tenant?->id,
            'ledger_import_id' => 1,
            'ledger_id' => 1,
            'column_id' => 1,
            'filename' => $this->faker->word().'.pdf',
            'status' => LedgerImportAttachmentStatus::PENDING,
            'attached_file_id' => 0,
            'source_attached_file_id' => 0,
            'hashedbasename' => '',
        ];
    }
}
