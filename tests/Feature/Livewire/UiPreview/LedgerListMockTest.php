<?php

namespace Tests\Feature\Livewire\UiPreview;

use App\Livewire\UiPreview\LedgerListMock;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * 台帳リスト再設計 S1（#510）の試作コンポーネント。
 * 一覧の形、検索状態、意味検索の切り替えが状態として保たれることを確かめる。
 *
 * TODO(#510-S2): 本実装（records/grid・records/cards の分割）に合わせて差し替える。
 */
class LedgerListMockTest extends TestCase
{
    public function test_auto_shape_renders_skeleton_then_resolves_by_pointer(): void
    {
        Livewire::test(LedgerListMock::class)
            ->assertSet('shape', 'auto')
            ->assertSeeHtml('ll-skeleton-row')
            ->call('resolveShape', false)
            ->assertSet('shape', 'table')
            ->assertSeeHtml('ll-table');

        Livewire::test(LedgerListMock::class)
            ->call('resolveShape', true)
            ->assertSet('shape', 'card');
    }

    public function test_user_override_wins_over_pointer_detection(): void
    {
        Livewire::test(LedgerListMock::class)
            ->set('shape', 'card')
            ->call('resolveShape', false)
            ->assertSet('shape', 'card');
    }

    public function test_relevance_band_appears_only_after_applied_with_semantic_on(): void
    {
        Livewire::test(LedgerListMock::class)
            ->call('resolveShape', false)
            ->assertDontSeeHtml('関連度')
            ->call('startTyping')
            ->assertSet('searchState', 'typing')
            ->assertDontSeeHtml('関連度')
            ->call('applySearch')
            ->assertSeeHtml('関連度 95')
            ->call('toggleSemantic')
            ->assertDontSeeHtml('関連度 95')
            ->call('toggleSemantic')
            ->assertSeeHtml('関連度 95')
            ->call('clearSearch')
            ->assertSet('searchState', 'before')
            ->assertDontSeeHtml('関連度 95');
    }
}
