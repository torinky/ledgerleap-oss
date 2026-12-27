<?php

use App\Enums\FolderPermissionType;
use App\Http\Requests\Api\V1\Etl\LedgerTransferRequest;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDeletion;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Repositories\WritableFolderRepository;
use App\Services\Bi\LedgerTransferSettingService;
use App\Services\Ledger\LedgerArchiveService;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Stancl\Tenancy\Facades\Tenancy;

// IMP-06c（#440）ETL 向けの口。
// 1 リクエスト 1 テナントで、転送の対象に選ばれた定義のレコードだけを列名キーの型付きで返す。
// ホストは絶対 URL で渡す（ApiTenantBoundaryTest の冒頭の注記を参照）。

/**
 * ロールに各テナントの先頭フォルダの権限を与え、利用者に付ける。
 *
 * @param  array<int, Tenant>  $tenants
 */
function transferTestGrant(User $user, string $roleName, array $tenants, FolderPermissionType $permission = FolderPermissionType::READ, array $permissions = []): Role
{
    $role = Role::findOrCreate($roleName, 'web');
    foreach ($permissions as $name) {
        // view_ledgers はシーダーで入る権限で、テストの DB には無い
        $role->givePermissionTo(Permission::findOrCreate($name, 'web'));
    }
    $user->assignRole($role);
    foreach ($tenants as $tenant) {
        DB::table('role_folder_permissions')->insertOrIgnore([
            'role_id' => $role->id,
            'folder_id' => transferTestRootFolder($tenant)->id,
            'permission' => $permission->value,
            'modifier_id' => $user->id,
        ]);
    }
    transferTestFlush($user);

    return $role;
}

function transferTestRootFolder(Tenant $tenant): Folder
{
    return Folder::withoutGlobalScopes()->where('tenant_id', $tenant->id)->whereNull('parent_id')->orderBy('id')->first()
        ?? Folder::withoutGlobalScopes()->where('tenant_id', $tenant->id)->orderBy('id')->first()
        ?? Folder::factory()->for($tenant)->create();
}

function transferTestFlush(User $user): void
{
    app(UserService::class)->flushAllUserPermissionsCache();
    app(TenantAccessService::class)->clearAllCache();
    app(WritableFolderRepository::class)->clearAllCache($user);
}

/**
 * 点検日（YMD）、測定値（number）、判定（select）、確認項目（chk）を持つ定義。
 * 列 ID は 0、1、3、4（2 は削除済みの欠番を想定）。
 */
function transferTestDefine(Folder $folder, string $title): LedgerDefine
{
    return LedgerDefine::factory()->create([
        'title' => $title,
        'folder_id' => $folder->id,
        'column_define' => [
            ['id' => 0, 'name' => '点検日', 'type' => 'YMD', 'order' => 1],
            ['id' => 1, 'name' => '測定値', 'type' => 'number', 'order' => 2],
            ['id' => 3, 'name' => '判定', 'type' => 'select', 'order' => 3, 'options' => ['良', '否']],
            ['id' => 4, 'name' => '確認項目', 'type' => 'chk', 'order' => 4, 'options' => ['外観', '異音']],
        ],
    ]);
}

/**
 * content は列 ID を添字にした配列で、欠番（2）も空文字で埋めて ID 順に渡す。
 * AsColumnArrayJson::set() は代入の時点で array_values() を掛けるため、欠番のある配列を
 * 代入すると保存時の正規化より先に添字が詰まる。アプリの経路も ID 順にそろえてから代入する。
 */
function transferTestLedger(LedgerDefine $define, array $content = []): Ledger
{
    $content = array_replace([0 => '2026-09-01', 1 => '12.5', 2 => '', 3 => '良', 4 => ['外観']], $content);
    ksort($content);

    return Ledger::factory()->create([
        'ledger_define_id' => $define->id,
        'content' => $content,
    ]);
}

beforeEach(function () {
    Queue::fake();
    config(['tenancy.central_domains' => ['127.0.0.1']]);
    tenancy()->end();

    $this->tenantA = Tenant::create(['name' => '設備部']);
    $this->tenantA->domains()->create(['domain' => 'localhost']);
    $this->tenantB = Tenant::create(['name' => '品質部']);

    // 転送の設定を切り替える管理者
    $this->manager = User::factory()->create();
    transferTestGrant($this->manager, 'transfer-manager-role', [$this->tenantA, $this->tenantB], FolderPermissionType::ADMIN, ['manage_ledger_transfer']);

    // ETL の主体。両テナントに所属し、専用の権限と etl:* のトークンを持つ
    $this->etl = User::factory()->create();
    transferTestGrant($this->etl, 'transfer-etl-role', [$this->tenantA, $this->tenantB], FolderPermissionType::READ, ['transfer_ledger_records']);
    $this->etlToken = $this->etl->createToken('etl', ['etl:*'])->plainTextToken;

    $settings = app(LedgerTransferSettingService::class);

    Tenancy::initialize($this->tenantA);
    $this->folderA = transferTestRootFolder($this->tenantA);
    $this->subFolderA = Folder::factory()->create(['title' => '第二工場', 'parent_id' => $this->folderA->id]);
    $this->defineOn = transferTestDefine($this->subFolderA, '設備点検表');
    $this->defineOff = transferTestDefine($this->folderA, '作業メモ');
    $settings->setFolderTransfer($this->manager, $this->folderA, true);
    $settings->setDefineTransfer($this->manager, $this->defineOff, false);
    $settings->setPattern($this->manager, $this->defineOn, '点検型');
    $this->ledgerOn = transferTestLedger($this->defineOn);
    $this->ledgerOff = transferTestLedger($this->defineOff);
    tenancy()->end();

    Tenancy::initialize($this->tenantB);
    $folderB = transferTestRootFolder($this->tenantB);
    $this->defineB = transferTestDefine($folderB, '他部門の点検表');
    $settings->setFolderTransfer($this->manager, $folderB, true);
    $this->ledgerB = transferTestLedger($this->defineB);
    tenancy()->end();
});

function transferTestUrl(Tenant $tenant, string $path): string
{
    return "http://127.0.0.1/{$tenant->id}/api/v1/etl/{$path}";
}

test('returns typed content keyed by column name for transfer-enabled definitions only', function () {
    $response = $this->withToken($this->etlToken)
        ->getJson(transferTestUrl($this->tenantA, 'ledgers'))
        ->assertOk();

    $data = $response->json('data');
    expect($data)->toHaveCount(1);

    $record = $data[0];
    expect($record['record_id'])->toBe($this->ledgerOn->id)
        ->and($record['tenant_id'])->toBe((string) $this->tenantA->id)
        ->and($record['deleted'])->toBeFalse()
        ->and($record['define_title'])->toBe('設備点検表')
        ->and($record['analytics_pattern'])->toBe('点検型')
        ->and($record['tags'])->not->toContain('点検型')
        ->and($record['folder_id'])->toBe($this->subFolderA->id)
        ->and($record['folder_path'])->toContain('第二工場')
        ->and($record['column_names'])->toBe(['点検日', '測定値', '判定', '確認項目'])
        ->and($record['content'])->toBe([
            '点検日' => '2026-09-01',
            '測定値' => 12.5,
            '判定' => '良',
            '確認項目' => ['外観'],
        ])
        ->and($record)->not->toHaveKey('attachment_text');

    expect($response->json('meta.document_id_format'))->toBe('{tenant_id}:{record_id}')
        ->and($response->json('meta.external_version_field'))->toBe('transfer_version')
        ->and($response->json('meta.external_version_type'))->toBe('external_gte')
        // #498 §2.1: transfer_version は changed_at（同期の時刻）のマイクロ秒単位の UNIX タイムスタンプ。
        ->and($record['transfer_version'])->toBe((int) Carbon::parse($this->ledgerOn->fresh()->getRawOriginal('changed_at'), config('app.timezone'))->format('Uu'));
});

test('never mixes rows of another tenant, in path form and domain form', function () {
    foreach ([transferTestUrl($this->tenantA, 'ledgers'), 'http://localhost/api/v1/etl/ledgers'] as $url) {
        $data = $this->withToken($this->etlToken)->getJson($url)->assertOk()->json('data');

        expect(collect($data)->pluck('tenant_id')->unique()->all())->toBe([(string) $this->tenantA->id])
            ->and(collect($data)->pluck('record_id')->all())->not->toContain($this->ledgerB->id);
    }

    $dataB = $this->withToken($this->etlToken)->getJson(transferTestUrl($this->tenantB, 'ledgers'))->assertOk()->json('data');
    expect(collect($dataB)->pluck('record_id')->all())->toBe([$this->ledgerB->id]);
});

test('refuses a token without the explicit etl ability', function () {
    $wildcard = $this->etl->createToken('wildcard')->plainTextToken;   // 既定の ['*']
    $mcp = $this->etl->createToken('mcp', ['mcp:*'])->plainTextToken;

    $this->withToken($wildcard)->getJson(transferTestUrl($this->tenantA, 'ledgers'))->assertForbidden();
    $this->withToken($mcp)->getJson(transferTestUrl($this->tenantA, 'schema'))->assertForbidden();
});

test('refuses a user without the transfer permission even with an etl token', function () {
    $reader = User::factory()->create();
    transferTestGrant($reader, 'transfer-plain-reader', [$this->tenantA]);
    $token = $reader->createToken('etl', ['etl:*'])->plainTextToken;

    foreach (['ledgers', 'ledger-deletions', 'readable-folders', 'schema'] as $path) {
        $this->withToken($token)->getJson(transferTestUrl($this->tenantA, $path))->assertForbidden();
    }
});

test('refuses a tenant the etl user does not belong to', function () {
    $other = Tenant::create(['name' => '経理部']);

    $this->withToken($this->etlToken)->getJson(transferTestUrl($other, 'ledgers'))->assertForbidden();
});

test('rejects parameters outside the allow list instead of ignoring them', function () {
    $this->withToken($this->etlToken)
        ->getJson(transferTestUrl($this->tenantA, 'ledgers').'?q=点検&status=approved')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['q', 'status']);
});

test('narrows by definition, folder and tag within the transfer targets only', function () {
    $url = transferTestUrl($this->tenantA, 'ledgers');

    $ids = fn (string $query) => collect($this->withToken($this->etlToken)->getJson($url.$query)->assertOk()->json('data'))->pluck('record_id')->all();

    expect($ids("?ledger_define_id={$this->defineOff->id}"))->toBe([])
        ->and($ids("?folder_id={$this->subFolderA->id}"))->toBe([$this->ledgerOn->id])
        ->and($ids('?tags=点検型'))->toBe([$this->ledgerOn->id])
        ->and($ids('?tags=存在しないタグ'))->toBe([]);
});

test('pages by id inside a fixed window and returns the start of the next run', function () {
    tenancy()->initialize($this->tenantA);
    $second = transferTestLedger($this->defineOn, [1 => '3']);
    tenancy()->end();

    $url = transferTestUrl($this->tenantA, 'ledgers');
    $first = $this->withToken($this->etlToken)->getJson($url.'?'.http_build_query(['limit' => 1, 'ledger_define_id' => $this->defineOn->id]))->assertOk();

    expect($first->json('data.0.record_id'))->toBe($this->ledgerOn->id)
        ->and($first->json('meta.has_more'))->toBeTrue();

    // meta.next をそのまま送れば、絞り込みと件数も引き継がれる
    $next = $first->json('meta.next');
    expect($next)->toMatchArray(['limit' => 1, 'ledger_define_id' => (string) $this->defineOn->id, 'last_id' => $this->ledgerOn->id])
        ->and($next)->not->toHaveKey('updated_after');
    $rest = $this->withToken($this->etlToken)->getJson($url.'?'.http_build_query($next))->assertOk();

    expect($rest->json('data.0.record_id'))->toBe($second->id)
        ->and($rest->json('data.0.content.測定値'))->toEqual(3)
        ->and($rest->json('meta.has_more'))->toBeFalse()
        ->and($rest->json('meta.window.updated_before'))->toBe($next['updated_before']);

    $nextRun = Carbon::parse($rest->json('meta.next_run.updated_after'));
    expect($nextRun->diffInSeconds(Carbon::parse($next['updated_before'])))->toEqual(60);
});

test('includes attachment text only when asked', function () {
    tenancy()->initialize($this->tenantA);
    $ledger = $this->ledgerOn->fresh();
    // 実データの形: 列 ID → ファイルのキー → ['meta']['content']（ProcessAttachedFile が書く）
    $ledger->content_attached = ['', '', '', '', [
        'a1b2.pdf' => ['meta' => ['content' => '添付の本文'], 'text' => 'a1b2.pdf'],
        'c3d4.pdf' => ['meta' => ['content' => '二つ目の本文'], 'text' => 'c3d4.pdf'],
    ]];
    $ledger->save();
    tenancy()->end();

    $record = $this->withToken($this->etlToken)
        ->getJson(transferTestUrl($this->tenantA, 'ledgers').'?include_attachment_text=1')
        ->assertOk()
        ->json('data.0');

    expect($record['attachment_text'])->toBe(['確認項目' => ['添付の本文', '二つ目の本文']]);
});

test('returns deleted records with a mark and a transfer version not below the last one sent', function () {
    $sentTransferVersion = $this->withToken($this->etlToken)->getJson(transferTestUrl($this->tenantA, 'ledgers'))->assertOk()->json('data.0.transfer_version');

    tenancy()->initialize($this->tenantA);
    $version = (int) $this->ledgerOn->fresh()->version;
    app(LedgerArchiveService::class)->archiveAndDelete($this->ledgerOn->fresh(), 'manual');
    app(LedgerArchiveService::class)->archiveAndDelete($this->ledgerOff->fresh(), 'manual');
    tenancy()->end();

    $response = $this->withToken($this->etlToken)
        ->getJson(transferTestUrl($this->tenantA, 'ledger-deletions'))
        ->assertOk();

    // 転送の対象かどうかで絞らない。対象から外したあとの削除も受け側へ届ける
    $byRecord = collect($response->json('data'))->keyBy('record_id');
    expect($byRecord->keys()->all())->toBe([$this->ledgerOn->id, $this->ledgerOff->id])
        ->and($byRecord[$this->ledgerOn->id]['deleted'])->toBeTrue()
        ->and($byRecord[$this->ledgerOn->id]['version'])->toBe($version)
        ->and($byRecord[$this->ledgerOn->id]['transfer_version'])->toBeGreaterThanOrEqual($sentTransferVersion)
        ->and($byRecord[$this->ledgerOn->id])->not->toHaveKey('content');

    $this->withToken($this->etlToken)
        ->getJson(transferTestUrl($this->tenantA, 'ledger-deletions').'?last_id='.$response->json('meta.next_run.last_id'))
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

test('reflects a permission change on the next call of the readable folder map', function () {
    $url = transferTestUrl($this->tenantA, 'readable-folders');
    $viewer = User::factory()->create();
    $role = transferTestGrant($viewer, 'transfer-viewer-role', [$this->tenantA], FolderPermissionType::READ, ['view_ledgers']);

    $row = fn () => collect($this->withToken($this->etlToken)->getJson($url)->assertOk()->json('data'))->firstWhere('user_id', $viewer->id);

    $before = $this->withToken($this->etlToken)->getJson($url)->assertOk();
    expect($row()['readable_folder_ids'])->toContain($this->folderA->id, $this->subFolderA->id);

    // 権限の行を消しても権限の行の最終更新は動かない。作り直しの合図は mapping_hash で出す。
    DB::table('role_folder_permissions')->where('role_id', $role->id)->delete();

    $after = $this->withToken($this->etlToken)->getJson($url)->assertOk();
    expect($row())->toBeNull()
        ->and($after->json('meta.mapping_hash'))->not->toBe($before->json('meta.mapping_hash'));
});

test('lists accepted parameters and column types per pattern', function () {
    $schema = $this->withToken($this->etlToken)->getJson(transferTestUrl($this->tenantA, 'schema'))->assertOk()->json();

    expect($schema['endpoints']['ledgers']['parameters'])->toBe(LedgerTransferRequest::allowedParameters())
        ->and($schema['transfer_enabled_define_count'])->toBe(1);

    $pattern = collect($schema['columns_by_pattern'])->firstWhere('analytics_pattern', '点検型');
    expect(collect($pattern['columns'])->mapWithKeys(fn ($c) => [$c['name'] => $c['value_types']])->all())->toBe([
        '点検日' => ['date'],
        '測定値' => ['number'],
        '判定' => ['string'],
        '確認項目' => ['array'],
    ]);
});

test('the set of transfer targets stays inside the initialized tenant', function () {
    // 行の問い合わせにも TenantScope が掛かるため、上の混入テストはこの集合が漏れても通る。
    // 集合そのものの境界をここで固定する。
    tenancy()->initialize($this->tenantA);
    $ids = app(LedgerTransferSettingService::class)->enabledDefineIds()->all();
    tenancy()->end();

    expect($ids)->toBe([$this->defineOn->id]);
});

test('leaves out a user who can read the folder but lacks view_ledgers', function () {
    // アプリの閲覧判定（LedgerDefinePolicy::ledgerView）は view_ledgers とフォルダの READ の両方を求める
    $folderOnly = User::factory()->create();
    transferTestGrant($folderOnly, 'transfer-folder-only-role', [$this->tenantA]);
    $viewer = User::factory()->create();
    transferTestGrant($viewer, 'transfer-full-viewer-role', [$this->tenantA], FolderPermissionType::READ, ['view_ledgers']);

    $ids = collect($this->withToken($this->etlToken)->getJson(transferTestUrl($this->tenantA, 'readable-folders'))->assertOk()->json('data'))->pluck('user_id')->all();

    expect($ids)->toContain($viewer->id)
        ->not->toContain($folderOnly->id);
});

test('includes a member of a child organization through a role given to the parent organization', function () {
    $role = Role::findOrCreate('transfer-org-role', 'web');
    $role->givePermissionTo(Permission::findOrCreate('view_ledgers', 'web'));
    DB::table('role_folder_permissions')->insertOrIgnore([
        'role_id' => $role->id,
        'folder_id' => $this->subFolderA->id,
        'permission' => FolderPermissionType::READ->value,
        'modifier_id' => $this->manager->id,
    ]);

    $parent = Organization::factory()->create(['name' => '本部']);
    $child = Organization::factory()->create(['name' => '課', 'parent_id' => $parent->id]);
    $parent->assignRole($role);
    $member = User::factory()->create();
    $member->organizations()->attach($child->id);
    transferTestFlush($member);

    $row = collect($this->withToken($this->etlToken)->getJson(transferTestUrl($this->tenantA, 'readable-folders'))->assertOk()->json('data'))
        ->firstWhere('user_id', $member->id);

    expect($row)->not->toBeNull()
        ->and($row['readable_folder_ids'])->toBe([$this->subFolderA->id]);
});

test('compares the window in the app timezone even when the caller sends another offset', function () {
    $updatedAt = Carbon::parse($this->ledgerOn->fresh()->getRawOriginal('updated_at'), config('app.timezone'));
    $after = $updatedAt->copy()->subMinute()->setTimezone('Asia/Tokyo')->toIso8601String();
    $before = $updatedAt->copy()->addMinute()->setTimezone('Asia/Tokyo')->toIso8601String();

    $ids = collect($this->withToken($this->etlToken)
        ->getJson(transferTestUrl($this->tenantA, 'ledgers').'?'.http_build_query(['updated_after' => $after, 'updated_before' => $before]))
        ->assertOk()
        ->json('data'))->pluck('record_id')->all();

    expect($ids)->toBe([$this->ledgerOn->id]);
});

test('does not move the deletion cursor past a deletion that has not completed', function () {
    tenancy()->initialize($this->tenantA);
    $archive = app(LedgerArchiveService::class);
    $first = $archive->archiveAndDelete($this->ledgerOn->fresh(), 'manual');
    // 同時に走った削除が、まだ本体を消している途中の状態
    $pending = LedgerDeletion::factory()->create(['ledger_define_id' => $this->defineOn->id, 'completed_at' => null]);
    $third = $archive->archiveAndDelete($this->ledgerOff->fresh(), 'manual');
    tenancy()->end();

    $url = transferTestUrl($this->tenantA, 'ledger-deletions');
    $response = $this->withToken($this->etlToken)->getJson($url)->assertOk();

    expect(collect($response->json('data'))->pluck('deletion_id')->all())->toBe([$first])
        ->and($response->json('meta.blocked_by_incomplete_deletion_id'))->toBe($pending->id)
        ->and($response->json('meta.next_run.last_id'))->toBe($first);

    tenancy()->initialize($this->tenantA);
    $pending->update(['completed_at' => now()]);
    tenancy()->end();

    $rest = $this->withToken($this->etlToken)->getJson($url.'?last_id='.$first)->assertOk();
    expect(collect($rest->json('data'))->pluck('deletion_id')->all())->toBe([$pending->id, $third])
        ->and($rest->json('meta.blocked_by_incomplete_deletion_id'))->toBeNull();
});

test('leaves out records of a soft-deleted definition', function () {
    tenancy()->initialize($this->tenantA);
    DB::table('ledger_defines')->where('id', $this->defineOn->id)->update(['deleted_at' => now()]);
    tenancy()->end();

    $this->withToken($this->etlToken)
        ->getJson(transferTestUrl($this->tenantA, 'ledgers'))
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

test('changes the scope hash when a definition joins the transfer or is renamed', function () {
    $url = transferTestUrl($this->tenantA, 'ledgers');
    $hash = fn () => $this->withToken($this->etlToken)->getJson($url)->assertOk()->json('meta.scope_hash');

    $initial = $hash();
    expect($initial)->toBe($hash());

    tenancy()->initialize($this->tenantA);
    app(LedgerTransferSettingService::class)->setDefineTransfer($this->manager, $this->defineOff->fresh(), true);
    tenancy()->end();
    $joined = $hash();
    expect($joined)->not->toBe($initial);

    tenancy()->initialize($this->tenantA);
    DB::table('ledger_defines')->where('id', $this->defineOn->id)->update(['title' => '設備点検表（改）']);
    tenancy()->end();
    expect($hash())->not->toBe($joined);
});

test('caps a future updated_before at the current time', function () {
    $future = now()->addDay()->toIso8601String();

    $before = $this->withToken($this->etlToken)
        ->getJson(transferTestUrl($this->tenantA, 'ledgers').'?'.http_build_query(['updated_before' => $future]))
        ->assertOk()
        ->json('meta.window.updated_before');

    expect(Carbon::parse($before)->lessThanOrEqualTo(now()))->toBeTrue();
});

test('raises the transfer version when only the workflow state changes', function () {
    $url = transferTestUrl($this->tenantA, 'ledgers');
    $before = $this->withToken($this->etlToken)->getJson($url)->assertOk()->json('data.0');

    // 点検依頼や承認は状態と担当者だけを変え、ledgers.version を据え置く（WorkflowService）
    tenancy()->initialize($this->tenantA);
    DB::table('ledgers')->where('id', $this->ledgerOn->id)->update([
        'status' => 'pending_inspection',
        'updated_at' => now()->addSeconds(5)->format('Y-m-d H:i:s'),
    ]);
    tenancy()->end();

    $this->travel(10)->seconds();
    $after = $this->withToken($this->etlToken)->getJson($url)->assertOk()->json('data.0');

    expect($after['version'])->toBe($before['version'])
        ->and($after['transfer_version'])->toBeGreaterThan($before['transfer_version']);
});

test('a row whose updated_at was moved to the past still arrives through changed_at', function () {
    // #498 §2.1: 増分は changed_at（同期の時刻）で取る。CSV 取り込みなどで updated_at
    // （業務の時刻）を過去へ書き換えても、changed_at は書き込んだ今の時刻になるため、
    // updated_after のカーソルにこの行が引っかかることを確かめる。
    $url = transferTestUrl($this->tenantA, 'ledgers');
    $cursor = now()->toIso8601String();

    $this->travel(1)->seconds();
    tenancy()->initialize($this->tenantA);
    DB::table('ledgers')->where('id', $this->ledgerOn->id)->update([
        'updated_at' => now()->subYear()->format('Y-m-d H:i:s'),
    ]);
    tenancy()->end();

    $ids = collect($this->withToken($this->etlToken)
        ->getJson($url.'?'.http_build_query(['updated_after' => $cursor]))
        ->assertOk()
        ->json('data'))->pluck('record_id')->all();

    expect($ids)->toContain($this->ledgerOn->id);
});

test('a restored record wins over its deletion record', function () {
    tenancy()->initialize($this->tenantA);
    $defineId = $this->defineOn->id;
    app(LedgerArchiveService::class)->archiveAndDelete($this->ledgerOn->fresh(), 'define_cascade');
    $this->defineOn->fresh()->delete();
    tenancy()->end();

    $deletion = $this->withToken($this->etlToken)->getJson(transferTestUrl($this->tenantA, 'ledger-deletions'))->assertOk()->json('data.0');

    $this->travel(5)->seconds();
    Artisan::call('ledger-define:restore', ['tenant' => $this->tenantA->id, 'id' => $defineId, '--by' => 'test']);

    $record = collect($this->withToken($this->etlToken)->getJson(transferTestUrl($this->tenantA, 'ledgers'))->assertOk()->json('data'))
        ->firstWhere('record_id', $this->ledgerOn->id);

    // 受け側は external_gte で、版の大きい方が残る
    expect($record)->not->toBeNull()
        ->and($record['transfer_version'])->toBeGreaterThan($deletion['transfer_version']);
});
