<?php

namespace Tests\Feature\Livewire\Ledger\V2;

use App\Enums\FolderPermissionType;
use App\Livewire\Ledger\LedgerHistoryManager;
use App\Livewire\Ledger\RelatedLedgers;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\Ledger\RecordBody;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 記録の詳細（全画面）の道具の帯と本文の表示レベル（#636 S1）。
 *
 * - 表示レベル 1、2、3 が混ざった台帳（営業日報の形）で、各レベルの項目の数と隠した数が合う
 * - 値の無い項目は全画面と行の展開で出し、読むドロワーでは出さない
 * - 閉じた区切りの記憶の鍵は、テナントと台帳の定義ごと（別のテナントの同じ番号の定義と混ざらない）
 * - 履歴と関連レコードは、全画面では道具の帯の選びに従い、旧の画面では今までどおり自分の選びで動く
 * - 閲覧の権限が無い利用者には、帯も本文も出さない
 */
class ShowV2ToolsTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private Ledger $ledger;

    private LedgerDefine $define;

    private User $reader;

    private User $outsider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();

        Permission::findOrCreate('view_ledgers', 'web');
        $readerRole = Role::findOrCreate('show-v2-tools-reader', 'web');
        $readerRole->givePermissionTo('view_ledgers');
        $outsiderRole = Role::findOrCreate('show-v2-tools-outsider', 'web');
        $outsiderRole->givePermissionTo('view_ledgers');
        $this->reader = User::factory()->create()->assignRole($readerRole);
        $this->outsider = User::factory()->create()->assignRole($outsiderRole);

        // 営業日報の形: 表示レベル 1 が 2 項目、2 が 2 項目（1 つは空）、3 が 2 項目（1 つは空）。
        $columns = [
            ['id' => 0, 'name' => '顧客名', 'type' => 'text', 'order' => 1, 'display_level' => 1, 'group' => '基本', 'options' => []],
            ['id' => 1, 'name' => '訪問日', 'type' => 'text', 'order' => 2, 'display_level' => 1, 'group' => '基本', 'options' => []],
            ['id' => 2, 'name' => '訪問目的', 'type' => 'text', 'order' => 3, 'display_level' => 2, 'group' => '商談', 'options' => []],
            ['id' => 3, 'name' => '同行者', 'type' => 'text', 'order' => 4, 'display_level' => 2, 'group' => '商談', 'options' => []],
            ['id' => 4, 'name' => '商談内容', 'type' => 'text', 'order' => 5, 'display_level' => 3, 'group' => 'メモ', 'options' => []],
            ['id' => 5, 'name' => '引継ぎ', 'type' => 'text', 'order' => 6, 'display_level' => 3, 'group' => 'メモ', 'options' => []],
        ];

        $this->tenant->run(function () use ($readerRole, $outsiderRole, $columns) {
            $folder = Folder::factory()->create();
            $otherFolder = Folder::factory()->create();
            RoleFolderPermission::create([
                'role_id' => $outsiderRole->id, 'folder_id' => $otherFolder->id,
                'permission' => FolderPermissionType::READ, 'modifier_id' => $this->outsider->id,
            ]);
            $this->define = LedgerDefine::factory()->create(['folder_id' => $folder->id, 'column_define' => $columns]);
            $this->ledger = Ledger::factory()->create([
                'ledger_define_id' => $this->define->id,
                'content' => ['A社', '2026-11-01', '提案', null, '長めの内容', null],
                'version' => 2,
            ]);
            LedgerDiff::factory()->create([
                'ledger_id' => $this->ledger->id, 'creator_id' => $this->reader->id, 'modifier_id' => $this->reader->id,
                'content' => ['A社', '2026-11-01', '提案', null, '旧', null], 'column_define' => $columns, 'version' => 1,
            ]);
            LedgerDiff::factory()->create([
                'ledger_id' => $this->ledger->id, 'creator_id' => $this->reader->id, 'modifier_id' => $this->reader->id,
                'content' => ['A社', '2026-11-01', '提案', null, '長めの内容', null], 'column_define' => $columns, 'version' => 2,
            ]);
            RoleFolderPermission::create([
                'role_id' => $readerRole->id, 'folder_id' => $folder->id,
                'permission' => FolderPermissionType::READ, 'modifier_id' => $this->reader->id,
            ]);
        });

        app(UserService::class)->flushAllUserPermissionsCache();
        app(TenantAccessService::class)->clearAllCache();
    }

    private function renderBody(string $variant, ?string $tenantId = null): string
    {
        return $this->tenant->run(function () use ($variant, $tenantId) {
            $body = app(RecordBody::class)->forRecord($this->ledger->fresh(), $variant);
            if ($tenantId !== null) {
                $body['tenantId'] = $tenantId;
            }

            return view('components.ledger-v2.record-body', [
                'body' => $body, 'variant' => $variant, 'level' => 3, 'tenantId' => (string) $this->tenant->id,
            ])->render();
        });
    }

    #[Test]
    public function every_level_has_its_field_count_and_the_hidden_count_matches(): void
    {
        $body = $this->tenant->run(fn () => app(RecordBody::class)->forRecord($this->ledger->fresh(), 'page'));
        $fields = collect($body['sections'])->flatMap(fn ($section) => $section['fields']);

        // 値の無い項目も出る（全項目で入力漏れを探せる）。
        $this->assertCount(6, $fields);
        $this->assertSame([1 => 2, 2 => 2, 3 => 2], $fields->countBy('level')->sortKeys()->all());
        $this->assertSame(2, $fields->where('empty', true)->count());

        // 各レベルで出る数と、隠れる数（本文の上の 1 行が言う数）。空の項目は全項目のときだけ出し、隠した数には入れない。
        $filled = $fields->where('empty', false);
        foreach ([1 => [2, 2], 2 => [3, 1], 3 => [6, 0]] as $level => [$shown, $hidden]) {
            $visible = $level === 3 ? $fields->count() : $filled->where('level', '<=', $level)->count();
            $this->assertSame($shown, $visible, "level {$level} shown");
            $this->assertSame($hidden, $filled->where('level', '>', $level)->count(), "level {$level} hidden");
        }

        $html = $this->renderBody('page');
        $this->assertSame(2, substr_count($html, 'data-ll-field-level="1"'));
        $this->assertSame(2, substr_count($html, 'data-ll-field-level="2"'));
        $this->assertSame(2, substr_count($html, 'data-ll-field-level="3"'));
        $this->assertSame(2, substr_count($html, 'data-ll-field-empty="1"'));
        // 空の項目は印（data-ll-field-empty）つきで届く。概要と詳細では JS が隠し、全項目だけで出す（applyLevel）。
        // 隠した項目の数を言う 1 行（文言の :count は JS が数えて置き換える）と、「全項目で見る」。
        $this->assertStringContainsString('data-ll-hidden-note', $html);
        $this->assertStringContainsString(__('ledger.v2_record.show_all_fields'), $html);
        // 全画面は本文の見出しの帯と要約を持たない（道具は見出しの下の帯）。
        $this->assertStringNotContainsString('data-ll-record-bar', $html);
        $this->assertStringNotContainsString('ll-record-summary', $html);
    }

    #[Test]
    public function the_reader_drawer_still_omits_empty_fields_and_the_row_keeps_them(): void
    {
        $reader = $this->renderBody('reader');
        $this->assertSame(0, substr_count($reader, 'data-ll-field-empty="1"'));
        $this->assertStringNotContainsString('data-ll-hidden-note', $reader);

        $row = $this->renderBody('row');
        $this->assertSame(2, substr_count($row, 'data-ll-field-empty="1"'));
        // 行の展開には表示レベルを出さない（2026-11-21。一覧の上の表示レベルと同じものと受け取られ、混乱した）。常に全項目。
        $this->assertStringNotContainsString('ll-rb-levels', $row);
        $this->assertStringNotContainsString('本文: 表示レベル（行の展開）', $row);
    }

    #[Test]
    public function the_closed_section_memory_key_is_scoped_by_tenant_and_define(): void
    {
        $key = 'll-rb-closed:'.$this->tenant->id.':'.$this->define->id;
        $this->assertStringContainsString('data-ll-remember-key="'.$key.'"', $this->renderBody('page'));

        // 同じ番号の定義でも、別のテナントなら別の鍵になる（記憶が混ざらない）。
        $other = $this->renderBody('page', 'other-tenant');
        $this->assertStringNotContainsString('data-ll-remember-key="'.$key.'"', $other);
        $this->assertStringContainsString('data-ll-remember-key="ll-rb-closed:other-tenant:'.$this->define->id.'"', $other);

        // 行の展開と読むドロワーは覚えない。
        $this->assertStringNotContainsString('data-ll-remember-key', $this->renderBody('row'));
        $this->assertStringNotContainsString('data-ll-remember-key', $this->renderBody('reader'));
    }

    #[Test]
    public function the_detail_page_shows_the_tool_band_above_the_tabs_and_hides_it_without_view_rights(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $url = route('ledger.show', ['tenant' => $this->tenant, 'ledgerId' => $this->ledger->id]);

        $html = $this->actingAs($this->reader)->get($url)->assertOk()->getContent();
        foreach (['詳細: 道具の面', '詳細: 道具の帯', '本文: 表示レベル', '本文: 開き方', '本文: 目次', '本文: すべてコピー', '詳細: 目次（畳んだ形）', '詳細: 使えない理由'] as $name) {
            $this->assertStringContainsString('data-m="'.$name.'"', $html, $name);
        }
        // 帯は見出しの下、種別のタブの上にある。
        $this->assertLessThan(strpos($html, 'data-m="詳細: タブ"'), strpos($html, 'data-ll-detail-tools'));
        $this->assertGreaterThan(strpos($html, 'data-m="詳細: 見出し"'), strpos($html, 'data-ll-detail-tools'));

        $denied = $this->actingAs($this->outsider)->get($url)->getContent();
        $this->assertStringNotContainsString('data-ll-detail-tools', $denied);
        $this->assertStringNotContainsString('data-ll-record-body', $denied);
        $this->assertStringNotContainsString('長めの内容', $denied);
    }

    #[Test]
    public function history_follows_the_band_in_v2_and_keeps_its_own_selector_in_the_old_screen(): void
    {
        $this->tenant->run(function () {
            // 全画面: 選びは帯が決め、届いた値で絞る。隠した変更の数を表の下で言う（列は全て表示レベル 3）。
            Livewire::actingAs($this->reader)->withoutLazyLoading()
                ->test(LedgerHistoryManager::class, ['ledgerId' => $this->ledger->id, 'v2' => true, 'displayLevel' => 1])
                ->call('comparePrevious')
                ->assertSeeHtml('data-ll-hidden-changes')
                ->dispatch('displayLevelUpdated', displayLevel: 3)
                ->assertSet('historyDisplayLevel', 3)
                ->assertDontSeeHtml('data-ll-hidden-changes');

            // 旧の画面（v2 でない）: 自分の選びを持ち、隠した変更の数は出さない。
            Livewire::actingAs($this->reader)->withoutLazyLoading()
                ->test(LedgerHistoryManager::class, ['ledgerId' => $this->ledger->id, 'displayLevel' => 1])
                ->call('comparePrevious')
                ->assertSeeHtml('wire:model.live="historyDisplayLevel"')
                ->assertDontSeeHtml('data-ll-hidden-changes');
        });
    }

    #[Test]
    public function related_records_hide_their_own_selector_when_the_band_owns_the_level(): void
    {
        $this->tenant->run(function () {
            // 全画面: 選びは帯にあり、届いた表示レベルで列を絞る。
            Livewire::actingAs($this->reader)->withoutLazyLoading()
                ->test(RelatedLedgers::class, ['ledgerId' => $this->ledger->id, 'displayLevel' => 3, 'levelControl' => false])
                ->assertSet('displayLevel', 3)
                ->assertDontSeeHtml('wire:model.live="displayLevel"')
                ->dispatch('displayLevelUpdated', displayLevel: 1)
                ->assertSet('displayLevel', 1);

            // 旧の画面（既定）: 自分の選びを持つ。
            Livewire::actingAs($this->reader)->withoutLazyLoading()
                ->test(RelatedLedgers::class, ['ledgerId' => $this->ledger->id])
                ->assertSeeHtml('wire:model.live="displayLevel"');
        });
    }
}
