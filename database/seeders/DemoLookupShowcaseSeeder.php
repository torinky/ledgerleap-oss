<?php

namespace Database\Seeders;

use App\Enums\WorkflowStatus;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * 検索の結果（`/l/{値}`、#669）と、所属していないスペースの件数と問い合わせ先（#472）を実機で見るための記録。
 *
 * 識別番号 `LK-0001` を、demo-tenant の 2 つの台帳（経費申請、設備点検表）と、other-tenant の 2 件に置く。
 * demo-tenant の管理者（admin@example.com）が `/l/LK-0001` を引くと、自分のスペースに 2 件、
 * 所属していない other-tenant に 2 件と、その情報オーナー（他テナント太郎）が出る。
 * 他テナントだけに当たる語は「他テナントの設備」。
 * 記録には最初の変更履歴（LedgerDiff）を付け、`latest_diff_id` を合わせる。無いと詳細が開かない（ワークフローの欄が履歴を読む）。
 * ledgers と ledger_diffs は Mroonga でトランザクションが効かないので、記録を作ってから履歴を作る（`DemoPortalShowcaseSeeder` と同じ）。
 * 状態は下書きにする（none のままだと、ワークフローが有効な定義の詳細が開けない）。
 * 履歴の無い既存の記録は、作り直さずに履歴だけを足す。
 * 識別番号の完全一致の行（#661）は `SUP-0042`。other-tenant の「他テナントの部品契約」は、番号と題の列に「権限が無くても見せる」印を付け、
 * 本文の列には付けない。demo-tenant の管理者が `/l/SUP-0042` を引くと、番号と題の行が鍵つきで出る（リンクは出ない）。
 * 本文にだけ `SUP-0042` を書いた記録は、行に出ない（キーワード一致では出さない）。
 * 関連レコードの場面 F（手がかりが無い記録、#676）として、`[DEMO] 現場メモ（グループなし）` に列がすべて空の記録を 1 件置く。
 * 部品発注の一覧に空の行が混ざらないよう、自由記述の台帳に置く。
 * 場面 B、D、E（#676）は {@see self::seedRelatedScenes()} が置く。
 * 新しく作った記録の意味検索の索引は作らない。実機で意味の近さを見るときは `ProcessLedgerForRagJob::dispatchSync` を流す。
 * 開発とデモ環境専用。何度流しても増えない。DemoOtherTenantSeeder の後に流す。
 */
class DemoLookupShowcaseSeeder extends Seeder
{
    public const IDENTIFIER = 'LK-0001';

    /** 識別番号の完全一致の行（#661）を実機で見るための番号。other-tenant の、列に印を付けた台帳にだけある。 */
    public const IDENTITY_NUMBER = 'SUP-0042';

    /**
     * 関連タブと右の関連パネルの識別の行（#661）を見るための番号。demo-tenant の中だけにある。
     * SUP-0042 と分けるのは、/l/SUP-0042 が自分のスペースの 1 件に当たると詳細へ移ってしまい、所属外スペースの欄が見えなくなるため。
     */
    public const RELATED_NUMBER = 'SUP-0142';

    public function run(): void
    {
        $demo = Tenant::find('demo-tenant');
        $other = Tenant::find(DemoOtherTenantSeeder::TENANT);
        $owner = User::where('email', DemoOtherTenantSeeder::EMAIL)->first();

        if (! $demo || ! $other || ! $owner) {
            $this->command?->warn('   - 検索の結果の見本: demo-tenant か other-tenant が無いので飛ばした');

            return;
        }

        $demo->run(function () {
            // 識別番号の列の ID は台帳定義ごとに違う（経費申請は 0、設備点検表は 5）
            foreach (['[DEMO] 経費申請' => 0, '[DEMO] 設備点検表' => 5] as $title => $columnId) {
                $define = LedgerDefine::firstWhere('title', $title);
                if (! $define) {
                    continue;
                }
                $found = Ledger::where('ledger_define_id', $define->id)->where('content', 'like', '%'.self::IDENTIFIER.'%')->get();
                if ($found->isEmpty()) {
                    $found = collect([Ledger::factory()->create([
                        'ledger_define_id' => $define->id,
                        'tenant_id' => 'demo-tenant',
                        'content' => [$columnId => self::IDENTIFIER],
                    ])]);
                }
                $found->each(fn (Ledger $ledger) => $this->ensureDiff($ledger));
            }
        });

        $other->run(function () use ($owner) {
            $define = LedgerDefine::firstWhere('title', '他テナントの点検表');
            if (! $define) {
                return;
            }
            $found = Ledger::where('ledger_define_id', $define->id)->where('content', 'like', '%'.self::IDENTIFIER.'%')->get();
            for ($i = $found->count(); $i < 2; $i++) {
                $found->push(Ledger::factory()->create([
                    'ledger_define_id' => $define->id,
                    'tenant_id' => DemoOtherTenantSeeder::TENANT,
                    'creator_id' => $owner->id,
                    'modifier_id' => $owner->id,
                    'content' => [0 => '', 1 => self::IDENTIFIER.' の点検記録 '.($i + 1)],
                ]));
            }
            $found->each(fn (Ledger $ledger) => $this->ensureDiff($ledger));
        });

        $this->seedIdentityRows($other, $owner);
        $this->seedIdentitySourceRecord($demo);
        $this->seedRelatedScenes($demo);

        $this->command?->info('   ✓ 検索の結果の見本: /l/'.self::IDENTIFIER);
    }

    /** 変更履歴が無い記録に、最初の履歴を足して `latest_diff_id` を合わせる。ある記録は変えない。 */
    private function ensureDiff(Ledger $ledger): void
    {
        // 作ったばかりの記録は、DB の既定値（status）をまだ持っていない
        if ($ledger->wasRecentlyCreated) {
            $ledger->refresh();
        }

        // 状態が none の記録は、ワークフローが有効な定義の詳細で開けない（見出しの段が証跡を要る）。通常のデモの記録と同じ下書きにする
        if ($ledger->status === WorkflowStatus::NONE) {
            Ledger::withoutTimestamps(fn () => $ledger->update(['status' => WorkflowStatus::DRAFT]));
        }

        if ((int) $ledger->latest_diff_id > 0) {
            // 前の版が none の状態で作った履歴を、記録の状態に合わせる
            LedgerDiff::withoutTimestamps(fn () => LedgerDiff::whereKey($ledger->latest_diff_id)->where('status', '!=', $ledger->status)->update(['status' => $ledger->status]));

            return;
        }

        $at = $ledger->updated_at ?? now();
        $diff = LedgerDiff::withoutTimestamps(fn () => LedgerDiff::create([
            'ledger_id' => $ledger->id,
            'content' => '',
            'column_define' => '',
            'ledger_define_id' => $ledger->ledger_define_id,
            'creator_id' => $ledger->creator_id,
            'modifier_id' => $ledger->modifier_id,
            'status' => $ledger->status,
            'version' => $ledger->version ?? 1,
            'inspector_id' => null,
            'approver_id' => null,
            'requested_at' => null,
            'inspected_at' => null,
            'approved_at' => null,
            'returned_at' => null,
            'comments' => null,
            'completed_inspector_role_ids' => [],
            'completed_approver_role_ids' => [],
            'created_at' => $at,
            'updated_at' => $at,
        ]));

        Ledger::withoutTimestamps(fn () => $ledger->update(['latest_diff_id' => $diff->id]));
    }

    /**
     * demo-tenant に、関連タブと右の関連パネルで「読めない台帳の識別の行」を 2 ページ以上で見る場面を作る（#661）。
     * 営業部の「[DEMO] 部品発注」に識別番号 SUP-0142 の記録を 1 件置き、技術部の「[DEMO] 部品契約（技術部）」に、
     * 印を付けた列が同じ番号の記録を 29 件置く。営業の利用者（sales1@example.com）は技術部を読めないので、識別の行になる。
     */
    private function seedIdentitySourceRecord(Tenant $demo): void
    {
        $demo->run(function () {
            $sales = Folder::firstWhere('title', '営業部');
            $tech = Folder::firstWhere('title', '技術部');
            if (! $sales || ! $tech) {
                return;
            }
            $source = LedgerDefine::firstWhere('title', '[DEMO] 部品発注')
                ?? LedgerDefine::factory()->create([
                    'title' => '[DEMO] 部品発注',
                    'folder_id' => $sales->id,
                    'tenant_id' => 'demo-tenant',
                    'column_define' => [
                        ['id' => 0, 'name' => '発注番号', 'type' => 'auto_number', 'order' => 1, 'options' => [], 'display_level' => 1],
                        ['id' => 1, 'name' => '件名', 'type' => 'text', 'order' => 2, 'options' => [], 'display_level' => 1],
                    ],
                ]);
            $this->ensureSummaryLevel($source, [0, 1]);
            $ledger = Ledger::where('ledger_define_id', $source->id)->where('content', 'like', '%'.self::RELATED_NUMBER.'%')->first()
                ?? Ledger::factory()->create([
                    'ledger_define_id' => $source->id,
                    'tenant_id' => 'demo-tenant',
                    'content' => [0 => self::RELATED_NUMBER, 1 => '部品の発注'],
                ])->refresh();
            $this->ensureDiff($ledger);

            // 手がかりが無い記録（関連レコードの場面 F、#676）。番号も名前も語も取れないよう、列をすべて空にする。
            $isBlank = fn (Ledger $l) => trim(implode('', array_map('strval', (array) $l->content))) === '';
            $memo = LedgerDefine::firstWhere('title', '[DEMO] 現場メモ（グループなし）');
            if ($memo) {
                $blank = Ledger::where('ledger_define_id', $memo->id)->get()->first($isBlank)
                    ?? Ledger::factory()->create([
                        'ledger_define_id' => $memo->id,
                        'tenant_id' => 'demo-tenant',
                        'content' => [],
                    ])->refresh();
                $this->ensureDiff($blank);
            }

            $hidden = LedgerDefine::firstWhere('title', '[DEMO] 部品契約（技術部）')
                ?? LedgerDefine::factory()->create([
                    'title' => '[DEMO] 部品契約（技術部）',
                    'folder_id' => $tech->id,
                    'tenant_id' => 'demo-tenant',
                    'column_define' => [
                        ['id' => 0, 'name' => '管理番号', 'type' => 'auto_number', 'order' => 1, 'options' => [], 'disclose_identity' => true],
                        ['id' => 1, 'name' => '件名', 'type' => 'text', 'order' => 2, 'options' => [], 'disclose_identity' => true],
                        ['id' => 2, 'name' => '備考', 'type' => 'text', 'order' => 3, 'options' => []],
                    ],
                ]);
            $have = Ledger::where('ledger_define_id', $hidden->id)->count();
            for ($i = $have + 1; $i <= 29; $i++) {
                $row = Ledger::factory()->create([
                    'ledger_define_id' => $hidden->id,
                    'tenant_id' => 'demo-tenant',
                    'content' => [0 => self::RELATED_NUMBER, 1 => sprintf('技術部 部品契約 %02d', $i), 2 => '社内メモ: 見本の記録 '.$i],
                ])->refresh();
                $this->ensureDiff($row);
            }
        });
    }

    /**
     * 関連レコードの場面 B、D、E（#676、モック `内部の設計メモ`）を、営業の利用者（sales1）が開ける台帳に置く。
     *
     * - B: 営業部の「[DEMO] 訪問メモ」。番号の列が無く、本文に SUP-0142 と注文書の番号、訪問先に社名がある。
     *   技術部の部品契約の印の列に SUP-0142 があるので、読めない側の識別の行も出る。同じ訪問先の前の記録を 1 件置く。
     * - D: 「[DEMO] 現場メモ（グループなし）」の打合せの記録。番号も名前も無く、語（安全大会、ヒヤリハット、安全衛生）だけがある。
     *   語が 2 つ以上重なる記録を、sales1 が読めない技術部の「[DEMO] ヒヤリハット報告（技術部）」に 6 件置き、件数の欄に出す。
     * - E: 同じ現場メモに、語が「異音」1 つだけの記録。一致は語 1 つだけなので、関係の薄い行にたたまれる。
     */
    private function seedRelatedScenes(Tenant $demo): void
    {
        $demo->run(function () {
            $sales = Folder::firstWhere('title', '営業部');
            $tech = Folder::firstWhere('title', '技術部');
            $memo = LedgerDefine::firstWhere('title', '[DEMO] 現場メモ（グループなし）');
            if (! $sales || ! $tech || ! $memo) {
                return;
            }

            $visit = LedgerDefine::firstWhere('title', '[DEMO] 訪問メモ')
                ?? LedgerDefine::factory()->create([
                    'title' => '[DEMO] 訪問メモ',
                    'folder_id' => $sales->id,
                    'tenant_id' => 'demo-tenant',
                    'column_define' => [
                        ['id' => 0, 'name' => '訪問日', 'type' => 'YMD', 'order' => 1, 'options' => [], 'display_level' => 1],
                        ['id' => 1, 'name' => '題', 'type' => 'text', 'order' => 2, 'options' => [], 'display_level' => 1],
                        ['id' => 2, 'name' => '訪問先', 'type' => 'text', 'order' => 3, 'options' => [], 'display_level' => 1],
                        ['id' => 3, 'name' => '内容', 'type' => 'textarea', 'order' => 4, 'options' => [], 'display_level' => 2],
                    ],
                ]);
            $this->ensureRecord($visit, [0 => '2026-12-04', 1 => '定例の訪問', 2 => '東京ポンプ工業', 3 => 'ポンプ A 型の予備部品について相談した。']);
            $this->ensureRecord($visit, [0 => '2026-12-11', 1 => '納期の打合せ', 2 => '東京ポンプ工業', 3 => self::RELATED_NUMBER.' の納期の件で東京ポンプ工業を訪問した。先方の注文書 ORD-88412 を受け取った。']);

            $this->ensureRecord($memo, [0 => '', 1 => '2026-11-10', 2 => '', 3 => '11 月の安全大会の打合せ。ヒヤリハットの事例を共有した。', 4 => '']);
            $this->ensureRecord($memo, [0 => '', 1 => '2026-12-10', 2 => '', 3 => '12 月の安全大会の打合せ。ヒヤリハットの事例を集め、安全衛生の担当から報告する。', 4 => '']);
            $this->ensureRecord($memo, [0 => '', 1 => '2026-12-09', 2 => '', 3 => '異音', 4 => '']);

            $nearMiss = LedgerDefine::firstWhere('title', '[DEMO] ヒヤリハット報告（技術部）')
                ?? LedgerDefine::factory()->create([
                    'title' => '[DEMO] ヒヤリハット報告（技術部）',
                    'folder_id' => $tech->id,
                    'tenant_id' => 'demo-tenant',
                    'column_define' => [
                        ['id' => 0, 'name' => '報告番号', 'type' => 'auto_number', 'order' => 1, 'options' => [], 'display_level' => 1],
                        ['id' => 1, 'name' => '件名', 'type' => 'text', 'order' => 2, 'options' => [], 'display_level' => 1],
                        ['id' => 2, 'name' => '内容', 'type' => 'textarea', 'order' => 3, 'options' => [], 'display_level' => 2],
                    ],
                ]);
            for ($i = 1; $i <= 6; $i++) {
                $this->ensureRecord($nearMiss, [0 => '', 1 => sprintf('ヒヤリハット %02d', $i), 2 => sprintf('試験室のヒヤリハット %02d。安全衛生の委員会へ報告し、安全大会で共有する。', $i)]);
            }
        });
    }

    /**
     * 列の値がすべて同じ記録が無ければ作り、変更履歴を付ける。何度流しても増えない。
     * 語が 1 つだけの記録（場面 E）は部分一致で見分けられないので、値を列ごとに比べる。
     *
     * @param  array<int, string>  $content
     */
    private function ensureRecord(LedgerDefine $define, array $content): void
    {
        $same = fn (Ledger $l) => collect($content)->every(fn (string $v, int $id) => (string) ($l->content[$id] ?? '') === $v);
        $ledger = Ledger::where('ledger_define_id', $define->id)->get()->first($same)
            ?? Ledger::factory()->create([
                'ledger_define_id' => $define->id,
                'tenant_id' => 'demo-tenant',
                'content' => $content,
            ])->refresh();
        $this->ensureDiff($ledger);
    }

    /**
     * 列の表示レベルを 1（概要）にそろえる。前の版のシーダーは表示レベルを付けずに定義を作り、既定の 3 になっていた。
     * 3 の列は一覧と関連パネルの呼び名から外れ、行が「台帳名 #ID」になる（#676 の場面 B で見つけた）。
     *
     * @param  list<int>  $columnIds
     */
    private function ensureSummaryLevel(LedgerDefine $define, array $columnIds): void
    {
        $columns = collect($define->column_define)->map(fn ($c) => $c->toArray());
        if ($columns->every(fn (array $c) => ! in_array((int) $c['id'], $columnIds, true) || (int) ($c['display_level'] ?? 3) === 1)) {
            return;
        }
        $define->column_define = $columns->map(fn (array $c) => in_array((int) $c['id'], $columnIds, true) ? ['display_level' => 1] + $c : $c)->all();
        $define->save();
    }

    /** other-tenant に、列の印を付けた台帳と、完全一致する記録 2 件、本文にだけ番号がある記録 1 件を置く。 */
    private function seedIdentityRows(Tenant $other, User $owner): void
    {
        $other->run(function () use ($owner) {
            $folder = Folder::firstWhere('title', '他テナントの報告書');
            if (! $folder) {
                return;
            }
            $define = LedgerDefine::firstWhere('title', '他テナントの部品契約')
                ?? LedgerDefine::factory()->create([
                    'title' => '他テナントの部品契約',
                    'folder_id' => $folder->id,
                    'tenant_id' => DemoOtherTenantSeeder::TENANT,
                    'column_define' => [
                        ['id' => 0, 'name' => '契約番号', 'type' => 'text', 'order' => 1, 'options' => [], 'disclose_identity' => true],
                        ['id' => 1, 'name' => '件名', 'type' => 'text', 'order' => 2, 'options' => [], 'disclose_identity' => true],
                        ['id' => 2, 'name' => '備考', 'type' => 'text', 'order' => 3, 'options' => []],
                    ],
                ]);

            $rows = [
                [self::IDENTITY_NUMBER, '東京工場 部品供給契約（更新）', '社内メモ: 単価を見直す'],
                [self::IDENTITY_NUMBER, '第 2 工場 部品供給契約', '社内メモ: 数量は年度で更新'],
                ['SUP-9999', '本文に番号があるだけの契約', self::IDENTITY_NUMBER.' と同じ部品を扱う'],
            ];
            // 識別の行が 2 ページ以上になる場面（#661）。同じ番号の記録を 27 件足し、合計 29 件にする（1 ページは 20 件）
            for ($i = 3; $i <= 29; $i++) {
                $rows[] = [self::IDENTITY_NUMBER, sprintf('第 %d 工場 部品供給契約', $i), '社内メモ: 見本の記録 '.$i];
            }
            foreach ($rows as [$number, $title, $memo]) {
                $ledger = Ledger::where('ledger_define_id', $define->id)->where('content', 'like', '%'.$title.'%')->first()
                    ?? Ledger::factory()->create([
                        'ledger_define_id' => $define->id,
                        'tenant_id' => DemoOtherTenantSeeder::TENANT,
                        'creator_id' => $owner->id,
                        'modifier_id' => $owner->id,
                        'content' => [0 => $number, 1 => $title, 2 => $memo],
                    ])->refresh();
                $this->ensureDiff($ledger);
            }
        });
    }
}
