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
 * 一覧の形（自動、表、カード）。選択は「自動」のまま保ち、実際の形だけを pointer 判定で決める（#518）。
 * 以前は、判定のたびに選択（shape）を表かカードへ書き換えたため、「自動」を選ぶと選択欄が表へ戻った。
 */
class LedgerListV2ShapeTest extends TestCase
{
    use GrantsTenantAccess;
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();
        $this->user = User::factory()->create();
        Folder::create(['title' => '/', 'creator_id' => $this->user->id, 'modifier_id' => $this->user->id]);
        $this->allowTenantAccess($this->tenant);
        $this->actingAs($this->user);
        config(['ledgerleap.features.ledger_v2' => true]);
    }

    #[Test]
    public function auto_stays_auto_and_only_the_effective_shape_follows_the_pointer(): void
    {
        $component = Livewire::test(IndexManagerV2::class)
            ->assertSet('shape', 'auto')
            ->assertSeeHtml('ll-skeleton-row');

        // タッチ（粗いポインタ）はカード。選択は自動のまま。
        $component->call('resolveShape', true)->assertSet('shape', 'auto');
        $this->assertSame('card', $component->instance()->effectiveShape());

        // マウスは表。選択は自動のまま。
        $component->call('resolveShape', false)->assertSet('shape', 'auto');
        $this->assertSame('table', $component->instance()->effectiveShape());
    }

    #[Test]
    public function choosing_auto_again_returns_to_the_pointer_based_shape(): void
    {
        $component = Livewire::test(IndexManagerV2::class)->call('resolveShape', true);

        // 表を選ぶと表。自動へ戻すと、報告済みの pointer 判定でカードへ戻る（選択欄は自動のまま）。
        $component->set('shape', 'table');
        $this->assertSame('table', $component->instance()->effectiveShape());

        $component->set('shape', 'auto')->assertSet('shape', 'auto');
        $this->assertSame('card', $component->instance()->effectiveShape());
        $this->assertSame('auto', $this->user->fresh()->ui_preferences['shape']);
    }

    #[Test]
    public function an_explicit_choice_wins_over_the_pointer(): void
    {
        $component = Livewire::test(IndexManagerV2::class, ['shape' => 'card'])->call('resolveShape', false);

        $this->assertSame('card', $component->instance()->effectiveShape());
        $component->assertSet('shape', 'card');
    }
}
