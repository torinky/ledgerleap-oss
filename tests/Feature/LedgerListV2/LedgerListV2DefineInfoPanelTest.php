<?php

namespace Tests\Feature\LedgerListV2;

use App\Enums\TagSource;
use App\Livewire\Ledger\V2\IndexManager as IndexManagerV2;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Tag;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 台帳リスト再設計 S5（#514）: 台帳ヘッダの情報パネル（モック v15 の .dh-desc-side）。
 * 事実 6 行、タグの付け外し、台帳の管理ボタン 3 つを出す。タグは誰でも付け外しでき、
 * 分類（システムのタグ）は出さず外せない。設定ボタンは管理権限が無ければ無効。
 */
class LedgerListV2DefineInfoPanelTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private Folder $folder;

    private LedgerDefine $define;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        Livewire::withoutLazyLoading();

        $tenant = $this->getTenant();
        $this->user = User::factory()->create();
        $root = Folder::factory()->create(['parent_id' => null]);
        $this->folder = Folder::factory()->create(['parent_id' => $root->id]);
        $this->define = LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'list_description' => '**台帳の説明**',
            'column_define' => [
                ['id' => 0, 'name' => 'テキスト', 'type' => 'text', 'order' => 1, 'display_level' => 1],
            ],
        ]);

        $this->actingAs($this->user);
        foreach (['view_ledger_defines', 'ledgerView', 'view_auto_links'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        $this->user->givePermissionTo(['view_ledger_defines', 'ledgerView', 'view_auto_links']);

        $older = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => 'record one'],
            'tenant_id' => $tenant->id,
        ]);
        $older->forceFill(['updated_at' => '2026-09-28 14:30:00'])->saveQuietly();

        $newer = Ledger::factory()->create([
            'ledger_define_id' => $this->define->id,
            'content' => [0 => 'record two'],
            'tenant_id' => $tenant->id,
        ]);
        $newer->forceFill(['updated_at' => '2026-10-01 09:00:00'])->saveQuietly();
    }

    protected function getTablesToTruncate(): array
    {
        return ['folders', 'ledgers', 'ledger_defines', 'tags', 'auto_links', 'personal_access_tokens'];
    }

    private function renderPage(): Testable
    {
        return Livewire::withQueryParams([
            'f' => [$this->folder->id], 'l' => [$this->define->id], 'cf' => $this->folder->id, 'sh' => 'table',
        ])->test(IndexManagerV2::class, ['shape' => 'table']);
    }

    #[Test]
    public function the_updated_at_column_and_the_card_show_the_japanese_era_in_parentheses(): void
    {
        // 旧一覧の更新日時は「2026-10-01 09:00:00 (R8)」と和暦を括弧で添える。新一覧でも落とさない（#518）。
        $table = $this->renderPage()->html();
        $this->assertSame(2, substr_count($table, 'data-ll-wareki>(R8)<'));

        $card = Livewire::withQueryParams([
            'f' => [$this->folder->id], 'l' => [$this->define->id], 'cf' => $this->folder->id, 'sh' => 'card',
        ])->test(IndexManagerV2::class, ['shape' => 'card'])->html();
        $this->assertSame(2, substr_count($card, 'data-ll-wareki>(R8)<'));
    }

    #[Test]
    public function the_info_panel_keeps_only_facts_the_header_lacks(): void
    {
        $html = $this->renderPage()->html();

        $this->assertStringContainsString('id="ll-define-desc-'.$this->define->id.'"', $html);
        // 最新の記録は記録の updated_at の最大（定義の更新とは別物）。
        $this->assertStringContainsString(__('ledger.v2_grid.define_latest_record'), $html);
        $this->assertStringContainsString('2026-10-01 09:00', $html);
        $this->assertStringContainsString(__('ledger.v2_grid.define_updated'), $html);
        // 件数、ワークフロー、機密区分の値は台帳ヘッダが担う。指定なしの台帳だけ、パネルに 1 行残す。
        $this->assertStringContainsString('data-ll-define-unclassified', $html);
        $this->assertStringContainsString(__('ledger.v2_grid.define_confidentiality'), $html);
        $this->assertStringContainsString(__('ledger.v2_grid.define_confidentiality_none'), $html);
        $this->assertStringContainsString(__('ledger.v2_grid.define_path'), $html);
    }

    #[Test]
    public function the_confidentiality_note_marks_folder_inheritance(): void
    {
        $this->folder->forceFill(['confidentiality_level' => 'internal'])->saveQuietly();

        $html = $this->renderPage()->html();

        $this->assertStringContainsString(__('ledger.confidentiality.level.internal'), $html);
        // 区分はヘッダのチップが担う。パネルに同じ行は出さない。
        $this->assertStringNotContainsString('data-ll-define-unclassified', $html);
        // 台帳ヘッダにもチップが出る（モック v15）。画面右上の旧スタンプは新一覧では出さない。
        $this->assertStringContainsString('data-ll-define-conf="internal"', $html);
        $this->assertStringContainsString(__('ledger.v2_grid.conf_chip_inherited', ['label' => __('ledger.confidentiality.level.internal')]), $html);
        $this->assertStringNotContainsString('fixed top-16 right-4', $html);
    }

    #[Test]
    public function the_define_name_title_is_the_title_only(): void
    {
        $html = $this->renderPage()->html();

        // 題のリンクの title は題だけ（場所は帯が担う）。
        $this->assertMatchesRegularExpression('/class="ll-hit-link[^"]*" title="'.preg_quote(e($this->define->title), '/').'"/', $html);
    }

    #[Test]
    public function the_header_path_shows_only_when_the_define_sits_outside_the_current_folder(): void
    {
        // 現在のフォルダーに直に置かれた台帳は、場所を帯に任せて 2 行目に出さない。
        $this->assertStringNotContainsString('data-ll-define-path', $this->renderPage()->html());

        // 親フォルダーを現在地にして子の台帳を含めると、台帳の場所は帯と違うので 2 行目に残る。
        $html = Livewire::withQueryParams([
            'f' => [$this->folder->id], 'l' => [$this->define->id], 'cf' => $this->folder->parent_id, 'sh' => 'table',
        ])->test(IndexManagerV2::class, ['shape' => 'table'])->html();
        $this->assertStringContainsString('data-ll-define-path', $html);
    }

    #[Test]
    public function no_header_chip_without_a_confidentiality_setting(): void
    {
        $this->assertStringNotContainsString('data-ll-define-conf', $this->renderPage()->html());
    }

    #[Test]
    public function a_user_can_add_and_remove_a_tag(): void
    {
        $component = $this->renderPage();

        $component->call('addTag', $this->define->id, '納期');

        $this->assertDatabaseHas('tags', [
            'ledger_define_id' => $this->define->id,
            'name' => '納期',
            'folder_id' => $this->folder->id,
        ]);

        // 同じ名前は重複しない。先頭の「#」と空文字は付けない。
        $component->call('addTag', $this->define->id, '納期');
        $component->call('addTag', $this->define->id, '#納期');
        $component->call('addTag', $this->define->id, '   ');
        $this->assertSame(1, Tag::query()->where('ledger_define_id', $this->define->id)->where('name', '納期')->count());

        // 付け直したらチップが描かれる。台帳ヘッダの 2 行目にも読み取り用のタグが出る（#514 §5-18）。
        $component->call('$refresh')->assertSee('納期')->assertSeeHtml('data-ll-define-tagrow');

        // 2 行目のタグを押すと、その語を検索範囲（#語）として足して絞る（#514 §5-23）。
        $component->assertSeeHtml('applyScopeToken');
        $component->call('applyScopeToken', '納期')->assertSet('search', '#納期');

        $tag = Tag::query()->where('ledger_define_id', $this->define->id)->where('name', '納期')->firstOrFail();
        $component->call('removeTag', $this->define->id, $tag->id);

        $this->assertDatabaseMissing('tags', ['id' => $tag->id]);
    }

    #[Test]
    public function a_system_tag_is_not_listed_nor_removable(): void
    {
        $system = Tag::factory()->create([
            'ledger_define_id' => $this->define->id,
            'folder_id' => $this->folder->id,
            'name' => '分類A',
            'source' => TagSource::System,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);

        $component = $this->renderPage();
        $component->assertDontSee('分類A');

        $component->call('removeTag', $this->define->id, $system->id);
        $this->assertDatabaseHas('tags', ['id' => $system->id]);
    }

    #[Test]
    public function the_settings_button_is_disabled_without_manage_permission(): void
    {
        $html = $this->renderPage()->html();

        // 設定は管理権限（LedgerDefinePolicy::update）が無いので無効なボタンとして出る。
        $this->assertStringContainsString(__('ledger.not_allow_manage'), $html);
        $this->assertStringNotContainsString('ledgerDefine/edit', $html, '設定リンク（ledgerDefine.edit）は無権限では出さない');
        // アクセスと権限・活動履歴は権限に関わらず出る。
        $this->assertStringContainsString(__('ledger.access_and_permissions.title'), $html);
        $this->assertStringContainsString(__('ledger.activity.title'), $html);
    }

    #[Test]
    public function the_settings_link_is_shown_to_managers(): void
    {
        Gate::before(fn ($user, $ability) => $ability === 'update' ? true : null);

        $html = $this->renderPage()->html();

        $this->assertStringContainsString('ledgerDefine/edit', $html);
        $this->assertStringNotContainsString(__('ledger.not_allow_manage'), $html);
    }

    #[Test]
    public function the_create_from_this_define_entry_follows_the_create_permission_and_carries_the_source(): void
    {
        // 入口 3（#574）。作る先は開いた先で選ぶので、機能権限（create_ledger_defines）だけを見る。元の台帳は ID で渡す。
        $this->assertStringNotContainsString('data-ll-define-from-this', $this->renderPage()->html());

        Permission::firstOrCreate(['name' => 'create_ledger_defines', 'guard_name' => 'web']);
        $this->user->givePermissionTo('create_ledger_defines');
        app(UserService::class)->flushAllUserPermissionsCache();

        $html = $this->renderPage()->html();
        $this->assertStringContainsString('data-ll-define-from-this', $html);
        $this->assertStringContainsString(__('ledger.define_v2.create.entry_from_this'), $html);
        $this->assertStringContainsString('source='.$this->define->id, $html);
    }

    #[Test]
    public function the_manage_buttons_open_the_permission_and_activity_modals(): void
    {
        $component = $this->renderPage();

        $html = $component->html();
        $this->assertStringContainsString("openPermissionModal('LedgerDefine', {$this->define->id}", $html);
        $this->assertStringContainsString("openActivityModal('LedgerDefine', {$this->define->id}", $html);

        $component->call('openPermissionModal', 'LedgerDefine', $this->define->id, $this->define->title)
            ->assertSet('showPermissionModal', true)
            ->assertSet('modalResourceType', 'LedgerDefine')
            ->assertSet('modalResourceId', $this->define->id);

        $component->call('openActivityModal', 'LedgerDefine', $this->define->id, $this->define->title)
            ->assertSet('showActivityModal', true);
    }

    #[Test]
    public function the_define_title_goes_to_the_new_list_and_the_settings_link_opens_in_the_same_tab(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        Gate::before(fn ($user, $ability) => $ability === 'update' ? true : null);

        $html = $this->renderPage()->html();

        // 台帳名は新しい一覧へ（旧の一覧 ledger/define/{id} へ戻さない。#576 X12）
        $this->assertStringContainsString('ledger-v2/define/'.$this->define->id, $html);
        $this->assertStringNotContainsString('/ledger/define/'.$this->define->id, $html);
        // 「設定」は同じタブで開く。別タブの印（target）を付けない
        $this->assertStringContainsString('data-ll-define-setting', $html);
        $this->assertStringNotContainsString('ledgerDefineEdit_', $html);
    }

    #[Test]
    public function a_user_who_cannot_read_the_folder_sees_why_the_panels_do_not_open_593(): void
    {
        // 行は出て中身は伏せる台帳（ADD-19）。開く操作は ledgerView で止まるので、押せる見た目にせず理由を出す。
        $this->user->revokePermissionTo('ledgerView');
        app(UserService::class)->flushAllUserPermissionsCache();

        $component = $this->renderPage();
        $html = $component->html();

        $this->assertStringContainsString('data-ll-define-noread', $html);
        // この利用者は台帳を見る機能の権限が無いので、機能の側の文が出る
        $this->assertStringContainsString(__('ledger.change_contacts.cannot_read_feature'), $html);
        // 頼む先は読めない人にも出す（開く口は別の openChangeContacts）
        $this->assertStringContainsString('data-ll-define-ask-noread', $html);
        $this->assertMatchesRegularExpression('/<button[^>]*disabled[^>]*\s+wire:click="openPermissionModal\(\'LedgerDefine\'/', $html);
        $this->assertMatchesRegularExpression('/<button[^>]*disabled[^>]*\s+wire:click="openActivityModal\(\'LedgerDefine\'/', $html);

        // 押せない部品を書き換えて呼んでも開かない（判定はサーバーでやり直す）
        $component->call('openPermissionModal', 'LedgerDefine', $this->define->id, $this->define->title)
            ->assertSet('showPermissionModal', false);
    }

    #[Test]
    public function a_viewer_sees_why_settings_are_disabled_and_where_to_ask(): void
    {
        $component = $this->renderPage();
        $html = $component->html();

        // 問い合わせ先の場所を、変える組の添え書きで言う。同じダイアログを開く「変更を頼む人を見る」は重ねない（2026-12-11 のモック）
        $this->assertStringContainsString('data-ll-define-change-note', $html);
        $this->assertStringContainsString(e(__('ledger.v2_grid.define_change_note')), $html);
        $this->assertStringNotContainsString('data-ll-define-ask', $html);
        // 問い合わせ先は、アクセスと権限のパネルの「変更の問い合わせ先」
        $component->call('openPermissionModal', 'LedgerDefine', $this->define->id, $this->define->title)
            ->assertSet('showPermissionModal', true)
            ->assertSeeHtml('data-ll-access-owners');
    }

    #[Test]
    public function the_confidentiality_chip_from_a_folder_opens_the_folder_sheet_only_for_those_who_can_manage_it(): void
    {
        config(['ledgerleap.features.ledger_v2' => true]);
        $this->folder->forceFill(['confidentiality_level' => 'internal'])->saveQuietly();

        // 管理できない人には、押せるチップを出さない（403 になる道を作らない）
        $this->assertStringNotContainsString('wire:click.prevent="openFolderSheet('.$this->folder->id.')"', $this->renderPage()->html());

        Gate::before(fn ($user, $ability) => $ability === 'update' ? true : null);
        $html = $this->renderPage()->html();
        $this->assertStringContainsString('wire:click.prevent="openFolderSheet('.$this->folder->id.')"', $html);
        $this->assertStringContainsString('/folders/'.$this->folder->id.'/edit', $html, 'シートが開けないときの戻り道');
    }

    #[Test]
    public function the_info_frame_is_full_width_with_a_description_and_compact_without_one(): void
    {
        $this->define->forceFill(['list_description' => null])->saveQuietly();
        $compact = $this->renderPage()->html();
        $this->assertStringContainsString('data-ll-define-frame="compact"', $compact);
        $this->assertStringNotContainsString('data-ll-define-description', $compact);

        $this->define->forceFill(['list_description' => '説明の本文'])->saveQuietly();
        $full = $this->renderPage()->html();
        $this->assertStringContainsString('data-ll-define-frame="full"', $full);
        $this->assertStringContainsString('data-ll-define-description', $full);
        $this->assertStringContainsString('説明の本文', $full);
        // どちらの形にも事実の行、タグ、台帳の管理がある。タグの追加の語は「タグを追加」
        foreach ([$compact, $full] as $html) {
            $this->assertStringContainsString('data-ll-define-facts', $html);
            $this->assertStringContainsString('data-ll-define-tags', $html);
            $this->assertStringContainsString('data-ll-define-manage', $html);
            $this->assertStringContainsString(__('ledger.v2_grid.define_tag_add_label'), $html);
        }
    }

    #[Test]
    public function the_manage_links_open_the_settings_tab_and_the_columns_tab_directly(): void
    {
        Gate::before(fn ($user, $ability) => $ability === 'update' ? true : null);

        $html = $this->renderPage()->html();

        $this->assertMatchesRegularExpression('#ledgerDefine/edit/'.$this->define->id.'\?tab=settings"[^>]*data-ll-define-setting#', $html);
        $this->assertMatchesRegularExpression('#ledgerDefine/edit/'.$this->define->id.'\?tab=columns"[^>]*data-ll-define-columns#', $html);
        $this->assertStringContainsString(__('ledger.define_v2.edit.tab_settings'), $html);
        $this->assertStringContainsString(__('ledger.define_v2.edit.tab_columns'), $html);
    }

    #[Test]
    public function the_permission_modal_is_narrower_than_the_old_list(): void
    {
        $html = $this->renderPage()->html();
        // アクセスと権限だけ約 768px へ絞る（活動履歴は表が広いので今のまま）
        // 変更を頼む人だけの層（読めない台帳向け）も同じ幅で、合わせて 2 つ
        // 幅 375 では全面に出す（モック r4-access-related、#668）
        $this->assertSame(2, substr_count($html, 'w-full max-w-3xl p-4 sm:w-11/12'));
    }
}
