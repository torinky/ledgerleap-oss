<?php

/**
 * v2 の品質点検（quality-sweep.md）のうち、機械で判定できる項目。#601（v2 移行 P4）。
 *
 * 試験名の先頭に機能対応表の行の ID（V2Screens の id）が入る。人の点検は色、文言、使い心地に絞る。
 * 既知の欠陥は skip ではなく `todo` 相当の ->skip(理由 + Issue 番号) で印を付ける。直ったら外す。
 */

use Illuminate\Support\Carbon;
use Tests\Browser\Support\V2Screens;
use Tests\Browser\Support\V2World;

beforeEach(function () {
    Carbon::setTestNow('2026-11-07 09:00:00');
    $this->world = V2World::build($this->getTenant());
    $this->actingAs($this->world->user);
});

/**
 * 既知の欠陥。試験は消さず、Issue 番号を添えて飛ばす。直したら該当の行を消す（飛ばしたまま通るかは、行を消して確かめる）。
 * キーは「項目:画面の ID」。
 */
const V2_KNOWN = [
    'screenshot:FORM-create' => '#601 撮るたびに数画素の揺れが出る（約 2 回に 1 回。原因は未特定）。安定する撮り方が決まるまで基準を持たない',
    'screenshot:FORM-edit' => '#601 同上',
];

function v2SkipIfKnown(string $check, string $screen): void
{
    $key = $check.':'.V2Screens::all()[$screen]['id'];
    if (isset(V2_KNOWN[$key])) {
        test()->markTestSkipped('既知の欠陥 '.V2_KNOWN[$key]);
    }
}

function v2Path(string $screen, V2World $w): string
{
    return V2Screens::all()[$screen]['path']($w);
}

/**
 * 画面を開き、エラーページ（403、404、500）でないことを確かめてから返す。
 * 権限や固定データの不足でエラーページが開くと、以降の点検が空振りで通ってしまうため。
 */
function v2Visit(string $screen, V2World $w)
{
    $page = visit(v2Path($screen, $w));
    $text = (string) $page->script('document.body.innerText.slice(0, 80)');
    expect($text)->not->toMatch('/^\s*(403|404|419|500|503)\b/u', "{$screen} がエラーページになっている: {$text}");

    return $page;
}

/** 横あふれ量（px）。0 以下ならあふれていない。 */
const V2_OVERFLOW_JS = 'document.documentElement.scrollWidth - document.documentElement.clientWidth';

// ── 1. コンソールのエラーが無い ─────────────────────────────────────────
it('コンソールに JavaScript のエラーが出ない', function (string $screen) {
    v2SkipIfKnown('console', $screen);
    v2Visit($screen, $this->world)->assertNoJavaScriptErrors();
})->with(V2Screens::dataset());

// ── 2. 375px で横にあふれない ─────────────────────────────────────────
it('375px と 390px で横にあふれない', function (string $screen) {
    // 390px は #591（一覧が 546px に広がり、焦点が画面の外へ出た）の再発を止める
    $page = v2Visit($screen, $this->world);
    foreach ([375, 390] as $width) {
        $page->resize($width, 812)->wait(1);
        expect($page->script(V2_OVERFLOW_JS))->toBeLessThanOrEqual(0, "{$width}px で横にあふれた（px）");
    }
})->with(V2Screens::dataset());

// ── 3. Esc で重なりが閉じる ─────────────────────────────────────────────
const V2_VISIBLE_JS = "(sel) => { const el = document.querySelector(sel); return !! el && el.getClientRects().length > 0 && getComputedStyle(el).visibility !== 'hidden'; }";

function v2IsVisible($page, string $selector): bool
{
    return (bool) $page->script('('.V2_VISIBLE_JS.')('.json_encode($selector).')');
}

it('Esc で記事の読むドロワーが閉じる', function () {
    $page = v2Visit('台帳リスト（フォルダー）', $this->world)->wait(1);
    $page->script("window.dispatchEvent(new CustomEvent('ll-open-reader', { detail: { ledgerId: {$this->world->ledger->id}, columnId: null } }))");
    $page->wait(1);
    expect(v2IsVisible($page, '[data-ll-readpane]'))->toBeTrue();

    $page->keys('html > body', 'Escape')->wait(1);
    expect(v2IsVisible($page, '[data-ll-readpane]'))->toBeFalse();
})->group('LIST-esc');

it('行を展開したまま読むドロワーを開いても、前後の送りの順序に同じ記録が 2 度入らない', function () {
    $page = v2Visit('台帳リスト（フォルダー）', $this->world)->wait(1);
    $id = $this->world->ledger->id;
    // 行を展開する（本文 record-body も data-ll-record-id を持つ）。
    $page->script("(() => { const t = document.querySelector('[x-data*=\"openIds\"]'); const d = Alpine.\$data(t); d.openIds.push({$id}); window.llFetchRecordBody && window.llFetchRecordBody({$id}); })()");
    $page->wait(2);
    expect($page->script("document.querySelectorAll('[data-ll-record-id=\"{$id}\"]').length"))->toBeGreaterThan(1);

    $page->script("window.dispatchEvent(new CustomEvent('ll-open-reader', { detail: { ledgerId: {$id}, columnId: null } }))");
    $page->wait(1);
    $order = $page->script("(() => { const o = Alpine.\$data(document.querySelector('[data-ll-readpane]')).orderIds; return o.length === new Set(o).size; })()");
    expect($order)->toBeTrue();
})->group('LIST-reader-order');

it('Esc で台帳フォームのシートが閉じる', function () {
    $page = v2Visit('台帳リスト（台帳定義）', $this->world)->wait(1);
    $page->script("document.querySelector('a[href*=\"/ledger/edit/\"]').click()");
    $page->wait(2);
    expect(v2IsVisible($page, '[data-ll-form-sheet]'))->toBeTrue();

    $page->keys('html > body', 'Escape')->wait(2);
    expect(v2IsVisible($page, '[data-ll-form-sheet]'))->toBeFalse();
})->group('FORM-esc');

// ── 4. 焦点が下の帯に隠れない ───────────────────────────────────────────
it('末尾の入力欄に焦点を移しても、保存バーに隠れない', function (string $screen) {
    $page = v2Visit($screen, $this->world)->resize(375, 667)->wait(1);
    $gap = $page->script(<<<'JS'
(() => {
    const fields = [...document.querySelectorAll('[data-ll-form] input:not([type=hidden]):not([type=file]), [data-ll-form] textarea, [data-ll-form] select')]
        .filter((el) => el.getClientRects().length > 0 && ! el.disabled);
    const last = fields.at(-1);
    const bar = [...document.querySelectorAll('[data-ll-form-savebar]')].find((el) => el.getClientRects().length > 0);
    if (! last || ! bar) { return null; }
    last.focus();
    return bar.getBoundingClientRect().top - last.getBoundingClientRect().bottom;
})()
JS);
    expect($gap)->not->toBeNull('入力欄か保存バーが見つからない')->and($gap)->toBeGreaterThanOrEqual(0, '末尾の入力欄が保存バーに重なっている（px）: '.var_export($gap, true));
})->with(['FORM-create 台帳フォーム（新規）' => ['台帳フォーム（新規）'], 'FORM-edit 台帳フォーム（編集）' => ['台帳フォーム（編集）']]);

// ── 5. 狭い幅で詳細へ移ったら焦点が移る ─────────────────────────────────
it('375px で記事を開くと、焦点が読むドロワーの中へ移る', function () {
    v2SkipIfKnown('detail-focus', '台帳リスト（フォルダー）');
    $page = v2Visit('台帳リスト（フォルダー）', $this->world)->resize(375, 812)->wait(1);
    // 一覧の行を開き、行の中の「読む」ボタンを押す（行を開くまで、ボタンは描かれない）
    $page->script("document.querySelector('[id^=ledger-row-]').click()");
    $page->wait(1);
    $page->script("(() => { const b = [...document.querySelectorAll('*')].find((el) => el.getAttribute('@click')?.includes('ll-open-reader') && el.getClientRects().length > 0); if (b) { b.focus(); b.click(); } return !! b; })()");
    $page->wait(1);
    expect(v2IsVisible($page, '[data-ll-readpane]'))->toBeTrue('読むドロワーが開かない');
    expect($page->script("document.activeElement ? document.activeElement.tagName + '#' + document.activeElement.id + ' in=' + !! document.activeElement.closest('[data-ll-readpane]') : 'none'"))->toContain('in=true');
})->group('LIST-detail-focus');

// 閉じ方 2 通り（Esc と閉じるボタン）。#604: 閉じたら、焦点が一覧の記事の行へ戻る（開いたボタンは描き直しで差し替わるので、行の中なら戻ったとする）。
it('375px で読むドロワーを閉じると、焦点が一覧の記事の行へ戻る', function (string $how) {
    $page = v2Visit('台帳リスト（フォルダー）', $this->world)->resize(375, 812)->wait(1);
    $page->script("document.querySelector('[id^=ledger-row-]').click()");
    $page->wait(1);
    $page->script("(() => { const b = [...document.querySelectorAll('*')].find((el) => el.getAttribute('@click')?.includes('ll-open-reader') && el.getClientRects().length > 0); if (b) { b.focus(); b.click(); } return !! b; })()");
    $page->wait(1);
    expect(v2IsVisible($page, '[data-ll-readpane]'))->toBeTrue('読むドロワーが開かない');
    if ($how === 'Esc') {
        $page->keys('html > body', 'Escape')->wait(1);
    } else {
        $page->script("document.querySelector('[data-ll-readpane-close]').click()");
        $page->wait(1);
    }
    expect(v2IsVisible($page, '[data-ll-readpane]'))->toBeFalse('読むドロワーが閉じない');
    expect($page->script("(() => { const a = document.activeElement; if (! a || a === document.body) { return 'none'; } return a.closest('[id^=ledger-row-], [id^=ll-detail-]') ? 'in-row' : a.tagName + '#' + a.id; })()"))->toBe('in-row');
})->with(['Esc' => ['Esc'], '閉じるボタン' => ['button']])->group('LIST-detail-focus');

// ── 6. スクリーンショットの差分 ─────────────────────────────────────────
it('見た目が変わらない', function (string $screen) {
    v2SkipIfKnown('screenshot', $screen);
    $page = v2Visit($screen, $this->world)->resize(1280, 800)->wait(2);
    // 動きと点滅するカーソルを止める。止めないと、撮る瞬間で画が変わる
    $page->script("(() => { const s = document.createElement('style'); s.textContent = '*, *::before, *::after { animation: none !important; transition: none !important; caret-color: transparent !important; }'; document.head.appendChild(s); document.activeElement?.blur?.(); })()");
    $page->wait(3)->assertScreenshotMatches(false);
})->with(V2Screens::dataset());

// ── 7. G2 の画面が空振りで通らない（#630） ───────────────────────────────
it('取り込みのドロワーが ?openImport で開き、見出しが読める', function (int $width) {
    $page = v2Visit('取り込みのドロワー', $this->world)->resize($width, 812)->wait(2);
    expect(v2IsVisible($page, '[aria-labelledby=im-title]'))->toBeTrue('取り込みのドロワーが開かない');
    expect($page->script("document.querySelector('#im-title')?.innerText ?? ''"))->not->toBe('');
})->with([1280, 375])->group('IM-A02');

it('通知とタスクの画面に、タブと本文が出る', function (string $screen) {
    $page = v2Visit($screen, $this->world)->resize(1280, 800)->wait(2);
    expect($page->script("document.querySelectorAll('[role=tab]').length"))->toBeGreaterThan(0, "{$screen} にタブが無い");
})->with(['通知（一覧）', 'タスク（未処理）'])->group('AP-N01');
