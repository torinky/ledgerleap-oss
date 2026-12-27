<?php

namespace Tests\Feature\LedgerListV2;

use App\Livewire\Ledger\V2\IndexManager as IndexManagerV2;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\User;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 記録の行の展開と折りたたみ（#514 S5 item5、item6。本文は #553 S1 で遅延取得へ）。
 *
 * 開閉は Alpine の状態（表の x-data の openIds）と x-show / x-collapse で持つ。
 * 本文は初回の描画では描かず、サーバが描いた空の入れ物（wire:ignore、data-ll-record-id / -version）だけを置き、
 * 行を初めて開いたときに GET ledgerV2.recordBodies で取りに行く。
 * hidden 属性で持つと、Livewire の morph がサーバ描画の hidden を戻して勝手に閉じる（2026-10-05 §6 落とし穴）。
 */
class LedgerListV2RowExpandTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private User $user;

    private Folder $folder;

    private LedgerDefine $define;

    private Ledger $record;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        Livewire::withoutLazyLoading();

        $this->user = User::factory()->create(['email' => 're.'.Str::random(8).'@example.com']);
        $root = Folder::factory()->create(['parent_id' => null]);
        $this->folder = Folder::factory()->create(['parent_id' => $root->id]);
        $this->define = LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'workflow_enabled' => false,
            'column_define' => [
                ['id' => 0, 'name' => '本文', 'type' => 'text', 'order' => 1, 'display_level' => 1],
            ],
        ]);
        $this->record = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => '記録の値'],
            'tenant_id' => $this->getTenant()->id,
        ]);
        // 版は DB の既定（1）で入る。モデルは作った値しか持たないので、描画の突き合わせの前に読み直す。
        $this->record->refresh();

        $this->actingAs($this->user);
        foreach (['view_ledger_defines', 'ledgerView', 'view_auto_links'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        $this->user->givePermissionTo(['view_ledger_defines', 'ledgerView', 'view_auto_links']);
    }

    protected function getTablesToTruncate(): array
    {
        return ['folders', 'ledgers', 'ledger_defines', 'auto_links', 'personal_access_tokens'];
    }

    private function v2(): Testable
    {
        return Livewire::withQueryParams([
            'f' => [$this->folder->id],
            'l' => [$this->define->id],
            'cf' => $this->folder->id,
        ])->test(IndexManagerV2::class, ['shape' => 'table']);
    }

    #[Test]
    public function each_row_has_a_leading_toggle_button_that_controls_its_detail_row(): void
    {
        $component = $this->v2();
        $id = $this->record->id;

        // K4: 行頭の開閉ボタンが aria-expanded と aria-controls を持ち、相手の展開部に id がある。
        $component->assertSeeHtml('ll-row-toggle');
        $component->assertSeeHtml('aria-controls="ll-detail-'.$id.'"');
        $component->assertSeeHtml('id="ll-detail-'.$id.'"');
        $component->assertSeeHtml(":aria-expanded=\"openIds.includes({$id}) ? 'true' : 'false'\"");
        // 名前は状態で入れ替えない（aria-expanded と二重に読み上げられる）。束縛した :aria-label を持たず、固定の aria-label を持つ。
        preg_match('/<button[^>]*ll-row-toggle[^>]*>/s', $component->html(), $button);
        $this->assertNotEmpty($button);
        $this->assertMatchesRegularExpression('/\saria-label="/', $button[0]);
        $this->assertStringNotContainsString(':aria-label', $button[0]);
        // WAI-ARIA 1.2: table / grid の下の row に aria-expanded を付けない（戻さない回帰）。
        preg_match('/<tr id="ledger-row-'.$id.'"[^>]*>/s', $component->html(), $m);
        $this->assertNotEmpty($m);
        $this->assertStringNotContainsString('aria-expanded', $m[0]);
    }

    #[Test]
    public function the_initial_render_places_only_an_empty_container_for_lazy_fetch(): void
    {
        $component = $this->v2();

        $component->assertStatus(200);

        // 展開の器はあるが、本文（要約の帯・節・項目）は描かない。空の入れ物と、記録 ID と版を持つ行だけを置く。
        $component->assertSeeHtml('data-ll-detail-row');
        // 記録 ID と版は入れ物ではなく行に置く。入れ物に付けた wire:ignore は属性も morph の対象から外すため。
        $component->assertSeeHtml('wire:key="ll-detail-'.$this->record->id.'"');
        $component->assertSeeHtml('data-ll-record-id="'.$this->record->id.'"');
        // 版は一覧の取り出し（LedgerListQuery::SELECT_COLUMNS）に含める。空だと口から返る版と突き合わせられず、
        // 差し込んだ本文が骨組みのまま残る。
        $component->assertSeeHtml('data-ll-record-version="'.$this->record->version.'"');
        $component->assertSeeHtml('ll-detail-body"');
        $component->assertSeeHtml('wire:ignore');
        // 本文の部品は遅延取得のため、初回の描画には無い（要約の帯を手がかりに）。
        $component->assertDontSeeHtml('ll-record-summary');
        // 旧実装の展開部のセル（変更履歴・添付の合計）はもう描かない。
        $component->assertDontSeeHtml('data-ll-detail-history');
        $component->assertDontSeeHtml('data-ll-detail-attachments');
        // 開閉は Alpine の状態（openIds）と x-show / x-collapse で行う。記録 ID は x-show に焼き込まず行の data 属性で渡す。
        $component->assertSeeHtml("x-show=\"openIds.includes(Number(\$el.closest('tr').dataset.llRecordId))\"");
        $component->assertSeeHtml('x-collapse');
        $component->assertSeeHtml('toggleRow('.$this->record->id.')');
    }

    #[Test]
    public function the_expand_all_toggle_drives_the_same_alpine_state_and_fetches_unloaded_ids(): void
    {
        $component = $this->v2();

        $component->assertStatus(200);

        // 列見出しの「行をすべて展開 / たたむ」も行ごとの開閉と同じ openIds を読む。
        $component->assertSeeHtml('allOpen');
        $component->assertSeeHtml('expandAll()');
        $component->assertSeeHtml('collapseAll()');
        // すべて展開は未取得の ID をまとめて取りに行き、行を開いたときも遅延取得を呼ぶ。
        $component->assertSeeHtml('llFetchRecordBodies');
        $component->assertSeeHtml('llFetchRecordBody');
    }
}
