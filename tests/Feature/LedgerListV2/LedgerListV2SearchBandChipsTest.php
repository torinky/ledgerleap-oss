<?php

namespace Tests\Feature\LedgerListV2;

use App\Livewire\Ledger\V2\IndexManager as IndexManagerV2;
use App\Models\Folder;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\FakesUnavailableEmbeddingService;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 新一覧の検索バンド 2 段目（切替チップ、閲覧範囲の注記）と、適用中の条件の先頭に置く検索した語のバッジ（#514）。
 */
class LedgerListV2SearchBandChipsTest extends TestCase
{
    use FakesUnavailableEmbeddingService;
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeUnavailableEmbeddingService();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();
        $user = User::factory()->create();
        Folder::create(['title' => '/', 'creator_id' => $user->id, 'modifier_id' => $user->id]);
        $this->allowTenantAccess($this->tenant);
        $this->actingAs($user);
        config(['ledgerleap.features.ledger_v2' => true, 'rag.enabled' => true]);
    }

    #[Test]
    public function chips_are_applied_marks_that_follow_the_properties(): void
    {
        Livewire::test(IndexManagerV2::class)
            ->assertSeeHtml('data-ll-chip="semantic"')
            ->assertSet('useSemanticSearch', false)
            ->assertSet('useTechnicalTerm', true)
            ->toggle('useSemanticSearch')
            ->assertSet('useSemanticSearch', true)
            ->assertSeeHtml('ll-semlegend')
            ->toggle('useTechnicalTerm')
            ->assertSet('useTechnicalTerm', false);
    }

    #[Test]
    public function an_off_method_chip_is_rendered_hidden_and_the_x_turns_it_off(): void
    {
        $component = Livewire::test(IndexManagerV2::class);
        // 専門用語は既定でオン、意味検索はオフ。オフのチップは隠した状態で描く（オンへ切り替えると即時に出す）。
        $this->assertMatchesRegularExpression('/data-ll-chip="semantic"[^>]*style="display: none"/s', $component->html());
        $this->assertDoesNotMatchRegularExpression('/data-ll-chip="technical"[^>]*style="display: none"/s', $component->html());

        $component->set('useTechnicalTerm', false);
        $this->assertMatchesRegularExpression('/data-ll-chip="technical"[^>]*style="display: none"/s', $component->html());

        $component->set('useTechnicalTerm', true)->set('useSemanticSearch', true)
            ->call('$set', 'useSemanticSearch', false)
            ->assertSet('useSemanticSearch', false);
    }

    #[Test]
    public function partial_match_and_synonym_off_marks_follow_their_properties(): void
    {
        $hidden = fn (string $html, string $key) => (bool) preg_match('/data-ll-chip="'.$key.'"[^>]*style="display: none"/s', $html);

        $component = Livewire::test(IndexManagerV2::class);
        // 既定は、部分一致オフ、同義語オン。どちらの印も隠した状態で描く。
        $this->assertTrue($hidden($component->html(), 'partial'));
        $this->assertTrue($hidden($component->html(), 'synonym-off'));

        $component->set('useScopePartialMatch', true)->set('useSynonym', false);
        $this->assertFalse($hidden($component->html(), 'partial'));
        $this->assertFalse($hidden($component->html(), 'synonym-off'));

        // 意味検索のあいだは同義語が使えないので、同義語オフの印は出さない。
        $component->set('useSemanticSearch', true);
        $this->assertTrue($hidden($component->html(), 'synonym-off'));
    }

    #[Test]
    public function semantic_chip_is_hidden_when_rag_is_disabled(): void
    {
        config(['rag.enabled' => false]);

        Livewire::test(IndexManagerV2::class)
            ->assertDontSeeHtml('data-ll-chip="semantic"')
            ->assertSeeHtml('data-ll-chip="technical"');
    }

    #[Test]
    public function the_search_band_no_longer_repeats_the_scope_as_a_note(): void
    {
        // 場所は帯（現在地と対象）が担う。閲覧範囲の注記は出さない（重複の削減、案 A）。
        Livewire::test(IndexManagerV2::class)
            ->assertDontSeeHtml('data-ll-scope-note');
    }

    #[Test]
    public function search_band_has_no_result_card_and_shows_lexeme_badges_with_synonym_tooltip(): void
    {
        Livewire::test(IndexManagerV2::class)
            ->set('search', '営業')
            // 検索結果カード（当て方・ヒット数・範囲の内訳）は無い（#514、2026-10-06 の回答）。
            ->assertDontSeeHtml('data-ll-search-summary')
            ->assertDontSee('当て方')
            // 検索した語のバッジは、適用中の条件の行（2 段目）へ移った。
            ->assertSeeHtml('data-ll-lexeme')
            // 「営業」はテスト DB の辞書に類義語がある（描画のたびに SearchContext が引き直すため、値の差し替えはできない）
            ->assertSeeHtml('data-ll-synonyms')
            ->assertSeeHtml('セールス');
    }
}
