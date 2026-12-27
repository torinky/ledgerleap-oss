<?php

namespace Database\Seeders;

use App\Enums\AttachedFileStatus;
use App\Helpers\AttachedFilePathHelper;
use App\Models\AttachedFile;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * 関連レコード v2（#668 案 R5）の添付のドロワーを実機で確かめるための見本。
 *
 * 「[DEMO] 設備点検表」に「添付資料」の列（files、詳細の表示レベル）を足し、点検番号 INSP-0002 の記録に CSV を 1 件付ける。
 * INSP-0002 は INSP-0001 の関連レコード（意味の近い候補）に出るので、関連の行の添付から添付のドロワーを開ける。
 * 開発 DB の demo-tenant にだけ作る。何度流しても増えない。
 * 実行: ./vendor/bin/sail artisan db:seed --class=DemoRelatedAttachmentSeeder
 */
class DemoRelatedAttachmentSeeder extends Seeder
{
    private const TENANT = 'demo-tenant';

    private const DEFINE_TITLE = '[DEMO] 設備点検表';

    private const COLUMN_ID = 6;

    private const NAME = '点検メモ_INSP-0002.csv';

    public function run(): void
    {
        $tenant = Tenant::find(self::TENANT);
        if (! $tenant) {
            return;
        }
        $tenant->run(function () {
            $define = LedgerDefine::where('title', self::DEFINE_TITLE)->first();
            if (! $define) {
                return;
            }

            // 列を足す（無ければ）。ledger_defines は DB へ直に書き、定義の更新の副作用（再採番、履歴）を起こさない。
            $columns = json_decode((string) DB::table('ledger_defines')->where('id', $define->id)->value('column_define'), true) ?: [];
            if (! collect($columns)->contains(fn ($c) => (int) ($c['id'] ?? -1) === self::COLUMN_ID)) {
                $columns[] = [
                    'id' => self::COLUMN_ID, 'file' => [], 'hint' => '', 'name' => '添付資料', 'type' => 'files', 'group' => '詳細情報',
                    'order' => count($columns), 'unique' => false, 'options' => ['accept' => 'all', 'max_files' => 5, 'max_size_mb' => 10],
                    'required' => false, 'sort_index' => null, 'useOptions' => false, 'placeholder' => '', 'display_level' => 2,
                ];
                DB::table('ledger_defines')->where('id', $define->id)->update(['column_define' => json_encode($columns, JSON_UNESCAPED_UNICODE)]);
            }

            // 点検番号（列 5）が INSP-0002 の記録。content は DB の生の値（列 ID を添字にした JSON の配列）で読み書きする。
            $row = DB::table('ledgers')->where('ledger_define_id', $define->id)->get(['id', 'content', 'creator_id', 'modifier_id'])
                ->first(fn ($r) => (json_decode((string) $r->content, true)[5] ?? null) === 'INSP-0002');
            if (! $row) {
                return;
            }
            if (AttachedFile::query()->where('ledger_id', $row->id)->where('column_id', self::COLUMN_ID)->exists()) {
                return;
            }

            $body = "項目,結果\n外観,異常なし\n動作,正常\n";
            $hash = hash('sha256', $define->id.'|'.self::COLUMN_ID.'|'.self::NAME).'.csv';
            $path = AttachedFilePathHelper::getAttachmentPath($define->id, $hash);
            Storage::disk('public')->put($path, $body);
            DB::table('attached_files')->insert([
                'tenant_id' => self::TENANT, 'ledger_id' => $row->id, 'ledger_define_id' => $define->id, 'column_id' => self::COLUMN_ID,
                'filename' => self::NAME, 'hashedbasename' => $hash, 'path' => $path, 'mime' => 'text/csv', 'size' => strlen($body),
                'status' => AttachedFileStatus::COMPLETED->value, 'contain_content' => false, 'optimized' => false,
                'creator_id' => $row->creator_id, 'modifier_id' => $row->modifier_id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            // ファイルの値は PHP の serialize を「___serialized___」で包んだ形（他の添付の列と同じ）。
            $content = json_decode((string) $row->content, true);
            $content[self::COLUMN_ID] = '___serialized___'.serialize([$hash => self::NAME]);
            DB::table('ledgers')->where('id', $row->id)->update(['content' => json_encode($content, JSON_UNESCAPED_UNICODE)]);
        });
    }
}
