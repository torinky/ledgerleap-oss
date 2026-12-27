<?php

namespace Tests\Feature\Livewire\Ledger;

use App\Livewire\Ledger\IndexManager;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\DatabaseMigrationsOnce;

/**
 * タグとキーワードを併用したときの絞り込み（Issue #419）。
 *
 * 既存のテストはタグ単独（`IndexManagerIntegrationTest::it_filters_by_tag_only_from_query_string`）
 * しか見ておらず、併用の積が壊れても気づけなかった。
 *
 * 注意: `Livewire::withoutLazyLoading()` は `Livewire::test()` の呼び出しごとに指定する。
 * 一度しか呼ばないと 2 回目以降は遅延読み込みのプレースホルダしか描画されず、
 * レコードが常に 0 件になる（2026-08-18 の調査で実際に誤った結論に至った）。
 */
#[Group('database-migrations')]
class IndexManagerTagKeywordTest extends TestCase
{
    use DatabaseMigrationsOnce;

    protected bool $tenancy = true;

    private User $user;

    private Folder $root;

    private Folder $sub;

    protected function setUp(): void
    {
        parent::setUp();

        // LedgerObserver が Embedding コンテナへジョブを投げる。全文検索の責務外なので止める
        // （`test-external-dependency-isolation`）。
        Queue::fake();

        $this->setUpDatabaseMigrationsOnce();

        $this->tenant = static::$sharedTenantForMigrationsOnce;

        $this->user = User::factory()->create();
        Permission::firstOrCreate(['name' => 'ledgerView', 'guard_name' => 'web']);
        $this->user->givePermissionTo('ledgerView');
        Permission::firstOrCreate(['name' => 'view_ledger_defines', 'guard_name' => 'web']);
        $this->user->givePermissionTo('view_ledger_defines');

        $this->root = Folder::factory()->create(['parent_id' => null, 'title' => 'Root']);
        $this->sub = Folder::factory()->create(['parent_id' => $this->root->id, 'title' => 'Sub']);

        $this->be($this->user);
    }

    protected function tearDown(): void
    {
        $this->tearDownDatabaseMigrationsOnce();
        parent::tearDown();
    }

    private function define(string $title, ?string $tagName = null, ?Folder $folder = null): LedgerDefine
    {
        $define = LedgerDefine::factory()->create([
            'folder_id' => ($folder ?? $this->sub)->id,
            'title' => $title,
            'column_define' => [
                ['id' => 0, 'name' => 'Name', 'type' => 'text', 'order' => 1, 'display_level' => 1],
            ],
        ]);

        if ($tagName !== null) {
            Tag::factory()->create([
                'ledger_define_id' => $define->id,
                'folder_id' => ($folder ?? $this->sub)->id,
                'name' => $tagName,
            ]);
        }

        return $define;
    }

    private function record(LedgerDefine $define, string $body): void
    {
        Ledger::factory()->create([
            'ledger_define_id' => $define->id,
            'content' => $define->normalizeByColumnDefine([0 => $body]),
        ]);
    }

    /**
     * 検索してヒットしたレコードの目印を返す。
     *
     * @return array<int, string>
     */
    private function search(string $query, bool $partialMatch = false): array
    {
        tenancy()->initialize($this->tenant);
        Livewire::withoutLazyLoading();

        $html = Livewire::withQueryParams([
            'q' => $query,
            'cf' => $this->root->id,
            'sp' => $partialMatch,
        ])->test(IndexManager::class)->html();

        return array_values(array_filter(
            ['Alphamark', 'Betamark', 'Gammamark', 'Deltamark'],
            fn (string $mark) => str_contains($html, $mark)
        ));
    }

    #[Test]
    public function タグとキーワードは積になる(): void
    {
        $this->record($this->define('AlphaLedger', 'urgent'), 'Zzkeyword Alphamark');
        $this->record($this->define('BetaLedger', 'urgent'), 'Otherword Betamark');
        $this->record($this->define('GammaLedger'), 'Zzkeyword Gammamark');

        sleep(1);

        $this->assertSame(['Alphamark'], $this->search('#urgent Zzkeyword'));
        $this->assertSame(['Betamark'], $this->search('#urgent Otherword'));
        $this->assertSame([], $this->search('#nosuchtag Zzkeyword'));
    }

    #[Test]
    public function タグを外すとキーワードだけの結果に戻る(): void
    {
        $this->record($this->define('AlphaLedger', 'urgent'), 'Zzkeyword Alphamark');
        $this->record($this->define('GammaLedger'), 'Zzkeyword Gammamark');

        sleep(1);

        $this->assertSame(['Alphamark'], $this->search('#urgent Zzkeyword'));
        $this->assertSame(['Alphamark', 'Gammamark'], $this->search('Zzkeyword'));
    }

    #[Test]
    public function 完全一致では名前の一部が同じフォルダのレコードが混ざらない(): void
    {
        $this->record($this->define('AlphaLedger', 'urgent'), 'Zzkeyword Alphamark');
        $named = Folder::factory()->create(['parent_id' => $this->root->id, 'title' => 'Urgentcase']);
        $this->record($this->define('DeltaLedger', null, $named), 'Zzkeyword Deltamark');

        sleep(1);

        $this->assertSame(['Alphamark'], $this->search('#urgent Zzkeyword'));
        $this->assertSame(['Alphamark', 'Deltamark'], $this->search('#urgent Zzkeyword', true));
    }

    #[Test]
    public function 空白を含む台帳の枠組み名は引用符で指せる(): void
    {
        $this->record($this->define('[DEMO] 営業日報'), 'Zzkeyword Alphamark');
        $this->record($this->define('GammaLedger'), 'Zzkeyword Gammamark');

        sleep(1);

        $this->assertSame(['Alphamark'], $this->search('#"[DEMO] 営業日報" Zzkeyword'));
    }
}
