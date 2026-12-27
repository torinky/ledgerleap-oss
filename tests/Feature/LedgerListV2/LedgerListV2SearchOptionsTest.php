<?php

namespace Tests\Feature\LedgerListV2;

use App\Livewire\Ledger\V2\IndexManager as IndexManagerV2;
use App\Models\Folder;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\GrantsTenantAccess;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 新一覧の検索オプション（#514 §5-17）。1 行目と重ならない 3 つの節、変更数の印、既定に戻す。
 */
class LedgerListV2SearchOptionsTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();
        $user = User::factory()->create();
        Folder::create(['title' => '/', 'creator_id' => $user->id, 'modifier_id' => $user->id]);
        $this->allowTenantAccess($this->tenant);
        $this->actingAs($user);
        config(['ledgerleap.features.ledger_v2' => true, 'rag.enabled' => true]);
    }

    #[Test]
    public function the_options_do_not_repeat_what_the_first_row_already_has(): void
    {
        $component = Livewire::test(IndexManagerV2::class)
            ->assertSeeHtml('data-ll-search-options="1"')
            ->assertSee(__('ledger.v2_search.options.method'))
            ->assertSee(__('ledger.v2_search.options.sort'));

        // 表示 Lv と保存は 1 行目だけ。オプションの中には出さない（旧一覧の共有部品は使わない）。
        $html = $component->html();
        $options = explode('ll-m-stage', substr($html, strpos($html, 'data-ll-search-options')))[0];
        $this->assertStringNotContainsString(__('ledger.saved_search.save_button'), $options);
        $this->assertStringNotContainsString(__('ledger.form.display_level'), $options);
    }

    #[Test]
    public function the_changed_count_badge_follows_non_default_options(): void
    {
        Livewire::test(IndexManagerV2::class)
            ->assertDontSeeHtml('data-ll-options-changed')
            ->set('useScopePartialMatch', true)
            ->set('orderAsc', true)
            ->assertSeeHtml('data-ll-options-changed');
    }

    #[Test]
    public function reset_restores_the_search_method_defaults(): void
    {
        Livewire::test(IndexManagerV2::class)
            ->set('useTechnicalTerm', false)
            ->set('useScopePartialMatch', true)
            ->set('useSemanticSearch', true)
            ->call('resetSearchOptions')
            ->assertSet('useTechnicalTerm', true)
            ->assertSet('useScopePartialMatch', false)
            ->assertSet('useSemanticSearch', false)
            ->assertSet('useSynonym', true);
    }

    #[Test]
    public function the_column_filter_toggle_lives_in_the_user_menu(): void
    {
        Livewire::test(IndexManagerV2::class)
            ->assertSeeHtml('data-ll-colfilter-button')
            ->call('toggleColumnFilter')
            ->assertSet('columnFilter', false);
    }

    #[Test]
    public function reset_restores_the_synonym_after_semantic_search_stashed_it(): void
    {
        // 類義語をオフ、意味検索をオンにすると、類義語の状態は退避される。既定に戻すと類義語はオンに戻る。
        Livewire::test(IndexManagerV2::class)
            ->set('useSynonym', false)
            ->set('useSemanticSearch', true)
            ->call('resetSearchOptions')
            ->assertSet('useSemanticSearch', false)
            ->assertSet('useSynonym', true);
    }
}
