<?php

namespace Tests\Feature\Http;

use App\Enums\AttachedFileStatus;
use App\Models\AttachedFile;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

class AttachedFileDownloadVlmTableFormatTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    private const TABLE_HTML = '<table><tr><td colspan="2">合計</td><td>1,000</td></tr><tr><td>a</td><td>b</td><td>c</td></tr></table>';

    protected Tenant $tenant;

    protected User $user;

    protected AttachedFile $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();
        tenancy()->initialize($this->tenant);

        $this->user = User::factory()->create();
        $define = LedgerDefine::factory()->create();
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $define->id,
            'tenant_id' => $this->tenant->id,
        ]);

        $this->file = AttachedFile::factory()->create([
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $define->id,
            'status' => AttachedFileStatus::COMPLETED->value,
            'finalized_source' => 'vlm',
            'vlm_markdown' => self::TABLE_HTML,
            'vlm_processed_at' => now(),
        ]);

        $this->grantTenantAccess($this->user, $this->tenant);

        Gate::before(fn () => true);
        $this->actingAs($this->user);
    }

    private function url(array $query = []): string
    {
        return route('file.download-vlm', array_merge([
            'tenant' => $this->tenant->id,
            'attachedFile' => $this->file->id,
            'format' => 'markdown',
        ], $query));
    }

    #[Test]
    public function 既定ではパイプ記法で落ちる(): void
    {
        $response = $this->get($this->url());

        $response->assertOk();
        $this->assertStringContainsString('| 合計 | < | 1,000 |', $response->getContent());
        $this->assertStringNotContainsString('<table>', $response->getContent());
    }

    #[Test]
    public function table_html_を指定すると元の_html_で落ちる(): void
    {
        $response = $this->get($this->url(['table' => 'html']));

        $response->assertOk();
        $this->assertStringContainsString('<table>', $response->getContent());
    }

    #[Test]
    public function 未知の値はパイプ記法に丸められる(): void
    {
        $response = $this->get($this->url(['table' => 'xml']));

        $response->assertOk();
        $this->assertStringNotContainsString('<table>', $response->getContent());
    }
}
