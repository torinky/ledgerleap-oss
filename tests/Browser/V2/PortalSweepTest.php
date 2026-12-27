<?php

/**
 * マイポータル v2 のブラウザ試験（#639 の R8）。
 *
 * 3 人の利用者（管理者、実務担当者、点検者）で、幅 1280 と 375 の画面を開く。
 * 後から描く欄（#[Lazy]）は見える所まで送らないと描かれないので、下まで送ってから点検する。
 * 機械で判定できる項目（コンソールのエラー、横あふれ、描かれ残った骨組み、利用者ごとに出るべき欄）だけを見る。
 * 色、文言、使い心地は人が見る。
 */

use App\Enums\FolderPermissionType;
use App\Enums\WorkflowStatus;
use App\Models\Ledger;
use App\Models\LedgerDiff;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\Browser\Support\V2World;

beforeEach(function () {
    Carbon::setTestNow('2026-11-07 09:00:00');
    $this->world = V2World::build($this->getTenant());
    $this->world->define->forceFill(['workflow_enabled' => true])->save();

    $makeUser = function (string $name, FolderPermissionType $permission, array $permissions): User {
        $role = Role::findOrCreate('browser-portal-'.$permission->value, 'web')->givePermissionTo($permissions);
        RoleFolderPermission::create([
            'role_id' => $role->id,
            'folder_id' => $this->world->folder->id,
            'permission' => $permission->value,
            'modifier_id' => $this->world->user->id,
        ]);

        return User::factory()->create(['name' => $name])->assignRole($role);
    };
    $this->clerk = $makeUser('実務 花子', FolderPermissionType::WRITE, ['view_ledgers', 'create_ledgers', 'update_ledgers']);
    $this->inspector = $makeUser('点検 一郎', FolderPermissionType::INSPECT, ['view_ledgers']);

    // 実務担当者の差し戻し（理由つき）と、点検者が担当の点検待ち。
    $record = function (User $creator, WorkflowStatus $status, array $diff) {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->world->define->id,
            'status' => $status,
            'content' => ['会議室の備品の発注', '来週の会議に間に合わせる'],
            'creator_id' => $creator->id,
            'modifier_id' => $creator->id,
        ]);
        $d = LedgerDiff::factory()->create(array_merge([
            'ledger_id' => $ledger->id,
            'ledger_define_id' => $this->world->define->id,
            'creator_id' => $creator->id,
            'inspector_id' => null,
            'approver_id' => null,
            'status' => $status,
        ], $diff));
        DB::table('ledgers')->where('id', $ledger->id)->update(['latest_diff_id' => $d->id]);
    };
    $record($this->clerk, WorkflowStatus::DRAFT, [
        'returned_at' => now()->subDay(),
        'comments' => '見積書が添付されていません。見積書を添えて、金額の根拠を用途の欄に書き足してから、もう一度出してください。',
    ]);
    $record($this->clerk, WorkflowStatus::PENDING_INSPECTION, ['inspector_id' => $this->inspector->id]);

    app(PermissionRegistrar::class)->forgetCachedPermissions();
    app(UserService::class)->flushAllUserPermissionsCache();
    app(UserService::class)->clearFolderPermissionCache();
    app(TenantAccessService::class)->clearAllCache();
});

/** ポータルを開き、後から描く欄が描かれるまで下へ送る。エラーページなら止める。 */
function portalVisit(User $user, int $width)
{
    test()->actingAs($user);
    $page = visit(route('my-portal', ['tenant' => test()->world->tenant->id], false))->resize($width, 812)->wait(1);
    $text = (string) $page->script('document.body.innerText.slice(0, 80)');
    expect($text)->not->toMatch('/^\s*(403|404|419|500|503)\b/u', "ポータルがエラーページになっている: {$text}");

    for ($i = 0; $i < 6; $i++) {
        $page->script('window.scrollBy(0, 600)');
        $page->wait(1);
    }
    $page->script('window.scrollTo(0, 0)');

    return $page->wait(1);
}

const PORTAL_SECTIONS_JS = "[...document.querySelectorAll('[data-m^=\"ポータル: \"]')].map((el) => el.getAttribute('data-m'))";

dataset('portal users', [
    '管理者' => ['manager'],
    '実務担当者' => ['clerk'],
    '点検者' => ['inspector'],
]);

dataset('portal widths', [1280, 375]);

function portalUser(string $key): User
{
    return $key === 'manager' ? test()->world->user : test()->{$key};
}

it('後から描く欄がすべて描かれ、コンソールにエラーが出ず、横にあふれない', function (string $key, int $width) {
    $page = portalVisit(portalUser($key), $width);

    expect($page->script("document.querySelectorAll('[aria-busy=true]').length"))->toBe(0, '骨組みのまま残った欄がある');
    expect($page->script('document.documentElement.scrollWidth - document.documentElement.clientWidth'))->toBeLessThanOrEqual(0, "{$width}px で横にあふれた（px）");
    $page->assertNoJavaScriptErrors();
})->with('portal users')->with('portal widths')->group('MP-sweep');

it('利用者ごとに、出るべき欄が出る', function (string $key, array $expected, array $absent) {
    $sections = portalVisit(portalUser($key), 1280)->script(PORTAL_SECTIONS_JS);

    foreach ($expected as $name) {
        expect($sections)->toContain("ポータル: {$name}");
    }
    foreach ($absent as $name) {
        expect($sections)->not->toContain("ポータル: {$name}");
    }
})->with([
    // 管理者には自分の待ちが無いので、ほかの人の分だけを出す（MP-A05）。
    '管理者' => ['manager', ['見出し', 'はじめに', '続きから', 'フォルダーから探す', 'あなたのロールと権限'], []],
    // 実務担当者は差し戻しを未処理の申請に持ち、点検待ちの申請を自分の申請に持つ。
    '実務担当者' => ['clerk', ['未処理の申請', '自分の申請', '続きから'], []],
    '点検者' => ['inspector', ['未処理の申請'], []],
])->group('MP-sweep');

it('375px で差し戻しの理由が 2 行に収まり、横にあふれない', function () {
    $page = portalVisit(test()->clerk, 375);

    $lines = $page->script("(() => { const el = document.querySelector('[data-m=\"ポータル: 未処理の申請\"] .line-clamp-2'); if (! el) { return null; } return Math.round(el.getBoundingClientRect().height / parseFloat(getComputedStyle(el).lineHeight)); })()");
    expect($lines)->not->toBeNull('差し戻しの理由が見つからない')->and($lines)->toBeLessThanOrEqual(2);
    expect($page->script('document.documentElement.scrollWidth - document.documentElement.clientWidth'))->toBeLessThanOrEqual(0);
})->group('MP-sweep');
