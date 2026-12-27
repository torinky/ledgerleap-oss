<?php

namespace Tests\Feature\Services;

use App\Enums\FolderPermissionType;
use App\Jobs\LedgerDefine\RebuildIdentityValuesForDefine;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\Ledger\IdentityValueIndex;
use App\Services\UserService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tests\Traits\DatabaseMigrationsOnce;

/**
 * #676 U2: 名前の逆引きの控え（IdentityValueIndex）の試験。
 * Mroonga の表（TokenTable の辞書）を使うので DatabaseMigrationsOnce を使う。
 */
#[Group('database-migrations')]
class IdentityValueIndexTest extends TestCase
{
    use DatabaseMigrationsOnce;

    protected bool $fakeQueue = true;

    private User $user;

    private Folder $folder;

    private LedgerDefine $define;

    protected function getTablesToTruncateForMigrationsOnce(): array
    {
        return ['ledgers', 'ledger_chunks', 'attached_files', 'activity_log', 'taggables', 'tags', 'role_folder_permissions', 'folders', 'ledger_defines', 'ledger_identity_values', 'ledger_identity_terms'];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDatabaseMigrationsOnce();
        config(['rag.enabled' => false]);

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'view_ledgers']));
        $role = Role::firstOrCreate(['name' => 'u2_reader']);
        $this->user->assignRole($role);
        app(UserService::class)->clearUserPermissionsCache($this->user);

        $this->folder = Folder::factory()->create(['creator_id' => $this->user->id, 'modifier_id' => $this->user->id]);
        RoleFolderPermission::create(['role_id' => $role->id, 'folder_id' => $this->folder->id, 'permission' => FolderPermissionType::READ->value, 'modifier_id' => $this->user->id]);
        $this->define = $this->makeDefine($this->folder);
    }

    protected function tearDown(): void
    {
        $this->tearDownDatabaseMigrationsOnce();
        parent::tearDown();
    }

    /** 列: 0 注文番号（自動採番）、1 題、2 取引先（印）、3 本文、4 備考（印なし）。 */
    private function makeDefine(Folder $folder, bool $markPartner = true): LedgerDefine
    {
        return LedgerDefine::factory()->create([
            'folder_id' => $folder->id,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
            'column_define' => $this->columns($markPartner),
        ]);
    }

    private function columns(bool $markPartner): array
    {
        return [
            ['id' => 0, 'name' => '注文番号', 'type' => 'auto_number', 'order' => 1, 'options' => ['prefix' => 'ORD-', 'digits' => 6, 'revision' => ''], 'display_level' => 1],
            ['id' => 1, 'name' => '題', 'type' => 'text', 'order' => 2, 'options' => [], 'display_level' => 1],
            ['id' => 2, 'name' => '取引先', 'type' => 'text', 'order' => 3, 'options' => [], 'display_level' => 2, 'disclose_identity' => $markPartner],
            ['id' => 3, 'name' => '本文', 'type' => 'textarea', 'order' => 4, 'options' => [], 'display_level' => 3],
            ['id' => 4, 'name' => '備考', 'type' => 'text', 'order' => 5, 'options' => [], 'display_level' => 3],
        ];
    }

    private function ledger(array $content, ?LedgerDefine $define = null): Ledger
    {
        $content += [0 => '', 1 => '', 2 => '', 3 => '', 4 => ''];
        ksort($content);

        return Ledger::factory()->create([
            'ledger_define_id' => ($define ?? $this->define)->id,
            'content' => $content,
            'creator_id' => $this->user->id,
            'modifier_id' => $this->user->id,
        ]);
    }

    private function values(int $ledgerId): array
    {
        return DB::table('ledger_identity_values')->where('ledger_id', $ledgerId)->orderBy('column_id')->pluck('value', 'column_id')->all();
    }

    private function hasTerm(string $term): bool
    {
        return DB::table('ledger_identity_terms')->where('term', $term)->exists();
    }

    private function index(): IdentityValueIndex
    {
        return app(IdentityValueIndex::class);
    }

    #[Test]
    public function creating_updating_and_deleting_a_ledger_keeps_the_index_and_the_dictionary_in_step(): void
    {
        $ledger = $this->ledger([0 => 'ORD-000042', 1 => '題', 2 => '東京ポンプ工業', 4 => '備考の値']);

        $this->assertSame([0 => 'ord-000042', 2 => '東京ポンプ工業'], $this->values($ledger->id), '印の無い列と空の値は入れない');
        $this->assertTrue($this->hasTerm('ord-000042'));
        $this->assertTrue($this->hasTerm('東京ポンプ工業'));

        $ledger->content = [0 => 'ORD-000042', 1 => '題', 2 => '大阪精機', 3 => '', 4 => ''];
        $ledger->save();

        $this->assertSame([0 => 'ord-000042', 2 => '大阪精機'], $this->values($ledger->id));
        $this->assertTrue($this->hasTerm('大阪精機'));

        $ledger->delete();

        $this->assertSame([], $this->values($ledger->id));
    }

    #[Test]
    public function short_long_and_empty_values_are_not_indexed_and_array_values_become_one_row_each(): void
    {
        $long = str_repeat('あ', 192);
        $ledger = $this->ledger([0 => 'A', 2 => $long]);
        $this->assertSame([], $this->values($ledger->id));

        $columns = $this->columns(true);
        $columns[2] = ['id' => 2, 'name' => '担当', 'type' => 'user_name', 'order' => 3, 'options' => [], 'display_level' => 2, 'disclose_identity' => true];
        $define = LedgerDefine::factory()->create(['folder_id' => $this->folder->id, 'creator_id' => $this->user->id, 'modifier_id' => $this->user->id, 'column_define' => $columns]);
        $multi = $this->ledger([2 => ['山田太郎', '鈴木花子', '山田太郎']], $define);

        $rows = DB::table('ledger_identity_values')->where('ledger_id', $multi->id)->pluck('value')->sort()->values()->all();
        $this->assertSame(['山田太郎', '鈴木花子'], $rows);
    }

    #[Test]
    public function removing_the_mark_removes_the_rows_of_that_column_after_the_job_runs(): void
    {
        $ledger = $this->ledger([0 => 'ORD-000050', 2 => '東京ポンプ工業']);
        $this->assertArrayHasKey(2, $this->values($ledger->id));

        $this->define->update(['column_define' => $this->columns(false)]);
        Queue::assertPushed(RebuildIdentityValuesForDefine::class, fn ($job) => $job->ledgerDefineId === $this->define->id);

        app()->call([new RebuildIdentityValuesForDefine($this->define->id), 'handle']);

        $this->assertSame([0 => 'ord-000050'], $this->values($ledger->id));
    }

    #[Test]
    public function saving_a_define_without_a_change_in_marked_columns_does_not_queue_a_rebuild(): void
    {
        $columns = $this->columns(true);
        $columns[1]['name'] = '題名';
        $this->define->update(['column_define' => $columns]);

        Queue::assertNotPushed(RebuildIdentityValuesForDefine::class);
    }

    #[Test]
    public function lookup_finds_a_partner_record_whose_marked_value_is_written_in_a_japanese_sentence(): void
    {
        $partner = $this->ledger([0 => 'ORD-000042', 1 => '基本契約', 2 => '東京ポンプ工業']);
        $source = $this->ledger([0 => 'ORD-000099', 1 => '連絡', 3 => '先日、東京ポンプ工業の山田さんから納期の連絡があった。']);

        $rows = $this->index()->lookup($source, [$this->define->id], 50);

        $this->assertCount(1, $rows);
        $this->assertSame($partner->id, $rows[0]['ledger_id']);
        $this->assertSame(2, $rows[0]['column_id']);
        $this->assertSame('東京ポンプ工業', $rows[0]['value']);
    }

    #[Test]
    public function lookup_matches_an_order_number_regardless_of_case(): void
    {
        $partner = $this->ledger([0 => 'ORD-000042', 1 => '注文']);
        $source = $this->ledger([0 => 'ORD-000099', 3 => '参照: ord-000042 の件']);

        $rows = $this->index()->lookup($source, [$this->define->id], 50);

        $this->assertSame([$partner->id], array_column($rows, 'ledger_id'));
    }

    #[Test]
    public function lookup_does_not_return_a_record_of_another_tenant_or_of_an_unreadable_define(): void
    {
        // 他のテナントの同じ値（辞書は共有でも、控えをテナントで絞って引く）
        DB::table('ledger_identity_values')->insert(['tenant_id' => 'another-tenant', 'ledger_define_id' => $this->define->id, 'ledger_id' => 999999, 'column_id' => 2, 'value' => '東京ポンプ工業', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('ledger_identity_terms')->insertOrIgnore([['term' => '東京ポンプ工業']]);

        $hiddenFolder = Folder::factory()->create(['creator_id' => $this->user->id, 'modifier_id' => $this->user->id]);
        $hiddenDefine = $this->makeDefine($hiddenFolder);
        $hidden = $this->ledger([1 => '隠れた', 2 => '東京ポンプ工業'], $hiddenDefine);
        $source = $this->ledger([3 => '東京ポンプ工業の件']);

        $this->assertSame([], $this->index()->lookup($source, [$this->define->id], 50), '他のテナントと、読めない台帳は返さない');
        $this->assertSame([$hidden->id], array_column($this->index()->lookup($source, [$hiddenDefine->id], 50), 'ledger_id'), '台帳を渡せば返る');
    }

    #[Test]
    public function the_open_records_own_values_are_not_clues(): void
    {
        $source = $this->ledger([0 => 'ORD-000007', 2 => '東京ポンプ工業', 3 => '東京ポンプ工業と ORD-000007 の件']);
        $other = $this->ledger([0 => 'ORD-000008', 1 => '別件', 2 => '大阪精機']);

        $this->assertSame([], $this->index()->lookup($source, [$this->define->id], 50));

        $source2 = $this->ledger([0 => 'ORD-000009', 3 => '大阪精機の件']);
        $this->assertSame([$other->id], array_column($this->index()->lookup($source2, [$this->define->id], 50), 'ledger_id'));
    }

    #[Test]
    public function the_command_rebuilds_rows_for_records_saved_without_the_observer(): void
    {
        $ledger = $this->ledger([0 => 'ORD-000070', 2 => '東京ポンプ工業']);
        DB::table('ledger_identity_values')->truncate();
        DB::table('ledger_identity_terms')->truncate();
        $this->assertSame([], $this->values($ledger->id));

        $this->artisan('ledger:rebuild-identity-values', ['--tenant' => tenant('id')])->assertSuccessful();

        $this->assertSame([0 => 'ord-000070', 2 => '東京ポンプ工業'], $this->values($ledger->id));
        $this->assertTrue($this->hasTerm('東京ポンプ工業'));

        // 使われなくなった語は、作り直しで辞書から消える
        DB::table('ledger_identity_terms')->insertOrIgnore([['term' => '消えるはずの語']]);
        $this->artisan('ledger:rebuild-identity-values')->assertSuccessful();
        $this->assertFalse($this->hasTerm('消えるはずの語'));
        $this->assertTrue($this->hasTerm('東京ポンプ工業'));
    }
}
