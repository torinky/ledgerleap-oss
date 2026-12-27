<?php

namespace Tests\Feature\Livewire\Common;

use App\Enums\FolderPermissionType;
use App\Livewire\Common\PermissionDisplay as OldPermissionDisplay;
use App\Livewire\Common\V2\PermissionDisplay as NewPermissionDisplay;
use App\Livewire\Ledger\RelatedLedgers as OldRelatedLedgers;
use App\Livewire\Ledger\V2\RelatedLedgers as NewRelatedLedgers;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\UserService;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * アクセスと権限、関連レコードの、旧の部品と v2 の部品の同値（#668、受け入れ条件「旧と新が同じものを返す」）。
 *
 * 旧は `common.permission-display` と `ledger.related-ledgers`、新は `Common\V2\PermissionDisplay` と `Ledger\V2\RelatedLedgers`。
 * 同じ利用者、同じ記録に対して、両方を開き、返す判定を並べて比べる。
 *
 * どこまでを同値とするか（この試験の範囲）:
 *  - 同値とする: 利用者ごとの最高権限（あなたの権限）、書き込み以上の人に見せる一覧の中身（人、ロール、組織と、そこに付く権限）、
 *    関連レコードで「読める記録」の集合（読める記録は出て、読めない記録は出ない）。
 *  - 同値としない（意図して変えた）:
 *      ・閲覧のみの人への名前とメールの一覧。旧は全員に渡し、v2 は渡さない（CM-P55）。試験では、旧が渡し v2 が渡さないことを確かめる。
 *      ・対象を読めない人が開くこと。旧は呼び手に任せ、v2 は部品の側でも開かせない（CM-P21）。
 *      ・関連レコードの並びと件数。探し方を #676（`ccf0a49dd`）で変えたので、比べない。読める記録の集合も、新の探し方が足す語の一致は含めず、
 *        識別番号が一致した記録だけを比べる。
 *      ・読めない記録の件数と識別の行。旧には無い。ただし、読めない記録は、旧にも新の読める側にも出ないことは確かめる。
 */
class OldNewJudgmentParityTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private Folder $open;

    private Folder $closed;

    private LedgerDefine $openDefine;

    private LedgerDefine $closedDefine;

    private Ledger $source;

    private Ledger $inOpen;

    private Ledger $inClosed;

    private User $reader;

    private User $writer;

    private User $admin;

    private User $outsider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        config(['rag.enabled' => false]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $names = ['view_folders', 'update_folders', 'view_ledgers', 'view_ledger_defines', 'update_ledger_defines'];
        foreach ($names as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $readRole = Role::findOrCreate('c668p-read', 'web')->givePermissionTo(['view_folders', 'view_ledgers']);
        $writeRole = Role::findOrCreate('c668p-write', 'web')->givePermissionTo(['view_folders', 'view_ledgers']);
        $adminRole = Role::findOrCreate('c668p-admin', 'web')->givePermissionTo($names);
        $noFolderRole = Role::findOrCreate('c668p-none', 'web')->givePermissionTo(['view_folders', 'view_ledgers']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $owner = User::factory()->create();
        $this->reader = User::factory()->create(['name' => 'Reader P', 'email' => 'reader-p@example.test'])->assignRole($readRole);
        $this->writer = User::factory()->create(['name' => 'Writer P', 'email' => 'writer-p@example.test'])->assignRole($writeRole);
        $this->admin = User::factory()->create(['name' => 'Admin P', 'email' => 'admin-p@example.test'])->assignRole($adminRole);
        $this->outsider = User::factory()->create(['name' => 'Outsider P', 'email' => 'outsider-p@example.test'])->assignRole($noFolderRole);

        // 開いているフォルダー: 閲覧、書き込み、管理が読める。閉じたフォルダー: 管理だけが読める。
        $this->open = Folder::factory()->create(['title' => 'Open P']);
        $this->closed = Folder::factory()->create(['title' => 'Closed P']);
        foreach ([[$readRole, FolderPermissionType::READ], [$writeRole, FolderPermissionType::WRITE], [$adminRole, FolderPermissionType::ADMIN]] as [$role, $level]) {
            RoleFolderPermission::create(['role_id' => $role->id, 'folder_id' => $this->open->id, 'permission' => $level->value, 'modifier_id' => $owner->id]);
        }
        RoleFolderPermission::create(['role_id' => $adminRole->id, 'folder_id' => $this->closed->id, 'permission' => FolderPermissionType::ADMIN->value, 'modifier_id' => $owner->id]);

        $columns = [new ColumnDefine(0, '管理番号', 'auto_number', 1), new ColumnDefine(1, 'タイトル', 'text', 2)];
        $this->openDefine = LedgerDefine::factory()->for($this->open)->create(['column_define' => $columns]);
        $this->closedDefine = LedgerDefine::factory()->for($this->closed)->create(['column_define' => $columns]);
        $this->source = $this->record($this->openDefine, $owner, 'EQ-PARITY', '起点');
        $this->inOpen = $this->record($this->openDefine, $owner, 'EQ-PARITY', '開いている側の関連');
        $this->inClosed = $this->record($this->closedDefine, $owner, 'EQ-PARITY', '閉じている側の関連');

        app(UserService::class)->flushAllUserPermissionsCache();
        app(UserService::class)->clearFolderPermissionCache();
    }

    protected function getTablesToTruncate(): array
    {
        return ['folders', 'ledger_defines'];
    }

    private function record(LedgerDefine $define, User $by, string $number, string $title): Ledger
    {
        return Ledger::factory()->for($define, 'define')->for($by, 'creator')->for($by, 'modifier')
            ->create(['content' => [0 => $number, 1 => $title]]);
    }

    /** @return list<array{0: string, 1: int}> */
    private function targets(): array
    {
        return [['Ledger', $this->source->id], ['LedgerDefine', $this->openDefine->id], ['Folder', $this->open->id]];
    }

    /** @return array<string, mixed> */
    private function listOf(object $component): array
    {
        $roles = $component->getAccessRolesProperty()->mapWithKeys(fn ($i) => [$i->role->name => $i->permissions->map->value->sort()->values()->all()])->sortKeys()->all();
        $orgs = $component->getAccessOrganizationsProperty()->mapWithKeys(fn ($i) => [$i->organization->id => $i->permissions->map->value->sort()->values()->all()])->sortKeys()->all();
        $users = collect($component->getAccessUsersProperty()->items())->pluck('email')->sort()->values()->all();

        return ['roles' => $roles, 'organizations' => $orgs, 'users' => $users];
    }

    #[Test]
    public function 利用者ごとの最高権限は_旧と新で同じ(): void
    {
        $expected = ['reader' => 'read', 'writer' => 'write', 'admin' => 'admin'];
        foreach ($expected as $who => $level) {
            $this->actingAs($this->{$who});
            foreach ($this->targets() as [$type, $id]) {
                $old = Livewire::test(OldPermissionDisplay::class, ['resourceId' => $id, 'resourceType' => $type])->instance();
                $new = Livewire::test(NewPermissionDisplay::class, ['resourceId' => $id, 'resourceType' => $type, 'surface' => 'tab'])->instance();

                $this->assertSame($level, $old->getCurrentUserHighestPermissionProperty()?->value, "旧: {$who} / {$type}");
                $this->assertSame($old->getCurrentUserHighestPermissionProperty()?->value, $new->getCurrentUserHighestPermissionProperty()?->value, "新が旧と違う: {$who} / {$type}");
                $this->assertEquals($old->getCurrentUserAllPermissionsProperty(), $new->getCurrentUserAllPermissionsProperty(), "全権限が違う: {$who} / {$type}");
            }
        }
    }

    #[Test]
    public function 書き込み以上の人に見せる一覧は_旧と新で同じ中身(): void
    {
        foreach (['writer', 'admin'] as $who) {
            $this->actingAs($this->{$who});
            foreach ($this->targets() as [$type, $id]) {
                $old = $this->listOf(Livewire::test(OldPermissionDisplay::class, ['resourceId' => $id, 'resourceType' => $type])->instance());
                $new = $this->listOf(Livewire::test(NewPermissionDisplay::class, ['resourceId' => $id, 'resourceType' => $type, 'surface' => 'tab'])->instance());

                $this->assertNotEmpty($old['roles'], "旧の一覧が空では比べられない: {$who} / {$type}");
                $this->assertContains('writer-p@example.test', $old['users'], "旧の一覧に書き込みの人が居る: {$who} / {$type}");
                $this->assertSame($old, $new, "一覧の中身が違う: {$who} / {$type}");
            }
        }
    }

    #[Test]
    public function 閲覧のみの人への一覧は_旧が渡し_v2が渡さない_意図して変えた差(): void
    {
        $this->actingAs($this->reader);
        foreach ($this->targets() as [$type, $id]) {
            $old = $this->listOf(Livewire::test(OldPermissionDisplay::class, ['resourceId' => $id, 'resourceType' => $type])->instance());
            $new = $this->listOf(Livewire::test(NewPermissionDisplay::class, ['resourceId' => $id, 'resourceType' => $type, 'surface' => 'tab'])->instance());

            $this->assertContains('writer-p@example.test', $old['users'], "旧は全員の名前とメールを渡す: {$type}");
            $this->assertSame(['roles' => [], 'organizations' => [], 'users' => []], $new, "v2 は閲覧のみの人に渡さない（CM-P55）: {$type}");
        }
    }

    #[Test]
    public function 対象を読めない人には_v2は開かせない_旧は呼び手に任せる(): void
    {
        $this->actingAs($this->outsider);
        foreach ($this->targets() as [$type, $id]) {
            Livewire::test(NewPermissionDisplay::class, ['resourceId' => $id, 'resourceType' => $type, 'surface' => 'tab'])->assertForbidden();
        }
    }

    /** @return list<int> */
    private function readableIds(object $component, string $key): array
    {
        $groups = $component->viewData($key);
        // 新は関係の種類で分かれている。全部の種類を合わせて旧と比べる
        $groups = $key === 'sections' ? collect($groups)->except('weak')->flatten(1) : $groups;

        return collect($groups)->flatten(1)->map(fn (array $i) => $i['ledger']->id)->sort()->values()->all();
    }

    #[Test]
    public function 関連レコードで読める記録の集合は_旧と新で同じ_読めない記録はどちらにも出ない(): void
    {
        $cases = [
            'reader' => [$this->inOpen->id],
            'writer' => [$this->inOpen->id],
            'admin' => [$this->inOpen->id, $this->inClosed->id],
        ];
        foreach ($cases as $who => $expected) {
            $this->actingAs($this->{$who});
            $old = Livewire::withoutLazyLoading()->test(OldRelatedLedgers::class, ['ledgerId' => $this->source->id]);
            $new = Livewire::withoutLazyLoading()->test(NewRelatedLedgers::class, ['ledgerId' => $this->source->id]);

            $oldIds = $this->readableIds($old, 'groupedResults');
            $newIds = $this->readableIds($new, 'sections');
            sort($expected);

            $this->assertSame($expected, $oldIds, "旧: {$who}");
            $this->assertSame($oldIds, $newIds, "新が旧と違う: {$who}");

            if (! in_array($this->inClosed->id, $expected, true)) {
                // 読めない記録の題は、どちらの画面にも出ない
                $old->assertDontSee('閉じている側の関連');
                $new->assertDontSee('閉じている側の関連');
            }
        }
    }
}
