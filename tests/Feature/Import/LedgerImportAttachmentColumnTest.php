<?php

namespace Tests\Feature\Import;

use App\Enums\AttachedFileStatus;
use App\Enums\FolderPermissionType;
use App\Enums\LedgerImportAttachmentStatus;
use App\Enums\WorkflowStatus;
use App\Helpers\AttachedFilePathHelper;
use App\Imports\LedgerImport;
use App\Imports\LedgerImportPreflight;
use App\Imports\LedgerImportTargets;
use App\Jobs\Ledger\ProcessAttachedFile;
use App\Models\AttachedFile;
use App\Models\ColumnDefine;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerImportAttachment;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Services\Ledger\LedgerImportWriter;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * ADR 8（`内部の設計メモ`）の判定表を、
 * 実際に書き込んで確かめる（#498 §3 スプリント 4a、§4 テスト計画）。
 *
 * セルは「この行に足す添付の一覧」であり、書かれていない添付は外さない。
 * JSON のハッシュ名は、この行の添付を指せば残し、同じ台帳定義の別の行の削除されていない添付を
 * 指し保管領域にファイルがあれば複製して付け直し、どちらでもなければ元の名前で添付待ちにする。
 */
#[CoversClass(LedgerImportWriter::class)]
class LedgerImportAttachmentColumnTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected User $user;

    protected LedgerDefine $ledgerDefine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->tenant = $this->getTenant();

        Storage::fake('public');
        Storage::fake('local');

        $this->user = User::factory()->create();
        $this->actingAs($this->user);

        $this->ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'workflow_enabled' => false,
            'column_define' => [
                new ColumnDefine(0, '氏名', 'text', 1, [], false, false, 1, '', [], 1, null),
                new ColumnDefine(1, '添付', 'files', 1, [], false, false, 1, '', [], 1, null),
            ],
        ]);

        // ledgerView（閲覧権限。折り紙 §3 契約の付け直しの境界）を満たすロールを既定で与える。
        // 「閲覧できない実行者」のテストだけ、別のロール無しの利用者を使う。
        $this->grantLedgerView($this->user);
    }

    private function grantLedgerView(User $user): void
    {
        $role = Role::firstOrCreate(['name' => 'attachment-column-test-role-'.$user->id, 'guard_name' => 'web']);
        $role->givePermissionTo(Permission::firstOrCreate(['name' => 'view_ledgers', 'guard_name' => 'web']));
        $role->givePermissionTo(Permission::firstOrCreate(['name' => 'update_ledgers', 'guard_name' => 'web']));
        $user->assignRole($role);

        if ($this->ledgerDefine->folder) {
            RoleFolderPermission::create([
                'role_id' => $role->id,
                'folder_id' => $this->ledgerDefine->folder_id,
                'permission' => FolderPermissionType::READ,
                'modifier_id' => $user->id,
            ]);
        }
    }

    private function writer(): LedgerImportWriter
    {
        return app(LedgerImportWriter::class);
    }

    private function importId(): int
    {
        return random_int(1, 2_000_000_000);
    }

    private function row(string $id, string $name, string $files): array
    {
        return [
            '[[[id]]]' => $id, '[[[updated_at]]]' => '', '氏名' => $name, '添付' => $files,
        ];
    }

    /**
     * 同じ台帳定義に、保管領域に実体を持つ AttachedFile を作る（付け直しの候補）。
     */
    private function makeSourceAttachedFile(array $overrides = []): AttachedFile
    {
        $sourceLedger = Ledger::factory()->create(['ledger_define_id' => $this->ledgerDefine->id]);

        $source = AttachedFile::factory()->create(array_merge([
            'ledger_define_id' => $this->ledgerDefine->id,
            'ledger_id' => $sourceLedger->id,
            'column_id' => 1,
            'filename' => '元の資料.pdf',
            'size' => strlen('original-bytes'),
            // 既定は抽出が終わった状態（複製で抽出結果をそのまま写せる、レビュー F2）。
            // まだ抽出の途中の複製元を確かめるテストは $overrides で null に戻す。
            'processing_finalized_at' => now(),
            'finalized_source' => 'tika',
            'status' => AttachedFileStatus::FINALIZED_BY_TIKA->value,
        ], $overrides));

        // ファクトリの path は内部で作った別の台帳定義の ID を使って組み立てているため、
        // この台帳定義のディレクトリへ path を作り直す（画面の保存経路 CreateColumn::storeFile() と
        // 同じ形。複製は path のファイル名の中の hashedbasename の stem を新しい stem へ置換する）。
        $path = AttachedFilePathHelper::getAttachmentPath($this->ledgerDefine->id, $source->hashedbasename);
        Storage::disk('public')->put($path, 'original-bytes');
        $source->update(['path' => $path]);

        return $source->fresh();
    }

    #[Test]
    public function この行の添付を指すハッシュ名は残り版ができない(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'SAME', 1 => ['own-hash.pdf' => '既存.pdf']],
        ]);

        $counts = $this->writer()->writeRows(
            $this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, [],
            [1 => $this->row((string) $ledger->id, 'SAME', '{"own-hash.pdf":"既存.pdf"}')],
            LedgerImportTargets::load($this->ledgerDefine), $this->user->id
        );

        $this->assertSame(1, $counts['unchanged']);
        $this->assertSame(0, $counts['attachment_reused']);
        $this->assertSame(0, $counts['attachment_pending']);
        $this->assertSame(1, $ledger->fresh()->version);
    }

    #[Test]
    public function 同じ定義の別の行の添付は複製して付け直す(): void
    {
        $source = $this->makeSourceAttachedFile();
        $sourceLedger = Ledger::find($source->ledger_id);
        // AsColumnArrayJson::set() は 1 階層目を array_values() で詰め直すため、列 0 を空で
        // 埋めておかないと列 1 の値が列 0 へずれる（Mroonga のベクターカラム対策）。
        $sourceLedger->update(['content_attached' => [0 => [], 1 => [$source->hashedbasename => ['meta' => ['content' => '抽出した本文']]]]]);

        $target = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'TARGET', 1 => []],
        ]);

        $counts = $this->writer()->writeRows(
            $this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, [],
            [1 => $this->row((string) $target->id, 'TARGET-AFTER', json_encode([$source->hashedbasename => '元の資料.pdf']))],
            LedgerImportTargets::load($this->ledgerDefine), $this->user->id
        );

        $this->assertSame(1, $counts['attachment_reused']);
        $this->assertSame(0, $counts['attachment_pending']);
        $this->assertSame(0, $counts['attachment_dropped']);

        $target->refresh();
        $newHashes = array_keys($target->content[1]);
        $this->assertCount(1, $newHashes);
        $newHash = $newHashes[0];
        $this->assertNotSame($source->hashedbasename, $newHash);
        $this->assertSame('元の資料.pdf', $target->content[1][$newHash]);

        // 複製は元と別のファイルの実体を持つ（ADR 8: ファイルを共有しない）。
        $newAttachedFile = AttachedFile::where('ledger_id', $target->id)->where('hashedbasename', $newHash)->firstOrFail();
        $this->assertNotSame($source->path, $newAttachedFile->path);
        Storage::disk('public')->assertExists($newAttachedFile->path);
        $this->assertSame('original-bytes', Storage::disk('public')->get($newAttachedFile->path));

        // content_attached の本文が複製される。
        $this->assertSame('抽出した本文', $target->content_attached[1][$newHash]['meta']['content'] ?? null);

        // 付け直しの控えが attached になっている（§7）。
        $control = LedgerImportAttachment::where('ledger_id', $target->id)->where('hashedbasename', $newHash)->firstOrFail();
        $this->assertSame(LedgerImportAttachmentStatus::ATTACHED, $control->status);
        $this->assertSame($source->id, $control->source_attached_file_id);
        $this->assertSame($newAttachedFile->id, $control->attached_file_id);
    }

    #[Test]
    public function 別の台帳定義を指すハッシュ名は付け直さず添付待ちになる(): void
    {
        $otherDefine = LedgerDefine::factory()->create(['tenant_id' => $this->tenant->id]);
        $outsideLedger = Ledger::factory()->create(['ledger_define_id' => $otherDefine->id]);
        $path = 'tenants/'.$this->tenant->id.'/Ledger/Attachments/'.$otherDefine->id.'/outside.pdf';
        Storage::disk('public')->put($path, 'outside-bytes');
        $outside = AttachedFile::factory()->create([
            'ledger_define_id' => $otherDefine->id,
            'ledger_id' => $outsideLedger->id,
            'path' => $path,
            'filename' => '他の定義.pdf',
        ]);

        $target = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'TARGET', 1 => []],
        ]);

        $counts = $this->writer()->writeRows(
            $this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, [],
            [1 => $this->row((string) $target->id, 'TARGET-AFTER', json_encode([$outside->hashedbasename => '他の定義.pdf']))],
            LedgerImportTargets::load($this->ledgerDefine), $this->user->id
        );

        $this->assertSame(0, $counts['attachment_reused']);
        $this->assertSame(1, $counts['attachment_pending']);
        $pending = LedgerImportAttachment::where('ledger_id', $target->id)->firstOrFail();
        $this->assertSame(LedgerImportAttachmentStatus::PENDING, $pending->status);
        $this->assertSame(0, $pending->source_attached_file_id);
        $this->assertSame('他の定義.pdf', $pending->filename);
    }

    #[Test]
    public function 閲覧権限の無い実行者は候補があっても付け直さない(): void
    {
        $source = $this->makeSourceAttachedFile();

        $target = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'TARGET', 1 => []],
        ]);

        $unauthorizedUser = User::factory()->create(); // ロールもフォルダ権限も与えない

        $counts = $this->writer()->writeRows(
            $this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, [],
            [1 => $this->row((string) $target->id, 'TARGET-AFTER', json_encode([$source->hashedbasename => '元の資料.pdf']))],
            LedgerImportTargets::load($this->ledgerDefine), $unauthorizedUser->id
        );

        $this->assertSame(0, $counts['attachment_reused']);
        $this->assertSame(1, $counts['attachment_pending']);
    }

    #[Test]
    public function 保管領域からファイルが消えた候補は付け直さず添付待ちになる(): void
    {
        $source = $this->makeSourceAttachedFile();
        Storage::disk('public')->delete($source->path);

        $target = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'TARGET', 1 => []],
        ]);

        $counts = $this->writer()->writeRows(
            $this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, [],
            [1 => $this->row((string) $target->id, 'TARGET-AFTER', json_encode([$source->hashedbasename => '元の資料.pdf']))],
            LedgerImportTargets::load($this->ledgerDefine), $this->user->id
        );

        $this->assertSame(0, $counts['attachment_reused']);
        $this->assertSame(1, $counts['attachment_pending']);
    }

    /**
     * #498 スプリント4a レビュー F2: 複製元がまだ抽出の途中（processing_finalized_at が null、
     * または status が処理中・失敗の系統）だと、抽出の結果は使えない値のまま複製されてしまい、
     * 進める処理が無いまま「処理中」で止まる。抽出の列は写さず、新しい添付を UPLOADED にして
     * ProcessAttachedFile を積み、自分で抽出をやり直させる。
     */
    #[Test]
    public function 複製元が抽出の途中なら抽出の列を写さず再抽出する(): void
    {
        Bus::fake();
        $source = $this->makeSourceAttachedFile([
            'processing_finalized_at' => null,
            'finalized_source' => null,
            'status' => AttachedFileStatus::VLM_PROCESSING->value,
            'vlm_markdown' => '途中の抽出結果（使ってはいけない）',
        ]);

        $target = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'TARGET', 1 => []],
        ]);

        $counts = $this->writer()->writeRows(
            $this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, [],
            [1 => $this->row((string) $target->id, 'TARGET-AFTER', json_encode([$source->hashedbasename => '元の資料.pdf']))],
            LedgerImportTargets::load($this->ledgerDefine), $this->user->id
        );

        $this->assertSame(1, $counts['attachment_reused']);

        $target->refresh();
        $newHash = array_key_first($target->content[1]);
        $newAttachedFile = AttachedFile::where('ledger_id', $target->id)->where('hashedbasename', $newHash)->firstOrFail();

        $this->assertNull($newAttachedFile->processing_finalized_at);
        $this->assertNull($newAttachedFile->vlm_markdown);
        $this->assertNull($newAttachedFile->finalized_source);
        $this->assertSame(AttachedFileStatus::UPLOADED, $newAttachedFile->status);

        Bus::assertBatched(function ($batch) use ($newAttachedFile) {
            foreach ($batch->jobs as $job) {
                if ($job instanceof ProcessAttachedFile
                    && $job->attachedFile->id === $newAttachedFile->id) {
                    return true;
                }
            }

            return false;
        });
    }

    #[Test]
    public function ファイル名だけの要素は同じ元の名前があれば変えない(): void
    {
        // macOS の分解形（NFD）で届いた名前と、既存の結合形（NFC）の名前を大文字小文字も変えて比べる。
        // 濁点付きの仮名は結合形と分解形でバイト列が変わる（「ガ」= 結合形 1 文字 or 「カ」+ 濁点）。
        $nfcName = '報告ガ.pdf';
        $nfdName = \Normalizer::normalize($nfcName, \Normalizer::FORM_D);
        $this->assertNotSame($nfcName, $nfdName, '前提: NFD 変換で見た目は同じでもバイト列が変わること');

        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'SAME', 1 => ['existing-hash.pdf' => $nfcName]],
        ]);

        $counts = $this->writer()->writeRows(
            $this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, [],
            [1 => $this->row((string) $ledger->id, 'SAME', $nfdName)],
            LedgerImportTargets::load($this->ledgerDefine), $this->user->id
        );

        $this->assertSame(0, $counts['attachment_pending']);
        $this->assertSame(1, $counts['unchanged']);
    }

    #[Test]
    public function ファイル名だけの要素で一致が無ければ添付待ちになる(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'TARGET', 1 => []],
        ]);

        $counts = $this->writer()->writeRows(
            $this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, [],
            [1 => $this->row((string) $ledger->id, 'TARGET-AFTER', '新しい資料.pdf')],
            LedgerImportTargets::load($this->ledgerDefine), $this->user->id
        );

        $this->assertSame(1, $counts['attachment_pending']);
        $pending = LedgerImportAttachment::where('ledger_id', $ledger->id)->firstOrFail();
        $this->assertSame('新しい資料.pdf', $pending->filename);
    }

    /**
     * #498 スプリント4a レビュー F3（計画書メモ §12.7 処置5）: 添付待ちを書くとき、同じレコード・
     * 同じ列・同じ元の名前（NFC、大文字小文字を区別しない）の、attached ではない行が既にあれば
     * 新しく作らない。件数も重ねた分を数えない。
     */
    #[Test]
    public function 同じレコード同じ列同じ名前の添付待ちは重ねて作らない(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'TARGET', 1 => []],
        ]);
        // 前回の取り込みで既に控えている添付待ち（大文字小文字と正規化形を変えてある）。
        LedgerImportAttachment::create([
            'ledger_import_id' => $this->importId(),
            'ledger_id' => $ledger->id,
            'column_id' => 1,
            'filename' => \Normalizer::normalize('報告ガ.PDF', \Normalizer::FORM_D),
            'status' => LedgerImportAttachmentStatus::PENDING,
            'attached_file_id' => 0,
        ]);

        $counts = $this->writer()->writeRows(
            $this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, [],
            // 同じ行のセルの中でも同じ名前が重なる（前後の空白・大文字小文字違い）。
            [1 => $this->row((string) $ledger->id, 'TARGET-AFTER', '報告ガ.pdf|報告ガ.pdf | 新規.pdf')],
            LedgerImportTargets::load($this->ledgerDefine), $this->user->id
        );

        // 既存の1件と重なる「報告ガ.pdf」は増えず、新規の「新規.pdf」だけが1件増える。
        $this->assertSame(1, $counts['attachment_pending']);
        $this->assertSame(2, LedgerImportAttachment::where('ledger_id', $ledger->id)->count());
        $this->assertSame(
            1,
            LedgerImportAttachment::where('ledger_id', $ledger->id)->where('filename', '新規.pdf')->count()
        );
    }

    #[Test]
    public function jsonとして読めない値は捨てて既存の添付を保つ(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'SAME', 1 => ['own-hash.pdf' => '既存.pdf']],
        ]);

        $counts = $this->writer()->writeRows(
            $this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, [],
            [1 => $this->row((string) $ledger->id, 'SAME', '{invalid-json')],
            LedgerImportTargets::load($this->ledgerDefine), $this->user->id
        );

        $this->assertSame(1, $counts['attachment_dropped']);
        $this->assertSame(1, $counts['unchanged']);
        $this->assertSame(['own-hash.pdf' => '既存.pdf'], $ledger->fresh()->content[1]);
    }

    #[Test]
    public function 空欄のセルは添付の列を変えない(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'SAME', 1 => ['own-hash.pdf' => '既存.pdf']],
        ]);

        $counts = $this->writer()->writeRows(
            $this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, [],
            [1 => $this->row((string) $ledger->id, 'SAME', '')],
            LedgerImportTargets::load($this->ledgerDefine), $this->user->id
        );

        $this->assertSame(1, $counts['unchanged']);
        $this->assertSame(['own-hash.pdf' => '既存.pdf'], $ledger->fresh()->content[1]);
    }

    #[Test]
    public function 承認済み行で添付だけ足すと確認なしでfilled_approvedになる(): void
    {
        // ファイル名だけの添付待ちは content を変えない（列そのものは動かない）ため、
        // content が実際に動く「付け直し」の複製で、足すだけの変化を確かめる（ADR 8）。
        // 既存の添付が「空」から埋まる場合は元々の isFillOnly でも補填になるため、
        // 既に添付が 1 件ある行へさらに足す（新しい値が既存を含む超集合）場面で確かめる
        // （isAttachmentSuperset の分岐そのものを通す）。
        $source = $this->makeSourceAttachedFile();

        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'APPROVED-NAME', 1 => ['already-attached.pdf' => '既存の添付.pdf']],
            'status' => WorkflowStatus::APPROVED,
        ]);

        // acknowledgements は空（approved_value_change は確認していない）。
        $counts = $this->writer()->writeRows(
            $this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, [],
            [1 => $this->row((string) $ledger->id, 'APPROVED-NAME', json_encode([$source->hashedbasename => '元の資料.pdf']))],
            LedgerImportTargets::load($this->ledgerDefine), $this->user->id
        );

        $this->assertSame(1, $counts['filled_approved']);
        $this->assertSame(1, $counts['attachment_reused']);
        $this->assertSame(0, $counts['approved_change_blocked']);
        $this->assertSame(WorkflowStatus::APPROVED, $ledger->fresh()->status);
    }

    #[Test]
    public function 承認済み行で他の列も変わると確認なしでは書き込まれない(): void
    {
        $ledger = Ledger::factory()->create([
            'ledger_define_id' => $this->ledgerDefine->id,
            'content' => [0 => 'APPROVED-NAME', 1 => []],
            'status' => WorkflowStatus::APPROVED,
        ]);

        $counts = $this->writer()->writeRows(
            $this->ledgerDefine, $this->importId(), LedgerImport::MODE_UPDATE, [],
            [1 => $this->row((string) $ledger->id, 'CHANGED-NAME', '新しい添付.pdf')],
            LedgerImportTargets::load($this->ledgerDefine), $this->user->id
        );

        $this->assertSame(1, $counts['approved_change_blocked']);
        $this->assertSame(0, $counts['filled_approved']);
        // 添付待ちの控え（recordPendingAttachments）は分類より前に作られるため、行が
        // ブロックされても残る（既存の挙動。§2.9 の対象は「付け直し」の複製で、これは
        // ファイル名だけの要素の添付待ちであり、行を書かなくても記録自体は起きる）。
        $this->assertSame(1, LedgerImportAttachment::where('ledger_id', $ledger->id)->count());
    }

    /**
     * #498 スプリント 4a（ADR 8）: エクスポートは BOM を付ける。取り込み側（点検・書き込みとも
     * LedgerImport::CSV_SETTINGS を共有）は BOM を読み飛ばし、1 列目の見出しがそのまま読める。
     */
    #[Test]
    public function 取り込みの読み込みはbomを読み飛ばす(): void
    {
        $ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'workflow_enabled' => false,
            'column_define' => [
                new ColumnDefine(0, '名前', 'text', 1, [], false, false, 1, '', [], 1, null),
            ],
        ]);

        $bom = "\xEF\xBB\xBF";
        $csv = $bom.'"名前","[[[id]]]","[[[updated_at]]]"'."\r\n".'"BOM経由","",""'."\r\n";
        $path = tempnam(sys_get_temp_dir(), 'bom').'.csv';
        file_put_contents($path, $csv);

        $preflight = new LedgerImportPreflight($ledgerDefine, LedgerImport::MODE_UPDATE, $this->user->id);
        Excel::import($preflight, $path, null, \Maatwebsite\Excel\Excel::CSV);
        unlink($path);

        // BOM を読み飛ばせていれば、1 列目が「名前」の値として読め、新規 1 件になる。
        // 読み飛ばせずヘッダに BOM が残ると見出しが一致せず、この行は捨てられる。
        $this->assertSame(1, $preflight->counts()['created']);
    }
}
