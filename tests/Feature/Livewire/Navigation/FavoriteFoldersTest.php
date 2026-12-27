<?php

namespace Tests\Feature\Livewire\Navigation;

use App\Livewire\Navigation\FavoriteFolders;
use App\Models\User;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class FavoriteFoldersTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
    }

    #[Test]
    public function it_renders_nothing_when_no_tenant(): void
    {
        tenancy()->end();

        $user = User::factory()->create();
        $this->actingAs($user);

        Livewire::test(FavoriteFolders::class)
            ->assertDontSeeHtml('data-nav-group="ledger-fav"');
    }
}
