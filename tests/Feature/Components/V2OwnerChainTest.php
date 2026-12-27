<?php

namespace Tests\Feature\Components;

use App\Enums\FolderPermissionType;
use App\Models\User;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 人の行（x-v2.person）と情報オーナーの並び（x-v2.owner-chain）（#658、ADR 10）。
 */
class V2OwnerChainTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
    }

    protected function getTablesToTruncate(): array
    {
        return [];
    }

    private function user(int $id, string $name, string $email): User
    {
        return (new User)->forceFill(['id' => $id, 'name' => $name, 'email' => $email]);
    }

    private function holder(User $user, string $via, bool $super = false): object
    {
        return (object) ['user' => $user, 'via' => $via, 'super' => $super, 'level' => FolderPermissionType::ADMIN];
    }

    /** @return array<int, array<string, mixed>> */
    private function units(): array
    {
        $at = Carbon::parse('2026-10-03 09:00:00');
        $empty = collect();

        return [
            ['unit' => 'record', 'creator' => $this->user(1, '山田花子', 'yamada@example.com'), 'modifier' => $this->user(2, '田中太郎', 'tanaka@example.com'), 'createdAt' => $at, 'modifiedAt' => $at->copy()->addDays(56), 'holders' => $empty],
            ['unit' => 'define', 'creator' => $this->user(3, 'システム管理者', 'admin@example.com'), 'modifier' => $this->user(3, 'システム管理者', 'admin@example.com'), 'createdAt' => $at, 'modifiedAt' => $at, 'holders' => $empty],
            ['unit' => 'folder', 'creator' => null, 'modifier' => null, 'createdAt' => null, 'modifiedAt' => null, 'holders' => collect([
                $this->holder($this->user(4, '鈴木次郎', 'suzuki@example.com'), '設備管理者（製造一課に付与）'),
                $this->holder($this->user(5, '運用管理者', 'ops@example.com'), 'Super Admin', true),
            ])],
        ];
    }

    private function abouts(): array
    {
        return [
            'record' => ['kind' => 'record', 'identifier' => 'INS-2026-00122', 'title' => '射出成形機の点検', 'def' => '設備点検表'],
            'define' => ['kind' => 'define', 'name' => '設備点検表', 'targetId' => 12],
            'folder' => ['kind' => 'folder', 'name' => '設備点検', 'targetId' => 3],
        ];
    }

    #[Test]
    public function a_person_row_shows_the_initial_the_name_the_sub_text_the_mail_and_a_mail_button(): void
    {
        $view = $this->blade('<x-v2.person name="山田花子" email="yamada@example.com" :sub="[\'作った人\', \'2026-10-03\']" mail-href="mailto:yamada@example.com?subject=x" />');

        $view->assertSee('山', false);
        $view->assertSee('山田花子');
        $view->assertSee('作った人、2026-10-03');
        $view->assertSee('yamada@example.com');
        $view->assertSee('href="mailto:yamada@example.com?subject=x"', false);
        $view->assertSee('山田花子にメールを送る（yamada@example.com）', false);
    }

    #[Test]
    public function a_person_without_an_email_has_no_mail_button(): void
    {
        $this->blade('<x-v2.person name="Taro Test" mail-href="mailto:x@example.com" />')
            ->assertSee('T', false)
            ->assertDontSee('data-ll-person-mail', false);
    }

    #[Test]
    public function the_chain_lists_the_units_from_the_smallest_with_numbers_and_the_ask_line_only_on_the_folder(): void
    {
        $html = (string) $this->blade('<x-v2.owner-chain :units="$units" :abouts="$abouts" />', ['units' => $this->units(), 'abouts' => $this->abouts()]);

        $order = [];
        preg_match_all('/data-ll-owner-unit="(record|define|folder)"/', $html, $m);
        $this->assertSame(['record', 'define', 'folder'], $m[1]);
        $this->assertStringContainsString('レコードを作った人、直近で変えた人', $html);
        $this->assertStringContainsString('台帳の枠組み（設備点検表）', $html);
        $this->assertStringContainsString('フォルダーの管理（設備点検）', $html);
        $this->assertSame(1, substr_count($html, 'data-ll-owner-ask'), '「アクセスの変更を頼むとき」の行はフォルダーだけ');
        $this->assertStringContainsString('1 から順に問い合わせてください', $html);
        $this->assertSame(['1', '2', '3'], array_values(array_filter(array_map('trim', explode('|', implode('|', array_map(fn ($n) => strip_tags($n), $this->badgeNumbers($html))))))));
    }

    /** @return array<int, string> */
    private function badgeNumbers(string $html): array
    {
        preg_match_all('/badge ll-tag [^"]*badge-sm[^>]*>(\d+)</', $html, $m);

        return $m[1];
    }

    #[Test]
    public function the_same_person_as_creator_and_modifier_is_one_row_and_a_system_admin_is_marked(): void
    {
        $html = (string) $this->blade('<x-v2.owner-chain :units="$units" :abouts="$abouts" />', ['units' => $this->units(), 'abouts' => $this->abouts()]);

        $this->assertStringContainsString('作った人、直近で変えた人', $html, '同じ人は 1 行にまとめる');
        // 名前の「システム管理者」（台帳の枠組みの人）と、運用管理者の行の札の 2 か所だけ。
        $this->assertSame(1, substr_count($html, 'll-person__name">システム管理者</span>'));
        $this->assertStringContainsString('Super Admin、システム管理者', $html, '暗黙でなく割り当てがあるときも、システム管理者の札を付ける');
    }

    #[Test]
    public function each_person_gets_a_mail_link_for_their_own_unit_and_nothing_else_links_out(): void
    {
        $html = (string) $this->blade('<x-v2.owner-chain :units="$units" :abouts="$abouts" />', ['units' => $this->units(), 'abouts' => $this->abouts()]);

        preg_match_all('/href="([^"]+)"/', $html, $m);
        foreach ($m[1] as $href) {
            $this->assertStringStartsWith('mailto:', html_entity_decode($href), '読めない人に、レコードやフォルダーへのリンクを出さない');
        }
        $this->assertCount(5, $m[1], '山田、田中、システム管理者、鈴木、運用管理者の 5 人');
        $this->assertStringContainsString(rawurlencode('INS-2026-00122'), html_entity_decode($m[1][0]));
        $this->assertStringContainsString(rawurlencode('台帳「設備点検表」'), html_entity_decode($m[1][2]));
        $this->assertStringContainsString(rawurlencode('フォルダー「設備点検」'), html_entity_decode($m[1][3]));
    }

    #[Test]
    public function a_unit_with_nobody_says_so_and_a_closed_disclosure_renders_nothing(): void
    {
        $units = $this->units();
        $units[0]['creator'] = null;
        $units[0]['modifier'] = null;

        $html = (string) $this->blade('<x-v2.owner-chain :units="$units" :abouts="$abouts" />', ['units' => $units, 'abouts' => $this->abouts()]);
        $this->assertStringContainsString('data-ll-owner-absent', $html);
        $this->assertStringContainsString('いま問い合わせられる人がいません', $html);

        $closed = (string) $this->blade('<x-v2.owner-chain :units="$units" :abouts="$abouts" :disclosed="false" />', ['units' => $this->units(), 'abouts' => $this->abouts()]);
        $this->assertSame('', trim($closed), '「別々の組織」の設定や除外したスペースでは、責任の層も出さない');
    }
}
