<?php

namespace Tests\Unit\Services\AttachedFile;

use App\Helpers\AttachedFilePathHelper;
use App\Models\AttachedFile;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AttachedFile\VlmImageResolver;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class VlmImageResolverTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    protected User $user;

    protected LedgerDefine $ledgerDefine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->tenant = $this->getTenant();
        $this->user = User::factory()->create();

        tenancy()->initialize($this->tenant);

        $folder = Folder::factory()->create([
            'tenant_id' => $this->tenant->id,
            'creator_id' => $this->user->id,
        ]);
        $this->ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'folder_id' => $folder->id,
        ]);
    }

    private function makeAttachedFile(string $hashedBasename = 'abc.jpg'): AttachedFile
    {
        $ledger = Ledger::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'creator_id' => $this->user->id,
        ]);

        return AttachedFile::factory()->create([
            'tenant_id' => $this->tenant->id,
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $this->ledgerDefine->id,
            'column_id' => 0,
            'filename' => 'sample.pdf',
            'hashedbasename' => $hashedBasename,
            'path' => 'attachments/sample.pdf',
            'mime' => 'application/pdf',
            'vlm_markdown' => '# Invoice',
        ]);
    }

    #[Test]
    public function 保存済みの画像参照を_vlm_image_ルートへ書き換える(): void
    {
        Storage::fake('local');
        $file = $this->makeAttachedFile();

        $path = AttachedFilePathHelper::getVlmImageStoragePath(
            $file->hashedbasename,
            '63f3.jpg',
            $this->tenant->id,
        );
        Storage::disk('local')->put($path, 'fake');

        $markdown = "本文\n\n![](images/63f3.jpg)\n\n続き";

        $result = app(VlmImageResolver::class)->resolve($markdown, $file, $this->tenant->id);

        $this->assertStringNotContainsString('images/63f3.jpg', $result);
        $this->assertStringContainsString('/vlm-image/63f3.jpg', $result);
        $this->assertStringContainsString('63f3.jpg', $result);
        $this->assertStringContainsString('本文', $result);
        $this->assertStringContainsString('続き', $result);
    }

    #[Test]
    public function 保存されていない画像参照は_alt_ごと除去する(): void
    {
        Storage::fake('local');
        $file = $this->makeAttachedFile();

        $markdown = "本文\n\n![img alt](images/missing.jpg)\n\n続き";

        $result = app(VlmImageResolver::class)->resolve($markdown, $file, $this->tenant->id);

        $this->assertStringNotContainsString('images/missing.jpg', $result);
        $this->assertStringNotContainsString('img alt', $result);
        $this->assertStringContainsString('本文', $result);
        $this->assertStringContainsString('続き', $result);
    }

    #[Test]
    public function 画像参照が無い_markdown_はそのまま返す(): void
    {
        Storage::fake('local');
        $file = $this->makeAttachedFile();

        $markdown = '## 見出し'."\n\n".'本文';

        $this->assertSame($markdown, app(VlmImageResolver::class)->resolve($markdown, $file, $this->tenant->id));
    }

    #[Test]
    public function 生成される_ルート_ur_l_はルートの_where_と形状が整合する(): void
    {
        Storage::fake('local');
        $file = $this->makeAttachedFile();

        $path = AttachedFilePathHelper::getVlmImageStoragePath(
            $file->hashedbasename,
            '63f3.jpg',
            $this->tenant->id,
        );
        Storage::disk('local')->put($path, 'fake');

        $result = app(VlmImageResolver::class)->resolve('![](images/63f3.jpg)', $file, $this->tenant->id);

        // ルート where(name, [A-Za-z0-9._-]+) に必ず一致する位置へ画像名が置かれる。
        $this->assertMatchesRegularExpression(
            '#/files/[0-9]+/vlm-image/[A-Za-z0-9._-]+(?:\.[A-Za-z0-9]+)?\)$#',
            $result
        );
    }

    #[Test]
    public function null_と空文字はそのまま返す(): void
    {
        Storage::fake('local');
        $file = $this->makeAttachedFile();

        $resolver = app(VlmImageResolver::class);

        $this->assertNull($resolver->resolve(null, $file, $this->tenant->id));
        $this->assertSame('', $resolver->resolve('', $file, $this->tenant->id));
    }
}
