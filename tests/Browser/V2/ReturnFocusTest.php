<?php

/**
 * 詳細から「リストに戻る」で一覧へ戻ったとき、元の記録の行へ送り、フォーカスを当て、使い終えたら URL から外す。
 * 一覧に無い番号（権限の無い記録、別の台帳）は、何も出さず、URL だけ外す。
 */

use Illuminate\Support\Carbon;
use Tests\Browser\Support\V2World;

beforeEach(function () {
    Carbon::setTestNow('2026-11-07 09:00:00');
    $this->world = V2World::build($this->getTenant());
    $this->actingAs($this->world->user);
});

function returnListUrl($test, int $focus): string
{
    return route('ledgerV2.byDefine', ['tenant' => $test->world->tenant->id, 'defineId' => $test->world->define->id, 'focus' => $focus], false);
}

it('詳細の「リストに戻る」は、元の記録の番号を添えて一覧へ戻す', function () {
    $show = route('ledger.show', ['tenant' => $this->world->tenant->id, 'ledgerId' => $this->world->ledger->id], false);
    $page = visit($show)->resize(1280, 800)->wait(2);
    $href = $page->script("document.querySelector('[data-ll-detail-bar] a[data-m=\"詳細: リストに戻る\"]').getAttribute('href')");
    expect($href)->toContain('focus='.$this->world->ledger->id);
});

it('一覧は、戻った記録の行にフォーカスを当て、URL から focus を外す', function (int $width) {
    $id = $this->world->ledger->id;
    $page = visit(returnListUrl($this, $id))->resize($width, 800)->wait(3);
    $m = $page->script('(() => ({
        active: document.activeElement ? document.activeElement.id : null,
        url: location.search,
    }))()');
    expect($m['active'])->toBeIn(['ledger-row-'.$id, 'ledger-card-'.$id]);
    expect($m['url'])->not->toContain('focus=');
})->with([1280, 375]);

it('一覧に無い番号が来ても、何もせずに URL だけ外す', function () {
    $page = visit(returnListUrl($this, 99999999))->resize(1280, 800)->wait(4);
    $m = $page->script("(() => ({
        marked: document.querySelectorAll('.ll-return-mark').length,
        url: location.search,
    }))()");
    expect($m['marked'])->toBe(0);
    expect($m['url'])->not->toContain('focus=');
});
