<?php

/**
 * 一覧と詳細と編集の行き来（2026-11-21 の指摘 1、3、4、8）。
 * 1: 読むパネルを開いているあいだ、読んでいる記録の行に目印を付け続け、閉じたら外す。
 * 3: パネルを開くたびに絞り込みを決め直す（全文から絞る、詳細を表示からすべて）。
 * 4: 権限の無い人（操作が無い記録）には、承認と差し戻しの帯を出さない。行の名前は本物のリンク。
 * 8: 編集の「閉じる」は、出発点（?from=）に戻る。出発点が無ければその記録の詳細。
 */

use Illuminate\Support\Carbon;
use Tests\Browser\Support\V2World;

beforeEach(function () {
    Carbon::setTestNow('2026-11-07 09:00:00');
    $this->world = V2World::build($this->getTenant());
    $this->actingAs($this->world->user);
});

function flowListUrl($test): string
{
    return route('ledgerV2.byDefine', ['tenant' => $test->world->tenant->id, 'defineId' => $test->world->define->id], false);
}

it('読むパネルを開くと行に目印が付き、閉じると外れる', function () {
    $id = $this->world->ledger->id;
    $page = visit(flowListUrl($this))->resize(1280, 800)->wait(3);
    $page->script("window.dispatchEvent(new CustomEvent('ll-open-reader', { detail: { ledgerId: {$id}, columnId: null } }))");
    $page->wait(1);
    $open = $page->script("document.querySelectorAll('[data-ll-reading]').length");
    expect($open)->toBe(1);
    $page->script("document.querySelector('[data-ll-readpane-close]').click()");
    $page->wait(1);
    expect($page->script("document.querySelectorAll('[data-ll-reading]').length"))->toBe(0);
});

it('絞り込みは、開くたびに「全文」なら絞った状態、「詳細を表示」ならすべての項目になる', function () {
    $id = $this->world->ledger->id;
    $page = visit(flowListUrl($this))->resize(1280, 800)->wait(3);
    $filter = "Alpine.\$data(document.getElementById('ll-readpane')).filter";
    $page->script("window.dispatchEvent(new CustomEvent('ll-open-reader', { detail: { ledgerId: {$id}, columnId: null } }))");
    $page->wait(1);
    expect($page->script($filter))->toBe('all');
    $page->script("window.dispatchEvent(new CustomEvent('ll-open-reader', { detail: { ledgerId: {$id}, columnId: 0 } }))");
    $page->wait(1);
    expect($page->script($filter))->toBe('long');
});

it('操作が無い記録では、読むパネルに承認と差し戻しの帯が出ない', function () {
    $id = $this->world->ledger->id;
    $page = visit(flowListUrl($this))->resize(1280, 800)->wait(3);
    $page->script("window.dispatchEvent(new CustomEvent('ll-open-reader', { detail: { ledgerId: {$id}, columnId: null } }))");
    $page->wait(2);
    $visible = $page->script("(() => { const f = document.querySelector('[data-m=\"読む: 操作の帯\"]'); return !! f && f.offsetParent !== null; })()");
    expect($visible)->toBeFalse();
});

it('一覧の行の名前は同じタブの本物のリンクで、詳細の矢印は新しいタブで開き、関連は操作の列に無い', function () {
    $page = visit(flowListUrl($this))->resize(1280, 800)->wait(3);
    $m = $page->script("(() => ({
        link: document.querySelectorAll('[data-ll-record-link]').length,
        related: document.querySelectorAll('[data-ll-cell=\"actions\"] [data-ll-related]').length,
        detail: document.querySelectorAll('[data-ll-cell=\"actions\"] [data-ll-open-detail][target=_blank][rel~=noopener]').length,
        nameSameTab: document.querySelectorAll('[data-ll-record-link]:not([target])').length,
    }))()");
    expect($m['related'])->toBe(0);
    expect($m['detail'])->toBeGreaterThan(0);
    expect($m['nameSameTab'])->toBeGreaterThan(0);
    expect($m['link'])->toBeGreaterThan(0);
});

it('編集の「閉じる」は出発点に戻る', function (string $from, string $expect) {
    $tenant = $this->world->tenant->id;
    $id = $this->world->ledger->id;
    $params = ['tenant' => $tenant, 'ledgerId' => $id] + ($from === '' ? [] : ['from' => $from]);
    $page = visit(route('ledger.edit', $params, false))->resize(1280, 800)->wait(3);
    $page->script("Alpine.\$data(document.querySelector('[data-ll-form]')).leave()");
    $page->wait(3);
    $url = $page->script('location.pathname + location.search');
    // 一覧は ?focus= を読んだあと URL から外す。一覧の画面（/ledger-v2/）に着いたことを見る。
    expect($url)->toContain($expect === 'list' ? '/ledger-v2/' : '/ledger/'.$id);
    expect($url)->not->toContain('/edit');
})->with([['detail', 'detail'], ['list', 'list'], ['', 'detail']]);
