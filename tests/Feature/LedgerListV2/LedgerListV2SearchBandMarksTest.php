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
 * 検索オプションのカードの操作と、帯の適用中の印の関係（#656）。
 *
 * 操作の一覧は、カードの Blade から読む。操作を足す、替える、消すと、このテストの対象も変わる。
 * 操作ごとに「既定では印が隠れ、既定と違う値にすると印が出る」を確かめる。
 * 静的な検査（内部の検査）は印の書き方を見る。ここは描かれた HTML で見る。
 * 決まり: 開発規約
 */
class LedgerListV2SearchBandMarksTest extends TestCase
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

    /**
     * カードの操作（並び替えを除く）。wire:model.live の名前と、検索の方法の一覧の名前を読む。
     *
     * @return array<int, string>
     */
    private function controlsInTheCard(): array
    {
        $source = file_get_contents(resource_path('views/components/ledger-v2/search-options.blade.php'));
        preg_match_all('/wire:model\.live="([A-Za-z]+)"([^>]*)/', $source, $literal, PREG_SET_ORDER);
        preg_match_all("/\\['((?:use|mine)[A-Za-z]*)',/", $source, $listed);

        $exempt = [];
        $names = $listed[1];
        foreach ($literal as $match) {
            if (str_contains($match[0], 'data-ll-band-exempt')) {
                $exempt[] = $match[1];

                continue;
            }
            $names[] = $match[1];
        }

        return array_values(array_unique(array_diff($names, $exempt)));
    }

    /** 帯の印（data-ll-mark）の開きタグ。無ければ null。 */
    private function markTag(string $html, string $prop): ?string
    {
        return preg_match('/<[a-z]+\b[^>]*data-ll-mark="'.preg_quote($prop, '/').'"[^>]*>/s', $html, $m) ? $m[0] : null;
    }

    private function markIsShown(string $html, string $prop): bool
    {
        $tag = $this->markTag($html, $prop);

        return $tag !== null && ! str_contains($tag, 'display: none');
    }

    #[Test]
    public function the_card_has_controls_to_check(): void
    {
        $controls = $this->controlsInTheCard();

        // 読み取りが壊れて空になると、下の全部が素通りになる。最低限の顔ぶれを固定する。
        $this->assertContains('useTechnicalTerm', $controls);
        $this->assertContains('filterStatus', $controls);
        $this->assertContains('mine', $controls);
        $this->assertContains('orderBy', $controls);
        $this->assertContains('orderAsc', $controls);
    }

    /** 印が自分で宣言する「出る状態」。on はオン、off はオフ、set は値を選んだとき。 */
    private function whenOf(string $html, string $prop): string
    {
        $tag = $this->markTag($html, $prop) ?? '';

        return preg_match('/data-ll-mark-when="(on|off|set)"/', $tag, $m) ? $m[1] : '';
    }

    /** 印が出る状態と、出ない状態の値。 */
    private function statesFor(string $when, mixed $default, string $sample): array
    {
        return match ($when) {
            'on' => [true, false],
            'off' => [false, true],
            default => [$sample, $default],
        };
    }

    /** 値を選ぶ印が宣言する、有効な値の見本（data-ll-mark-sample）。 */
    private function sampleOf(string $html, string $prop): string
    {
        $tag = $this->markTag($html, $prop) ?? '';

        return preg_match('/data-ll-mark-sample="([A-Za-z_]+)"/', $tag, $m) ? $m[1] : 'draft';
    }

    #[Test]
    public function every_control_in_the_card_has_a_mark_that_shows_only_in_its_declared_state(): void
    {
        $component = Livewire::test(IndexManagerV2::class);

        foreach ($this->controlsInTheCard() as $prop) {
            $default = $component->get($prop);
            // 印は、出ていないときも HTML にある（隠して描く）。status は選ぶまで描かれないので、先に値を入れて宣言を読む。
            $when = $this->whenOf($component->html(), $prop) ?: $this->whenOf($component->set($prop, 'draft')->html(), $prop);
            $component->set($prop, $default);
            $this->assertContains($when, ['on', 'off', 'set'], "{$prop}: 印が出る状態を data-ll-mark-when で宣言していない");
            // 隠して描く印は、既定の状態の HTML にある。status だけは選ぶまで描かれないので、見本の値で描いてから読む。
            $html = $this->markTag($component->html(), $prop) !== null ? $component->html() : $component->set($prop, 'draft')->html();
            $sample = $this->sampleOf($html, $prop);
            $component->set($prop, $default);

            [$shown, $hidden] = $this->statesFor($when, $default, $sample);

            $component->set($prop, $shown);
            $this->assertTrue($this->markIsShown($component->html(), $prop), "{$prop}: {$when} の状態で印が出ない");

            $component->set($prop, $hidden);
            $this->assertFalse($this->markIsShown($component->html(), $prop), "{$prop}: {$when} の反対の状態で印が残る");

            $component->set($prop, $default);
        }
    }

    #[Test]
    public function the_x_of_a_mark_puts_its_control_back_to_the_hidden_state(): void
    {
        $component = Livewire::test(IndexManagerV2::class);

        foreach ($this->controlsInTheCard() as $prop) {
            $default = $component->get($prop);
            $when = $this->whenOf($component->html(), $prop) ?: $this->whenOf($component->set($prop, 'draft')->html(), $prop);
            $html = $this->markTag($component->html(), $prop) !== null ? $component->html() : $component->set($prop, 'draft')->html();
            $component->set($prop, $default);
            [$shown] = $this->statesFor($when, $default, $this->sampleOf($html, $prop));
            $component->set($prop, $shown);

            // × は印の中の wire:click="$set('<prop>', ...)"。印の開きタグから後ろの限られた範囲にあること。
            $html = $component->html();
            $start = strpos($html, 'data-ll-mark="'.$prop.'"');
            $this->assertNotFalse($start, "{$prop}: 印が無い");
            $this->assertStringContainsString("\$set('{$prop}'", html_entity_decode(substr($html, $start, 3000)), "{$prop}: 印に × が無い");

            $component->set($prop, $default);
        }
    }
}
