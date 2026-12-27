<?php

/**
 * CSV の取り込み前の確認で、対象のレコードの例を開く（#633）。
 *
 * 幅 1280 と 375 で、更新、承認済み、取り込まない行の「対象を見る」を開き、前後の値と理由が見えること、
 * 横にあふれないことを見る。JS のエラーは見ない（アップロードの完了を直に伝えるので、Livewire のアップロードの
 * 管理が、始めた記録の無い完了としてエラーを出す）。例の中身と権限による出し分けは LedgerImportTargetSamplesTest が見る。
 */

use App\Enums\WorkflowStatus;
use App\Jobs\Ledger\RunImportPreflightJob;
use App\Models\Ledger;
use App\Services\Ledger\LedgerImportCheckCsv;
use App\Services\Ledger\LedgerImportPreflightStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Tests\Browser\Support\V2World;

beforeEach(function () {
    Carbon::setTestNow('2026-11-07 09:00:00');
    $this->world = V2World::build($this->getTenant());
    $this->world->define->forceFill(['workflow_enabled' => true])->save();
    $this->actingAs($this->world->user);
    // 確認結果の CSV を、実際の置き場に残さない。
    Storage::fake(LedgerImportCheckCsv::DISK);

    $record = fn (array $content, WorkflowStatus $status) => Ledger::factory()->create([
        'ledger_define_id' => $this->world->define->id,
        'content' => $content,
        'status' => $status,
        'creator_id' => $this->world->user->id,
        'modifier_id' => $this->world->user->id,
    ])->id;

    $rows = [['[[[id]]]', '件名', '備考']];
    $rows[] = [$record(['会議室の備品の発注', '佐藤が担当'], WorkflowStatus::DRAFT), '会議室の備品の発注', '高橋が担当'];
    $rows[] = [$record(['複合機の保守契約', '年額 120,000円'], WorkflowStatus::APPROVED), '複合機の保守契約', '年額 132,000円'];
    $rows[] = [$record(['名刺の増刷', ''], WorkflowStatus::APPROVED), '名刺の増刷', '営業部 200枚'];
    $long = str_repeat('見積書を添えて、金額の根拠を書き足してから出してください。', 6);
    $rows[] = [$record(['長い備考の例', $long.'期限は月末。'], WorkflowStatus::DRAFT), '長い備考の例', $long.'期限は翌月10日。'];
    for ($i = 1; $i <= 21; $i++) {
        $rows[] = [$record(["消耗品の発注 {$i}", '佐藤が担当'], WorkflowStatus::DRAFT), "消耗品の発注 {$i}", '鈴木が担当'];
    }
    $rows[] = ['EXP-0099', '読めない ID', ''];
    $rows[] = ['999999999', '別の台帳の ID', ''];

    $this->csv = implode("\n", array_map(
        fn (array $row) => implode(',', array_map(fn ($cell) => '"'.$cell.'"', $row)),
        $rows,
    ))."\n";
});

it('対象を開くと、行番号、前後の値、取り込まない理由が見え、横にあふれない', function (int $width) {
    $url = route('ledgerV2.byDefine', ['tenant' => $this->world->tenant->id, 'defineId' => $this->world->define->id], false);
    $page = visit($url)->resize($width, 812)->wait(3);
    $page->script("Livewire.all().find((c) => c.el.matches('[data-import=\"root\"]')).\$wire.openModal()");
    $page->wait(2);
    // 試験用の HTTP サーバーはファイルの受信に対応していない。一時ファイルを直に置き、アップロードの完了だけを画面から伝える。
    $upload = UploadedFile::fake()->createWithContent('import.csv', $this->csv);
    $name = TemporaryUploadedFile::generateHashNameWithOriginalNameEmbedded($upload);
    FileUploadConfiguration::storage()->putFileAs(FileUploadConfiguration::path(), $upload, $name);
    $signed = json_encode(TemporaryUploadedFile::signPath($name), JSON_THROW_ON_ERROR);
    $page->script("Livewire.all().find((c) => c.el.matches('[data-import=\"root\"]')).\$wire.call('_finishUpload', 'importFile', [{$signed}], false)");
    $page->wait(3);

    // 試験ではキューを止めてあるので、積まれた確認をここで動かす。画面は自分で結果を取りに来る。
    $jobs = Queue::pushed(RunImportPreflightJob::class);
    expect($jobs)->toHaveCount(1);
    $jobs->first()->handle(app(LedgerImportPreflightStore::class));
    $page->wait(4);
    $page->script("Livewire.all().find((c) => c.el.matches('[data-import=\"root\"]')).\$wire.goToPreflightStep()");
    $page->wait(2);

    $page->script("document.querySelectorAll('[data-import=\"targets\"] > button').forEach((b) => b.click())");
    $page->wait(1);

    $lists = $page->script("[...document.querySelectorAll('[data-m=\"取り込み: 対象の一覧\"]')].filter((el) => el.offsetParent !== null).map((el) => el.innerText)");
    expect($lists)->toHaveCount(3);
    [$updated, $rejected, $approved] = $lists;
    expect($updated)->toContain('23件のうち、先頭の20件')->toContain('佐藤が担当 → 高橋が担当')->toContain('期限は翌月10日。')
        ->and($rejected)->toContain('EXP-0099')->toContain(__('ledger.import_drawer.targets_rejected_invalid_id'))
        ->toContain(__('ledger.import_drawer.targets_rejected_not_in_ledger'))
        ->and($approved)->toContain('年額 120,000円 → 年額 132,000円')->toContain('営業部 200枚');

    // 全件の CSV は、対象の一覧の近くから受け取れる。
    $csv = $page->script("(() => { const a = document.querySelector('[data-import=\"check-csv\"] a'); return a && a.offsetParent !== null ? a.innerText.trim() + ' ' + a.pathname : null; })()");
    expect($csv)->toContain(__('ledger.import_drawer.check_csv_button'))->toContain('/ledger/import-check/');

    $overflow = $page->script("[...document.querySelectorAll('[data-m=\"取り込み: 対象の一覧\"], [data-m=\"取り込み: 対象の一覧\"] [role=region]')].filter((el) => el.scrollWidth > el.clientWidth + 1).length");
    expect($overflow)->toBe(0)
        ->and($page->script('document.documentElement.scrollWidth <= window.innerWidth'))->toBeTrue();
})->with([1280, 375]);
