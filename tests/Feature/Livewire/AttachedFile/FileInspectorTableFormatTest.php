<?php

namespace Tests\Feature\Livewire\AttachedFile;

use App\Livewire\AttachedFile\FileInspector;
use App\Models\AttachedFile;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class FileInspectorTableFormatTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private const TABLE_HTML = '<table><tr><td colspan="2">合計</td><td>1,000</td></tr><tr><td>a</td><td>b</td><td>c</td></tr></table>';

    protected Tenant $tenant;

    protected User $user;

    protected AttachedFile $file;

    protected LedgerDefine $define;

    protected Ledger $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();
        tenancy()->initialize($this->tenant);

        $this->user = User::factory()->create();
        $this->define = LedgerDefine::factory()->create();
        $this->ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'tenant_id' => $this->tenant->id,
        ]);

        $this->file = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->define->id,
            'status' => 'finalized_by_vlm',
            'finalized_source' => 'vlm',
            'vlm_markdown' => "## 請求書\n\n".self::TABLE_HTML,
            'vlm_processed_at' => now(),
        ]);

        Gate::before(fn () => true);
        $this->actingAs($this->user);
    }

    #[Test]
    public function 既定の表記はパイプ記法である(): void
    {
        Livewire::test(FileInspector::class, ['fileId' => $this->file->id])
            ->assertSet('tableFormat', 'pipe');
    }

    #[Test]
    public function 原文表示の要求でパイプ記法のテキストが返る(): void
    {
        Livewire::test(FileInspector::class, ['fileId' => $this->file->id])
            ->call('switchSource', 'vlm')
            ->call('requestPreviewText', 'raw')
            ->assertDispatched('preview-text-ready', function (string $event, array $params): bool {
                return str_contains($params['text'], '| 合計 | < | 1,000 |')
                    && ! str_contains($params['text'], '<table>');
            });
    }

    #[Test]
    public function html_へ切り替えると元の_html_が返る(): void
    {
        Livewire::test(FileInspector::class, ['fileId' => $this->file->id])
            ->call('switchSource', 'vlm')
            ->call('setTableFormat', 'html')
            ->assertSet('tableFormat', 'html')
            ->assertDispatched('preview-text-ready', function (string $event, array $params): bool {
                return str_contains($params['text'], '<table>');
            });
    }

    #[Test]
    public function 未知の表記はパイプ記法に丸められる(): void
    {
        Livewire::test(FileInspector::class, ['fileId' => $this->file->id])
            ->call('setTableFormat', 'xml')
            ->assertSet('tableFormat', 'pipe');
    }

    #[Test]
    public function 別のファイルを開くと表記が既定へ戻る(): void
    {
        $otherFile = AttachedFile::factory()->create([
            'ledger_id' => $this->ledger->id,
            'ledger_define_id' => $this->define->id,
            'status' => 'finalized_by_vlm',
            'finalized_source' => 'vlm',
            'vlm_markdown' => "## 見積書\n\n".self::TABLE_HTML,
            'vlm_processed_at' => now(),
        ]);

        Livewire::test(FileInspector::class, ['fileId' => $this->file->id])
            ->call('switchSource', 'vlm')
            ->call('setTableFormat', 'html')
            ->assertSet('tableFormat', 'html')
            ->call('openInspector', ['id' => $otherFile->id])
            ->assertSet('tableFormat', 'pipe');
    }
}
