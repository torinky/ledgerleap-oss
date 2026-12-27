<?php

namespace Tests\Feature\Livewire\Ledger\V2;

use App\Enums\FolderPermissionType;
use App\Livewire\Ledger\V2\RelatedLedgers;
use App\Livewire\Ledger\V2\RelatedPanel;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\Ledger\RelatedLedgerService;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tests\Traits\DatabaseMigrationsOnce;

/**
 * #676 U4: 関連レコードの画面（詳細のタブと右のパネル）。
 * 探し方の帯と注記、並びの切り替え、回数の枠を 1 回の表示で 1 回だけ使うこと、件数を 1 回だけ数えること、所属外では読めない側を出さないこと、件数のシートに単位 1 を出さないこと。
 * 件数は Groonga で数えるので DatabaseMigrationsOnce を使う。
 */
#[Group('database-migrations')]
class RelatedDiscoveryU4Test extends TestCase
{
    use DatabaseMigrationsOnce;

    protected bool $fakeQueue = true;

    private User $user;

    private LedgerDefine $define;

    private LedgerDefine $hiddenDefine;

    protected function getTablesToTruncateForMigrationsOnce(): array
    {
        return ['ledgers', 'ledger_chunks', 'attached_files', 'activity_log', 'taggables', 'tags', 'role_folder_permissions', 'folders', 'ledger_defines', 'ledger_identity_values', 'ledger_identity_terms'];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDatabaseMigrationsOnce();
        config(['rag.enabled' => false]);
        Cache::flush();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'view_ledgers']));
        $role = Role::firstOrCreate(['name' => 'u4_reader']);
        $this->user->assignRole($role);
        app(UserService::class)->clearUserPermissionsCache($this->user);
        RateLimiter::clear('identity-rows:human:'.$this->user->id);

        $readable = Folder::factory()->create(['creator_id' => $this->user->id, 'modifier_id' => $this->user->id]);
        RoleFolderPermission::create(['role_id' => $role->id, 'folder_id' => $readable->id, 'permission' => FolderPermissionType::READ->value, 'modifier_id' => $this->user->id]);
        $hidden = Folder::factory()->create(['creator_id' => $this->user->id, 'modifier_id' => $this->user->id]);

        $this->define = $this->makeDefine($readable, false);
        $this->hiddenDefine = $this->makeDefine($hidden, true);
    }

    protected function tearDown(): void
    {
        $this->tearDownDatabaseMigrationsOnce();
        parent::tearDown();
    }

    /** 列: 0 管理番号（自動採番）、1 題、2 取引先（印は引数）、3 本文、4 備考（印なし）。 */
    private function makeDefine(Folder $folder, bool $markPartner): LedgerDefine
    {
        return LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'column_define' => [
                ['id' => 0, 'name' => '管理番号', 'type' => 'auto_number', 'order' => 1, 'options' => ['prefix' => 'EQ-', 'digits' => 3, 'revision' => ''], 'display_level' => 1],
                ['id' => 1, 'name' => '題', 'type' => 'text', 'order' => 2, 'options' => [], 'display_level' => 1],
                ['id' => 2, 'name' => '取引先', 'type' => 'text', 'order' => 3, 'options' => [], 'display_level' => 2, 'disclose_identity' => $markPartner],
                ['id' => 3, 'name' => '本文', 'type' => 'textarea', 'order' => 4, 'options' => [], 'display_level' => 3],
                ['id' => 4, 'name' => '備考', 'type' => 'text', 'order' => 5, 'options' => [], 'display_level' => 3],
            ],
        ]);
    }

    private function ledger(array $content, ?LedgerDefine $define = null): Ledger
    {
        $content += [0 => '', 1 => '', 2 => '', 3 => '', 4 => ''];
        ksort($content);

        return Ledger::factory()->create([
            'ledger_define_id' => ($define ?? $this->define)->id,
            'content' => $content,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);
    }

    private function tab(Ledger $source)
    {
        return Livewire::withoutLazyLoading()->test(RelatedLedgers::class, ['ledgerId' => $source->id]);
    }

    private function attempts(): int
    {
        return RateLimiter::attempts('identity-rows:human:'.$this->user->id);
    }

    #[Test]
    public function 探し方の帯と注記は_番号あり_番号なし_語だけ_手がかりなしで出し分ける(): void
    {
        // 番号あり: 手がかりの札に番号が出て、注記は無い
        $c = $this->tab($this->ledger([0 => 'EQ-001', 1 => '起点', 2 => '山田製作所']));
        $c->assertSee('data-ll-clue="num"', false)->assertSee('data-ll-clue="name"', false)
            ->assertDontSee('data-ll-related-note', false);

        // 番号なし（名前はある）
        $c = $this->tab($this->ledger([1 => '起点', 2 => '山田製作所']));
        $c->assertDontSee('data-ll-clue="num"', false)->assertSee('data-ll-clue="name"', false)
            ->assertSee(__('ledger.v2_related.note_no_number'));

        // 語だけ（番号も名前も無い）
        $c = $this->tab($this->ledger([3 => '軸受と潤滑油の交換を依頼した']));
        $c->assertDontSee('data-ll-clue="num"', false)->assertDontSee('data-ll-clue="name"', false)->assertSee('data-ll-clue="word"', false)
            ->assertSee(__('ledger.v2_related.note_few'));

        // 手がかりなし: 注記と、探せなかった文。トグルと並びは押せない
        $c = $this->tab($this->ledger([]));
        $c->assertSee(__('ledger.v2_related.note_none'))->assertSee(__('ledger.v2_related.no_clues'))
            ->assertSeeHtml('data-ll-related-state="unavailable"');
        $c->assertSeeHtml('data-ll-related-toggle="identifier"');
        $this->assertMatchesRegularExpression('/data-ll-related-toggle="identifier"[^>]*disabled|disabled[^>]*data-ll-related-toggle="identifier"/', $c->html());
        $this->assertMatchesRegularExpression('/disabled[^>]*data-ll-related-order-btn="recent"|data-ll-related-order-btn="recent"[^>]*disabled/', $c->html());
    }

    #[Test]
    public function 当たった手がかりの札が_関連の理由に出て_パネルの行にも出る(): void
    {
        $source = $this->ledger([0 => 'EQ-001', 1 => '起点', 2 => '山田製作所']);
        $this->ledger([0 => 'EQ-001', 1 => '同じ番号の記録', 2 => '山田製作所']);

        $html = $this->tab($source)->set('displayLevel', 3)->html();
        $this->assertStringContainsString('data-ll-reason="num"', $html);
        $this->assertStringContainsString('EQ-001', $html);

        $panel = Livewire::withoutLazyLoading()->test(RelatedPanel::class)->call('open', $source->id);
        $panel->assertSeeHtml('data-ll-relpanel-item')->assertSeeHtml('data-ll-reason="num"');
    }

    #[Test]
    public function 並びを切り替えると_discoverにrecentが渡る(): void
    {
        $source = $this->ledger([0 => 'EQ-001', 1 => '起点']);
        $orders = [];
        $real = app(RelatedLedgerService::class);
        $spy = \Mockery::mock($real);
        $spy->shouldReceive('discover')->andReturnUsing(function (...$args) use (&$orders, $real) {
            $orders[] = $args[5] ?? 'relevance';

            return $real->discover(...$args);
        });
        $this->app->instance(RelatedLedgerService::class, $spy);

        $c = $this->tab($source);
        $this->assertSame('relevance', end($orders));
        $c->set('order', 'recent')->assertSet('order', 'recent');
        $this->assertSame('recent', end($orders));
        $c->set('order', 'でたらめ')->assertSet('order', 'relevance');
        $c->assertSee('aria-pressed="true"', false);
    }

    #[Test]
    public function 開くとき回数の枠を1回だけ使い_件数の読み込みを2回呼んでも2回目は数えない(): void
    {
        $source = $this->ledger([0 => 'EQ-001', 1 => '起点', 2 => '山田製作所', 3 => 'x']);
        $this->ledger([1 => '読めない', 2 => '山田製作所', 3 => 'y'], $this->hiddenDefine);

        $c = $this->tab($source);
        $this->assertSame(1, $this->attempts(), '開くときの 1 回');
        $c->assertSeeHtml('data-ll-related-counts-pending');

        $c->call('loadUnreadableCounts');
        $this->assertSame(1, $this->attempts(), '件数の読み込みは、開くときに使った枠を引き継ぐ');
        $c->assertDontSeeHtml('data-ll-related-counts-pending')->assertSeeHtml('data-ll-related-count-row');

        // 覚えた結果を捨てる（回数の記録も消える）。2 回目の呼び出しが数え直せば、枠を使って 1 になる
        Cache::flush();
        $c->call('loadUnreadableCounts');
        $this->assertSame(0, $this->attempts(), '2 回目は数えない');
        // 描き直しは覚えた結果だけを読む。無ければ数え直さず、もう一度読み込むを出す
        $c->assertSeeHtml('data-ll-related-counts-reload')->assertSeeHtml('data-ll-identity-expired');
        $this->assertSame(0, $this->attempts());

        $c->call('reloadUnreadableCounts');
        $this->assertSame(1, $this->attempts(), 'もう一度読み込むときだけ、枠を新しく使う');
        $c->assertSeeHtml('data-ll-related-count-row');
    }

    #[Test]
    public function 所属していないテナントの記録では_識別の行も件数も出ない(): void
    {
        $source = $this->ledger([0 => 'EQ-001', 1 => '起点', 2 => '山田製作所', 3 => 'x']);
        $this->ledger([1 => '読めない', 2 => '山田製作所', 3 => 'y'], $this->hiddenDefine);
        $this->mock(TenantAccessService::class, fn ($m) => $m->shouldReceive('getAccessibleTenants')->andReturn(collect()));

        $c = $this->tab($source);
        $c->call('loadUnreadableCounts');

        $this->assertSame(0, $this->attempts());
        $c->assertDontSeeHtml('data-ll-related-locked')->assertDontSeeHtml('data-ll-related-counts-pending')->assertDontSee('読めない');
    }

    #[Test]
    public function 件数のシートには_台帳とフォルダーの単位だけが出て_記録の作成者の単位1は出ない(): void
    {
        $source = $this->ledger([0 => 'EQ-001', 1 => '起点', 2 => '山田製作所', 3 => 'x']);
        // 取引先は印の列。備考（印なし）に社名がある記録は、行にならず件数だけになる
        $this->ledger([1 => '備考に社名', 2 => '別会社', 3 => 'z', 4 => '山田製作所'], $this->hiddenDefine);

        $c = $this->tab($source);
        $c->call('loadUnreadableCounts');
        $html = $c->html();

        $this->assertStringContainsString('data-ll-contact-count', $html);
        $this->assertStringNotContainsString('data-ll-contact-row', $html, '識別の行は無い');
        $sheet = substr($html, strpos($html, 'data-ll-contact-count'));
        $this->assertStringContainsString('data-ll-owner-unit="define"', $sheet);
        $this->assertStringContainsString('data-ll-owner-unit="folder"', $sheet);
        $this->assertStringNotContainsString('data-ll-owner-unit="record"', $sheet);
    }

    #[Test]
    public function 右のパネルも_同じ帯と読めない側を出し_開くとき1回だけ枠を使う(): void
    {
        $source = $this->ledger([0 => 'EQ-001', 1 => '起点', 2 => '山田製作所', 3 => 'x']);
        $this->ledger([1 => '読めない', 2 => '山田製作所', 3 => 'y'], $this->hiddenDefine);

        $c = Livewire::withoutLazyLoading()->test(RelatedPanel::class)->call('open', $source->id);

        $this->assertSame(1, $this->attempts());
        $c->assertSeeHtml('data-ll-related-tools')->assertSeeHtml('data-ll-clue="num"')->assertSeeHtml('data-ll-related-disclosed')
            ->assertSeeHtml('data-ll-related-counts-pending');
        $c->call('loadUnreadableCounts')->call('loadUnreadableCounts');
        $this->assertSame(1, $this->attempts());
        $c->call('toggleWeak')->assertSet('showWeak', true);
    }

    #[Test]
    public function 右のパネルも_所属していないテナントの記録では_識別の行も件数も出さず_枠を使わない(): void
    {
        $source = $this->ledger([0 => 'EQ-001', 1 => '起点', 2 => '山田製作所', 3 => 'x']);
        $this->ledger([1 => '読めない', 2 => '山田製作所', 3 => 'y'], $this->hiddenDefine);
        $this->mock(TenantAccessService::class, fn ($m) => $m->shouldReceive('getAccessibleTenants')->andReturn(collect()));

        $c = Livewire::withoutLazyLoading()->test(RelatedPanel::class)->call('open', $source->id);
        $c->call('loadUnreadableCounts');

        $this->assertSame(0, $this->attempts());
        $c->assertDontSeeHtml('data-ll-related-locked')->assertDontSeeHtml('data-ll-related-counts-pending')->assertDontSee('読めない');
    }

    #[Test]
    public function 回数の枠と件数の済みと記録とテナントは_画面から書き換えられない(): void
    {
        $source = $this->ledger([0 => 'EQ-001', 1 => '起点', 2 => '山田製作所', 3 => 'x']);
        $other = $this->ledger([0 => 'EQ-002', 1 => '別の記録', 3 => 'y']);

        $tab = $this->tab($source);
        $panel = Livewire::withoutLazyLoading()->test(RelatedPanel::class)->call('open', $source->id);
        $cases = [
            [$tab, 'quotaPaid', false], [$tab, 'quotaDenied', false], [$tab, 'countsLoaded', false], [$tab, 'ledgerId', $other->id], [$tab, 'tenantId', 'other-tenant'],
            [$panel, 'quotaPaid', false], [$panel, 'quotaDenied', false], [$panel, 'countsLoaded', false], [$panel, 'ledgerId', $other->id], [$panel, 'tenantId', 'other-tenant'],
        ];
        foreach ($cases as [$component, $property, $value]) {
            try {
                $component->set($property, $value);
                $this->fail($property.' を画面から書き換えられた');
            } catch (CannotUpdateLockedPropertyException) {
                $this->addToAssertionCount(1);
            }
        }
        // 拒んだあとも、開いた記録と使った枠はサーバの値のまま
        $tab->assertSet('ledgerId', $source->id)->assertSet('quotaPaid', true);
        $panel->assertSet('ledgerId', $source->id)->assertSet('quotaPaid', true);
    }
}
