<?php

namespace Tests\Feature\Livewire\Ledger\V2;

use App\Enums\FolderPermissionType;
use App\Livewire\Ledger\V2\RelatedLedgers;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\Ledger\RelatedLedgerService;
use App\Services\RagSearchService;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 関連レコード v2（#668）。判定は旧と同じサービスを通るので、ここは手当てと見せ方を確かめる。
 * 読めない記録は開かない、ページ送りが Livewire の往復で進む（CM-R18）、件数と 0 件の文。
 */
class RelatedLedgersV2Test extends TestCase
{
    use RefreshDatabaseWithTenant;

    private User $user;

    private LedgerDefine $define;

    private Ledger $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        config(['rag.enabled' => false]);

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'view_ledgers']));
        $role = Role::firstOrCreate(['name' => 'c668_related_reader']);
        $this->user->assignRole($role);
        app(UserService::class)->clearUserPermissionsCache($this->user);

        $folder = Folder::factory()->create();
        RoleFolderPermission::create(['role_id' => $role->id, 'folder_id' => $folder->id, 'permission' => FolderPermissionType::READ->value, 'modifier_id' => $this->user->id]);

        $this->define = LedgerDefine::factory()->for($folder)->create([
            'column_define' => [new ColumnDefine(0, '管理番号', 'auto_number', 1), new ColumnDefine(1, 'タイトル', 'text', 2)],
        ]);
        $this->ledger = $this->record('EQ-668', '起点');
    }

    private function record(string $number, string $title): Ledger
    {
        return Ledger::factory()->for($this->define, 'define')->for($this->user, 'creator')->for($this->user, 'modifier')
            ->create(['content' => [0 => $number, 1 => $title]]);
    }

    private function open(?int $id = null)
    {
        return Livewire::withoutLazyLoading()->test(RelatedLedgers::class, ['ledgerId' => $id ?? $this->ledger->id]);
    }

    #[Test]
    public function 識別番号が同じ記録を_カードと件数で出す(): void
    {
        $this->record('EQ-668', '同じ番号の記録');

        $c = $this->open();

        $c->assertSee('data-ll-related-v2', false)
            ->assertSee('data-ll-related-cards', false)
            ->assertSee(__('ledger.v2_related.heading', ['name' => 'EQ-668']))
            ->assertSee(__('ledger.v2_related.section.num_value', ['value' => 'EQ-668']))
            ->assertSee(__('ledger.v2_related.readable_count', ['count' => 1]))
            ->assertSee('data-ll-clue="num"', false)
            ->assertDontSee('data-ll-related-state="zero"', false);
    }

    #[Test]
    public function 一致が無いときは_読める範囲だけを調べていると言う(): void
    {
        $this->open()->assertSee(__('ledger.v2_related.zero_title'))->assertSee(__('ledger.v2_related.zero_note'));
    }

    #[Test]
    public function ページ送りは_livewireの往復で進み_範囲の文字が変わる(): void
    {
        foreach (range(1, 22) as $i) {
            $this->record('EQ-668', "同番号 {$i}");
        }

        $c = $this->open();
        $c->assertSee(__('ledger.v2_related.range', ['from' => 1, 'to' => 20, 'total' => 22]));

        $c->call('nextPage', 'related_page')
            ->assertSee(__('ledger.v2_related.range', ['from' => 21, 'to' => 22, 'total' => 22]));

        $c->call('previousPage', 'related_page')
            ->assertSee(__('ledger.v2_related.range', ['from' => 1, 'to' => 20, 'total' => 22]));
    }

    #[Test]
    public function 読めない記録の関連は開かせない(): void
    {
        $stranger = User::factory()->create();
        $this->actingAs($stranger);

        Livewire::withoutLazyLoading()->test(RelatedLedgers::class, ['ledgerId' => $this->ledger->id])->assertForbidden();
    }

    #[Test]
    public function 読めない台帳の記録は_識別番号が同じでも一覧に出ない(): void
    {
        $otherFolder = Folder::factory()->create();
        $hiddenDefine = LedgerDefine::factory()->for($otherFolder)->create([
            'title' => '読めない台帳の枠',
            'column_define' => [new ColumnDefine(0, '管理番号', 'auto_number', 1), new ColumnDefine(1, 'タイトル', 'text', 2)],
        ]);
        Ledger::factory()->for($hiddenDefine, 'define')->for($this->user, 'creator')->for($this->user, 'modifier')
            ->create(['content' => [0 => 'EQ-668', 1 => '秘密の記録']]);

        $this->open()->assertDontSee('秘密の記録')->assertDontSee('読めない台帳の枠');
    }

    #[Test]
    public function 番号と意味の両方で当たった記録は_番号だけで当たった記録より上に来る(): void
    {
        config(['rag.enabled' => true]);
        $identifierOnly = $this->record('EQ-668', 'IDENT-ONLY-RECORD');
        $both = $this->record('EQ-668', 'BOTH-RECORD');
        $this->mock(RagSearchService::class, function ($mock) use ($both) {
            $mock->shouldReceive('searchLedgers')->andReturn([
                ['ledger_id' => $both->id, 'max_score' => 0.95, 'best_chunk_text' => '近い', 'chunk_count' => 1],
            ]);
        });

        $html = $this->open()->html();

        // 2 つの手がかりで当たった記録は、順位の足し算で上に来る。番号で当たったので番号の群にだけ入り、内容が似ている群には出ない
        $this->assertSame(1, substr_count($html, 'data-ll-relgroup="num"'));
        $this->assertStringNotContainsString('data-ll-relgroup="similar"', $html);
        $this->assertLessThan(
            strpos($html, route('ledger.show', ['tenant' => tenant()->id, 'ledgerId' => $identifierOnly->id])),
            strpos($html, route('ledger.show', ['tenant' => tenant()->id, 'ledgerId' => $both->id])),
        );
    }

    #[Test]
    public function 群の分け方は_パネルと同じ処理で_合流の並びそのものは変えない(): void
    {
        $a = $this->record('EQ-668', 'a');
        $b = $this->record('EQ-668', 'b');
        $c = $this->record('EQ-668', 'c');
        $service = app(RelatedLedgerService::class);

        $merged = $service->mergeResults(
            collect([['ledger' => $a, 'matched_keys' => []], ['ledger' => $b, 'matched_keys' => []]]),
            collect([['ledger' => $b, 'score' => 0.5], ['ledger' => $c, 'score' => 0.9]]),
        );
        // 合流の並びはスコア順（識別番号だけの一致は末尾）のまま。MCP など、ほかの呼び出し先の順は変わらない
        $this->assertSame([$c->id, $b->id, $a->id], array_map(fn ($i) => $i['ledger']->id, $merged));

        $groups = RelatedLedgerService::splitByGroup($merged);
        $this->assertSame([$b->id, $a->id], array_map(fn ($i) => $i['ledger']->id, $groups['identifiers']));
        $this->assertSame([$c->id], array_map(fn ($i) => $i['ledger']->id, $groups['semantics']));
    }

    #[Test]
    public function 開いた記録の対象は更新の往復で付け替えられない(): void
    {
        $otherFolder = Folder::factory()->create();
        $hiddenDefine = LedgerDefine::factory()->for($otherFolder)->create([
            'column_define' => [new ColumnDefine(0, '管理番号', 'auto_number', 1), new ColumnDefine(1, 'タイトル', 'text', 2)],
        ]);
        $hidden = Ledger::factory()->for($hiddenDefine, 'define')->for($this->user, 'creator')->for($this->user, 'modifier')
            ->create(['content' => [0 => 'SECRET-668', 1 => '読めない記録']]);

        $c = $this->open();

        try {
            $c->set('ledgerId', $hidden->id);
            $this->fail('ledgerId を書き換えられた');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('locked', strtolower($e->getMessage()));
        }
        $this->assertSame($this->ledger->id, $c->get('ledgerId'));
        $c->assertDontSee('SECRET-668');
    }

    #[Test]
    public function モックと同じ部位の名前が_実画面に付く(): void
    {
        $this->record('EQ-668', '同じ番号の記録');

        $html = $this->open()->html();

        foreach (['関連: 部品の枠', '関連: 見出し', '関連: 種類のカード', '関連: 探し方の帯', '関連: 探し方の切り替え', '関連: 使った値', '関連: 群', '関連: つながり', '関連: 台帳のグループ', '関連: カードの列', '関連: 表'] as $part) {
            $this->assertStringContainsString('data-m="'.$part.'"', $html, $part);
        }
    }

    #[Test]
    public function 識別番号の列が無い台帳の記録は_識別番号の群が出ない(): void
    {
        $define = LedgerDefine::factory()->for($this->define->folder)->create([
            'column_define' => [new ColumnDefine(0, 'タイトル', 'text', 1)],
        ]);
        $ledger = Ledger::factory()->for($define, 'define')->for($this->user, 'creator')->for($this->user, 'modifier')->create(['content' => [0 => '番号なし']]);

        $this->open($ledger->id)
            ->assertDontSee('data-m="関連: 台帳のグループ"', false);
    }

    #[Test]
    public function 列は詳細ページの表示レベルで変わり_つながりの列が先頭の次に付く(): void
    {
        $define = LedgerDefine::factory()->for($this->define->folder)->create([
            'column_define' => [
                new ColumnDefine(0, '管理番号', 'auto_number', 1, [], false, false, null, '', [], 1),
                new ColumnDefine(1, '概要列タイトル', 'text', 2, [], false, false, null, '', [], 1),
                new ColumnDefine(2, '詳細列メモ', 'text', 3, [], false, false, null, '', [], 2),
                new ColumnDefine(3, '全項目列備考', 'text', 4, [], false, false, null, '', [], 3),
            ],
        ]);
        Ledger::factory()->for($define, 'define')->for($this->user, 'creator')->for($this->user, 'modifier')
            ->create(['content' => [0 => 'EQ-668', 1 => 'a', 2 => 'b', 3 => 'c']]);

        $c = $this->open();
        $c->set('displayLevel', 1)->assertSee('概要列タイトル')->assertDontSee('詳細列メモ')->assertDontSee('全項目列備考');
        $c->set('displayLevel', 2)->assertSee('詳細列メモ')->assertDontSee('全項目列備考');
        $c->set('displayLevel', 3)->assertSee('全項目列備考');

        // つながりの列は、表の見出しで先頭の列（管理番号）の次に付く。並べ替えやメニューは出さない
        $html = $c->html();
        $this->assertStringContainsString(__('ledger.v2_related.reason_column'), $html);
        $thead = substr($html, strpos($html, '<thead'));
        $this->assertLessThan(strpos($thead, '概要列タイトル'), strpos($thead, __('ledger.v2_related.reason_column')));
        $this->assertLessThan(strpos($thead, __('ledger.v2_related.reason_column')), strpos($thead, '管理番号'));
        $this->assertStringNotContainsString('data-ll-sort', $html);
    }

    #[Test]
    public function 意味だけで当たった記録は_内容が似ている群に_割合を出さずに並ぶ(): void
    {
        config(['rag.enabled' => true]);
        $this->record('EQ-668', 'IDENT-ROW');
        $semantic = $this->record('EQ-999', 'SEMANTIC-ROW');
        $this->mock(RagSearchService::class, function ($mock) use ($semantic) {
            $mock->shouldReceive('searchLedgers')->andReturn([
                ['ledger_id' => $semantic->id, 'max_score' => 0.9, 'best_chunk_text' => '近い', 'chunk_count' => 1],
            ]);
        });

        $html = $this->open()->set('displayLevel', 3)->html();

        [$before, $similar] = explode('data-ll-relgroup="similar"', $html, 2);
        $this->assertStringContainsString('SEMANTIC-ROW', $similar);
        $this->assertStringNotContainsString('SEMANTIC-ROW', $before);
        $this->assertStringContainsString('IDENT-ROW', $before);
        $this->assertStringNotContainsString('90%', $html);
    }

    #[Test]
    public function 内容が似ている群は_3件だけ出し_残りはボタンで足す(): void
    {
        config(['rag.enabled' => true]);
        $similar = collect(range(1, 5))->map(fn (int $i) => $this->record('EQ-90'.$i, "SIMILAR-{$i}"));
        $this->mock(RagSearchService::class, fn ($mock) => $mock->shouldReceive('searchLedgers')->andReturn(
            $similar->map(fn (Ledger $l, int $i) => ['ledger_id' => $l->id, 'max_score' => 0.95 - $i / 100, 'best_chunk_text' => '近い', 'chunk_count' => 1])->all()
        ));

        $c = $this->open()->set('displayLevel', 3);
        $c->assertSee(__('ledger.v2_related.similar_more', ['count' => 2]))
            ->assertSee(__('ledger.v2_related.section.similar_note_part', ['count' => 3]))
            // 台帳ごとの件数は、一部しか出していないので出さない
            ->assertDontSee('data-ll-define-count', false)
            ->assertSee('SIMILAR-3')->assertDontSee('SIMILAR-4');

        $c->call('moreSimilar')->assertSee('SIMILAR-5')->assertDontSee('data-ll-related-more', false)->assertSee('data-ll-define-count', false);
    }

    #[Test]
    public function 更新の権限が無い行には_編集の入口を出さず_権限があれば出す(): void
    {
        $other = $this->record('EQ-668', '同じ番号の記録');
        $editUrl = route('ledger.edit', ['tenant' => tenant()->id, 'ledgerId' => $other->id]);

        $this->open()->set('displayLevel', 3)->assertDontSee($editUrl, false);

        $role = Role::firstOrCreate(['name' => 'c668_related_reader']);
        RoleFolderPermission::where('role_id', $role->id)->where('folder_id', $this->define->folder_id)->delete();
        RoleFolderPermission::create(['role_id' => $role->id, 'folder_id' => $this->define->folder_id, 'permission' => FolderPermissionType::WRITE->value, 'modifier_id' => $this->user->id]);
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'update_ledgers']));
        app(UserService::class)->clearUserPermissionsCache($this->user);
        app(TenantAccessService::class)->clearAllCache();

        $this->open()->set('displayLevel', 3)->assertSee($editUrl, false);
    }
}
