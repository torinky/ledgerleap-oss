<?php

namespace Tests\Feature\Views;

use App\Models\AdminAnnouncement;
use App\Models\User;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\View\ComponentAttributeBag;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class AdminAnnouncementBannerTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
    }

    #[Test]
    public function component_renders_actions_for_non_critical_announcements(): void
    {
        $html = view('components.admin.announcement-banner', [
            'announcement' => [
                'title' => 'メンテナンス予告',
                'body' => '明日 09:00 から 10:00 までシステムメンテナンスを実施します。',
                'level' => 'info',
                'dismiss_storage_key' => 'ledgerleap.test.banner',
                'links' => [
                    ['label' => __('ledger.details'), 'url' => '/announcements/maintenance'],
                ],
            ],
        ])->render();

        $this->assertStringContainsString('data-admin-announcement-banner', $html);
        $this->assertStringContainsString('メンテナンス予告', $html);
        $this->assertStringContainsString('明日 09:00 から 10:00 までシステムメンテナンスを実施します。', $html);
        $this->assertStringContainsString('ledgerleap.test.banner', $html);
        $this->assertStringContainsString(__('ledger.details'), $html);
        $this->assertStringContainsString(__('ledger.close'), $html);
        $this->assertStringContainsString('x-cloak', $html);
    }

    #[Test]
    public function v2_announcements_component_places_the_banner_in_flow_or_below_the_top_bar(): void
    {
        // G1-b（#629）: x-v2.page（流れの中）と台帳フォーム（上部バーの直下に重ねる）に、旧のレイアウトと同じお知らせを出す。
        $this->actingAs(User::factory()->create());
        AdminAnnouncement::create([
            'title' => '外枠のお知らせ',
            'body' => '台帳定義と台帳フォームにも帯が出る。',
            'level' => 'info',
            'status' => 'published',
            'scope' => ['current_tenant', 'global'],
            'sticky' => false,
            'priority' => 1,
            'starts_at' => now()->subHour(),
            'published_at' => now()->subHour(),
        ]);

        $flow = Blade::render('<x-v2.announcements />');
        $this->assertStringContainsString('data-m="外枠: お知らせの帯"', $flow);
        $this->assertStringContainsString('外枠のお知らせ', $flow);
        $this->assertStringContainsString('flex-none', $flow);
        $this->assertStringNotContainsString('z-[55]', $flow);
        // 帯の高さをトーストが読む（sync-offset が有効）。
        $this->assertStringContainsString('syncOffsetEnabled: true', $flow);

        $overlay = Blade::render('<x-v2.announcements :overlay="true" />');
        $this->assertStringContainsString('z-[55]', $overlay);
        $this->assertStringContainsString('top: var(--ll-topbar-h)', $overlay);
    }

    #[Test]
    public function v2_announcements_component_renders_nothing_without_announcements(): void
    {
        $this->actingAs(User::factory()->create());

        $this->assertSame('', trim(Blade::render('<x-v2.announcements />')));
    }

    #[Test]
    public function sticky_announcements_render_with_fixed_positioning_even_when_not_critical(): void
    {
        $html = view('components.admin.announcement-banner', [
            'announcement' => [
                'title' => '重要なお知らせ',
                'body' => '通常レベルでも固定表示したい告知です。',
                'level' => 'info',
                'sticky' => true,
                'dismiss_storage_key' => 'ledgerleap.test.banner.sticky',
                'links' => [],
            ],
        ])->render();

        $this->assertStringContainsString('sticky top-0 z-50', $html);
        $this->assertStringContainsString('重要なお知らせ', $html);
        $this->assertStringContainsString('通常レベルでも固定表示したい告知です。', $html);
        $this->assertStringContainsString(__('ledger.close'), $html);
    }

    #[Test]
    public function critical_announcements_render_without_dismiss_button(): void
    {
        $html = view('components.admin.announcement-banner', [
            'announcement' => [
                'title' => '障害連絡',
                'body' => '現在、ログイン処理に影響が発生しています。',
                'level' => 'critical',
                'dismiss_storage_key' => 'ledgerleap.test.banner.critical',
                'links' => [],
            ],
        ])->render();

        $this->assertStringContainsString('sticky top-0 z-50', $html);
        $this->assertStringContainsString('bg-error/20', $html);
        $this->assertStringNotContainsString(__('ledger.close'), $html);
    }

    #[Test]
    public function banner_can_force_visible_and_hide_dismiss_button(): void
    {
        $html = view('components.admin.announcement-banner', [
            'announcement' => [
                'title' => '強制表示のお知らせ',
                'body' => '既読状態に関係なく表示される告知です。',
                'level' => 'warning',
                'dismiss_storage_key' => 'ledgerleap.test.banner.force-visible',
                'links' => [],
            ],
            'respectDismissed' => false,
            'dismissible' => false,
        ])->render();

        $this->assertStringContainsString('data-admin-announcement-banner', $html);
        $this->assertStringContainsString('visible: true', $html);
        $this->assertStringContainsString('respectDismissed: false', $html);
        $this->assertStringContainsString('dismissible: false', $html);
        $this->assertStringContainsString('強制表示のお知らせ', $html);
        $this->assertStringContainsString('既読状態に関係なく表示される告知です。', $html);
        $this->assertStringNotContainsString(__('ledger.close'), $html);
    }

    #[Test]
    public function app_layout_includes_the_banner_when_configured(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        config([
            'ledgerleap.announcement_banner.current' => [
                'title' => '全体お知らせ',
                'body' => 'このページは公告バナーのレイアウト確認用です。',
                'level' => 'warning',
                'dismiss_storage_key' => 'ledgerleap.test.banner.layout',
                'links' => [
                    ['label' => __('ledger.details'), 'url' => '/announcements/layout-check'],
                ],
            ],
        ]);

        $html = view('layouts.app', [
            'slot' => new HtmlString('<div>page body</div>'),
            'attributes' => new ComponentAttributeBag([]),
        ])->render();

        $this->assertStringContainsString('data-admin-announcement-banner', $html);
        $this->assertStringContainsString('全体お知らせ', $html);
    }

    #[Test]
    public function app_layout_renders_multiple_announcements_as_a_stack_when_available(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        config([
            'ledgerleap.announcement_banner.current' => null,
            'ledgerleap.announcement_banner.feed' => [
                [
                    'title' => 'お知らせA',
                    'body' => '1件目です。',
                    'level' => 'info',
                    'status' => 'published',
                    'dismiss_storage_key' => 'ledgerleap.test.banner.feed.a',
                ],
                [
                    'title' => 'お知らせB',
                    'body' => '2件目です。',
                    'level' => 'warning',
                    'status' => 'published',
                    'dismiss_storage_key' => 'ledgerleap.test.banner.feed.b',
                ],
            ],
        ]);

        $html = view('layouts.app', [
            'slot' => new HtmlString('<div>page body</div>'),
            'attributes' => new ComponentAttributeBag([]),
        ])->render();

        $this->assertSame(2, substr_count($html, 'data-admin-announcement-banner'));
        $this->assertStringContainsString('お知らせA', $html);
        $this->assertStringContainsString('お知らせB', $html);
    }

    #[Test]
    public function drawer_layout_offsets_the_fixed_header_when_the_banner_is_present(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        config([
            'ledgerleap.announcement_banner.current' => [
                'title' => '全体お知らせ',
                'body' => 'このページは公告バナーのレイアウト確認用です。',
                'level' => 'warning',
                'dismiss_storage_key' => 'ledgerleap.test.banner.layout.drawer',
                'links' => [],
            ],
        ]);

        $html = view('layouts.appWithDrawer', [
            'slot' => new HtmlString('<div>page body</div>'),
            'attributes' => new ComponentAttributeBag([]),
            'drawer' => '',
        ])->render();

        $this->assertStringContainsString('class="fixed top-0 w-full z-60"', $html);
        $this->assertStringContainsString('style="padding-top: 5rem;"', $html);
    }

    #[Test]
    public function preview_page_is_available_for_visual_checks(): void
    {
        $response = $this->get('/__preview/admin-announcement-banner?level=warning');

        $response->assertOk();
        $response->assertSee('Admin announcement banner', false);
        $response->assertSee('期限接近のお知らせ', false);
        $response->assertSee('data-admin-announcement-banner', false);
    }
}
