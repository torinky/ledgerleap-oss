<?php

namespace Tests\Feature\Livewire\Notifications;

use App\Livewire\Notifications\Icon;
use App\Models\AdminAnnouncement;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

#[CoversClass(Icon::class)]
class IconTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected bool $tenancy = true;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        tenancy()->initialize($this->getTenant());

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    }

    #[Test]
    public function it_links_to_the_global_notifications_page(): void
    {
        Livewire::test(Icon::class)
            ->assertSeeHtml('href="'.route('notifications.index').'"');
    }

    #[Test]
    public function it_shows_combined_notification_count_badge(): void
    {
        AdminAnnouncement::create([
            'title' => '運用通知',
            'body' => '確認が必要なお知らせです。',
            'level' => 'info',
            'status' => 'published',
            'priority' => 10,
            'scope' => ['current_tenant'],
        ]);

        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(),
            'type' => 'App\\Notifications\\GenericNotification',
            'notifiable_type' => User::class,
            'notifiable_id' => $this->user->id,
            'data' => json_encode([
                'payload' => [
                    'event' => 'created',
                    'causer_name' => 'テスト太郎',
                    'subject_type' => 'App\\Models\\Ledger',
                    'subject_id' => 1,
                ],
            ]),
            'read_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Livewire::test(Icon::class)
            ->assertSet('notificationCount', 2)
            ->assertSeeHtml('data-notification-count="2"')
            ->assertSeeHtml('btn-info');
    }

    #[Test]
    public function it_hides_the_badge_when_there_are_no_notifications(): void
    {
        Livewire::test(Icon::class)
            ->set('notificationCount', 0)
            ->assertDontSeeHtml('data-notification-count')
            ->assertSeeHtml('aria-label="'.__('ledger.notifications').': 0"');
    }

    #[Test]
    public function it_shows_a_single_badge_matching_the_exact_notification_count(): void
    {
        Livewire::test(Icon::class)
            ->set('notificationCount', 3)
            ->assertSeeHtml('data-notification-count="3"')
            ->assertSeeText('3')
            ->assertSeeHtml('aria-label="'.__('ledger.notifications').': 3"')
            // ワークフローバッジ (badge-warning) は NAV-02 で削除済み。バッジは通知系の 1 個のみ。
            ->assertDontSeeHtml('badge-warning');
    }

    #[Test]
    public function it_caps_the_displayed_badge_label_at_99_plus_for_large_counts(): void
    {
        Livewire::test(Icon::class)
            ->set('notificationCount', 150)
            ->assertSeeHtml('data-notification-count="150"')
            ->assertSeeText('99+')
            ->assertSeeHtml('aria-label="'.__('ledger.notifications').': 99+"');
    }
}
