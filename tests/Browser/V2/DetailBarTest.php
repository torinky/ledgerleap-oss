<?php

/**
 * 記録の詳細の下の帯と、送ったあとのレコード名（#636 S2、AP-D18 から AP-D20、AP-D22）。
 * 寸法は、モックのメモ 内部の設計メモ §12.3（高さ 630）。数 px の差は許す。
 */

use Illuminate\Support\Carbon;
use Tests\Browser\Support\V2World;

beforeEach(function () {
    Carbon::setTestNow('2026-11-07 09:00:00');
    $this->world = V2World::build($this->getTenant());
    $this->actingAs($this->world->user);
});

const DETAIL_BAR_JS = <<<'JS'
(() => {
    const h = (el) => el ? Math.round(el.getBoundingClientRect().height) : null;
    const main = document.querySelector('[data-ll-detail-v2] main');
    const bar = document.querySelector('[data-ll-detail-bar]');
    const tools = document.querySelector('[data-ll-detail-tools] .ll-rb-bar');
    const ident = document.querySelector('[data-ll-detail-tools] .ll-rb-ident');
    return {
        tools: h(tools), bar: h(bar), barBg: bar ? getComputedStyle(bar).backgroundColor : null,
        handle: bar && bar.querySelector('.ll-db-handle') ? getComputedStyle(bar.querySelector('.ll-db-handle')).display : null,
        identShown: !! ident && ident.getClientRects().length > 0,
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        mainClient: main ? main.clientHeight : null, mainScroll: main ? main.scrollHeight : null,
        barTop: bar ? Math.round(bar.getBoundingClientRect().top) : null, innerH: innerHeight,
    };
})()
JS;

function detailBarUrl($test): string
{
    return route('ledger.show', ['tenant' => $test->world->tenant->id, 'ledgerId' => $test->world->ledger->id], false);
}

it('下の帯と道具の帯の高さが、幅ごとにメモの表と合う', function (int $width, int $barClosed, int $tools) {
    $page = visit(detailBarUrl($this))->resize($width, 630)->wait(2);
    $m = $page->script(DETAIL_BAR_JS);
    fwrite(STDERR, "\n[w=$width] ".json_encode($m)."\n");
    expect($m['bar'])->toBeBetween($barClosed - 6, $barClosed + 6);
    expect($m['overflow'])->toBeLessThanOrEqual(0);
    // 道具の帯は、メモ §12.3 の値。数 px の差は許す。
    expect($m['tools'])->toBeBetween($tools - 6, $tools + 6);
})->with([[1280, 53, 83], [960, 69, 45], [640, 69, 45], [375, 69, 123]]);

it('狭い幅は引き上げると 117px 前後になり、「この内容で新規作成」に届く', function () {
    $page = visit(detailBarUrl($this))->resize(375, 630)->wait(2);
    expect($page->script("document.querySelector('[data-ll-detail-bar]').getBoundingClientRect().height"))->toBeBetween(63, 75);
    $page->script("document.querySelector('.ll-db-handle').click()");
    $page->wait(1);
    expect($page->script("document.querySelector('[data-ll-detail-bar]').getBoundingClientRect().height"))->toBeBetween(110, 125);
    $page->script("document.querySelector('.ll-db-more button').click()");
    $page->wait(1);
    expect($page->script("(() => { const a = document.querySelector('[data-ll-duplicate-narrow]'); return !! a && a.getClientRects().length > 0; })()"))->toBeTrue();
});

it('見出しが画面の外へ出ると、道具の帯の左にレコード名が出る', function (int $width) {
    $page = visit(detailBarUrl($this))->resize($width, 630)->wait(2);
    expect($page->script(DETAIL_BAR_JS)['identShown'])->toBeFalse();
    $page->script("(() => { const m = document.querySelector('[data-ll-detail-v2] main'); const f = document.createElement('div'); f.style.height = '2000px'; m.appendChild(f); m.scrollTop = 400; })()");
    $page->wait(1);
    expect($page->script(DETAIL_BAR_JS)['identShown'])->toBeTrue();
})->with([1280, 375]);

it('送ったあと（帯の左にレコード名が出た状態）の道具の帯は、640 と 960 で 83px 前後', function (int $width) {
    $page = visit(detailBarUrl($this))->resize($width, 630)->wait(2);
    $page->script("(() => { const m = document.querySelector('[data-ll-detail-v2] main'); const f = document.createElement('div'); f.style.height = '2000px'; m.appendChild(f); m.scrollTop = 400; })()");
    $page->wait(1);
    $m = $page->script(DETAIL_BAR_JS);
    fwrite(STDERR, "\n[sent w=$width] ".json_encode($m)."\n");
    expect($m['identShown'])->toBeTrue()->and($m['tools'])->toBeBetween(40, 90);
})->with([640, 960]);
