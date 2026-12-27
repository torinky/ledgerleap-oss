<?php

namespace Database\Seeders;

use App\Enums\AttachedFileStatus;
use App\Enums\LedgerImportAttachmentStatus;
use App\Enums\LedgerImportMode;
use App\Enums\LedgerImportStatus;
use App\Helpers\AttachedFilePathHelper;
use App\Models\AttachedFile;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\LedgerImportAttachment;
use App\Models\LedgerImportRun;
use App\Models\Tenant;
use App\Models\User;
use App\Services\WorkflowService;
use Illuminate\Console\Command;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * 台帳フォーム v2（#526）の「添付ファイルの表現」を実機で確かめるための見本データ。
 *
 * 台帳定義「[見本] 射出成形機の点検（モック v1.4）」は、モック
 * 内部の設計メモ の
 * GROUP_NAMES と SPEC（9 区切り 57 列）に合わせる。列 ID は本番の流儀で 0 始まり（モックの i+1 から 1 引く）。
 * 見本の記録 8 件は、添付の状態、数、承認の状態、取り込み中の添付待ちを分けて持つ。
 *
 * 開発 DB の demo-tenant にだけ作る。何度流しても増えない。
 * 同じ題の定義があれば定義を更新し、その定義の記録、添付、取り込みを消して作り直す。
 * 実行: ./vendor/bin/sail artisan db:seed --class=DemoFileAttachmentShowcaseSeeder
 *
 * 取り込み（キュー待ち）は定義単位で「実行中」と判定されるため、この定義の全記録の編集画面に
 * 「CSV 取り込み #n が実行中です」の注意が出る。消すには ledger_imports の該当行の status を completed にする。
 */
class DemoFileAttachmentShowcaseSeeder extends Seeder
{
    public const TITLE = '[見本] 射出成形機の点検（モック v1.4）';

    private const TENANT = 'demo-tenant';

    private const COL_PHOTO_ALL = 40;

    private const COL_PHOTO_ABN = 41;

    private const COL_SHEET = 42;

    private const COL_LOG = 43;

    private LedgerDefine $define;

    /** @var array<string, User> */
    private array $users = [];

    private int $seq = 0;

    private int $numberSeq = 0;

    /** テストなど、コンソールの外で呼ばれたときは `$this->command` が無いので、何も出さない。 */
    private function say(string $level, string $message): void
    {
        /** @var Command|null $command */
        $command = $this->command;
        $command?->{$level}($message);
    }

    public function run(): void
    {
        $tenant = Tenant::find(self::TENANT);
        if (! $tenant) {
            $this->say('warn', 'demo-tenant が無いため、見本を作りません。');

            return;
        }

        $startedHere = ! tenancy()->initialized;
        if ($startedHere) {
            tenancy()->initialize($tenant);
        }

        try {
            // 埋め込み・RAG などのジョブは見本づくりでは流さない
            Queue::fake();

            $this->loadUsers();
            Auth::login($this->users['admin']);

            $this->define = $this->upsertDefine();
            $this->purge();

            $made = [];
            $made['モックの編集'] = $this->recordMockEdit();
            $made['添付なし'] = $this->recordNoFiles();
            $made['添付が多い（30 件）'] = $this->recordMany();
            $made['添付待ちあり（取り込み中）'] = $this->recordImporting();
            $made['承認済み（編集ロック）'] = $this->recordApproved();
            $made['点検待ち'] = $this->recordPendingInspection();
            $made['下書き（必須が一部未入力）'] = $this->recordDraft();
            $made['軽い（添付 3 件、すべて完了）'] = $this->recordLight();

            $this->say('info', "見本の台帳定義 ID: {$this->define->id}（新規作成 /{$tenant->id}/ledger/create/{$this->define->id}）");
            foreach ($made as $label => $id) {
                $this->say('info', "  {$label}: ledger {$id}  /{$tenant->id}/ledger/edit/{$id}");
            }
        } finally {
            if ($startedHere) {
                tenancy()->end();
            }
        }
    }

    // ------------------------------------------------------------------ 定義

    private function loadUsers(): void
    {
        $emails = [
            'admin' => 'admin@example.com',
            'sales' => 'sales1@example.com',
            'dev' => 'dev1@example.com',
            'inspector' => 'inspector1@example.com',
            'superadmin' => 'superadmin@example.com',
        ];
        foreach ($emails as $key => $email) {
            $this->users[$key] = User::query()->where('email', $email)->firstOrFail();
        }
    }

    private function upsertDefine(): LedgerDefine
    {
        /** @var Folder $folder */
        $folder = Folder::query()->findOrFail(LedgerDefine::query()->findOrFail(3)->folder_id);
        $admin = $this->users['admin'];
        $attributes = [
            'folder_id' => $folder->id,
            'workflow_enabled' => true,
            'column_define' => $this->columns(),
            'create_description' => '台帳フォーム v2 の添付の表現を確かめる見本（#526）。モック v1.4 と同じ 9 区切り 57 列。',
            'modifier_id' => $admin->id,
        ];

        $define = LedgerDefine::query()->where('title', self::TITLE)->first();
        if ($define) {
            $define->update($attributes);

            return $define->refresh();
        }

        return LedgerDefine::query()->create($attributes + [
            'title' => self::TITLE,
            'creator_id' => $admin->id,
        ]);
    }

    /** モックの GROUP_NAMES。 */
    private function groupNames(): array
    {
        return [
            '基本情報',
            '外観と稼働状態',
            '計測値（読み取り値を判定の基準に照らして確認する）',
            '安全確認',
            '潤滑と消耗品',
            '異常の検知と応急処置（異常ありの場合は必ず記入）',
            '写真と添付ファイル',
            '連絡と次回の点検予定（引継ぎ事項を含む）',
            '選択肢の見せ方（ラベルの長さと数の例）',
        ];
    }

    private function long4(): array
    {
        return [
            '目視だけで確認する。計器の値は読み取らず、外観の異常の有無だけを記録する。',
            '計器の値を読み取って記録する。基準値を外れたときは、その場で測り直してから記録する。',
            '分解して内部まで確認する。作業の前に、設備の電源を切り、施錠と札掛けを済ませる。',
            '外部の業者に依頼して確認する。依頼先と日時は、引継ぎ事項に書く。',
        ];
    }

    private function causes(): array
    {
        $out = [];
        foreach (['油圧ポンプ', '作動油フィルタ', 'シリンダのシール', '高圧ホース', '圧力センサー', 'サーボモーター', '冷却水の配管', '金型の温調回路'] as $a) {
            foreach (['の摩耗や劣化（交換の目安は 6 か月）', 'からの漏れ（継手の増し締めで止まらない場合）', 'の詰まり（流量の低下が先に出る）'] as $b) {
                $out[] = $a.$b;
            }
        }

        return $out;
    }

    private function works(): array
    {
        return ['清掃', '給油', '増し締め', '調整', '交換', '点検', '測定', '記録', '撮影', '施錠', '札掛け', '試運転', '校正', '補充', '排水', '脱気', '洗浄', '乾燥', '養生', '塗装', '溶接', '研磨', '芯出し', '水平出し'];
    }

    private function notes5(): array
    {
        return [
            '作業の前に、電源を切って施錠し、点検中の札を掛けた。',
            '高温部に触れる前に、設備が冷えるまで待った。',
            '油が床に落ちた場合は、その場で拭き取り、滑り止めを敷いた。',
            '保護具（手袋、保護メガネ、安全靴）を着用した。',
            '異常に気づいたときは、作業を止めて現場リーダーへ知らせた。',
        ];
    }

    private function tools(): array
    {
        return ['トルクレンチ', '六角レンチ', 'スパナ', 'ドライバー', 'テスター', 'ノギス', '温度計', '圧力計', 'ウエス', 'グリスガン', 'ブラシ', '懐中電灯'];
    }

    private function areas(): array
    {
        return ['射出ユニット', '型締ユニット', '油圧ユニット', '電気盤', '金型', '取出機', '冷却水系', '潤滑系', '集中給油', '安全装置'];
    }

    private function classes(): array
    {
        return ['軽微な汚れ、緩みのみ', '部品の交換が必要（在庫あり）', '部品の交換が必要（取り寄せ）', '調整で復旧した', 'メーカー対応が必要', '運転を止めて再点検', '他の設備への影響あり', '原因は特定できない'];
    }

    /**
     * モックの SPEC を [区切り, 型, 名前, 必須, 選択肢または設定] に写したもの。順序と名前はモックのまま。
     * モックの H（隠し）の 2 列（システム連携フラグ、同期用メモ）は、本番では text と chk に「隠し」の表現が無い
     * （ColumnDefine::isHidden() が true になるのは YMD / YMDHM の default_offset だけ）ため、通常の列として作る。
     */
    private function spec(): array
    {
        $R = true;

        return [
            [0, 'auto_number', '点検番号', false, ['digits' => 5, 'prefix' => 'INS-2026-', 'revision' => '']],
            [0, 'text', '設備名（第2成形ライン 主射出機 No.3 / 旧設備からの移設機）', $R, []],
            [0, 'YMD', '点検日', $R, []],
            [0, 'YMDHM', '点検開始日時', $R, []],
            [0, 'user_name', '点検者', $R, []],
            [0, 'select', '点検区分', $R, ['日常', '週次', '月次', '臨時']],
            [1, 'select', '運転状態', $R, ['稼働中', '待機', '停止', '段取り替え', '調整中', '故障', '保守中']],
            [1, 'chk', '異常の有無（該当をすべて選ぶ）', $R, ['異音', '異臭', '振動', '油漏れ', '過熱', '変色']],
            [1, 'text', '銘板の記載内容', false, []],
            [1, 'textarea', '外観の所見', false, []],
            [1, 'select', '塗装の劣化度', false, ['良好', '軽微', '要補修']],
            [1, 'chk', '保護カバーの状態', false, ['取付済み', 'ボルト緩み', '破損']],
            [1, 'text', '周辺環境の状況', false, []],
            [2, 'number', '油圧', $R, ['unit' => 'MPa', 'min' => 0, 'max' => 35, 'step' => 0.1]],
            [2, 'number', '油温', $R, ['unit' => '℃', 'min' => 0, 'max' => 120]],
            [2, 'number', '電流値', false, ['unit' => 'A']],
            [2, 'number', '電圧', false, ['unit' => 'V']],
            [2, 'number', '回転数', false, ['unit' => 'rpm']],
            [2, 'number', '振動値', false, ['unit' => 'mm/s', 'step' => 0.1]],
            [2, 'number', '騒音', false, ['unit' => 'dB']],
            [2, 'number', '累計稼働時間', false, ['unit' => 'h']],
            [3, 'chk', '非常停止ボタンの動作', $R, ['確認済み', '押下で停止しない']],
            [3, 'chk', '安全柵とインターロック', false, ['柵の施錠', 'センサー動作', '表示灯']],
            [3, 'select', '保護具の着用', false, ['全員着用', '一部未着用', '未着用']],
            [3, 'YMD', '前回の安全教育日', false, []],
            [3, 'phone', '緊急連絡先', false, []],
            [3, 'text', '立会者', false, []],
            [4, 'select', '給油の実施', false, ['実施', '不要', '持ち越し']],
            [4, 'number', '給油量', false, ['unit' => 'mL']],
            [4, 'YMD', '次回給油予定日', false, []],
            [4, 'text', '使用した潤滑油の種類', false, []],
            [4, 'textarea', '消耗品の交換記録', false, []],
            [4, 'chk', 'システム連携フラグ', false, ['同期済み']],
            [5, 'select', '異常の区分', $R, ['なし', '軽微', '要処置', '緊急停止']],
            [5, 'textarea', '異常の内容', false, []],
            [5, 'textarea', '応急処置の内容', false, []],
            [5, 'YMDHM', '異常の発生日時', false, []],
            [5, 'select', '緊急度', false, ['低', '中', '高']],
            [5, 'text', '処置を行った者', false, []],
            [6, 'files', '設備全景の写真', false, ['accept' => 'image', 'max_size_mb' => 10, 'max_files' => 5]],
            [6, 'files', '異常箇所の写真', false, []],
            [6, 'files', '点検チェックシート（PDF）', false, ['accept' => 'pdf', 'max_size_mb' => 20]],
            [6, 'files', '計測データのログ', false, []],
            [6, 'text', '添付の補足説明', false, []],
            [7, 'user_name', '報告先', $R, []],
            [7, 'phone', '連絡先（内線または携帯）', false, []],
            [7, 'YMD', '次回点検予定日', $R, []],
            [7, 'select', '引継ぎの要否', false, ['不要', '必要']],
            [7, 'textarea', '引継ぎ事項', false, []],
            [7, 'text', '同期用メモ', false, []],
            [8, 'select', '点検の方法（4件、1つ約40字の文）', $R, $this->long4()],
            [8, 'select', '不具合の原因（24件、1つ20から40字）', false, $this->causes()],
            [8, 'chk', '実施した作業（24件、短い語）', $R, $this->works()],
            [8, 'chk', '守った注意事項（5件、1つ約25字の文）', $R, $this->notes5()],
            [8, 'chk', '使った工具（12件、短い語）', false, $this->tools()],
            [8, 'select', '点検した部位（10件、短い語）', false, $this->areas()],
            [8, 'select', '対応の分類（8件、1つ10から15字）', false, $this->classes()],
        ];
    }

    private function columns(): array
    {
        $groups = $this->groupNames();
        $columns = [];
        foreach ($this->spec() as $i => [$g, $type, $name, $required, $opt]) {
            $options = [];
            $useOptions = false;
            if (in_array($type, ['select', 'chk'], true)) {
                $options = $opt;
                $useOptions = true;
            } elseif ($type === 'number') {
                $options = $opt;
                $useOptions = true;
            } elseif ($type === 'auto_number') {
                $options = $opt;
                $useOptions = true;
            } elseif ($type === 'files') {
                // 添付の制約（#565）。設定の無い列は [] のまま、全体の上限だけで受ける
                $options = $opt;
            } elseif (in_array($type, ['YMD', 'YMDHM'], true)) {
                $options = ['default_offset' => '', 'overwrite_existing' => false];
                $useOptions = true;
            }
            $columns[] = [
                'id' => $i,
                'file' => [],
                'hint' => '',
                'name' => $name,
                'type' => $type,
                'group' => $groups[$g],
                'order' => $i + 1,
                'unique' => $type === 'auto_number',
                'options' => $options,
                // 入力欄の例示文（#565）。設備名だけに置き、ほかの列は空のまま
                'placeholder' => $i === 1 ? '例: 主射出機 No.3' : '',
                'required' => $required,
                'sort_index' => null,
                'useOptions' => $useOptions,
                'is_collapsed' => true,
                'display_level' => 1,
            ];
        }

        return $columns;
    }

    // ------------------------------------------------------------------ 後始末

    /** 冪等のため、この定義の記録、添付、取り込みを消す。ファイルも消す。 */
    private function purge(): void
    {
        $defineId = $this->define->id;
        $files = AttachedFile::withTrashed()->where('ledger_define_id', $defineId)->get();
        foreach ($files as $file) {
            Storage::disk('public')->delete($file->path);
            Storage::disk('public')->delete(AttachedFilePathHelper::getThumbnailStoragePath($file->hashedbasename, $file->tenant_id));
        }
        AttachedFile::withTrashed()->where('ledger_define_id', $defineId)->forceDelete();

        $runIds = LedgerImportRun::query()->where('ledger_define_id', $defineId)->pluck('id');
        LedgerImportAttachment::query()->whereIn('ledger_import_id', $runIds)->delete();
        LedgerImportRun::query()->where('ledger_define_id', $defineId)->delete();

        $ledgerIds = Ledger::query()->where('ledger_define_id', $defineId)->pluck('id');
        if ($ledgerIds->isNotEmpty()) {
            // latestDiff の参照を外してから消す
            Ledger::query()->whereIn('id', $ledgerIds)->update(['latest_diff_id' => null]);
            LedgerDiff::query()->whereIn('ledger_id', $ledgerIds)->delete();
            Ledger::query()->whereIn('id', $ledgerIds)->delete();
        }
    }

    // ------------------------------------------------------------------ 値

    /** モックの EDIT_VALUES（添付の列 40〜43 を除く）。 */
    private function baseValues(): array
    {
        return [
            1 => 'INS-2026-00117', 2 => '第2成形ライン 主射出機 No.3', 3 => '2026-10-08', 4 => '2026-10-08 08:30', 5 => '田中 太郎', 6 => '日常',
            7 => '稼働中', 8 => ['異音'], 9 => 'KS-450 / 2019年製', 10 => "左側面のカバーに擦れ跡あり。\n固定ボルトの緩みは見られない。", 11 => '軽微', 12 => ['取付済み'], 13 => '室温 28℃、湿度やや高い',
            14 => 12.8, 15 => 62, 16 => 18.4, 17 => 200, 18 => 1450, 19 => 2.1, 20 => 68, 21 => 18240,
            22 => ['確認済み'], 23 => ['柵の施錠', 'センサー動作'], 24 => '全員着用', 25 => '2026-04-12', 26 => '03-5550-0123', 27 => '佐藤 花子',
            28 => '実施', 29 => 40, 30 => '2026-11-08', 31 => 'ISO VG 46', 32 => '前回交換: 吸入フィルタ', 33 => [],
            34 => '軽微', 35 => '左側面カバーの擦れ跡', 36 => '擦れ部を養生し、巡回頻度を増やす', 37 => '2026-10-08 08:50', 38 => '低', 39 => '田中 太郎',
            44 => '全景は西側から撮影', 45 => '山田 次郎', 46 => '03-5550-0234', 47 => '2026-10-15', 48 => '不要', 49 => '', 50 => '',
            51 => $this->long4()[1], 52 => $this->causes()[4],
            53 => ['清掃', '給油', '増し締め', '点検', '記録', '試運転', '校正'],
            54 => [$this->notes5()[0], $this->notes5()[3]],
            55 => ['トルクレンチ', 'テスター'], 56 => '油圧ユニット', 57 => $this->classes()[2],
        ];
    }

    private function suffixed(string $label): array
    {
        $values = $this->baseValues();
        $values[1] = sprintf('INS-2026-%05d', 117 + (++$this->numberSeq));
        $values[2] .= '【見本: '.$label.'】';

        return $values;
    }

    // ------------------------------------------------------------------ ファイルの生成

    /**
     * 1 件の添付を作り、content 用の [hashedBasename => 元の名前] と、後で AttachedFile にする行を返す。
     *
     * @return array{hash: string, name: string, row: array}
     */
    private function makeFile(int $columnId, string $name, AttachedFileStatus $status, string $userKey, string $createdAt): array
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $this->seq++;
        $number = $this->seq;
        $isImage = in_array($ext, ['jpg', 'jpeg', 'png'], true);
        $body = match (true) {
            $isImage => $this->imageBytes($number, $ext, 360, 270),
            $ext === 'pdf' => $this->pdfBytes($name),
            default => $this->csvBytes($name),
        };
        $hash = hash('sha256', $this->define->id.'|'.$columnId.'|'.$name.'|'.$number.'|'.random_bytes(8)).($ext !== '' ? '.'.$ext : '');
        $path = AttachedFilePathHelper::getAttachmentPath($this->define->id, $hash);
        Storage::disk('public')->put($path, $body);

        $noThumb = [AttachedFileStatus::THUMBNAIL_FAILED, AttachedFileStatus::INITIAL_PROCESSING, AttachedFileStatus::PENDING_INITIAL_PROCESSING];
        if ($isImage && ! in_array($status, $noThumb, true)) {
            Storage::disk('public')->put(
                AttachedFilePathHelper::getThumbnailStoragePath($hash),
                $this->imageBytes($number, $ext, 200, 150)
            );
        }

        $mime = match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'pdf' => 'application/pdf',
            'csv' => 'text/csv',
            default => 'application/octet-stream',
        };

        return [
            'hash' => $hash,
            'name' => $name,
            'row' => [
                'ledger_define_id' => $this->define->id,
                'column_id' => $columnId - 1,
                'filename' => $name,
                'hashedbasename' => $hash,
                'path' => $path,
                'mime' => $mime,
                'size' => strlen($body),
                'status' => $status,
                'contain_content' => false,
                'optimized' => false,
                'creator_id' => $this->users[$userKey]->id,
                'modifier_id' => $this->users[$userKey]->id,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ],
        ];
    }

    /** GD で色つきの画像を作り、中に番号を書く。 */
    private function imageBytes(int $number, string $ext, int $w, int $h): string
    {
        $small = imagecreatetruecolor(90, 68);
        $hue = ($number * 47) % 360;
        [$r, $g, $b] = $this->hsv($hue, 0.45, 0.85);
        imagefilledrectangle($small, 0, 0, 90, 68, imagecolorallocate($small, $r, $g, $b));
        [$r2, $g2, $b2] = $this->hsv(($hue + 40) % 360, 0.55, 0.55);
        imagefilledellipse($small, 62, 22, 30, 30, imagecolorallocate($small, $r2, $g2, $b2));
        imagefilledrectangle($small, 6, 44, 50, 62, imagecolorallocate($small, $r2, $g2, $b2));
        imagestring($small, 5, 8, 8, '#'.$number, imagecolorallocate($small, 255, 255, 255));

        $img = imagecreatetruecolor($w, $h);
        imagecopyresampled($img, $small, 0, 0, 0, 0, $w, $h, 90, 68);
        ob_start();
        $ext === 'png' ? imagepng($img) : imagejpeg($img, null, 82);
        $bytes = (string) ob_get_clean();

        return $bytes;
    }

    private function hsv(int $h, float $s, float $v): array
    {
        $c = $v * $s;
        $x = $c * (1 - abs(fmod($h / 60, 2) - 1));
        $m = $v - $c;
        [$r, $g, $b] = match (intdiv($h, 60)) {
            0 => [$c, $x, 0],
            1 => [$x, $c, 0],
            2 => [0, $c, $x],
            3 => [0, $x, $c],
            4 => [$x, 0, $c],
            default => [$c, 0, $x],
        };

        return [(int) (($r + $m) * 255), (int) (($g + $m) * 255), (int) (($b + $m) * 255)];
    }

    /** 開ける最小の PDF（1 ページ、英数字の文字のみ）。 */
    private function pdfBytes(string $name): string
    {
        $text = 'Sample checklist '.(++$this->seq);
        $stream = "BT /F1 18 Tf 50 120 Td ({$text}) Tj ET";
        $objs = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 200] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objs as $i => $obj) {
            $offsets[$i + 1] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n{$obj}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objs) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $off) {
            $pdf .= sprintf("%010d 00000 n \n", $off);
        }
        $pdf .= 'trailer << /Size '.(count($objs) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";

        return $pdf;
    }

    private function csvBytes(string $name): string
    {
        $rows = ['time,pressure_mpa,oil_temp_c'];
        $seed = crc32($name);
        for ($i = 0; $i < 24; $i++) {
            $rows[] = sprintf('%02d:00,%.1f,%d', $i, 12 + (($seed >> ($i % 8)) & 7) / 10, 55 + (($seed >> $i) & 15));
        }

        return implode("\n", $rows)."\n";
    }

    /** 日時を、いまから days 日前の指定時刻にする。 */
    private function ago(int $days, string $time = '17:42:00'): string
    {
        return now()->subDays($days)->format('Y-m-d').' '.$time;
    }

    // ------------------------------------------------------------------ 記録

    /**
     * 記録を作る。ledgerId が必要な AttachedFile 行は、記録を作ったあとに入れる。
     *
     * @param  array<int, array<int, array>>  $filesByColumn  列 ID => makeFile の戻り値の配列
     */
    private function saveLedger(array $values, array $filesByColumn, string $creatorKey): Ledger
    {
        $content = $values;
        foreach ([self::COL_PHOTO_ALL, self::COL_PHOTO_ABN, self::COL_SHEET, self::COL_LOG] as $col) {
            $content[$col] = [];
            foreach ($filesByColumn[$col] ?? [] as $f) {
                $content[$col][$f['hash']] = $f['name'];
            }
        }
        ksort($content);
        // モックの列番号（1 始まり）を、本番の列 ID（0 始まり。content の添字と同じ）に直す
        $content = array_combine(array_map(fn ($k) => $k - 1, array_keys($content)), $content);

        $result = app(WorkflowService::class)->saveDraft(
            null,
            $this->define->id,
            $content,
            [],
            $this->users[$creatorKey]->id,
        );
        /** @var Ledger $ledger */
        $ledger = $result['ledger'];

        foreach ($filesByColumn as $files) {
            foreach ($files as $f) {
                $file = new AttachedFile;
                $file->forceFill($f['row'] + ['ledger_id' => $ledger->id]);
                $file->save();
            }
        }

        return $ledger->refresh();
    }

    private function recordMockEdit(): int
    {
        $c = fn (int $col, string $name, AttachedFileStatus $st = AttachedFileStatus::COMPLETED, string $u = 'sales', int $d = 1, string $t = '17:42:00') => $this->makeFile($col, $name, $st, $u, $this->ago($d, $t));
        $S = AttachedFileStatus::class;

        $photoAbn = [
            $c(41, '擦れ跡_1.jpg', $S::COMPLETED, 'sales', 1, '17:42:00'),
            $c(41, '擦れ跡_2.jpg', $S::OCR_PROCESSING, 'sales', 1, '17:43:10'),
            $c(41, '擦れ跡_3.jpg', $S::PENDING_OCR, 'dev', 1, '17:44:20'),
            $c(41, '擦れ跡_4.jpg', $S::THUMBNAIL_FAILED, 'dev', 2, '09:10:00'),
            $c(41, '擦れ跡_5.jpg', $S::OPTIMIZING, 'inspector', 3, '14:05:00'),
            $c(41, 'カバー外側_1.jpg', $S::INITIAL_PROCESSING, 'inspector', 0, '08:55:00'),
        ];
        $logs = [];
        for ($i = 1; $i <= 12; $i++) {
            $st = match ($i) {
                3 => $S::EXTRACTION_FAILED,
                7 => $S::EXTRACTING,
                11 => $S::TIKA_FAILED,
                default => $S::COMPLETED,
            };
            $logs[] = $c(43, 'log_'.str_pad((string) $i, 2, '0', STR_PAD_LEFT).'.csv', $st, ['sales', 'dev', 'inspector'][$i % 3], 12 - $i, sprintf('%02d:%02d:00', 8 + $i % 9, $i * 4 % 60));
        }

        $ledger = $this->saveLedger($this->baseValues(), [
            40 => [$c(40, '全景_20261008.jpg', $S::COMPLETED, 'sales', 1, '17:40:00')],
            41 => $photoAbn,
            42 => [$c(42, '点検シート_10-08.pdf', $S::OCR_PROCESSING, 'dev', 1, '17:45:00')],
            43 => $logs,
        ], 'sales');

        return $ledger->id;
    }

    private function recordNoFiles(): int
    {
        return $this->saveLedger($this->suffixed('添付なし'), [], 'sales')->id;
    }

    private function recordMany(): int
    {
        $users = ['sales', 'dev', 'inspector', 'superadmin', 'admin'];
        $photos = [];
        for ($i = 1; $i <= 30; $i++) {
            $photos[] = $this->makeFile(41, '異常箇所_'.str_pad((string) $i, 2, '0', STR_PAD_LEFT).'.jpg', AttachedFileStatus::COMPLETED, $users[$i % 5], $this->ago(30 - $i, sprintf('%02d:%02d:00', 8 + $i % 10, $i * 2 % 60)));
        }

        return $this->saveLedger($this->suffixed('添付が多い（30 件）'), [41 => $photos], 'dev')->id;
    }

    private function recordImporting(): int
    {
        $c = fn (int $col, string $name) => $this->makeFile($col, $name, AttachedFileStatus::COMPLETED, 'sales', $this->ago(2));
        $ledger = $this->saveLedger($this->suffixed('添付待ちあり（取り込み中）'), [
            40 => [$c(40, '全景_20261008.jpg')],
            41 => [$c(41, '擦れ跡_1.jpg')],
        ], 'sales');

        $run = LedgerImportRun::query()->create([
            'ledger_define_id' => $this->define->id,
            'user_id' => $this->users['admin']->id,
            'mode' => LedgerImportMode::OVERWRITE,
            'original_filename' => '射出成形機_点検_取り込み.csv',
            'stored_path' => 'tenants/'.self::TENANT.'/imports/showcase.csv',
            'status' => LedgerImportStatus::QUEUED,
            'total_rows' => 10,
            'processed_rows' => 3,
        ]);

        // モックの f-42（点検チェックシート）の場面と同じ 3 件
        foreach ([
            ['点検シート_10-09.pdf', LedgerImportAttachmentStatus::PENDING],
            ['計測ログ_10-09.csv', LedgerImportAttachmentStatus::MISSING],
            ['全景_20261008.jpg', LedgerImportAttachmentStatus::DUPLICATE],
        ] as [$filename, $status]) {
            LedgerImportAttachment::query()->create([
                'ledger_import_id' => $run->id,
                'ledger_id' => $ledger->id,
                'column_id' => self::COL_SHEET - 1,
                'filename' => $filename,
                'status' => $status,
                'attached_file_id' => 0,
                'source_attached_file_id' => 0,
                'hashedbasename' => '',
            ]);
        }

        return $ledger->id;
    }

    /** 3 件の完了済み添付（全景 1、異常箇所 1、PDF 1）。 */
    private function lightFiles(string $userKey = 'sales'): array
    {
        $S = AttachedFileStatus::COMPLETED;

        return [
            40 => [$this->makeFile(40, '全景_20261008.jpg', $S, $userKey, $this->ago(3))],
            41 => [$this->makeFile(41, '擦れ跡_1.jpg', $S, $userKey, $this->ago(3, '17:50:00'))],
            42 => [$this->makeFile(42, '点検シート_10-08.pdf', $S, $userKey, $this->ago(2, '09:00:00'))],
        ];
    }

    private function recordApproved(): int
    {
        $ledger = $this->saveLedger($this->suffixed('承認済み（編集ロック）'), $this->lightFiles(), 'sales');
        $wf = app(WorkflowService::class);
        $inspector = $this->users['admin']->id; // 点検・承認の権限を持つのは、この定義のフォルダでは admin と superadmin だけ
        $approver = $this->users['superadmin']->id;
        try {
            $wf->requestInspection($ledger->id, $this->users['sales']->id, $inspector, '見本: 点検依頼');
            $wf->requestApproval($ledger->id, $approver, $inspector, '見本: 点検済み');
            $wf->approve($ledger->id, $approver, '見本: 承認');
        } catch (\Throwable $e) {
            $this->say('warn', '承認済みにできませんでした: '.$e->getMessage());
        }

        return $ledger->id;
    }

    private function recordPendingInspection(): int
    {
        $ledger = $this->saveLedger($this->suffixed('点検待ち'), $this->lightFiles('dev'), 'dev');
        try {
            app(WorkflowService::class)->requestInspection($ledger->id, $this->users['dev']->id, $this->users['admin']->id, '見本: 点検依頼');
        } catch (\Throwable $e) {
            $this->say('warn', '点検待ちにできませんでした: '.$e->getMessage());
        }

        return $ledger->id;
    }

    private function recordDraft(): int
    {
        $values = $this->suffixed('下書き（必須が一部未入力）');
        // 必須のうち 点検者(5)、油圧(14)、異常の区分(34)、報告先(45)、次回点検予定日(47) を空にする
        foreach ([5, 14, 34, 45, 47] as $id) {
            $values[$id] = '';
        }
        $values[53] = [];

        return $this->saveLedger($values, [], 'sales')->id;
    }

    private function recordLight(): int
    {
        return $this->saveLedger($this->suffixed('軽い（添付 3 件、すべて完了）'), $this->lightFiles('inspector'), 'inspector')->id;
    }
}
