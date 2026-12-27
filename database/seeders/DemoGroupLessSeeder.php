<?php

namespace Database\Seeders;

use App\Enums\WorkflowStatus;
use App\Models\ColumnDefine;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * グループ（column.group）を設定していない台帳定義のダミーデータ（#553 の追加指示）。
 *
 * 一覧の行を開いた本文は、列の group ごとに節を作る。group が空の列は
 * 「その他」（`ledger.form.group_default`）の節にまとまる。グループを設定した台帳だけで
 * 動作を確かめると、この既定の節の見た目と、節が 1 つしかない本文を確かめられない。
 *
 * demo-tenant の「全社共通 / 報告書」に 1 つだけ置く。何度流しても増えない。
 * 実行: sail artisan db:seed --class=DemoGroupLessSeeder
 */
class DemoGroupLessSeeder extends Seeder
{
    /** 台帳定義の名前。既にあるかどうかの目印に使う。 */
    public const TITLE = '[DEMO] 現場メモ（グループなし）';

    public function run(): void
    {
        $tenant = Tenant::where('id', 'demo-tenant')->first();

        if (! $tenant) {
            $this->command->error('   ✗ Tenant "demo-tenant" not found. Please run DemoMinimalSeeder first.');

            return;
        }

        tenancy()->initialize($tenant);

        $folder = Folder::where('title', '報告書')->first();
        $user = User::where('email', 'demo@example.com')->first();

        if (! $folder || ! $user) {
            $this->command->error('   ✗ Folder "報告書" or user "demo@example.com" not found. Please run DemoCompleteSeeder first.');

            return;
        }

        $define = LedgerDefine::firstOrCreate(
            ['title' => self::TITLE, 'folder_id' => $folder->id],
            [
                'create_description' => null,
                'list_description' => null,
                'detail_description' => null,
                'creator_id' => $user->id,
                'modifier_id' => $user->id,
                'column_define' => $this->columns(),
            ]
        );

        if ($define->ledgers()->count() > 0) {
            $this->command->info("   ✓ LedgerDefine already has records: {$define->title}");

            return;
        }

        foreach ($this->records() as $index => $record) {
            // 保存確認の書式と版の違いを確かめられるよう、2 件目だけ値を変えて作る。
            Ledger::withoutTimestamps(fn () => Ledger::create([
                'ledger_define_id' => $define->id,
                'creator_id' => $user->id,
                'modifier_id' => $user->id,
                'status' => WorkflowStatus::DRAFT,
                'content' => $record,
                'created_at' => now()->subDays(3 - $index),
                'updated_at' => now()->subDays(3 - $index),
            ]));
        }

        $this->command->info("   ✓ LedgerDefine: {$define->title}（グループなし、記録 ".count($this->records()).' 件）');
    }

    /**
     * 列の定義。group を渡さない（null）ので、本文では「その他」の節にまとまる。
     *
     * @return list<ColumnDefine>
     */
    private function columns(): array
    {
        return [
            new ColumnDefine([
                'id' => 0, 'name' => 'メモ番号', 'type' => 'auto_number', 'order' => 0,
                'options' => ['prefix' => 'MEM-', 'digits' => 4], 'required' => true, 'unique' => false,
                'sort_index' => 1, 'hint' => '自動採番', 'file' => [], 'display_level' => 1,
            ]),
            new ColumnDefine([
                'id' => 1, 'name' => '記入日', 'type' => 'YMD', 'order' => 1,
                'options' => [], 'required' => true, 'unique' => false,
                'sort_index' => null, 'hint' => '', 'file' => [], 'display_level' => 1,
            ]),
            new ColumnDefine([
                'id' => 2, 'name' => '場所', 'type' => 'text', 'order' => 2,
                'options' => [], 'required' => false, 'unique' => false,
                'sort_index' => null, 'hint' => '現場の呼び名', 'file' => [], 'display_level' => 1,
            ]),
            new ColumnDefine([
                'id' => 3, 'name' => '気づいたこと', 'type' => 'textarea', 'order' => 3,
                'options' => [], 'required' => false, 'unique' => false,
                'sort_index' => null, 'hint' => '', 'file' => [], 'display_level' => 2,
            ]),
            new ColumnDefine([
                'id' => 4, 'name' => '対応', 'type' => 'textarea', 'order' => 4,
                'options' => [], 'required' => false, 'unique' => false,
                'sort_index' => null, 'hint' => '', 'file' => [], 'display_level' => 2,
            ]),
        ];
    }

    /**
     * 記録の中身（列の id を鍵にする。0 始まりで渡す。保存時に詰め直されるため、抜けると列がずれる）。
     *
     * @return list<array<int, string|null>>
     */
    private function records(): array
    {
        return [
            [
                0 => 'MEM-0001',
                1 => now()->subDays(3)->format('Y-m-d'),
                2 => '第2成形ライン',
                3 => "成形機の前に工具が置かれていた。\n足を取られそうになったので、定位置へ戻した。",
                4 => "工具の定位置を黄色い枠で示した。\n朝礼で周知した。",
            ],
            [
                0 => 'MEM-0002',
                1 => now()->subDays(2)->format('Y-m-d'),
                2 => '搬入口',
                3 => "フォークリフトの後退時に、歩行者とぶつかりかけた。\n\n## 見直すこと\n\n- 後退時の合図\n- 歩行者通路の区切り",
                4 => null,
            ],
            [
                0 => 'MEM-0003',
                1 => now()->subDays(1)->format('Y-m-d'),
                2 => '検査室',
                3 => "検査台の照明が切れていた。\n仮の照明で作業を続けた。",
                4 => '予備の照明に交換した。',
            ],
        ];
    }
}
